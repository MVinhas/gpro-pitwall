<?php

declare(strict_types=1);

namespace App\Calibration;

/**
 * Where a race's money starts and ends. Its ledger lines chain: each line's balance before (balance_after - amount) is
 * the previous line's balance after. The one "before" no line ends on is the start, the one "after" no line starts
 * from is the end. Read without ordering the lines: a race's lines share one timestamp and arrive newest first, and
 * GPRO's dates don't sort as strings. Lines without a balance (the race analysis) are left out.
 */
final readonly class LedgerChain
{
    private function __construct(public ?int $start, public ?int $end)
    {
    }

    /**
     * Both ends are null where a line is missing: a broken chain has no single one.
     *
     * @param list<array<string, mixed>> $lines user_economy_ledger rows of one race
     */
    public static function of(array $lines): self
    {
        $open = [];
        foreach ($lines as $line) {
            if (!is_numeric($line['balance_after'] ?? null)) {
                continue;
            }
            $after = (int) $line['balance_after'];
            $before = $after - (int) $line['amount'];
            $open[$before] = ($open[$before] ?? 0) + 1;
            $open[$after] = ($open[$after] ?? 0) - 1;
        }

        return new self(self::only($open, 1), self::only($open, -1));
    }

    /** @param array<int, int> $open */
    private static function only(array $open, int $sign): ?int
    {
        $ends = array_filter($open, static fn (int $count): bool => $count * $sign > 0);

        return count($ends) === 1 && reset($ends) === $sign ? array_key_first($ends) : null;
    }
}
