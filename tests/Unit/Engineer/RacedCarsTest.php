<?php

declare(strict_types=1);

namespace App\Tests\Unit\Engineer;

use App\Engineer\RacedCars;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RacedCars::class)]
final class RacedCarsTest extends TestCase
{
    private const array TODAY = ['Engine' => ['level' => 3, 'start' => 10], 'Front Wing' => ['level' => 4, 'start' => 0]];

    /** @return array<string, mixed> */
    private static function row(int $race, int $engine, int $wing, string $division = 'Amateur'): array
    {
        return [
            'race' => $race,
            'level' => $division,
            'parts_json' => json_encode([
                ['key' => 'engine', 'label' => 'Engine', 'level' => $engine],
                // The race archive writes "Front wing", the car page "Front Wing".
                ['key' => 'FWing', 'label' => 'Front wing', 'level' => $wing],
                ['key' => 'other', 'label' => 'Something else', 'level' => 9],
            ]),
        ];
    }

    public function testWithoutStoredRacesTodaysCarStandsForAll(): void
    {
        $cars = RacedCars::from(self::TODAY, [], [], [], 1);

        self::assertSame(['Engine' => 3.0, 'Front Wing' => 4.0], $cars->usual);
        self::assertSame(['Engine' => 3, 'Front Wing' => 4], $cars->held);
        self::assertSame([], $cars->since);
    }

    public function testASeasonHeldFromItsStartIsMeasuredOnTheCarItBeganWith(): void
    {
        $season = [self::row(2, 4, 4), self::row(1, 5, 4)];
        $cars = RacedCars::from(self::TODAY, $season, $season, [self::row(16, 7, 7), self::row(17, 5, 5)], 1);

        self::assertSame(['Engine' => 5, 'Front Wing' => 5], $cars->held);
        self::assertSame(['Engine' => 4.5, 'Front Wing' => 4.0], $cars->usual);
        self::assertSame([
            ['race' => 1, 'levels' => ['Engine' => 5, 'Front Wing' => 4]],
            ['race' => 2, 'levels' => ['Engine' => 4, 'Front Wing' => 4]],
        ], $cars->since);
    }

    public function testLastSeasonsLastCarMustBeStoredToCount(): void
    {
        $season = [self::row(1, 5, 4)];

        self::assertSame(
            ['Engine' => 5, 'Front Wing' => 4],
            RacedCars::from(self::TODAY, $season, $season, [self::row(12, 7, 7)], 1)->held,
        );
    }

    /** GPRO resets a Rookie car when the season ends, so what it finished on was never there to hold. */
    public function testARookieCarIsNotCarriedOver(): void
    {
        $season = [self::row(1, 1, 1)];

        self::assertSame(
            ['Engine' => 1, 'Front Wing' => 1],
            RacedCars::from(self::TODAY, $season, $season, [self::row(17, 6, 6, 'Rookie')], 1)->held,
        );
    }

    public function testStayTakenUpMidSeasonHoldsTheCarOfTheRaceBefore(): void
    {
        $season = [self::row(1, 5, 4), self::row(2, 7, 6), self::row(3, 6, 6)];
        $cars = RacedCars::from(self::TODAY, $season, $season, [self::row(17, 2, 2)], 3);

        self::assertSame(['Engine' => 7, 'Front Wing' => 6], $cars->held);
        self::assertSame([3], array_column($cars->since, 'race'));
    }

    public function testStayTakenUpNowHoldsTheCarLastRaced(): void
    {
        $season = [self::row(1, 5, 4), self::row(2, 7, 6)];
        $cars = RacedCars::from(self::TODAY, $season, $season, [], 3);

        self::assertSame(['Engine' => 7, 'Front Wing' => 6], $cars->held);
        self::assertSame([], $cars->since);
    }

    public function testARaceStoredWithoutEveryPartIsLeftOut(): void
    {
        $broken = ['race' => 1, 'level' => 'Amateur', 'parts_json' => '[{"label":"Engine","level":9}]'];
        $none = ['race' => 2, 'level' => 'Amateur', 'parts_json' => null];
        $cars = RacedCars::from(self::TODAY, [$broken, $none], [$broken, $none], [], 1);

        self::assertSame(['Engine' => 3, 'Front Wing' => 4], $cars->held);
        self::assertSame([], $cars->since);
    }
}
