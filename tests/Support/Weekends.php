<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Engineer\PartPrices;
use App\Engineer\RacedCars;
use App\Engineer\WeekendAdvice;
use App\Engineer\WeekendProblem;
use App\Engineer\WeekendSolver;
use App\Service\CarWearService;
use App\Service\WeekendPlanner;
use PDO;

/**
 * A made-up weekend for the season planner: five parts, seventeen tracks, no game formula.
 */
final class Weekends
{
    public const array PARTS = ['Engine' => 5, 'Gearbox' => 5, 'Brakes' => 4, 'Chassis' => 6, 'Cooling' => 6];
    public const array CONTRIBUTION = [
        'Engine' => ['power' => 5, 'handling' => 1, 'acceleration' => 2],
        'Gearbox' => ['power' => 1, 'handling' => 0, 'acceleration' => 4],
        'Brakes' => ['power' => 0, 'handling' => 1, 'acceleration' => 0],
        'Chassis' => ['power' => 0, 'handling' => 2, 'acceleration' => 0],
        'Cooling' => ['power' => 1, 'handling' => 0, 'acceleration' => 0],
    ];

    public static function wear(): CarWearService
    {
        $levels = [];
        for ($level = 1; $level <= 9; $level++) {
            $levels[$level] = 1.0205 - 0.0008 * $level;
        }

        return new CarWearService(new PDO('sqlite::memory:'), ['part_level_factors' => $levels]);
    }

    /**
     * @param array<string, float> $base
     * @return array{race: int, track_name: string, base: array<string, float>,
     *     demand: array{power: int, handling: int, acceleration: int}, laps: int, pace: float,
     *     seconds_per_place: float}
     */
    public static function race(int $number, array $base): array
    {
        return [
            'race' => $number,
            'track_name' => 'Track ' . $number,
            'base' => $base,
            'demand' => ['power' => 8 + $number % 5, 'handling' => 12, 'acceleration' => 10 + $number % 3],
            'laps' => 60,
            'pace' => 0.012,
            'seconds_per_place' => 5.0,
        ];
    }

    /**
     * @param array<string, mixed> $with
     */
    public static function problem(array $with = [], int $left = 14): WeekendProblem
    {
        $season = [];
        for ($n = 1; $n <= 17; $n++) {
            $base = [];
            foreach (array_keys(self::PARTS) as $i => $part) {
                $base[$part] = 18.0 + ($n * 7 + $i * 5) % 13;
            }
            $season[] = self::race($n, $base);
        }
        $parts = [];
        $prices = [];
        foreach (self::PARTS as $part => $level) {
            $parts[$part] = ['level' => $level, 'start' => 40];
            $prices[$part] = PartPrices::for($part);
        }

        /** @var array<string, array{level: int, start: int|float}> $car */
        $car = $with['parts'] ?? $parts;

        return new WeekendProblem(...array_merge([
            'objective' => 'stay',
            'division' => 'Amateur',
            'races' => array_slice($season, 17 - $left),
            'season' => $season,
            'parts' => $parts,
            'prices' => $prices,
            'driverFactor' => 1.0,
            'cash' => 30_000_000,
            'committed' => 1_900_000,
            'income' => 9_500_000,
            'habit' => 0,
            'spend' => 0,
            'seasonStart' => 20_000_000,
            'locked' => false,
            'energyCap' => 30,
            'usualCtr' => 0.0,
            'raced' => RacedCars::from($car, [], [], [], 1),
            'racePrize' => 8_000_000,
            'session' => [
                'rates' => array_fill_keys(array_keys(self::PARTS), 0.15),
                'laps' => 100, 'asked' => false, 'cost' => WeekendSolver::SESSION_COST,
            ],
            'testing' => null,
            'smoking' => null,
            'raised' => false,
            'levelsLast' => true,
            'bonus' => 0,
        ], $with));
    }

    /**
     * @param array<string, float> $wear
     * @return array<string, array{level: int, start: float}>
     */
    public static function parts(array $wear, float $rest = 40): array
    {
        $parts = [];
        foreach (self::PARTS as $part => $level) {
            $parts[$part] = ['level' => $level, 'start' => $wear[$part] ?? $rest];
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $with
     */
    public static function advice(array $with = [], int $left = 14): WeekendAdvice
    {
        return self::planner()->advise(self::problem($with, $left));
    }

    public static function planner(?ArrayCache $cache = null): WeekendPlanner
    {
        return new WeekendPlanner(self::wear(), $cache ?? new ArrayCache(), self::CONTRIBUTION);
    }
}
