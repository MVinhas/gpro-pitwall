<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * De-duplicated money movements per user. A fingerprint identifies one
 * movement, so projecting the same archive twice never doubles a row.
 */
class EconomyLedgerRepository
{
    /**
     * A race's own analysis lists the same payments the economy page does. The page carries the balance, so once
     * it holds the race's finish payment the analysis lines are the same money a second time.
     */
    private const string DISTINCT_MONEY = "AND NOT (l.source = 'race' AND EXISTS (
                 SELECT 1 FROM user_economy_ledger e
                 WHERE e.user_id = l.user_id AND e.season = l.season AND e.race = l.race
                   AND e.source = 'economy' AND e.description LIKE 'Race % finish position%'
             ))";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Insert the movement or, when its fingerprint is known, refresh it: a
     * movement attributed by a race header (or by its own race's analysis) is
     * authoritative, so a re-projection moves a row an earlier pass mis-filed.
     *
     * @param array{
     *     user_id: int, season: int, race: int, source: string, occurred_at: ?string,
     *     description: string, amount: int, balance_after: ?int, fingerprint: string
     * } $row
     */
    public function save(array $row): void
    {
        $this->write($row, true);
    }

    /**
     * Insert the movement unless its fingerprint is known. For a movement whose
     * race is only a guess (the archive stamp), so it never overrides a row an
     * authoritative pass already filed.
     *
     * @param array{
     *     user_id: int, season: int, race: int, source: string, occurred_at: ?string,
     *     description: string, amount: int, balance_after: ?int, fingerprint: string
     * } $row
     */
    public function saveIfNew(array $row): void
    {
        $this->write($row, false);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function write(array $row, bool $refresh): void
    {
        $conflict = $refresh
            ? "DO UPDATE SET
                season = excluded.season,
                race = excluded.race,
                source = excluded.source,
                occurred_at = CASE
                    WHEN excluded.occurred_at LIKE '%<%' AND occurred_at IS NOT NULL THEN occurred_at
                    ELSE excluded.occurred_at
                END,
                description = excluded.description,
                amount = excluded.amount,
                balance_after = excluded.balance_after"
            : 'DO NOTHING';
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_economy_ledger
                (user_id, season, race, source, occurred_at, description, amount, balance_after, fingerprint)
             VALUES
                (:user_id, :season, :race, :source, :occurred_at, :description, :amount, :balance_after, :fingerprint)
             ON CONFLICT(user_id, fingerprint) ' . $conflict
        );
        $stmt->execute([
            ':user_id' => $row['user_id'],
            ':season' => $row['season'],
            ':race' => $row['race'],
            ':source' => $row['source'],
            ':occurred_at' => $row['occurred_at'],
            ':description' => $row['description'],
            ':amount' => $row['amount'],
            ':balance_after' => $row['balance_after'],
            ':fingerprint' => $row['fingerprint'],
        ]);
    }

    /**
     * The race's money, each movement once.
     *
     * @return list<array<string, mixed>>
     */
    public function forRace(int $userId, int $season, int $race): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.* FROM user_economy_ledger l
             WHERE l.user_id = :u AND l.season = :s AND l.race = :r ' . self::DISTINCT_MONEY . '
             ORDER BY l.race, l.occurred_at, l.id'
        );
        $stmt->execute([':u' => $userId, ':s' => $season, ':r' => $race]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * The season's money, each movement once.
     *
     * @return list<array<string, mixed>>
     */
    public function forSeason(int $userId, int $season): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.* FROM user_economy_ledger l
             WHERE l.user_id = :u AND l.season = :s ' . self::DISTINCT_MONEY . '
             ORDER BY l.race, l.occurred_at, l.id'
        );
        $stmt->execute([':u' => $userId, ':s' => $season]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }
}
