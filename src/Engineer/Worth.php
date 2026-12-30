<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * What car and driver strength buy, measured on 6,574 stored races (2026-12-30) within the same race and
 * division. Master and Elite have too few races of their own and take Pro's figures.
 */
final class Worth
{
    /** Places a race a staff course gains: about a point of Efficiency, 0.11 s off each stop. */
    public const float STAFF_COURSE_PLACES = 0.07;

    /** Places a race gained per PHA point, weighted by the track's demand. */
    private const array PLACES_PER_PHA = ['Rookie' => 0.06, 'Amateur' => 0.24];
    private const float PLACES_PER_PHA_ELSEWHERE = 0.20;

    /** How much of the pace a CTR point buys on paper turned into places. In Rookie it did not. */
    private const array CTR_SHARE = ['Rookie' => 0.0, 'Amateur' => 0.8];
    private const float CTR_SHARE_ELSEWHERE = 0.9;

    /** PHA points 100 test laps end up adding to the car, demand-weighted. */
    private const array TEST_PHA = ['Rookie' => 0.0, 'Amateur' => 2.2];
    private const float TEST_PHA_ELSEWHERE = 3.0;

    /** Test points reach the car three races later and fade from there. */
    public const int TEST_DELAY = 3;
    private const float TEST_FADE = 0.942;

    /** PHA points one driver point is worth, from what each does to a lap. */
    private const array DRIVER_PHA = [
        'stamina' => 0.85,
        'concentration' => 0.69,
        'experience' => 0.55,
        'talent' => 0.51,
    ];

    public static function placesPerPha(string $division): float
    {
        return self::PLACES_PER_PHA[$division] ?? self::PLACES_PER_PHA_ELSEWHERE;
    }

    public static function ctrShare(string $division): float
    {
        return self::CTR_SHARE[$division] ?? self::CTR_SHARE_ELSEWHERE;
    }

    /**
     * The PHA a session adds before each of the next races.
     *
     * @return list<float>
     */
    public static function testing(string $division, int $laps, int $races): array
    {
        $points = (self::TEST_PHA[$division] ?? self::TEST_PHA_ELSEWHERE) * $laps / 100;
        $out = [];
        for ($i = 0; $i < $races; $i++) {
            $out[] = $i < self::TEST_DELAY ? 0.0 : $points * self::TEST_FADE ** ($i - self::TEST_DELAY);
        }

        return $out;
    }

    /**
     * What a driver course adds, as PHA points. Attributes with no measured effect on a lap count for nothing.
     *
     * @param array<string, float> $gains
     */
    public static function driverPha(array $gains): float
    {
        $pha = 0.0;
        foreach (self::DRIVER_PHA as $attribute => $worth) {
            $pha += $worth * ($gains[$attribute] ?? 0.0);
        }

        return $pha;
    }
}
