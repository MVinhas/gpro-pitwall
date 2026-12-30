<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Service\CarWearService;
use App\Service\WearAdvisorService;

/**
 * How many boost stints the next race is worth. GPRO documents no boost rules, so the model is Micael's account
 * of the game: a stint is three laps driven as if at CTR 100, and a manager has three of them. A driver stuck
 * behind a car banks none of the pace while the game still charges the wear, so blocking cuts the gain and never
 * the cost. KEEP is a tunable estimate, not a GPRO rule: the overtakes per attempt in the telemetry corpus of
 * 2026-11-11, by the track's overtaking rating.
 *
 * @phpstan-import-type Scenario from WeekendSolver
 * @phpstan-type Parts array<string, array{level: int, start: int|float, track_base: int|float, training?: int|float}>
 * @phpstan-type BoostBlock array{stints: int, why: 'part'|'cash'|'value', part: ?string, gain: int,
 *   cost: int}
 * @phpstan-type BoostChoice array{stints: int, places: float, gain: int, cost: int, blocked: ?BoostBlock}
 * @phpstan-type Refusal array{why: 'part'|'cash', part: ?string, cost: int}
 */
final readonly class BoostPlanner
{
    public const int MAX_STINTS = 3;
    public const int LAPS_PER_STINT = 3;
    public const array KEEP = [
        'Very Easy' => 1.0,
        'Easy' => 1.0,
        'Normal' => 0.55,
        'Hard' => 0.40,
        'Very Hard' => 0.30,
    ];

    private const int BOOST_CTR = 100;
    /** A stint that costs parts must clear their price by this much. */
    private const int MARGIN = 100_000;

    public function __construct(private CarWearService $wear)
    {
    }

    public static function keep(?string $overtaking): float
    {
        return self::KEEP[$overtaking ?? ''] ?? self::KEEP['Normal'];
    }

    public static function hardToPass(?string $overtaking): bool
    {
        return $overtaking === 'Hard' || $overtaking === 'Very Hard';
    }

    /**
     * The places one stint buys at this track, after blocking.
     */
    public static function placesPerStint(
        int $ctr,
        float $secondsPerPointPerLap,
        float $secondsPerPlace,
        ?string $overtaking,
    ): float {
        if ($secondsPerPointPerLap <= 0.0 || $secondsPerPlace <= 0.0) {
            return 0.0;
        }

        $seconds = self::LAPS_PER_STINT * max(0, self::BOOST_CTR - $ctr) * $secondsPerPointPerLap;

        return $seconds * self::keep($overtaking) / $secondsPerPlace;
    }

    /**
     * The stints to run under a plan. A count is ruled out when it takes a part to 100 % this race or costs more
     * than the season could still find, the upgrades it plans included. Its cost is what the extra wear does to the
     * rest of the plan, so wear that brings no part forward is close to free; past that, a stint has to gain more
     * than it costs.
     *
     * @param Scenario $plan
     * @param array<string, float> $base the race's base wear by part
     * @return BoostChoice
     */
    public function plan(
        WeekendSolver $solver,
        array $plan,
        array $base,
        float $driverFactor,
        int $laps,
        float $placesPerStint,
        int $gainPerStint,
    ): array {
        $money = $plan['headroom'] < 0 ? 0 : $plan['headroom'] + SeasonPlan::upgrades($plan['rows']);
        $cost = [0 => 0];
        $refused = [];
        for ($n = 1; $n <= self::MAX_STINTS; $n++) {
            $blocking = null;
            $added = $solver->costOfWear($plan, fn (string $part, int $level): float => $this->boostWear(
                ['track_base' => $base[$part] ?? 0.0, 'level' => $level],
                $driverFactor,
                $plan['ctr'],
                $laps,
                $n,
            ), $blocking);
            if ($added === null) {
                $refused[$n] = ['why' => 'part', 'part' => $blocking, 'cost' => 0];
            } elseif ($added > $money) {
                $refused[$n] = ['why' => 'cash', 'part' => null, 'cost' => $added];
            } else {
                $cost[$n] = $added;
            }
        }

        return self::choose($cost, $refused, false, $placesPerStint, $gainPerStint);
    }

    /**
     * Without a plan nothing can be priced, so only the wear limit holds a stint back.
     *
     * @param Parts $parts
     * @return BoostChoice
     */
    public function withoutPlan(array $parts, float $driverFactor, int $ctr, int $laps, float $placesPerStint): array
    {
        $cost = [0 => 0];
        $refused = [];
        for ($n = 1; $n <= self::MAX_STINTS; $n++) {
            $part = $this->limitingPart($parts, $driverFactor, $ctr, $laps, $n);
            if ($part === null) {
                $cost[$n] = 0;
            } else {
                $refused[$n] = ['why' => 'part', 'part' => $part, 'cost' => 0];
            }
        }

        return self::choose($cost, $refused, true, $placesPerStint, 0);
    }

    /**
     * @param non-empty-array<int, int> $cost season repairs each passing count adds, by count
     * @param array<int, Refusal> $refused
     * @return BoostChoice
     */
    private static function choose(
        array $cost,
        array $refused,
        bool $mostThatPass,
        float $placesPerStint,
        int $gainPerStint,
    ): array {
        $pick = 0;
        foreach ($cost as $n => $added) {
            if ($mostThatPass || $added <= 0) {
                $pick = $n;
            }
        }
        if (!$mostThatPass) {
            foreach ($cost as $n => $added) {
                $net = ($n - $pick) * $gainPerStint - ($added - $cost[$pick]);
                if ($n > $pick && $net > self::MARGIN) {
                    $pick = $n;
                }
            }
        }

        $next = $pick + 1;
        $blocked = null;
        if ($next <= self::MAX_STINTS) {
            $why = $refused[$next] ?? ['why' => 'value', 'part' => null, 'cost' => ($cost[$next] ?? 0) - $cost[$pick]];
            $blocked = ['stints' => $next, 'why' => $why['why'], 'part' => $why['part'], 'gain' => $gainPerStint,
                'cost' => $why['cost']];
        }

        return [
            'stints' => $pick,
            'places' => round($pick * $placesPerStint, 1),
            'gain' => $pick * $gainPerStint,
            'cost' => $cost[$pick],
            'blocked' => $blocked,
        ];
    }

    /**
     * The first part that ends this race below the limit without boost and at or past it with $stints. A part
     * past the limit already is the plan's business: swapped before the race, it carries the boost wear fresh;
     * stuck in a locked car, it smokes whatever the boost.
     *
     * @param Parts $parts
     */
    private function limitingPart(
        array $parts,
        float $driverFactor,
        int $ctr,
        int $laps,
        int $stints,
    ): ?string {
        $limit = WearAdvisorService::THRESHOLD_SWAP;
        foreach ($parts as $label => $part) {
            $race = (float) ($part['training'] ?? 0) + round(
                $this->wear->raceWear((float) $part['track_base'], (int) $part['level'], $driverFactor, $ctr),
                1,
            );
            $start = (float) $part['start'];
            if (WearAdvisorService::percent($start + $race) >= $limit) {
                continue;
            }

            $extra = $this->boostWear($part, $driverFactor, $ctr, $laps, $stints);
            if (WearAdvisorService::percent($start + $race + $extra) >= $limit) {
                return (string) $label;
            }
        }

        return null;
    }

    /**
     * @param array{level: int, track_base: int|float, ...} $part
     */
    private function boostWear(array $part, float $driverFactor, int $ctr, int $laps, int $stints): float
    {
        $base = (float) $part['track_base'];
        $level = (int) $part['level'];
        $atBoost = $this->wear->raceWear($base, $level, $driverFactor, self::BOOST_CTR);
        $atPlan = $this->wear->raceWear($base, $level, $driverFactor, $ctr);

        return $stints * self::LAPS_PER_STINT / max(1, $laps) * max(0.0, $atBoost - $atPlan);
    }
}
