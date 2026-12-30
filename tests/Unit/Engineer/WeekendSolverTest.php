<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\PartPrices;
use App\Engineer\PartSchedule;
use App\Engineer\PrizeTable;
use App\Engineer\RacedCars;
use App\Engineer\SmokeCost;
use App\Engineer\SmokeRisk;
use App\Engineer\WeekendProblem;
use App\Engineer\WeekendSolver;
use App\Engineer\Worth;
use App\Service\WearAdvisorService;
use App\Tests\Support\Weekends;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Scenario from WeekendSolver
 */
#[CoversClass(WeekendSolver::class)]
#[CoversClass(WeekendProblem::class)]
#[CoversClass(Worth::class)]
final class WeekendSolverTest extends TestCase
{
    /** @return array{Scenario, array{options: non-empty-list<Scenario>, advised: int, chosen: int}} */
    private static function solve(WeekendProblem $problem): array
    {
        $result = (new WeekendSolver($problem, Weekends::wear(), Weekends::CONTRIBUTION))->solve();

        return [$result['options'][$result['chosen']], $result];
    }

    /**
     * Every combination takes minutes, so a run checks one in thirty-one, spread over all of them;
     * WEEKEND_MATRIX=full checks all 1,440.
     *
     * @return iterable<string, array{WeekendProblem}>
     */
    public static function combinations(): iterable
    {
        $i = 0;
        foreach (self::everyCombination() as $name => $weekend) {
            if (getenv('WEEKEND_MATRIX') === 'full' || $i++ % 31 === 0) {
                yield $name => [Weekends::problem(...$weekend)];
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    private static function everyCombination(): iterable
    {
        $wears = [
            'fresh car' => Weekends::parts([], 10),
            'worn car' => Weekends::parts(['Engine' => 78, 'Brakes' => 67, 'Gearbox' => 66], 50),
            'one part blocks testing' => Weekends::parts(['Engine' => 92], 45),
            'everything nearly gone' => Weekends::parts([], 88),
        ];
        foreach (['stay', 'promote'] as $objective) {
            foreach ($wears as $car => $parts) {
                foreach ([null, 'do', 'skip'] as $testing) {
                    foreach ([null, 'do', 'skip'] as $smoking) {
                        foreach ([false, true] as $locked) {
                            foreach ([1, 5, 14] as $left) {
                                foreach ([1_500_000, 30_000_000] as $cash) {
                                    foreach (['Amateur', 'Pro', 'Rookie'] as $division) {
                                        if ($left !== 14 && $division !== 'Amateur') {
                                            continue;
                                        }
                                        $name = implode(' · ', [
                                            $objective, $car, 'test ' . ($testing ?? 'open'),
                                            'smoke ' . ($smoking ?? 'open'), $locked ? 'car updated' : 'car open',
                                            $left . ' left', '$' . $cash, $division,
                                        ]);
                                        yield $name => [[
                                            'objective' => $objective,
                                            'parts' => $parts,
                                            'testing' => $testing,
                                            'smoking' => $smoking,
                                            'locked' => $locked,
                                            'cash' => $cash,
                                            'division' => $division,
                                            'levelsLast' => $division !== 'Rookie',
                                            'session' => $division === 'Rookie' ? null : Weekends::problem()->session,
                                        ], $left];
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    #[DataProvider('combinations')]
    public function testEveryLineOfEveryPlanAddsUp(WeekendProblem $p): void
    {
        [$chosen, $result] = self::solve($p);
        $wear = Weekends::wear();

        foreach ($result['options'] as $option) {
            $session = $option['test'] === 'none' ? 0 : WeekendSolver::SESSION_COST;
            $balance = $p->cash;
            foreach ($option['rows'] as $i => $row) {
                self::assertSame(array_sum(array_column($row['replaced'], 'cost')), $row['repairs']);
                self::assertSame($i === 0 ? $p->committed + $p->spend + $session : $p->committed, $row['running']);
                $balance += $row['income'] - $row['running'] - $row['repairs'];
                self::assertSame($balance, $row['balance']);
            }
            self::assertSame($option['rows'][0]['repairs'] + $session, $option['spend']);
            self::assertEqualsWithDelta(
                $balance - max(0, $balance - 50_000_000) * 0.25,
                $option['end'],
                1,
            );
            self::assertLessThanOrEqual($p->energyCap, $option['ctr']);
            if ($option['headroom'] >= 0) {
                self::assertLessThanOrEqual($option['limit'] + 1.0, $option['score']);
            } elseif ($option['headroom'] < -1_000_000) {
                // A dollar short is fined a thousand: only when every plan is short is the limit this low.
                self::assertLessThan(-300_000_000.0, $option['limit'], 'short of money with a cheaper plan untried');
            }

            $swapped = array_column($option['rows'][0]['replaced'], 'part');
            foreach ($option['steps'] as $part => $steps) {
                self::assertCount(count($p->races), $steps);
                $step = $steps[0];
                $level = $p->parts[$part]['level'];
                self::assertSame(!in_array($step['kind'], ['keep', 'smoke'], true), in_array($part, $swapped, true));
                self::assertLessThanOrEqual($level + 1, $step['level']);

                // The part's race, worked out again from the wear model alone.
                $test = 0.15 * $option['laps'];
                $before = $p->parts[$part]['start'] + ($option['test'] === 'first' ? $test : 0);
                $start = match ($step['kind']) {
                    'keep', 'smoke' => $before,
                    'free_downgrade' => floor($before * (1 - 0.15 * ($level - $step['level'])) + 1e-9),
                    default => 0.0,
                };
                $race = round($wear->raceWear(
                    (float) ($p->races[0]['base'][$part] ?? 0),
                    $step['level'],
                    1.0,
                    $option['ctr'],
                ), 1);
                $end = $start + ($option['test'] === 'after' ? $test : 0) + $race;
                self::assertSame(
                    $step['kind'] === 'smoke',
                    WearAdvisorService::percent($end) >= 100,
                    $part . ' ends at ' . $end,
                );
                if ($option['test'] === 'after') {
                    self::assertLessThanOrEqual(90, $start + 0.15 * max(0, $option['laps'] - 50));
                }
                if ($option['test'] === 'first') {
                    self::assertLessThanOrEqual(90, $p->parts[$part]['start']);
                    self::assertLessThanOrEqual(99, $before);
                }
            }
            if ($p->locked) {
                self::assertSame([], $swapped);
            }
        }

        $tests = array_column($result['options'], 'test');
        if ($p->testing === 'skip') {
            self::assertSame('none', $chosen['test']);
        }
        if ($p->testing === 'do' && array_diff($tests, ['none']) !== []) {
            self::assertNotSame('none', $chosen['test']);
        }
        if ($p->smoking === 'do' && !$p->locked) {
            $same = array_filter(
                $result['options'],
                static fn (array $o): bool => $p->testing === null || ($o['test'] !== 'none') === ($p->testing === 'do'),
            );
            self::assertSame(in_array(true, array_column($same, 'smokes'), true), $chosen['smokes']);
        }
        if ($p->smoking === 'skip' && !$p->locked) {
            self::assertNotContains('smoke', array_map(
                static fn (array $s): string => $s[0]['kind'],
                $chosen['steps'],
            ));
        }
        $advised = $result['options'][$result['advised']];
        if (array_any($result['options'], static fn (array $o): bool => $o['headroom'] >= 0)) {
            self::assertGreaterThanOrEqual(0, $advised['headroom'], 'advice the money cannot carry');
        }
    }

    /** With parts at a price places pay for, Stay ends no weaker than it starts, for less than like for like. */
    public function testStayKeepsTheStrengthForLessThanReplacingLikeForLike(): void
    {
        $p = Weekends::problem(['testing' => 'skip', 'energyCap' => 0, 'prices' => self::prices(0.4)]);
        [$plan] = self::solve($p);

        $like = 0;
        foreach (Weekends::PARTS as $part => $level) {
            $wear = 40.0;
            foreach ($p->races as $race) {
                $wear += round((float) ($race['base'][$part] ?? 0), 1);
                if (WearAdvisorService::percent($wear) >= 100) {
                    $like += $p->prices[$part][$level];
                    $wear = round((float) ($race['base'][$part] ?? 0), 1);
                }
            }
        }

        self::assertGreaterThanOrEqual(-0.5, $plan['held']);
        self::assertLessThan($like, array_sum(array_column($plan['rows'], 'repairs')));
    }

    /**
     * Stay may not buy a level up for a part that still finishes, and a cheap one is worth having: driving harder just to
     * wear the old part out would be a way around that.
     */
    public function testNoRiskIsTakenOnlyToWearAPartOut(): void
    {
        $at = static fn (int $start, float $pace, int $cap): array => self::solve(Weekends::problem([
            'prices' => self::prices(0.1),
            'races' => array_map(static fn (array $race): array => ['pace' => $pace] + $race, Weekends::problem()->races),
            'testing' => 'skip',
            'parts' => Weekends::parts([], $start),
            'energyCap' => $cap,
        ]))[0];
        foreach ([60, 70, 76, 80] as $start) {
            $none = $at($start, 0.0, 30);
            self::assertSame([0, 0], [$none['ctr'], $none['later']], 'parts at ' . $start);
            // Hardly any pace in it, hardly anything to gain.
            self::assertLessThan(
                $at($start, 1e-6, 0)['score'] + WeekendSolver::TIE,
                $at($start, 1e-6, 30)['score'],
                'parts at ' . $start,
            );
        }
    }

    /** Holding the car is only worth so much: past twice what the places pay, Stay lets strength go. */
    public function testStayDoesNotHoldTheCarAtAnyPrice(): void
    {
        [$plan] = self::solve(Weekends::problem(['prices' => self::prices(3.0)]));

        self::assertLessThan(-1.0, $plan['held']);
        self::assertEqualsWithDelta(2.0 * PrizeTable::perPlace('Amateur'), $plan['rate'], 1.0);
    }

    /** @return array<string, array<int, int>> */
    private static function prices(float $times): array
    {
        return array_map(
            static fn (array $prices): array => array_map(static fn (int $x): int => (int) ($x * $times), $prices),
            Weekends::problem()->prices,
        );
    }

    /** @return iterable<string, array{string, int, float}> */
    public static function seasons(): iterable
    {
        yield 'stay' => ['stay', 30_000_000, 0.4];
        yield 'stay with little money' => ['stay', 4_000_000, 0.7];
        yield 'promote' => ['promote', 30_000_000, 1.0];
        yield 'promote with little money' => ['promote', 4_000_000, 1.0];
    }

    /**
     * The plan is made again before every race. Whoever does what it says each time must end the season as well off as
     * the first one said, never short of money on the way: a target that moves with the car would drift.
     */
    #[DataProvider('seasons')]
    public function testFollowingTheAdviceEveryRaceEndsWhereTheFirstPlanSaid(
        string $objective,
        int $cash,
        float $times,
    ): void {
        $season = [
            'objective' => $objective, 'session' => null, 'prices' => self::prices($times), 'levelsLast' => false,
        ];
        $start = Weekends::problem(['cash' => $cash] + $season, 7);
        $levels = array_map(static fn (array $part): int => $part['level'], $start->parts);
        [$first] = self::solve($start);

        $parts = $start->parts;
        $raced = [];
        $plan = $first;
        $gained = 0.0;
        $risked = 0.0;
        foreach ($start->races as $i => $race) {
            [$plan] = self::solve(Weekends::problem([
                'races' => array_slice($start->races, $i),
                'cash' => $cash,
                'parts' => $parts,
                'raced' => new RacedCars(array_map(floatval(...), $levels), $levels, $raced),
            ] + $season));
            self::assertGreaterThanOrEqual(0, $plan['headroom'], 'short of money at race ' . $race['race']);
            $cash = $plan['rows'][0]['balance'];
            $risked += $plan['ctr'] * $start->placesPerCtr($race);
            foreach ($plan['steps'] as $part => $steps) {
                $parts[$part] = ['level' => $steps[0]['level'], 'start' => $steps[0]['end'] / 10];
                foreach (Weekends::CONTRIBUTION[$part] as $attribute => $points) {
                    $gained += $points * $race['demand'][$attribute] / array_sum($race['demand'])
                        * ($steps[0]['level'] - $levels[$part]);
                }
            }
            $raced[] = [
                'race' => $race['race'],
                'levels' => array_map(static fn (array $part): int => $part['level'], $parts),
            ];
        }

        $promised = $first['ctr'] * $start->placesPerCtr($start->races[0]);
        foreach (array_slice($start->races, 1) as $race) {
            $promised += $first['later'] * $start->placesPerCtr($race);
        }
        // The money places bring is in the bank already: what is left to count is what the objective adds to it.
        $value = static fn (float $strength, float $risked, int $end): float => $end + PrizeTable::perPlace('Amateur')
            * ($objective === 'promote'
                ? (WeekendSolver::DEAREST_PROMOTE - 1) * ($strength * Worth::placesPerPha('Amateur') + $risked)
                : min(0.0, $strength) * Worth::placesPerPha('Amateur'));
        self::assertGreaterThan(
            $value($first['strength'] * count($start->races), $promised, $first['end']) - 500_000,
            $value($gained, $risked, $plan['end']),
        );
    }

    /** A session after the update wears the car before the race does: a part that then smokes starts smoking sooner. */
    public function testASmokingPartIsPricedWithTheTestItRan(): void
    {
        $p = Weekends::problem([
            'testing' => 'do',
            'energyCap' => 0,
            'cash' => 1_100_000,
            'committed' => 0,
            'prices' => self::prices(50.0),
            'parts' => array_map(
                static fn (array $part): array => ['level' => 1, 'start' => 40],
                Weekends::problem()->parts,
            ),
            'races' => [Weekends::race(17, ['Engine' => 12.0] + array_fill_keys(array_keys(Weekends::PARTS), 10.0))],
        ]);
        $worn = $p->parts;
        $worn['Engine']['start'] = 74;
        $p = Weekends::problem(['parts' => $worn] + get_object_vars($p), 1);
        [, $result] = self::solve($p);
        $after = array_find(
            $result['options'],
            static fn (array $o): bool => $o['test'] === 'after' && $o['steps']['Engine'][0]['kind'] === 'smoke',
        );
        self::assertNotNull($after);

        $risk = SmokeRisk::for(74 + 15, $after['race_wear']['Engine'], 60);
        self::assertNotNull($risk);
        $lost = SmokeCost::price($risk, 0.012, 5.0, PrizeTable::perPlace('Amateur'), $p->racePrize)['total'];
        $tested = Worth::testing('Amateur', 100, 1)[0] * Worth::placesPerPha('Amateur');
        self::assertSame(
            $p->income + (int) round($tested * PrizeTable::perPlace('Amateur')) - $lost,
            $after['rows'][0]['income'],
        );
    }

    /** A part worn past the race may be let go whatever the advice, as long as it would not likely break. */
    public function testLettingAPartSmokeIsOnOfferEvenWhenSwappingIsBetter(): void
    {
        $offered = 0;
        foreach (['stay', 'promote'] as $objective) {
            foreach (range(60, 90, 3) as $start) {
                $with = ['objective' => $objective, 'parts' => Weekends::parts(['Engine' => $start], 20), 'session' => null];
                [$advised, $result] = self::solve(Weekends::problem($with));
                [$let] = self::solve(Weekends::problem(['smoking' => 'do'] + $with));
                $smoking = array_find($result['options'], static fn (array $o): bool => $o['smokes']);
                $name = $objective . ' at ' . $start;
                self::assertSame($smoking !== null, $let['smokes'], $name);
                if ($smoking === null) {
                    continue;
                }
                $offered += $advised['smokes'] ? 0 : 1;
                self::assertSame('smoke', $let['steps']['Engine'][0]['kind'], $name);
                self::assertLessThanOrEqual($advised['score'] + WeekendSolver::TIE, $let['score'], $name);
                $risk = SmokeRisk::for($start, $let['race_wear']['Engine'], 60);
                self::assertFalse($risk?->likelyBreak(), $name);
            }
        }
        self::assertGreaterThan(2, $offered);
    }

    /** GPRO charges a session once a race: laps left over after it has run only cost their wear. */
    public function testLapsLeftOverFromAPaidSessionAreFree(): void
    {
        $session = Weekends::problem()->session;
        self::assertNotNull($session);
        $spend = static function (int $cost) use ($session): array {
            $options = Weekends::advice(['session' => ['laps' => 20, 'cost' => $cost] + $session])->options;

            return array_map(
                static fn (array $o): int => $o['spend'] - $o['rows'][0]['repairs'],
                array_column($options, null, 'test'),
            );
        };

        self::assertSame(['none' => 0, 'first' => 0, 'after' => 0], $spend(0));
        self::assertSame(['none' => 0, 'first' => 1_000_000, 'after' => 1_000_000], $spend(WeekendSolver::SESSION_COST));
    }

    /** A slow host gets a plan for every way to run the weekend, only less polished ones. */
    public function testEveryOptionIsPlannedEvenWithNoTimeLeft(): void
    {
        $problem = Weekends::problem(['objective' => 'promote', 'cash' => 6_000_000]);
        $solve = static fn (float ...$patience): array
            => (new WeekendSolver($problem, Weekends::wear(), Weekends::CONTRIBUTION))->solve(...$patience);

        $rushed = $solve(0.0);
        $usual = $solve();

        self::assertSame(array_column($usual['options'], 'test'), array_column($rushed['options'], 'test'));
        foreach ($rushed['options'] as $option) {
            self::assertLessThanOrEqual($option['limit'] + 1.0, $option['score']);
        }
    }

    public function testAFreshCarHasNothingToLetSmoke(): void
    {
        [$plan, $result] = self::solve(Weekends::problem(['smoking' => 'do', 'parts' => Weekends::parts([], 10)]));

        self::assertNotContains(true, array_column($result['options'], 'smokes'));
        self::assertFalse($plan['smokes']);
    }

    public function testPromoteBuysMoreStrengthThanStayAndKeepsItsReserve(): void
    {
        [$stay] = self::solve(Weekends::problem());
        [$promote] = self::solve(Weekends::problem(['objective' => 'promote']));

        self::assertGreaterThan($stay['strength'], $promote['strength']);
        self::assertLessThan($stay['end'], $promote['end']);
        self::assertGreaterThanOrEqual(10_000_000, $promote['end']);
    }

    public function testNearTheRelegationLineRiskIsWorthMore(): void
    {
        [$safe] = self::solve(Weekends::problem());
        [$raised] = self::solve(Weekends::problem(['raised' => true]));

        self::assertGreaterThanOrEqual($safe['ctr'], $raised['ctr']);
    }

    /** The test wears the old Engine, which is on its way out anyway: a new part must not carry it. */
    public function testTestingFirstLeavesTheNewPartClean(): void
    {
        $p = Weekends::problem(['testing' => 'do', 'parts' => Weekends::parts(['Engine' => 75], 20)]);
        [, $result] = self::solve($p);
        $by = array_column($result['options'], null, 'test');

        self::assertGreaterThan($by['after']['score'] - WeekendSolver::TIE, $by['first']['score']);
    }

    public function testAPartAboveNinetyLeavesOnlyTheUpdateFirst(): void
    {
        $p = Weekends::problem(['parts' => Weekends::parts(['Engine' => 91]), 'testing' => 'do']);
        $solver = new WeekendSolver($p, Weekends::wear(), Weekends::CONTRIBUTION);
        $result = $solver->solve();

        self::assertSame(0, $solver->lapsBeforeUpdate());
        self::assertSame(['none', 'after'], array_values(array_unique(array_column($result['options'], 'test'))));
        self::assertNotSame('keep', $result['options'][$result['chosen']]['steps']['Engine'][0]['kind']);
    }

    /** 85 + 0.15 a lap reaches 90 at lap 33; one 50-lap stint may still start there, and 99 stops it at 93. */
    public function testASessionOnAWornCarIsCutToTheLapsGproAllows(): void
    {
        $p = Weekends::problem(['parts' => Weekends::parts(['Engine' => 85])]);

        self::assertSame(80, (new WeekendSolver($p, Weekends::wear(), Weekends::CONTRIBUTION))->lapsBeforeUpdate());
    }

    public function testExtraWearIsPricedByTheSeasonItShortens(): void
    {
        $solver = new WeekendSolver(Weekends::problem(), Weekends::wear(), Weekends::CONTRIBUTION);
        $result = $solver->solve();
        $plan = $result['options'][$result['chosen']];
        $blocking = null;
        $solver->resume($plan);

        self::assertSame(0, $solver->costOfWear($plan, static fn (): float => 0.0));
        self::assertGreaterThan(0, $solver->costOfWear($plan, static fn (): float => 9.0));
        self::assertNull($solver->costOfWear($plan, static fn (): float => 95.0, $blocking));
        self::assertNotNull($blocking);
    }

    /** Where cash is short a dollar counts for more: wear and places have to be priced in the same one. */
    public function testWearAndPlacesArePricedInTodaysMoney(): void
    {
        $p = Weekends::problem(['objective' => 'promote', 'cash' => 6_000_000, 'session' => null]);
        $solver = new WeekendSolver($p, Weekends::wear(), Weekends::CONTRIBUTION);
        $result = $solver->solve();
        $plan = $result['options'][$result['chosen']];
        $solver->resume($plan);
        self::assertGreaterThan(0.0, array_sum(array_slice($plan['prices'], 0, count($p->races) + 1)));

        $next = $plan['ctr_next'] ?? null;
        self::assertNotNull($next);
        self::assertEqualsWithDelta(
            $plan['place_now'] * $p->placesPerCtr($p->races[0]) * ($next['ctr'] - $plan['ctr']),
            $next['gain'],
            1.0,
        );
        // Ten points of risk are only wear: asked either way they cost the same, but for the parts they wear out.
        $wear = Weekends::wear();
        $extra = $solver->costOfWear($plan, static fn (string $part, int $level): float =>
            round($wear->raceWear($p->races[0]['base'][$part] ?? 0.0, $level, 1.0, $next['ctr']), 1)
                - round($wear->raceWear($p->races[0]['base'][$part] ?? 0.0, $level, 1.0, $plan['ctr']), 1));
        if ($extra !== null) {
            self::assertGreaterThanOrEqual($next['cost'] - 2, $extra);
            self::assertLessThan(2 * max(100_000, $next['cost']), $extra);
        }
    }

    /** The Cockpit's card and the engineer's plan speak of the same car: at the plan's own risk they never differ. */
    public function testAskedAtThePlansOwnRiskASwapIsThePlans(): void
    {
        foreach ([1_500_000, 6_000_000, 30_000_000] as $cash) {
            $p = Weekends::problem([
                'testing' => 'skip',
                'smoking' => 'skip',
                'cash' => $cash,
                'parts' => Weekends::parts(['Engine' => 78, 'Brakes' => 85, 'Gearbox' => 81], 60),
            ]);
            $solver = new WeekendSolver($p, Weekends::wear(), Weekends::CONTRIBUTION);
            $result = $solver->solve();
            $plan = $result['options'][$result['chosen']];
            $solver->resume($plan);

            foreach ($plan['steps'] as $part => $steps) {
                self::assertSame($steps[0], $solver->swapAt($plan, $part, $plan['ctr'], 0.0));
            }
            self::assertNotSame('keep', $solver->swapAt($plan, 'Cooling', $plan['ctr'], 30.0)['kind']);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            yield 'weekend ' . $seed => [$seed];
        }
    }

    /**
     * Every testing option at every risk with every sequence of part changes for both parts, tried one by one, with
     * the money counted race by race. Half the weekends have too little of it for all they would like to do.
     */
    #[DataProvider('seeds')]
    public function testNoWeekendBeatsTheAdvice(int $seed): void
    {
        mt_srand($seed);
        $races = [];
        for ($n = 15; $n <= 17; $n++) {
            $races[] = Weekends::race($n, ['Engine' => mt_rand(250, 450) / 10, 'Brakes' => mt_rand(250, 450) / 10]);
        }
        $rates = ['Engine' => 0.17, 'Brakes' => 0.19];
        $promoting = $seed % 3 === 0;
        $p = Weekends::problem([
            'objective' => $promoting ? 'promote' : 'stay',
            'races' => $races,
            'season' => $races,
            'division' => 'Elite',
            'parts' => [
                'Engine' => ['level' => 2, 'start' => mt_rand(30, 90)],
                'Brakes' => ['level' => 2, 'start' => mt_rand(30, 90)],
            ],
            'prices' => ['Engine' => PartPrices::for('Engine'), 'Brakes' => PartPrices::for('Brakes')],
            'energyCap' => 3,
            // No prize to price a smoke with, so none is weighed.
            'racePrize' => 0,
            'levelsLast' => false,
            'cash' => $seed % 2 === 0 ? 20_000_000 : mt_rand(300_000, 2_500_000),
            'income' => $seed % 2 === 0 ? 9_500_000 : 2_600_000,
            'seasonStart' => 0,
            'session' => [
                'rates' => $rates, 'laps' => 100, 'asked' => false, 'cost' => WeekendSolver::SESSION_COST,
            ],
        ]);
        $solver = new WeekendSolver($p, Weekends::wear(), Weekends::CONTRIBUTION);
        $result = $solver->solve();

        $perPlace = PrizeTable::perPlace('Elite');
        $perPha = Worth::placesPerPha('Elite');
        // What the solver is asked to weigh: places in dollars, less what is spent.
        $place = $perPlace * ($promoting ? WeekendSolver::DEAREST_PROMOTE : 1);

        $most = [];
        $calm = [];
        foreach (['none' => 0, 'first' => $solver->lapsBeforeUpdate(), 'after' => 100] as $test => $laps) {
            if ($test === 'first' && $laps < 5) {
                continue;
            }
            $gained = $test === 'none' ? [0.0, 0.0, 0.0] : Worth::testing('Elite', $laps, 3);
            $session = $test === 'none' ? 0 : WeekendSolver::SESSION_COST;
            foreach (range(0, 3) as $ctr) {
                foreach ([0, 3] as $later) {
                    $risk = [$ctr, $later, $later];
                    $paths = [];
                    foreach (['Engine', 'Brakes'] as $part) {
                        $paths[] = self::everyPath($p, $part, $risk, $test, $laps, $rates[$part]);
                    }
                    foreach ($paths[0] as [$cost, $strength, $forced]) {
                        foreach ($paths[1] as [$other, $stronger, $pushed]) {
                            $cash = $p->cash;
                            $score = -$session;
                            $short = false;
                            foreach ($races as $i => $race) {
                                $repairs = $cost[$i] + $other[$i];
                                $places = ($strength[$i] + $stronger[$i] + $gained[$i]) * $perPha
                                    + $risk[$i] * $p->placesPerCtr($race);
                                $cash -= $repairs + ($i === 0 ? $session : 0);
                                $short = $short || $cash < ($i === 0 ? 0 : $p->committed);
                                $cash += $p->income + $places * $perPlace - $p->committed;
                                $score += $places * $place - $repairs;
                            }
                            if (!$promoting) {
                                // Strength given up costs as much again as the places it takes.
                                $score += min(0.0, array_sum($strength) + array_sum($stronger) + array_sum($gained))
                                    * $perPha * $perPlace;
                            }
                            if (!$short && $cash >= $p->committed) {
                                $most[$test][$ctr . '/' . $later] = max($most[$test][$ctr . '/' . $later] ?? -INF, $score);
                                if (!$forced && !$pushed) {
                                    $calm[$test][$ctr . '/' . $later] = max(
                                        $calm[$test][$ctr . '/' . $later] ?? -INF,
                                        $score,
                                    );
                                }
                            }
                        }
                    }
                }
            }
        }

        foreach ($result['options'] as $option) {
            $known = $most[$option['test']] ?? null;
            self::assertSame($known !== null, $option['headroom'] >= 0, $option['test']);
            if ($known === null) {
                continue;
            }
            $at = $option['ctr'] . '/' . $option['later'];
            self::assertLessThanOrEqual($known[$at] + 10.0, $option['score']);
            self::assertGreaterThanOrEqual($known[$at] - WeekendSolver::TIE / 2, $option['score']);
            // The risk is the best one for a car no part of which was worn out on purpose.
            $driven = $calm[$option['test']] ?? $known;
            self::assertGreaterThanOrEqual(max($driven) - 2 * WeekendSolver::TIE, $driven[$at] ?? -INF);
        }
    }

    /**
     * What one part can do over the races left: what it costs and how much stronger than now it is, race by race.
     *
     * @param list<int> $risk
     * @return list<array{list<int>, list<float>, bool}> and whether an upgrade came only because of the risk
     */
    private static function everyPath(
        WeekendProblem $p,
        string $part,
        array $risk,
        string $test,
        int $laps,
        float $rate,
    ): array {
        $wear = Weekends::wear();
        $level = $p->parts[$part]['level'];
        $session = (int) round($rate * $laps * 10);
        $open = [[$level, $p->parts[$part]['start'] * 10 + ($test === 'first' ? $session : 0), [], [], false]];
        foreach ($p->races as $i => $race) {
            $extra = $i === 0 && $test === 'after' ? $session : 0;
            $room = $extra > 0 ? 900 - (int) round($rate * 500) : 990;
            $load = [];
            $least = [];
            for ($to = 1; $to <= 9; $to++) {
                $load[$to] = $extra + (int) round(10 * $wear->raceWear($race['base'][$part], $to, 1.0, $risk[$i]));
                $least[$to] = $extra + (int) round(10 * $wear->raceWear($race['base'][$part], $to, 1.0, 0));
            }
            $adds = 0.0;
            foreach (Weekends::CONTRIBUTION[$part] as $attribute => $points) {
                $adds += $points * $race['demand'][$attribute] / array_sum($race['demand']);
            }
            $next = [];
            foreach ($open as [$from, $start, $costs, $strength, $forced]) {
                $finishes = $start <= $room && $start + $least[$from] <= 990;
                $moves = [[$from, $start, 0]];
                for ($to = 1; $to <= min(9, $from + 1); $to++) {
                    // Stay does not buy a level up for a part that still finishes.
                    if ($to <= $from || $p->promoting() || $start > $room || $start + $load[$from] > 990) {
                        $moves[] = [$to, 0, $p->prices[$part][$to]];
                    }
                }
                for ($to = 1; $to < $from; $to++) {
                    $moves[] = [$to, PartSchedule::downgraded($start, $from - $to), 0];
                }
                foreach ($moves as [$to, $begins, $cost]) {
                    if ($begins <= $room && $begins + $load[$to] <= 990) {
                        $next[] = [
                            $to,
                            $begins + $load[$to],
                            [...$costs, $cost],
                            [...$strength, $adds * ($to - $level)],
                            $forced || ($to > $from && $finishes && !$p->promoting()),
                        ];
                    }
                }
            }
            $open = $next;
        }

        return array_map(static fn (array $path): array => [$path[2], $path[3], $path[4]], $open);
    }
}
