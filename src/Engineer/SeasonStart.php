<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Calibration\LedgerChain;

final class SeasonStart
{
    /**
     * Cash the manager held before the season's first race. A mid-season join has no race 1 lines, and a broken chain
     * has no single head; the weekend state saved at race 1 stands in for both.
     *
     * @param list<array<string, mixed>> $seasonLedger user_economy_ledger rows
     * @param list<array<string, mixed>> $weekends user_weekend_state rows for the season
     */
    public static function cash(array $seasonLedger, array $weekends): ?int
    {
        $start = LedgerChain::of(array_values(array_filter(
            $seasonLedger,
            static fn (array $line): bool => (int) $line['race'] === 1,
        )))->start;
        if ($start !== null) {
            return $start;
        }

        foreach ($weekends as $weekend) {
            if ((int) $weekend['race'] === 1 && $weekend['cash'] !== null) {
                return (int) $weekend['cash'];
            }
        }

        return null;
    }
}
