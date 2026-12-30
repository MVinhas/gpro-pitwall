<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\PartSchedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PartSchedule::class)]
final class PartScheduleTest extends TestCase
{
    private const array PRICES = [1 => 1000, 2 => 1240, 3 => 1530, 4 => 1900];

    /**
     * @param list<float> $wear a race's wear, the same at every level
     * @param array<int, float> $terminal
     */
    private static function schedule(
        array $wear,
        float $rate = 0.0,
        bool $early = false,
        array $terminal = [],
        ?array $smoke = null,
        float $value = 1.0,
    ): PartSchedule {
        $rounds = count($wear);

        return new PartSchedule(
            array_map(static fn (float $w): array => array_fill(1, 4, (int) round($w * 10)), $wear),
            array_fill(0, $rounds, $value * $rate),
            self::PRICES,
            $early,
            $smoke ?? array_fill(0, $rounds, null),
            $terminal,
        );
    }

    /** @return list<string> */
    private static function actions(PartSchedule $s, int $level, float $wear): array
    {
        return array_map(
            static fn (array $step): string => $step['kind'] . ($step['kind'] === 'keep' ? '' : $step['level']),
            $s->path(0, $level, (int) round($wear * 10)),
        );
    }

    public function testAPartThatFinishesEveryRaceIsNeverTouched(): void
    {
        self::assertSame(['keep', 'keep', 'keep'], self::actions(self::schedule([30.0, 30.0, 30.0]), 3, 5.0));
    }

    /** 99 % still finishes; anything above it counts as 100. */
    public function testNinetyNineFinishesAndATenthMoreDoesNot(): void
    {
        self::assertSame(['keep'], self::actions(self::schedule([9.0]), 3, 90.0));
        self::assertNotSame(['keep'], self::actions(self::schedule([9.1]), 3, 90.0));
    }

    /** 78 % two levels down is 78 x 0.70 = 54 %, for nothing: cheaper than any new part. */
    public function testMoneyAloneTakesTheFreeDowngradeOverANewPart(): void
    {
        $schedule = self::schedule([30.0]);

        self::assertSame(['free_downgrade3'], self::actions($schedule, 4, 78.0));
        self::assertSame(0, $schedule->path(0, 4, 780)[0]['cost']);
        self::assertSame(660, $schedule->path(0, 4, 780)[0]['start']);
    }

    /** A strong enough exchange rate pays for the level instead. */
    public function testStrengthWorthMoreThanItsPriceBuysTheLevelUp(): void
    {
        self::assertSame(['upgrade3'], self::actions(self::schedule([30.0], 5000.0), 2, 80.0));
    }

    public function testOnlyOneLevelUpIsOnOffer(): void
    {
        self::assertSame(['upgrade2'], self::actions(self::schedule([30.0], 1.0e6), 1, 80.0));
    }

    public function testAnEarlyUpgradeNeedsThePermission(): void
    {
        self::assertSame(['keep', 'keep'], self::actions(self::schedule([10.0, 10.0], 5000.0), 2, 0.0));
        self::assertSame(['upgrade3', 'upgrade4'], self::actions(self::schedule([10.0, 10.0], 5000.0, true), 2, 0.0));
    }

    /** The level carries into next season, so the last race weighs what each level is worth then. */
    public function testTheLevelKeptAtSeasonEndIsWeighed(): void
    {
        $worth = [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 5000.0];

        self::assertSame(['free_downgrade3'], self::actions(self::schedule([30.0]), 4, 78.0));
        self::assertSame(['sidegrade4'], self::actions(self::schedule([30.0], terminal: $worth), 4, 78.0));
    }

    public function testASmokeCheaperThanTheSwapIsTaken(): void
    {
        $smoke = static fn (int $start, int $wear): ?int => 50;

        self::assertSame(
            ['smoke1'],
            self::actions(self::schedule([30.0], smoke: [$smoke]), 1, 80.0),
        );
        // A smoke priced null is not on offer.
        self::assertSame(
            ['sidegrade1'],
            self::actions(self::schedule([30.0], smoke: [static fn (int $start, int $wear): ?int => null]), 1, 80.0),
        );
    }

    /** No level can finish a race that wears a new part out: it is replaced and runs to the limit. */
    public function testARaceNoPartCanFinishStillHasAPlan(): void
    {
        $schedule = self::schedule([120.0, 20.0]);

        self::assertCount(2, $schedule->path(0, 2, 0));
        self::assertTrue($schedule->path(0, 2, 0)[0]['beyond']);
    }

    /**
     * Every sequence of keep, buy, downgrade and smoke, tried one by one. The schedule may skip moves it can
     * prove pointless, so it must still find the same best score.
     *
     * @param list<list<float>> $wear
     * @param list<float> $value
     * @param list<float> $dear
     * @param array<int, float> $terminal
     */
    private static function bruteForce(
        array $wear,
        array $value,
        array $dear,
        array $terminal,
        ?int $smokeCost,
        int $round,
        int $level,
        int $start,
    ): float {
        if ($round === count($wear)) {
            return $terminal[$level] ?? 0.0;
        }
        $moves = [[$level, $start, 0]];
        for ($to = 1; $to <= min(4, $level + 1); $to++) {
            $moves[] = [$to, 0, self::PRICES[$to]];
        }
        for ($to = 1; $to < $level; $to++) {
            $moves[] = [$to, (int) floor($start / 10 * (1 - 0.15 * ($level - $to)) + 1e-9) * 10, 0];
        }
        $best = -INF;
        foreach ($moves as [$to, $from, $cost]) {
            $end = $from + (int) round($wear[$round][$to] * 10);
            $gain = $value[$round] * $to - $cost * $dear[$round];
            if ($end <= 990) {
                $best = max($best, $gain + self::bruteForce(
                    $wear,
                    $value,
                    $dear,
                    $terminal,
                    $smokeCost,
                    $round + 1,
                    $to,
                    $end,
                ));
            } elseif ($smokeCost !== null && $to === $level && $cost === 0) {
                $best = max($best, $gain - $smokeCost + self::bruteForce(
                    $wear,
                    $value,
                    $dear,
                    $terminal,
                    $smokeCost,
                    $round + 1,
                    $to,
                    1000,
                ));
            }
        }

        return $best;
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= 60; $seed++) {
            yield 'case ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testItFindsTheBestOfEveryCombination(int $seed): void
    {
        mt_srand($seed);
        $rounds = 5;
        $wear = [];
        $value = [];
        for ($i = 0; $i < $rounds; $i++) {
            $base = mt_rand(150, 480) / 10;
            // A higher level never wears faster.
            for ($level = 4; $level >= 1; $level--) {
                $wear[$i][$level] = round($base * (1 + 0.04 * (4 - $level) * ($seed % 3)), 1);
            }
            ksort($wear[$i]);
            $value[$i] = mt_rand(5, 30) / 10;
        }
        $rate = [0.0, 40.0, 150.0, 400.0, 1500.0][$seed % 5];
        $value = array_map(static fn (float $x): float => $x * $rate, $value);
        // Money only gets easier as the season goes on.
        $dear = $seed % 3 === 0 ? [3.0, 2.2, 2.2, 1.4, 1.0] : array_fill(0, $rounds, 1.0);
        $terminal = $seed % 2 === 0 ? [1 => 0.0, 2 => 200.0, 3 => 380.0, 4 => 520.0] : [];
        $smokeCost = $seed % 4 === 0 ? mt_rand(100, 900) : null;
        $level = mt_rand(1, 4);
        $start = mt_rand(0, 95) * 10;

        $schedule = new PartSchedule(
            array_map(
                static fn (array $r): array => array_map(static fn (float $w): int => (int) round($w * 10), $r),
                $wear,
            ),
            $value,
            self::PRICES,
            true,
            array_fill(0, $rounds, $smokeCost === null ? null : static fn (int $s, int $w): int => $smokeCost),
            $terminal,
            dear: $dear,
        );
        $best = $schedule->score(0, $level, $start);

        self::assertEqualsWithDelta(
            self::bruteForce($wear, $value, $dear, $terminal, $smokeCost, 0, $level, $start),
            $best,
            0.01,
        );

        // Every plan close to the best is found once, the best one first, and none that is further off.
        $worth = static function (array $path) use ($value, $dear, $terminal, $smokeCost): float {
            $sum = $terminal[$path[4]['level']] ?? 0.0;
            foreach ($path as $i => $step) {
                $sum += $value[$i] * $step['level'] - $step['cost'] * $dear[$i]
                    - ($step['kind'] === 'smoke' ? $smokeCost : 0);
            }

            return $sum;
        };
        $all = $schedule->near($level, $start, 1.0e9, 1_000_000);
        $near = $schedule->near($level, $start, 300.0, 1_000_000);
        self::assertNotNull($all);
        self::assertNotNull($near);
        self::assertSame($schedule->path(0, $level, $start), $near[0]);
        self::assertSame(
            array_values(array_filter($all, static fn (array $path): bool => $worth($path) >= $best - 300.0 - 1e-6)),
            $near,
        );
        self::assertCount(count($near), array_unique(array_map(serialize(...), $near)));
        self::assertNull($schedule->near($level, $start, 1.0e9, count($all) - 1));
    }

    /** The first race split from the rest is the same season: that is how one future serves every weekend option. */
    #[DataProvider('seeds')]
    public function testAScheduleContinuedByAnotherIsTheWholeSeason(int $seed): void
    {
        mt_srand($seed);
        $wear = array_map(
            static fn (): array => array_fill(1, 4, mt_rand(150, 480)),
            array_fill(0, 5, null),
        );
        $value = array_fill(0, 5, 450.0);
        $terminal = [1 => 0.0, 2 => 200.0, 3 => 380.0, 4 => 520.0];
        $none = array_fill(0, 5, null);
        $whole = new PartSchedule($wear, $value, self::PRICES, true, $none, $terminal);
        $rest = new PartSchedule(
            array_slice($wear, 1),
            array_slice($value, 1),
            self::PRICES,
            true,
            array_slice($none, 1),
            $terminal,
        );
        $first = new PartSchedule([$wear[0]], [450.0], self::PRICES, true, [null], [], $rest);
        $start = mt_rand(0, 95) * 10;

        self::assertSame($whole->score(0, 2, $start), $first->score(0, 2, $start));
        self::assertSame($whole->path(0, 2, $start), $first->path(0, 2, $start));
        self::assertSame($whole->near(2, $start, 500.0, 1_000_000), $first->near(2, $start, 500.0, 1_000_000));
    }

    private static function week(
        float $wear,
        int $extra = 0,
        int $room = 990,
        bool $locked = false,
        ?int $smokeCost = null,
    ): PartSchedule {
        return new PartSchedule(
            [array_fill(1, 4, (int) round($wear * 10))],
            [0.0],
            self::PRICES,
            false,
            [$smokeCost === null ? null : static fn (int $s, int $w): int => $smokeCost],
            [],
            null,
            $extra,
            $room,
            $locked,
        );
    }

    /** 60 + 30 finishes; a 100-lap session on top takes it to 105, so the part must go first. */
    public function testTestingWearAfterTheUpdateCountsOnThePart(): void
    {
        self::assertSame(['keep'], self::actions(self::week(30.0), 2, 60.0));
        self::assertSame(['free_downgrade1'], self::actions(self::week(30.0, 150), 2, 60.0));
        self::assertSame(960, self::week(30.0, 150)->path(0, 2, 600)[0]['end']);
    }

    /** A part above the room would stop the session from starting, so it can't stay, nor smoke later. */
    public function testAPartAboveTheRoomForTestingIsReplaced(): void
    {
        self::assertSame(['keep'], self::actions(self::week(2.0, 20), 1, 92.0));
        self::assertSame(['sidegrade1'], self::actions(self::week(2.0, 20, 900), 1, 92.0));
        self::assertSame(['sidegrade1'], self::actions(self::week(30.0, 20, 900, false, 1), 1, 92.0));
    }

    public function testWithTheUpdateSpentThePartRacesAsItIs(): void
    {
        self::assertSame(['keep'], self::actions(self::week(30.0, 0, 990, true), 2, 60.0));
        self::assertSame(['smoke2'], self::actions(self::week(30.0, 0, 990, true, 700), 2, 80.0));
        self::assertSame(-700.0, self::week(30.0, 0, 990, true, 700)->score(0, 2, 800));
        self::assertSame(1000, self::week(30.0, 0, 990, true, 700)->path(0, 2, 800)[0]['end']);
    }
}
