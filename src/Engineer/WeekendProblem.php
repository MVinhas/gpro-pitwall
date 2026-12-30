<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * Everything the weekend solver needs to know, with nothing decided yet.
 *
 * @phpstan-type Demand array{power: int|float, handling: int|float, acceleration: int|float}
 * @phpstan-type Race array{race: int, track_name: ?string, base: ?array<string, float>, demand: ?Demand,
 *   laps: int, pace: float, seconds_per_place: float}
 * @phpstan-type Part array{level: int, start: int|float}
 * @phpstan-type Session array{rates: array<string, float>, laps: int, asked: bool, cost: int}
 */
final readonly class WeekendProblem
{
    /**
     * @param non-empty-list<Race> $races the races left, the next one first; its wear is known
     * @param list<Race> $season every race of the calendar, for what an average one asks
     * @param array<string, Part> $parts
     * @param array<string, array<int, int>> $prices by part, then level
     * @param int $committed salaries, facilities, tyres and laps a race
     * @param int $habit what the manager usually spends on courses a race
     * @param int $spend what is already decided for this weekend besides the car and testing
     * @param float $usualCtr the Clear Track Risk the income was earned at
     * @param RacedCars $raced the cars the income was earned with, and the one Stay holds
     * @param ?Session $session the testing session on offer, free once this race's is paid for; null when none can run
     * @param bool $raised near the relegation line: a place is worth more than its prize money
     * @param bool $levelsLast part levels carry into next season (not in Rookie)
     */
    public function __construct(
        public string $objective,
        public string $division,
        public array $races,
        public array $season,
        public array $parts,
        public array $prices,
        public float $driverFactor,
        public int $cash,
        public int $committed,
        public int $income,
        public int $habit,
        public int $spend,
        public ?int $seasonStart,
        public bool $locked,
        public int $energyCap,
        public float $usualCtr,
        public RacedCars $raced,
        public int $racePrize,
        public ?array $session,
        public ?string $testing,
        public ?string $smoking,
        public bool $raised,
        public bool $levelsLast,
        public int $bonus,
    ) {
    }

    public function promoting(): bool
    {
        return $this->objective === SeasonObjective::PROMOTE;
    }

    /** The same weekend with $cost already going to courses. */
    public function spending(int $cost): self
    {
        return clone($this, ['spend' => $cost]);
    }

    /**
     * Places one point of Clear Track Risk gains in a race.
     *
     * @param Race $race
     */
    public function placesPerCtr(array $race): float
    {
        return $race['laps'] > 0 && $race['seconds_per_place'] > 0
            ? Worth::ctrShare($this->division) * $race['pace'] * $race['laps'] / $race['seconds_per_place']
            : 0.0;
    }
}
