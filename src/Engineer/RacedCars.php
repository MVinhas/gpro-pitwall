<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * The cars behind this one. A plan is made again before every race, so what it is measured against has to stay put:
 * against today's car, a Stay plan that runs the car down now to build it up later would never come to the later.
 */
final readonly class RacedCars
{
    /**
     * @param array<string, float> $usual average part levels of the races the income was earned in
     * @param array<string, int> $held the car Stay keeps the season as strong as
     * @param list<array{race: int, levels: array<string, int>}> $since the cars raced since it was held
     */
    public function __construct(
        public array $usual,
        public array $held,
        public array $since,
    ) {
    }

    /**
     * @param array<string, array{level: int, ...}> $parts today's car
     * @param list<array<string, mixed>> $earned stored races the income was earned in
     * @param list<array<string, mixed>> $season this season's stored races
     * @param list<array<string, mixed>> $last last season's
     * @param int $from the race the car has been held from
     */
    public static function from(array $parts, array $earned, array $season, array $last, int $from): self
    {
        $today = array_map(static fn (array $part): int => $part['level'], $parts);
        $raced = self::levels($season, $today);

        $since = [];
        foreach ($raced as $race => $levels) {
            if ($race >= $from) {
                $since[] = ['race' => $race, 'levels' => $levels];
            }
        }
        $sums = [];
        $earners = self::levels($earned, $today);
        foreach ($earners as $levels) {
            foreach ($levels as $part => $level) {
                $sums[$part] = ($sums[$part] ?? 0) + $level;
            }
        }

        return new self(
            $earners === []
                ? array_map(floatval(...), $today)
                : array_map(static fn (int $sum): float => $sum / count($earners), $sums),
            // Levels only change in a car update, so the car held is the one of the race before.
            ($from > 1 ? $raced[$from - 1] ?? null : self::carriedOver($last, $today)) ?? $raced[$from] ?? $today,
            $since,
        );
    }

    /**
     * The levels last season ended on. Rookie cars start each season new.
     *
     * @param list<array<string, mixed>> $last
     * @param array<string, int> $today
     * @return ?array<string, int>
     */
    private static function carriedOver(array $last, array $today): ?array
    {
        $kept = array_values(array_filter($last, static fn (array $row): bool => ($row['level'] ?? null) !== 'Rookie'));

        return self::levels($kept, $today)[SeasonObjective::RACES] ?? null;
    }

    /**
     * Part levels by race, for the races that stored every part.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, int> $today
     * @return array<int, array<string, int>>
     */
    private static function levels(array $rows, array $today): array
    {
        $out = [];
        foreach ($rows as $row) {
            $stored = json_decode(is_string($row['parts_json'] ?? null) ? $row['parts_json'] : '', true);
            $levels = [];
            foreach (is_array($stored) ? $stored : [] as $part) {
                if (is_array($part) && is_string($part['label'] ?? null) && is_numeric($part['level'] ?? null)) {
                    $levels[ucwords($part['label'])] = (int) $part['level'];
                }
            }
            $levels = array_intersect_key($levels, $today);
            if ($today !== [] && count($levels) === count($today) && is_numeric($row['race'] ?? null)) {
                $out[(int) $row['race']] = $levels;
            }
        }
        ksort($out);

        return $out;
    }
}
