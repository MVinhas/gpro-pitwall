<?php

declare(strict_types=1);

namespace App\Engineer;

/**
 * The weekend in force as the season it leads to: what the Season screen stores and the tyre and driver advice are
 * checked against.
 *
 * @phpstan-import-type Row from WeekendSolver
 * @phpstan-type BudgetRow Row
 * @phpstan-type Plan array{
 *   v: 3, ctr: int, mode: 'fits'|'short', target: int, target_kind: 'cushion'|'reserve'|'reserve_out_of_reach',
 *   cushion: int, season_start: ?int, envelope: int, shortfall: ?int, upgrades: int, end: int, tax: int,
 *   rows: non-empty-list<BudgetRow>, partial: list<string>, race: int, objectives: array<int, string>}
 */
final class SeasonPlan
{
    public const int VERSION = 3;

    /**
     * @param array<int, string> $objectives the one in force at each race so far, this one included
     * @return Plan
     */
    public static function from(WeekendAdvice $weekend, array $objectives): array
    {
        $problem = $weekend->problem;
        $option = $weekend->plan();
        $partial = [];
        foreach ($option['rows'] as $row) {
            if (!$row['wear_known']) {
                $partial[] = ($row['track_name'] ?? 'race ' . $row['race']) . ' counted as an average track';
            }
        }

        return [
            'v' => self::VERSION,
            'ctr' => $option['ctr'],
            'mode' => $option['headroom'] < 0 ? 'short' : 'fits',
            'target' => $weekend->target,
            'target_kind' => $weekend->targetKind,
            'cushion' => $problem->committed,
            'season_start' => $problem->seasonStart,
            'envelope' => max(0, $option['headroom']),
            'shortfall' => $option['headroom'] < 0 ? -$option['headroom'] : null,
            'upgrades' => array_sum(array_column($weekend->moves(['upgrade']), 'cost')),
            'end' => $option['end'],
            'tax' => $option['tax'],
            'rows' => $option['rows'],
            'partial' => $partial,
            'race' => $option['rows'][0]['race'],
            'objectives' => $objectives,
        ];
    }

    /**
     * What the plan still means to spend on upgrades: money it could use for something else.
     *
     * @param list<array{replaced: list<array{cost: int, kind: string, ...}>, ...}> $rows
     */
    public static function upgrades(array $rows): int
    {
        $cost = 0;
        foreach (array_merge(...array_column($rows, 'replaced')) as $step) {
            $cost += $step['kind'] === 'upgrade' ? $step['cost'] : 0;
        }

        return $cost;
    }

    /**
     * The smallest margin of any row over its target: the cushion, or the end target on the last row. Negative when
     * some row misses its target.
     *
     * @param list<array{balance: int, ...}> $rows
     */
    public static function headroom(array $rows, int $cushion, int $endTarget): int
    {
        $last = array_key_last($rows);
        $headroom = PHP_INT_MAX;
        foreach ($rows as $i => $row) {
            $headroom = min($headroom, $row['balance'] - ($i === $last ? $endTarget : $cushion));
        }

        return $headroom;
    }
}
