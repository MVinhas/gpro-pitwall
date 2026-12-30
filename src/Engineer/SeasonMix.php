<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * Picks one season per part so that together they are worth the most without using more of anything, the money of
 * any race above all, than there is. Solved first as if parts could be split between seasons, which prices what is
 * scarce exactly and gives a limit no pick can beat; then as whole seasons.
 *
 * @phpstan-type Column array{worth: float, uses: list<float>, ...}
 */
final class SeasonMix
{
    private const float EPSILON = 1e-9;
    private const float TIE = 1e-6;
    private const int MOST_PIVOTS = 2_000;
    /** After this many, the first column that helps goes in, not the best one: that way no basis comes back. */
    private const int CAREFUL_PIVOTS = 400;

    /**
     * @param array<string, non-empty-list<Column>> $columns the seasons on offer, by part
     * @param list<float> $room how much there is of each thing
     * @param list<float> $fine what each unit over the room costs
     * @return array{worth: float, prices: list<float>, parts: array<string, float>,
     *         shares: array<string, array<int, float>>} prices: what one more unit of room would add; parts: what each
     *         part adds at those prices
     */
    public static function split(array $columns, array $room, array $fine): array
    {
        $parts = array_keys($columns);
        $rooms = count($room);
        /** @var list<array{int, int}> $owner part and column of each structural variable */
        $owner = [];
        $gain = [];
        foreach ($parts as $p => $part) {
            foreach ($columns[$part] as $k => $column) {
                $owner[] = [$p, $k];
                $gain[] = $column['worth'];
            }
        }
        $slack = count($owner);
        $over = $slack + $rooms;
        $rhs = $over + $rooms;

        // Every part starts on its first season, every room on what that leaves, or on being over it.
        $table = [];
        $basis = [];
        $first = [];
        foreach ($parts as $p => $part) {
            $row = array_fill(0, $rhs + 1, 0.0);
            $row[$rhs] = 1.0;
            foreach ($owner as $v => [$owns]) {
                if ($owns === $p) {
                    $row[$v] = 1.0;
                    $first[$p] ??= $v;
                }
            }
            $table[] = $row;
            $basis[] = $first[$p];
        }
        foreach ($room as $r => $most) {
            $row = array_fill(0, $rhs + 1, 0.0);
            $row[$rhs] = $most;
            foreach ($parts as $part) {
                $row[$rhs] -= $columns[$part][0]['uses'][$r];
            }
            foreach ($owner as $v => [$p, $k]) {
                $row[$v] = $columns[$parts[$p]][$k]['uses'][$r] - $columns[$parts[$p]][0]['uses'][$r];
            }
            $row[$slack + $r] = 1.0;
            $row[$over + $r] = -1.0;
            if ($row[$rhs] < 0.0) {
                foreach ($row as $v => $x) {
                    $row[$v] = -$x;
                }
                $basis[] = $over + $r;
            } else {
                $basis[] = $slack + $r;
            }
            $table[] = $row;
        }

        $cost = [...$gain, ...array_fill(0, $rooms, 0.0), ...array_map(static fn (float $f): float => -$f, $fine), 0.0];
        $reduced = array_map(static fn (float $c): float => -$c, $cost);
        foreach ($basis as $i => $v) {
            if ($cost[$v] !== 0.0) {
                foreach ($table[$i] as $j => $x) {
                    $reduced[$j] += $cost[$v] * $x;
                }
            }
        }

        for ($pivot = 0; $pivot < self::MOST_PIVOTS; $pivot++) {
            $in = self::entering($reduced, $rhs, $pivot >= self::CAREFUL_PIVOTS);
            $out = $in === null ? null : self::leaving($table, $basis, $in, $rhs);
            if ($in === null || $out === null) {
                break;
            }
            self::pivot($table, $reduced, $out, $in);
            $basis[$out] = $in;
        }

        $prices = array_map(static fn (float $x): float => max(0.0, $x), array_slice($reduced, $slack, $rooms));
        $worth = [];
        foreach ($parts as $p => $part) {
            $column = $columns[$part][0];
            $worth[$part] = $reduced[$first[$p]] + $column['worth'] - self::priced($column, $prices);
        }
        $shares = array_map(static fn (): array => [], $columns);
        foreach ($basis as $i => $v) {
            if ($v < $slack && $table[$i][$rhs] > self::EPSILON) {
                [$p, $k] = $owner[$v];
                $shares[$parts[$p]][$k] = $table[$i][$rhs];
            }
        }

        return ['worth' => $reduced[$rhs], 'prices' => $prices, 'parts' => $worth, 'shares' => $shares];
    }

    /**
     * The best whole season for every part: splits, then settles the most divided part on each of its seasons in turn,
     * dropping every branch whose limit does not beat the best pick so far.
     *
     * @param array<string, non-empty-list<Column>> $columns
     * @param list<float> $room
     * @param list<float> $fine
     * @param float $beat only a pick worth more than this is of use
     * @param int $tries how many branches to look into at most
     * @return ?array<string, int> the season picked, by part; null when none on offer beats it
     */
    public static function whole(array $columns, array $room, array $fine, float $beat, int &$tries): ?array
    {
        if ($tries-- <= 0) {
            return null;
        }
        $split = self::split($columns, $room, $fine);
        $spare = $split['worth'] - $beat;
        if ($spare <= self::TIE) {
            return null;
        }

        $pick = [];
        $divided = null;
        $least = 1.0 - 1e-6;
        foreach ($split['shares'] as $part => $shares) {
            arsort($shares);
            $pick[$part] = array_key_first($shares) ?? 0;
            $share = $shares[$pick[$part]] ?? 0.0;
            if ($share < $least) {
                $least = $share;
                $divided = $part;
            }
        }
        if ($divided === null) {
            return $pick;
        }

        // A season further than this from its part's best cannot be in a better pick.
        $useful = [];
        $was = [];
        foreach ($columns as $part => $seasons) {
            $near = [];
            foreach ($seasons as $k => $season) {
                $lost = $split['parts'][$part] - $season['worth'] + self::priced($season, $split['prices']);
                if ($lost < $spare) {
                    $near[] = $season;
                    $was[$part][] = $k;
                }
            }
            if ($near === []) {
                return null;
            }
            $useful[$part] = $near;
        }

        $order = $split['shares'][$divided] + array_fill_keys(array_keys($columns[$divided]), 0.0);
        arsort($order);
        $best = null;
        foreach (array_intersect(array_keys($order), $was[$divided]) as $k) {
            $branch = $useful;
            $branch[$divided] = [$columns[$divided][$k]];
            $pick = self::whole($branch, $room, $fine, $beat, $tries);
            if ($pick !== null) {
                $beat = self::worth($branch, $room, $fine, $pick);
                $best = array_map(static fn (array $was, int $at): int => $was[$at], $was, $pick);
                $best = array_combine(array_keys($was), $best);
                $best[$divided] = $k;
            }
        }

        return $best;
    }

    /**
     * What a pick is worth, less what it is fined for.
     *
     * @param array<string, non-empty-list<Column>> $columns
     * @param list<float> $room
     * @param list<float> $fine
     * @param array<string, int> $pick
     */
    public static function worth(array $columns, array $room, array $fine, array $pick): float
    {
        $worth = 0.0;
        foreach ($pick as $part => $k) {
            $worth += $columns[$part][$k]['worth'];
            foreach ($columns[$part][$k]['uses'] as $r => $use) {
                $room[$r] -= $use;
            }
        }
        foreach ($room as $r => $left) {
            $worth += $fine[$r] * min(0.0, $left);
        }

        return $worth;
    }

    /**
     * @param Column $column
     * @param list<float> $prices
     */
    public static function priced(array $column, array $prices): float
    {
        $sum = 0.0;
        foreach ($prices as $r => $price) {
            $sum += $price * $column['uses'][$r];
        }

        return $sum;
    }

    /** @param array<int, float> $reduced */
    private static function entering(array $reduced, int $rhs, bool $first): ?int
    {
        $in = null;
        $least = -self::EPSILON;
        for ($j = 0; $j < $rhs; $j++) {
            if ($reduced[$j] < $least) {
                $least = $reduced[$j];
                $in = $j;
                if ($first) {
                    break;
                }
            }
        }

        return $in;
    }

    /**
     * @param list<array<int, float>> $table
     * @param array<int, int> $basis
     */
    private static function leaving(array $table, array $basis, int $in, int $rhs): ?int
    {
        $out = null;
        $least = INF;
        foreach ($table as $i => $row) {
            if ($row[$in] > self::EPSILON) {
                $ratio = $row[$rhs] / $row[$in];
                $tied = $ratio < $least + self::EPSILON && $basis[$i] < $basis[$out ?? $i];
                if ($tied || $ratio < $least - self::EPSILON) {
                    $least = $ratio;
                    $out = $i;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<int, float>> $table
     * @param array<int, float> $reduced
     */
    private static function pivot(array &$table, array &$reduced, int $out, int $in): void
    {
        $by = $table[$out][$in];
        $row = $table[$out];
        $used = [];
        foreach ($row as $j => $x) {
            if ($x !== 0.0) {
                $row[$j] = $x / $by;
                $used[$j] = $row[$j];
            }
        }
        $table[$out] = $row;
        foreach ($table as $i => $other) {
            $times = $other[$in];
            if ($i !== $out && $times !== 0.0) {
                foreach ($used as $j => $x) {
                    $other[$j] -= $times * $x;
                }
                $other[$in] = 0.0;
                $table[$i] = $other;
            }
        }
        $times = $reduced[$in];
        foreach ($used as $j => $x) {
            $reduced[$j] -= $times * $x;
        }
        $reduced[$in] = 0.0;
    }
}
