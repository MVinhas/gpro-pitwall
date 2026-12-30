<?php

declare(strict_types=1);

namespace App\Engineer;

use Closure;

/**
 * The best thing to do with one part before each remaining race, at a given exchange rate between money and car
 * strength. Exact: it weighs every buy, free downgrade and smoke over the whole season, not race by race.
 *
 * Wear is counted in tenths of a percent, as whole numbers. A move that cannot be the best is not tried: a part is
 * only replaced or downgraded when it would reach 100 % this race, since doing it a race later costs the same and
 * leaves it fresher from then on (a free downgrade even takes 15 % of more wear). That holds as long as money is
 * never dearer in a later race than in an earlier one. The one move worth making early is a level up, and only when
 * the manager is paying for strength.
 *
 * A move reads: score, kind, level raced, cost, start wear, past the limit.
 *
 * @phpstan-type Kind 'keep'|'smoke'|'free_downgrade'|'downgrade'|'sidegrade'|'upgrade'
 * @phpstan-type Move array{float, Kind, int, int, int, bool}
 * @phpstan-type Step array{kind: Kind, level: int, cost: int, start: int, end: int, beyond: bool}
 */
final class PartSchedule
{
    /** The highest wear that still finishes: 99 %. */
    public const int LIMIT = 990;
    public const int WORN_OUT = 1000;
    public const int MAX_LEVEL = 9;
    private const float DOWNGRADE_RELIEF = 0.15;

    /** @var array<int, float> best score by packed state; the move is found again when a path is read */
    private array $memo = [];
    private readonly int $rounds;
    private readonly int $top;

    /**
     * @param list<array<int, int>> $wear race wear in tenths by round, then level
     * @param list<float> $value dollars one level of this part is worth at each round
     * @param array<int, int> $prices what a new part costs by level
     * @param bool $early whether a level up may be bought before the part needs replacing
     * @param list<(Closure(int, int): ?int)|null> $smoke by round: what running the part to 100 % costs, from its
     *                                                   start and race wear; null when it may not smoke
     * @param array<int, float> $terminal what holding a level into next season is worth
     * @param ?self $next the schedule of the races after these, which then takes the place of $terminal
     * @param int $extra wear a testing session adds in the first race week, after its car update
     * @param int $room the most wear the part may carry out of the first update: a session after it needs less
     * @param bool $locked the first race's car update is spent: the part races as it is
     * @param list<float> $dear by round: what a dollar spent there counts for, above 1 where cash is short
     * @param bool $must whether the part has to smoke in the first race; a score of -INF says that it cannot
     */
    public function __construct(
        private readonly array $wear,
        private readonly array $value,
        private readonly array $prices,
        private readonly bool $early,
        private readonly array $smoke,
        private readonly array $terminal,
        private readonly ?self $next = null,
        public readonly int $extra = 0,
        private readonly int $room = self::LIMIT,
        private readonly bool $locked = false,
        private readonly array $dear = [],
        private readonly bool $must = false,
    ) {
        $this->rounds = count($wear);
        $this->top = $prices === [] ? 0 : max(array_keys($prices));
    }

    /** Wear left after a free downgrade by $levels, in tenths: GPRO shows it as a whole percent, rounded down. */
    public static function downgraded(int $wear, int $levels): int
    {
        return (int) floor($wear / 10 * (1 - self::DOWNGRADE_RELIEF * $levels) + 1e-9) * 10;
    }

    public function score(int $round, int $level, int $wear): float
    {
        if ($round < $this->rounds) {
            return $this->memo[($round * 10 + $level) * 1001 + $wear] ??= $this->best($round, $level, $wear)[0];
        }

        return $this->next === null
            ? $this->terminal[$level] ?? 0.0
            : $this->next->score($round - $this->rounds, $level, $wear);
    }

    /**
     * What to do with the part before each race from $round on.
     *
     * @return list<Step>
     */
    public function path(int $round, int $level, int $wear): array
    {
        $steps = [];
        for ($i = $round; $i < $this->rounds; $i++) {
            $step = $this->step($i, $this->best($i, $level, $wear));
            [$level, $wear] = [$step['level'], $step['end']];
            $steps[] = $step;
        }

        return $this->next === null
            ? $steps
            : [...$steps, ...$this->next->path(max(0, $round - $this->rounds), $level, $wear)];
    }

    /** What the race, and any testing after the update, put on the part. */
    private function load(int $i, int $level): int
    {
        return $this->wear[$i][$level] + ($i === 0 ? $this->extra : 0);
    }

    private function fits(int $i, int $start, int $end): bool
    {
        return $end <= self::LIMIT && ($i > 0 || $start <= $this->room);
    }

    /**
     * Every plan from here that comes within $slack of the best one, the best first.
     *
     * @return ?list<list<Step>> null when there are more than $most
     */
    public function near(int $level, int $wear, float $slack, int $most): ?array
    {
        $paths = [];
        $complete = $this->collect(0, $level, $wear, $slack + 1e-6, $most, [], $paths);

        return $complete ? $paths : null;
    }

    /**
     * @param list<Step> $so
     * @param list<list<Step>> $paths
     */
    private function collect(int $i, int $level, int $wear, float $slack, int $most, array $so, array &$paths): bool
    {
        if ($i === $this->rounds) {
            if ($this->next !== null) {
                return $this->next->collect(0, $level, $wear, $slack, $most, $so, $paths);
            }
            $paths[] = $so;

            return count($paths) <= $most;
        }
        $best = $this->score($i, $level, $wear);
        $moves = $this->moves($i, $level, $wear);
        usort($moves, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($moves as $move) {
            $left = $slack - ($best - $move[0]);
            if ($left < 0.0) {
                break;
            }
            $step = $this->step($i, $move);
            if (!$this->collect($i + 1, $step['level'], $step['end'], $left, $most, [...$so, $step], $paths)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param Move $move
     * @return Step
     */
    private function step(int $i, array $move): array
    {
        [, $kind, $level, $cost, $start, $beyond] = $move;

        return [
            'kind' => $kind,
            'level' => $level,
            'cost' => $cost,
            'start' => $start,
            'end' => min(self::WORN_OUT, $start + $this->load($i, $level)),
            'beyond' => $beyond,
        ];
    }

    /** @return Move */
    private function best(int $i, int $level, int $wear): array
    {
        $moves = $this->moves($i, $level, $wear);
        $best = $moves[0];
        foreach ($moves as $move) {
            if ($move[0] > $best[0]) {
                $best = $move;
            }
        }

        return $best;
    }

    /**
     * The moves worth weighing before a race.
     *
     * @return non-empty-list<Move>
     */
    private function moves(int $i, int $level, int $wear): array
    {
        $points = $this->value[$i];
        if ($i === 0 && $this->locked) {
            return [$this->asItIs($i, $level, $wear, $points)];
        }
        $end = $wear + $this->load($i, $level);
        if ($i === 0 && $this->must) {
            $cost = $end > self::LIMIT ? $this->smokeCost($i, $level, $wear) : null;
            $score = $cost === null ? -INF : $points * $level - $cost + $this->score($i + 1, $level, self::WORN_OUT);

            return [[$score, 'smoke', $level, 0, $wear, false]];
        }
        $moves = [];
        if ($this->fits($i, $wear, $end)) {
            $moves[] = [$points * $level + $this->score($i + 1, $level, $end), 'keep', $level, 0, $wear, false];
            $up = $this->early && $level < $this->top ? $this->buy($i, $level, $level + 1, $points) : null;

            return $up === null ? $moves : [...$moves, $up];
        }

        for ($to = min($this->top, $level + 1); $to >= 1; $to--) {
            $buy = $this->buy($i, $level, $to, $points);
            if ($buy !== null) {
                $moves[] = $buy;
            }
        }
        for ($to = $level - 1; $to >= 1; $to--) {
            $start = self::downgraded($wear, $level - $to);
            $after = $start + $this->load($i, $to);
            if ($this->fits($i, $start, $after)) {
                $moves[] = [$points * $to + $this->score($i + 1, $to, $after), 'free_downgrade', $to, 0, $start, false];
            }
        }
        $cost = $this->smokeCost($i, $level, $wear);
        if ($cost !== null) {
            $score = $points * $level - $cost + $this->score($i + 1, $level, self::WORN_OUT);
            $moves[] = [$score, 'smoke', $level, 0, $wear, false];
        }
        if ($moves === []) {
            // The race wears any part out from new: a new one runs to the limit, and is replaced again after it.
            $price = $this->prices[$level] ?? 0;
            $moves[] = [
                $points * $level - $price * ($this->dear[$i] ?? 1.0) + $this->score($i + 1, $level, self::WORN_OUT),
                'sidegrade', $level, $price, 0, true,
            ];
        }

        return $moves;
    }

    /** Null when the part may not smoke, or when a session after the update could not start with it. */
    private function smokeCost(int $i, int $level, int $wear): ?int
    {
        $extra = $i === 0 ? $this->extra : 0;

        $blocked = $extra > 0 && ($wear > $this->room || $wear + $extra > self::LIMIT);

        return $blocked || $this->smoke[$i] === null
            ? null
            : ($this->smoke[$i])($wear + $extra, $this->wear[$i][$level]);
    }

    /**
     * The update is spent: a part that reaches 100 % smokes, whatever that costs.
     *
     * @return Move
     */
    private function asItIs(int $i, int $level, int $wear, float $points): array
    {
        $end = $wear + $this->load($i, $level);
        $smokes = $end > self::LIMIT;
        $cost = $smokes && $this->smoke[$i] !== null
            ? ($this->smoke[$i])(min(self::LIMIT, $wear + $this->extra), $this->wear[$i][$level]) ?? 0
            : 0;

        return [
            $points * $level - $cost + $this->score($i + 1, $level, min(self::WORN_OUT, $end)),
            $smokes ? 'smoke' : 'keep', $level, 0, $wear, false,
        ];
    }

    /** @return ?Move null when the part would not last the race from new */
    private function buy(int $i, int $level, int $to, float $points): ?array
    {
        $price = $this->prices[$to] ?? null;
        $end = $this->load($i, $to);
        if ($price === null || !$this->fits($i, 0, $end)) {
            return null;
        }

        return [
            $points * $to - $price * ($this->dear[$i] ?? 1.0) + $this->score($i + 1, $to, $end),
            $to > $level ? 'upgrade' : ($to < $level ? 'downgrade' : 'sidegrade'), $to, $price, 0, false,
        ];
    }
}
