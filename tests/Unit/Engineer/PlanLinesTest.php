<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\Course;
use App\Engineer\Money;
use App\Engineer\PlanLines;
use App\Engineer\RaceEngineer;
use App\Engineer\SeasonPlan;
use App\Engineer\WeekendAdvice;
use App\Engineer\WeekendSolver;
use App\Tests\Support\Weekends;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlanLines::class)]
#[CoversClass(WeekendAdvice::class)]
#[CoversClass(SeasonPlan::class)]
#[CoversClass(Course::class)]
final class PlanLinesTest extends TestCase
{
    private const array ENERGY = ['cap' => 30, 'estimate' => false, 'start' => 95];

    /** @return array<string, mixed> */
    private static function testing(WeekendAdvice $weekend): array
    {
        return PlanLines::testing($weekend, 'Losail', 'tunes for Monza (race 7)', 114);
    }

    /**
     * The defect this planner replaces: a test beside parts judged without its wear.
     *
     * @param array<string, mixed> $with
     */
    #[DataProvider('weekends')]
    public function testEveryLineSpeaksOfTheSamePlan(array $with): void
    {
        $weekend = Weekends::advice($with);
        $plan = $weekend->plan();
        $testing = self::testing($weekend);
        $parts = PlanLines::parts($weekend);
        $smoke = PlanLines::smoke($weekend, 114);

        self::assertSame($plan['test'] !== 'none', !str_starts_with($testing['answer'], 'Skip')
            && $testing['answer'] !== 'Testing blocked');
        $counted = [$parts['reason'] ?? '', $smoke['reason'] ?? ''];
        foreach ($counted as $reason) {
            if (str_contains($reason, 'on lap') || str_contains($reason, 'below 100')) {
                self::assertSame($plan['test'] !== 'none', str_contains($reason, 'the test'), $reason);
            }
        }
        foreach ($weekend->moves(['free_downgrade', 'downgrade', 'sidegrade']) as $part => $step) {
            self::assertStringContainsString($part . ' → L' . $step['level'], $parts['answer'] ?? '');
        }
        foreach (array_keys($weekend->moves(['smoke'])) as $part) {
            self::assertStringContainsString($part, $smoke['answer'] ?? '');
        }
        self::assertSame('CTR ' . $plan['ctr'], PlanLines::ctr($weekend, self::ENERGY, 0)['answer']);
        self::assertStringContainsString(
            Money::short($plan['end']),
            PlanLines::cash($weekend, SeasonPlan::from($weekend, []))['answer'],
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function weekends(): iterable
    {
        $worn = Weekends::parts(['Engine' => 78, 'Brakes' => 67, 'Gearbox' => 66], 50);
        foreach (['stay', 'promote'] as $objective) {
            foreach ([null, 'do', 'skip'] as $testing) {
                foreach (['worn' => $worn, 'blocked' => Weekends::parts(['Engine' => 92])] as $car => $parts) {
                    yield $objective . ' · ' . ($testing ?? 'open') . ' · ' . $car => [
                        ['objective' => $objective, 'testing' => $testing, 'parts' => $parts],
                    ];
                }
            }
        }
    }

    public function testChoosingToTestSaysWhatItCostsAndWhenToRunIt(): void
    {
        $line = self::testing(Weekends::advice([
            'testing' => 'do', 'parts' => Weekends::parts(['Engine' => 78, 'Brakes' => 67], 40),
        ]));

        self::assertContains($line['answer'], ['Test at Losail, then update the car', 'Update the car, then test at Losail']);
        self::assertStringStartsWith('Your call', $line['reason']);
        self::assertStringContainsString('laps, tunes for Monza (race 7)', $line['reason']);
        self::assertSame('$1M', $line['figure']);
        self::assertSame(['item' => 'testing', 'chosen' => 'do', 'season' => 114, 'race' => 4], $line['choice'] ?? null);
    }

    /** A part above 90 % closes the session on an updated car, and only an update opens it before that. */
    public function testAPartAboveNinetyBlocksOnlyAnUpdatedCar(): void
    {
        $parts = Weekends::parts(['Engine' => 92]);
        $locked = self::testing(Weekends::advice(['parts' => $parts, 'locked' => true, 'testing' => 'do']));
        $open = self::testing(Weekends::advice(['parts' => $parts, 'testing' => 'do']));

        self::assertSame('Testing blocked', $locked['answer']);
        self::assertSame('Engine at 92 %; GPRO allows no testing above 90 %', $locked['reason']);
        self::assertSame('Update the car, then test at Losail', $open['answer']);
        self::assertStringContainsString('Engine at 92 %', $open['reason']);
    }

    public function testTurningDownTheSmokeSaysWhatItCostsAndCanBeUndone(): void
    {
        $smoking = null;
        foreach (range(60, 80) as $start) {
            $with = ['parts' => Weekends::parts(['Engine' => $start]), 'testing' => 'skip'];
            $weekend = Weekends::advice($with);
            if ($weekend->moves(['smoke']) !== []) {
                $smoking = $with;
                break;
            }
        }
        self::assertNotNull($smoking, 'no start wear makes smoking the best plan');

        $let = PlanLines::smoke(Weekends::advice($smoking), 114);
        $declined = Weekends::advice(['smoking' => 'skip'] + $smoking);
        $line = PlanLines::smoke($declined, 114);

        self::assertStringStartsWith('Let the Engine', $let['answer'] ?? '');
        self::assertSame(
            ['item' => 'smoke', 'chosen' => null, 'season' => 114, 'race' => 4, 'offer' => 'skip'],
            $let['choice'] ?? [],
        );
        self::assertSame([], $declined->moves(['smoke']));
        self::assertStringStartsWith("Don't let the Engine", $line['answer'] ?? '');
        self::assertStringStartsWith('Your call', $line['reason'] ?? '');
        self::assertSame('skip', $line['choice']['chosen'] ?? null);
    }

    /** Whatever the advice, the manager may let a worn part go and see the whole weekend planned on it. */
    public function testASmokeTheAdviceTurnsDownIsStillOfferedWithItsPrice(): void
    {
        $with = ['parts' => Weekends::parts(['Engine' => 78]), 'session' => null, 'objective' => 'promote'];
        $weekend = Weekends::advice($with);
        self::assertSame([], $weekend->moves(['smoke']));
        $offer = PlanLines::smoke($weekend, 114);

        self::assertSame("Don't let the Engine smoke", $offer['answer'] ?? null);
        self::assertMatchesRegularExpression(
            '/^It would (be about [\d.]+ places worse over the season|work out about even)/',
            $offer['reason'] ?? '',
        );
        self::assertSame(['do', null], [$offer['choice']['offer'] ?? null, $offer['choice']['chosen'] ?? null]);

        $let = Weekends::advice(['smoking' => 'do'] + $with);
        $line = PlanLines::smoke($let, 114);
        self::assertSame(['Engine'], array_keys($let->moves(['smoke'])));
        self::assertSame('Let the Engine smoke this race', $line['answer'] ?? null);
        self::assertStringStartsWith('Your call; ', $line['reason'] ?? '');
        self::assertSame('do', $line['choice']['chosen'] ?? null);
        $rows = PlanLines::options($let);
        self::assertSame('No test, let parts smoke', $rows[$let->chosen]['label']);
        self::assertTrue($rows[$let->chosen]['chosen']);
    }

    public function testAskingAFreshCarToSmokeSaysThereIsNothingTo(): void
    {
        $line = PlanLines::smoke(Weekends::advice(['smoking' => 'do', 'parts' => Weekends::parts([], 10)]), 114);

        self::assertSame('No part to let smoke', $line['answer'] ?? null);
        self::assertSame('do', $line['choice']['chosen'] ?? null);
        self::assertNull(PlanLines::smoke(Weekends::advice(['parts' => Weekends::parts([], 10)]), 114));
    }

    /** Whatever the rest of the weekend, a choice made is on the card, with the button that takes it back. */
    public function testTurningDownTheSmokeIsShownEvenWhenNothingWouldSmoke(): void
    {
        foreach ([[], ['testing' => 'do'], ['parts' => Weekends::parts([], 5)]] as $with) {
            $line = PlanLines::smoke(Weekends::advice(['smoking' => 'skip'] + $with), 114);

            self::assertNotNull($line);
            self::assertStringStartsWith("Don't let", $line['answer']);
            self::assertStringStartsWith('Your call', $line['reason']);
            self::assertSame('skip', $line['choice']['chosen'] ?? null);
        }
        self::assertNull(PlanLines::smoke(Weekends::advice(['parts' => Weekends::parts([], 5)]), 114));
    }

    public function testAMissingSessionIsOnlyBlamedOnWearWhenAPartIsWorn(): void
    {
        $unknown = self::testing(Weekends::advice(['session' => null]));
        $worn = self::testing(Weekends::advice(['session' => null, 'parts' => Weekends::parts(['Engine' => 95])]));

        self::assertSame(['No test planned', 'Its wear on this car is not known'], [$unknown['answer'], $unknown['reason']]);
        self::assertSame('Testing blocked', $worn['answer']);
        self::assertStringContainsString('Engine at 95 %', $worn['reason']);
    }

    public function testLapsLeftOverFromAPaidSessionCostNothingMore(): void
    {
        $session = ['laps' => 40, 'cost' => 0] + (Weekends::problem()->session ?? []);

        self::assertSame('free', self::testing(Weekends::advice(['testing' => 'do', 'session' => $session]))['figure']);
    }

    public function testAnUpdatedCarOffersNoSwapsSmokeOrUpgrades(): void
    {
        $weekend = Weekends::advice(['locked' => true, 'objective' => 'promote', 'parts' => Weekends::parts(['Engine' => 85])]);

        self::assertSame('Car updated', PlanLines::parts($weekend)['answer'] ?? null);
        self::assertStringContainsString('Engine reaches 100 %', PlanLines::parts($weekend)['reason'] ?? '');
        self::assertNull(PlanLines::smoke($weekend, 114));
        self::assertNull(PlanLines::upgrades($weekend));
    }

    public function testTheOptionsMarkTheAdviceAndTheManagersCall(): void
    {
        $weekend = Weekends::advice(['testing' => 'do']);
        $rows = PlanLines::options($weekend);

        self::assertCount(count($weekend->options), $rows);
        self::assertSame([$weekend->advised], array_keys(array_filter(array_column($rows, 'advised'))));
        self::assertSame([$weekend->chosen], array_keys(array_filter(array_column($rows, 'chosen'))));
        self::assertSame('—', $rows[$weekend->advised]['against']);
        self::assertStringContainsStringIgnoringCase('test', $rows[$weekend->chosen]['label']);
        self::assertStringNotContainsString('No test', $rows[$weekend->chosen]['label']);
    }

    /** The advice is the best option the money carries, so nothing beats it by more than a tie. */
    public function testNoOptionInTheTableBeatsTheAdvice(): void
    {
        foreach (self::weekends() as [$with]) {
            $weekend = Weekends::advice($with);
            $best = $weekend->options[$weekend->advised];
            foreach ($weekend->options as $option) {
                if ($option['headroom'] >= 0) {
                    self::assertLessThanOrEqual($best['score'] + WeekendSolver::TIE, $option['score']);
                }
            }
        }
    }

    public function testCtrOffersItsValueUnlessAlreadySet(): void
    {
        $weekend = Weekends::advice();
        $ctr = $weekend->plan()['ctr'];

        self::assertNull(PlanLines::ctr($weekend, self::ENERGY, $ctr)['action']);
        self::assertSame(
            ['label' => 'Use ' . $ctr, 'href' => '/engineer?cockpit_risk=' . $ctr],
            PlanLines::ctr($weekend, self::ENERGY, $ctr + 1)['action'],
        );
    }

    /**
     * @param array{0: string, 1: int, 2: ?string} $course
     */
    #[DataProvider('courses')]
    public function testACourseSaysWhetherItPays(array $course, bool $goes, string $answer, string $reason): void
    {
        [$name, $cost, $choice] = $course;
        $offer = Course::driver(
            [['name' => $name, 'cost' => $cost, 'gains' => ['concentration' => 5.0, 'motivation' => 50.0]]],
            'Amateur',
            10,
            100_000.0,
            $choice,
        );
        self::assertNotNull($offer);
        $line = PlanLines::course(Weekends::advice(), $offer, 'training', 114);

        self::assertSame($goes, $offer->goes());
        self::assertSame($answer, $line['answer']);
        self::assertSame($reason, $line['reason']);
        self::assertSame('training', $line['choice']['item'] ?? null);
        self::assertSame($choice, $line['choice']['chosen'] ?? null);
    }

    /** @return iterable<string, array{array{string, int, ?string}, bool, string, string}> */
    public static function courses(): iterable
    {
        // 5 concentration x 0.69 PHA x 0.24 places x 10 races x $100k = $828k; motivation moves no lap time.
        yield 'pays' => [['Yoga', 700_000, null], true, 'Train driver: Yoga', 'Worth about $828k in places over 10 races'];
        yield 'does not' => [
            ['Yoga', 900_000, null], false, 'Skip driver training', 'Yoga: only worth about $828k in places over 10 races',
        ];
        yield 'your call to go' => [
            ['Yoga', 900_000, 'do'], true, 'Train driver: Yoga', 'Your call; worth about $828k in places over 10 races',
        ];
        yield 'your call to skip' => [
            ['Yoga', 700_000, 'skip'], false, 'Skip driver training',
            'Yoga: your call; worth about $828k in places over 10 races',
        ];
    }

    public function testACourseTheSeasonCannotCarryIsSkipped(): void
    {
        $course = Course::driver(
            [['name' => 'Yoga', 'cost' => 700_000, 'gains' => ['concentration' => 5.0]]],
            'Amateur',
            10,
            100_000.0,
            null,
        )?->unaffordable();
        self::assertNotNull($course);

        self::assertFalse($course->goes());
        self::assertStringContainsString(
            'but the season cannot pay for it',
            PlanLines::course(Weekends::advice(), $course, 'training', 114)['reason'],
        );
    }

    /** The best driver course is the one that returns most over its cost, not the biggest or the cheapest. */
    public function testTheDriverCourseIsPickedOnItsReturn(): void
    {
        $course = Course::driver([
            ['name' => 'Cheap', 'cost' => 100_000, 'gains' => ['concentration' => 0.5]],
            ['name' => 'Best', 'cost' => 500_000, 'gains' => ['stamina' => 4.0]],
            ['name' => 'Dear', 'cost' => 2_000_000, 'gains' => ['stamina' => 6.0]],
        ], 'Amateur', 10, 200_000.0, null);

        self::assertSame('Best', $course?->name);
        self::assertNull(Course::driver([], 'Amateur', 10, 200_000.0, null));
    }

    public function testStaffTrainEfficiencyWhenItIsOffered(): void
    {
        $rows = [
            ['value' => 'concentration', 'name' => 'Concentration training', 'cost' => '750000'],
            ['value' => 'efficiency', 'name' => 'Efficiency training', 'cost' => '1000000'],
        ];
        $course = Course::staff($rows, 153_846.0, null);

        self::assertSame('Efficiency training', $course?->name);
        self::assertSame(17, $course->races);
        self::assertFalse($course->pays());
        self::assertSame('Concentration training', Course::staff([$rows[0]], 1.0, null)?->name);
        self::assertNull(Course::staff([], 1.0, null));
    }

    /** "Later in the season" is only said of a plan that does upgrade later. */
    public function testHoldingAnUpgradeBackSaysWhetherOneComes(): void
    {
        $dear = array_map(
            static fn (array $prices): array => array_map(static fn (int $price): int => $price * 100, $prices),
            Weekends::problem()->prices,
        );
        $last = PlanLines::upgrades(Weekends::advice(['objective' => 'promote', 'prices' => $dear, 'session' => null], 1));
        self::assertSame('No upgrade this race', $last['answer'] ?? null);
        self::assertSame('None gains enough places for its price', $last['reason']);

        $later = null;
        foreach ([2_500_000, 3_000_000, 4_000_000, 6_000_000] as $cash) {
            $weekend = Weekends::advice(['objective' => 'promote', 'cash' => $cash, 'session' => null]);
            if ($weekend->moves(['upgrade']) === []) {
                $later = PlanLines::upgrades($weekend);
                break;
            }
        }
        self::assertSame('The money gains more places later in the season', $later['reason'] ?? null);
    }

    public function testTheSavedPlanReadsThePlanInForce(): void
    {
        $weekend = Weekends::advice(['objective' => 'promote', 'testing' => 'do']);
        $plan = SeasonPlan::from($weekend, [3 => 'stay', 4 => 'promote']);
        $option = $weekend->plan();

        self::assertSame(SeasonPlan::VERSION, $plan['v']);
        self::assertSame($option['rows'], $plan['rows']);
        self::assertSame($option['end'], $plan['end']);
        self::assertSame($option['headroom'] < 0 ? 'short' : 'fits', $plan['mode']);
        self::assertSame(max(0, $option['headroom']), $plan['envelope']);
        self::assertSame(array_sum(array_column($weekend->moves(['upgrade']), 'cost')), $plan['upgrades']);
        self::assertSame([], $plan['partial']);
        self::assertSame([3 => 'stay', 4 => 'promote'], $plan['objectives']);
    }

    public function testATrackWithoutWearFiguresIsNamedInTheSavedPlan(): void
    {
        $races = Weekends::problem()->races;
        $races[2]['base'] = null;
        $plan = SeasonPlan::from(Weekends::advice(['races' => $races]), []);

        self::assertSame([$races[2]['track_name'] . ' counted as an average track'], $plan['partial']);
    }

    public function testHeadroomIsTheThinnestRaceAgainstItsTarget(): void
    {
        $rows = [['balance' => 5], ['balance' => 3], ['balance' => 9]];

        self::assertSame(1, SeasonPlan::headroom($rows, 2, 7));
        self::assertSame(-1, SeasonPlan::headroom($rows, 2, 10));
    }

    public function testEveryPlanLineBelongsToAStep(): void
    {
        $weekend = Weekends::advice(['objective' => 'promote', 'parts' => Weekends::parts(['Engine' => 78])]);
        foreach ([PlanLines::parts($weekend), PlanLines::upgrades($weekend), self::testing($weekend)] as $line) {
            if ($line !== null) {
                self::assertSame(RaceEngineer::STEPS[$line['key']], $line['step']);
            }
        }
    }
}
