<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\BoostPlanner;
use App\Engineer\RacedCars;
use App\Engineer\WeekendProblem;
use App\Engineer\WeekendSolver;
use App\Service\CarWearService;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Level 1 wears 1.02^CTR, so a base-10 part wears 10.0 a race at CTR 0 and 72.45 at CTR 100. Over 60 laps one
 * stint adds (3 / 60) x 62.45 = 3.12, two add 6.24 and three add 9.37.
 */
#[CoversClass(BoostPlanner::class)]
final class BoostPlannerTest extends TestCase
{
    private const int LAPS = 60;

    private BoostPlanner $planner;
    private CarWearService $wear;

    protected function setUp(): void
    {
        $this->wear = new CarWearService(new PDO('sqlite::memory:'), [
            'driver_wear_factors' => [],
            'part_level_factors' => [1 => 1.02],
        ]);
        $this->planner = new BoostPlanner($this->wear);
    }

    /**
     * @return array<string, array{level: int, start: float, track_base: float}>
     */
    private function engine(float $start): array
    {
        return ['Engine' => ['level' => 1, 'start' => $start, 'track_base' => 10.0]];
    }

    /**
     * The boost advice on a solved plan at CTR 0, where only a level 1 part can be bought.
     *
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function plan(array $o = []): array
    {
        $o += [
            'rounds' => 1,
            'parts' => $this->engine(0.0),
            'locked' => false,
            'headroom' => null,
            'upgrade' => 0,
            'places' => 0.63,
            'gain' => 30_000,
        ];
        $base = array_fill_keys(array_keys($o['parts']), 10.0);
        $races = [];
        for ($i = 0; $i < $o['rounds']; $i++) {
            $races[] = [
                'race' => 4 + $i, 'track_name' => 'T' . $i, 'base' => $base, 'demand' => null, 'laps' => self::LAPS,
                'pace' => 0.0, 'seconds_per_place' => 5.0,
            ];
        }
        $solver = new WeekendSolver(new WeekendProblem(
            objective: 'stay',
            division: 'Amateur',
            races: $races,
            season: $races,
            parts: $o['parts'],
            prices: array_fill_keys(array_keys($o['parts']), [1 => 450_000]),
            driverFactor: 1.0,
            cash: 5_000_000,
            committed: 0,
            income: 0,
            habit: 0,
            spend: 0,
            seasonStart: null,
            locked: $o['locked'],
            energyCap: 0,
            usualCtr: 0.0,
            raced: RacedCars::from($o['parts'], [], [], [], 1),
            racePrize: 0,
            session: null,
            testing: null,
            smoking: 'skip',
            raised: false,
            levelsLast: false,
            bonus: 0,
        ), $this->wear, []);
        $solved = $solver->solve();
        $plan = $solved['options'][$solved['chosen']];
        $solver->resume($plan);
        $plan['rows'][0]['replaced'][] = ['part' => 'Engine', 'cost' => $o['upgrade'], 'level' => 2, 'kind' => 'upgrade'];

        return $this->planner->plan(
            $solver,
            ['headroom' => $o['headroom'] ?? $plan['headroom']] + $plan,
            $base,
            1.0,
            self::LAPS,
            $o['places'],
            $o['gain'],
        );
    }

    public function testKeepTableAndUnknownRating(): void
    {
        $this->assertSame(1.0, BoostPlanner::keep('Very Easy'));
        $this->assertSame(1.0, BoostPlanner::keep('Easy'));
        $this->assertSame(0.55, BoostPlanner::keep('Normal'));
        $this->assertSame(0.40, BoostPlanner::keep('Hard'));
        $this->assertSame(0.30, BoostPlanner::keep('Very Hard'));
        $this->assertSame(0.55, BoostPlanner::keep(null));
        $this->assertSame(0.55, BoostPlanner::keep('Bogus'));

        $this->assertTrue(BoostPlanner::hardToPass('Hard'));
        $this->assertTrue(BoostPlanner::hardToPass('Very Hard'));
        $this->assertFalse(BoostPlanner::hardToPass('Normal'));
        $this->assertFalse(BoostPlanner::hardToPass(null));
    }

    public function testPlacesPerStint(): void
    {
        $this->assertEqualsWithDelta(0.2, BoostPlanner::placesPerStint(20, 0.01, 12.0, 'Easy'), 1e-9);
        $this->assertEqualsWithDelta(0.08, BoostPlanner::placesPerStint(20, 0.01, 12.0, 'Hard'), 1e-9);
        $this->assertSame(0.0, BoostPlanner::placesPerStint(20, 0.01, 0.0, 'Easy'));
        $this->assertSame(0.0, BoostPlanner::placesPerStint(20, 0.0, 12.0, 'Easy'));
    }

    public function testAllThreeWhenTheyBringNoPartForward(): void
    {
        $choice = $this->plan();

        $this->assertSame(3, $choice['stints']);
        $this->assertSame(0, $choice['cost']);
        $this->assertSame(90_000, $choice['gain']);
        $this->assertSame(1.9, $choice['places']);
        $this->assertNull($choice['blocked']);
    }

    public function testAPartStopsTheStintThatTakesItToTheLimit(): void
    {
        // 93.0 without boost; 96.12 with one stint; 99.24 with two, which reads as 100 %.
        $choice = $this->plan(['parts' => $this->engine(83.0)]);

        $this->assertSame(1, $choice['stints']);
        $this->assertSame(30_000, $choice['gain']);
        $this->assertSame(
            ['stints' => 2, 'why' => 'part', 'part' => 'Engine', 'gain' => 30_000, 'cost' => 0],
            $choice['blocked'],
        );
    }

    public function testAStuckPartAlreadyPastTheLimitStopsNothing(): void
    {
        $parts = $this->engine(95.0) + ['Chassis' => ['level' => 1, 'start' => 0.0, 'track_base' => 10.0]];

        $choice = $this->plan(['parts' => $parts, 'locked' => true]);

        $this->assertSame(3, $choice['stints']);
        $this->assertNull($choice['blocked']);
    }

    public function testASwappedPartCarriesTheBoostWearFresh(): void
    {
        // Past the limit without boost, so the plan swaps it: the new part ends the race at 19.37.
        $choice = $this->plan(['parts' => $this->engine(95.0)]);

        $this->assertSame(3, $choice['stints']);
        $this->assertSame(0, $choice['cost']);
    }

    public function testWearRoundsUpToTheLimit(): void
    {
        // 95.93 without boost; one stint ends at 99.05, which reads as 100 %.
        $choice = $this->plan(['parts' => $this->engine(85.93)]);

        $this->assertSame(0, $choice['stints']);
        $this->assertSame(0.0, $choice['places']);
        $this->assertSame('part', $choice['blocked']['why'] ?? null);
        $this->assertSame(1, $choice['blocked']['stints'] ?? null);
    }

    public function testFreeStintsAreTakenEvenForNoGain(): void
    {
        $choice = $this->plan(['parts' => $this->engine(64.0), 'gain' => 0, 'places' => 0.0]);

        $this->assertSame(3, $choice['stints']);
        $this->assertSame(0, $choice['cost']);
        $this->assertNull($choice['blocked']);
    }

    public function testAStintIsRefusedWhenThePurchaseItAddsCostsMore(): void
    {
        // Three races end at 94.0 without boost and 97.12 with one stint; two stints end at 100.24, a new Engine.
        $choice = $this->plan(['rounds' => 3, 'parts' => $this->engine(64.0)]);

        $this->assertSame(1, $choice['stints']);
        $this->assertSame(0, $choice['cost']);
        $this->assertSame(
            ['stints' => 2, 'why' => 'value', 'part' => null, 'gain' => 30_000, 'cost' => 450_000],
            $choice['blocked'],
        );
    }

    public function testCashStopsAStintTheSeasonCannotCarry(): void
    {
        $o = ['rounds' => 3, 'parts' => $this->engine(64.0), 'gain' => 500_000, 'headroom' => 449_999];
        $choice = $this->plan($o);

        $this->assertSame(1, $choice['stints']);
        $this->assertSame(
            ['stints' => 2, 'why' => 'cash', 'part' => null, 'gain' => 500_000, 'cost' => 450_000],
            $choice['blocked'],
        );
        // An upgrade the plan still means to buy is money a stint may have instead.
        $this->assertSame(3, $this->plan(['upgrade' => 1] + $o)['stints']);
        $this->assertSame(1, $this->plan(['upgrade' => 1, 'headroom' => -1] + $o)['stints']);
    }

    /** From one free stint, three add two gains for a $450k Engine: they have to clear it by $100k. */
    public function testAPaidStintHasToClearTheMargin(): void
    {
        $o = ['rounds' => 3, 'parts' => $this->engine(64.0)];
        $at = $this->plan($o + ['gain' => 275_000]);
        $above = $this->plan($o + ['gain' => 275_001]);

        $this->assertSame(1, $at['stints']);
        $this->assertSame('value', $at['blocked']['why'] ?? null);
        $this->assertSame(3, $above['stints']);
        $this->assertSame(450_000, $above['cost']);
        $this->assertSame(825_003, $above['gain']);
        $this->assertNull($above['blocked']);
    }

    public function testAPlanAlreadyShortKeepsFreeStints(): void
    {
        $choice = $this->plan(['rounds' => 3, 'headroom' => -1]);

        $this->assertSame(3, $choice['stints']);
    }

    public function testWithoutPlanAppliesOnlyThePartLimit(): void
    {
        $limited = $this->planner->withoutPlan($this->engine(83.0), 1.0, 0, self::LAPS, 0.63);
        $free = $this->planner->withoutPlan($this->engine(0.0), 1.0, 0, self::LAPS, 0.63);

        $this->assertSame(1, $limited['stints']);
        $this->assertSame(0, $limited['gain']);
        $this->assertSame(0, $limited['cost']);
        $this->assertSame(0.6, $limited['places']);
        $this->assertSame('part', $limited['blocked']['why'] ?? null);
        $this->assertSame('Engine', $limited['blocked']['part'] ?? null);
        $this->assertSame(3, $free['stints']);
        $this->assertNull($free['blocked']);
    }
}
