<?php

declare(strict_types=1);

namespace App\Engineer;

use App\Calibration\LedgerCategories;

/**
 * What a race weekend costs and earns the manager, read from the season's ledger. Only races already run count:
 * the weekend being prepared has its lap costs on the ledger but no salaries, fees or prizes yet.
 *
 * @phpstan-type Outlook array{known: bool, committed: ?int, income: ?int, free_cash: ?int, end_committed: ?int,
 *   training: ?int}
 */
final readonly class CashOutlook
{
    private const string FINISH = '/^(Race \d+ finish|Driver race) position/i';

    /**
     * `training` is what the manager usually spends on driver and staff courses a race. It stays out of the
     * committed costs because this weekend's course is a decision of its own.
     *
     * @param array<string, mixed>|null $weekendState a user_weekend_state row, JSON columns undecoded
     * @param list<array<string, mixed>> $seasonLedger user_economy_ledger rows for the season
     * @return Outlook
     */
    public static function from(?array $weekendState, array $seasonLedger, int $cash, int $racesLeft): array
    {
        $unknown = [
            'known' => false,
            'committed' => null,
            'income' => null,
            'free_cash' => null,
            'end_committed' => null,
            'training' => null,
        ];

        if ($weekendState === null || ($weekendState['source'] ?? null) !== 'snapshot' || $seasonLedger === []) {
            return $unknown;
        }

        $driver = self::salary($weekendState['driver_json'] ?? null);
        $staff = self::salary($weekendState['staff_json'] ?? null);
        $td = ($weekendState['td_json'] ?? null) === null ? 0 : self::salary($weekendState['td_json']);
        if ($driver === null || $staff === null || $td === null) {
            return $unknown;
        }

        $races = self::racesRun($seasonLedger);
        $latest = $races[max(array_keys($races))];

        $committed = $driver + $td + $staff
            - self::matching($latest, '/^Facility cost/i')
            - self::sum($latest, 'Tyres')
            - self::average($races, static fn (array $l): int => self::matching($l, '/^(Practice|Qualify \d+) lap/i'));
        $income = self::sum($latest, 'Sponsors')
            + self::average($races, static fn (array $lines): int => self::sum($lines, 'Prize money'));

        $free = $cash + ($income - $committed) * $racesLeft;

        return [
            'known' => true,
            'committed' => $committed,
            'income' => $income,
            'free_cash' => $free,
            'end_committed' => $free,
            'training' => -self::average($races, static fn (array $lines): int => self::sum($lines, 'Training')),
        ];
    }

    /**
     * What the tyre supplier charged in the most recent race run.
     *
     * @param list<array<string, mixed>> $ledger user_economy_ledger rows
     */
    public static function latestTyreCost(array $ledger): int
    {
        if ($ledger === []) {
            return 0;
        }
        $races = self::racesRun($ledger);

        return abs(self::sum($races[max(array_keys($races))], 'Tyres'));
    }

    /**
     * The rows by race, without a weekend whose race has not paid out; every race when none has.
     *
     * @param non-empty-list<array<string, mixed>> $ledger
     * @return non-empty-array<int, list<array<string, mixed>>>
     */
    private static function racesRun(array $ledger): array
    {
        $byRace = [];
        foreach ($ledger as $row) {
            $byRace[(int) $row['race']][] = $row;
        }
        $run = array_filter(
            $byRace,
            static fn (array $lines): bool => self::matching($lines, self::FINISH) !== 0,
        );

        return $run === [] ? $byRace : $run;
    }

    /**
     * @param non-empty-array<int, list<array<string, mixed>>> $races
     * @param callable(list<array<string, mixed>>): int $of
     */
    private static function average(array $races, callable $of): int
    {
        return (int) round(array_sum(array_map($of, $races)) / count($races));
    }

    private static function salary(mixed $json): ?int
    {
        if (!is_string($json)) {
            return null;
        }
        $data = json_decode($json, true);
        $salary = is_array($data) ? ($data['salary'] ?? null) : null;

        return is_int($salary) || is_float($salary) ? (int) $salary : null;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private static function sum(array $lines, string $category): int
    {
        $total = 0;
        foreach ($lines as $line) {
            if (LedgerCategories::categorise((string) $line['description']) === $category) {
                $total += (int) $line['amount'];
            }
        }

        return $total;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private static function matching(array $lines, string $pattern): int
    {
        $total = 0;
        foreach ($lines as $line) {
            if (preg_match($pattern, trim((string) $line['description'])) === 1) {
                $total += (int) $line['amount'];
            }
        }

        return $total;
    }
}
