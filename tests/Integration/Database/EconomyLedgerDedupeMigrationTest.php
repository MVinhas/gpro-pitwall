<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Database\DatabaseSeeder;
use App\Repository\EconomyLedgerRepository;
use App\Repository\WeekendChoiceRepository;
use App\Security\ApiTokenCrypto;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseSeeder::class)]
final class EconomyLedgerDedupeMigrationTest extends TestCase
{
    private PDO $db;
    private DatabaseSeeder $seeder;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->seeder = new DatabaseSeeder(
            $this->db,
            ['Concentration' => 'concentration'],
            ['Rookie', 'Amateur'],
            [],
            new ApiTokenCrypto('seeder-test-secret'),
        );
        $this->seeder->migrate();
        $this->db->exec("INSERT INTO users (username, email_hash, email_encrypted) VALUES ('a', 'h1', 'e1'), ('b', 'h2', 'e2')");
    }

    /** A row as version 25 stored it: the date as GPRO worded it, inside the fingerprint. */
    private function legacy(int $user, int $race, string $at, string $description, int $amount, int $balance): void
    {
        $this->db->prepare(
            "INSERT INTO user_economy_ledger
                (user_id, season, race, source, occurred_at, description, amount, balance_after, fingerprint)
             VALUES (:u, 113, :r, 'economy', :at, :d, :a, :b, :f)"
        )->execute([
            ':u' => $user, ':r' => $race, ':at' => $at, ':d' => $description, ':a' => $amount, ':b' => $balance,
            ':f' => sha1("economy|{$at}|{$description}|{$amount}|{$balance}"),
        ]);
    }

    public function testOnePaymentStoredUnderThreeDatesBecomesOneRowUnderItsRace(): void
    {
        // The first sighting was filed under the race being entered; the headed page then named race 5.
        $this->legacy(1, 6, '<font color="yellow"><b>Today</b></font> at 21:34:18', 'Race 5 finish position (3)', 100, 900);
        $this->legacy(1, 5, '<strong class="orange">Yesterday</strong> at 21:34:18', 'Race 5 finish position (3)', 100, 900);
        $this->legacy(1, 5, 'Nov 3rd 2026, 21:34:18', 'Race 5 finish position (3)', 100, 900);
        // Same second, same amount, another balance: a different payment.
        $this->legacy(1, 5, 'Nov 3rd 2026, 21:34:18', 'Race 5 finish position (3)', 100, 1000);
        $this->legacy(2, 5, 'Nov 3rd 2026, 21:34:18', 'Race 5 finish position (3)', 100, 900);
        $this->db->exec('PRAGMA user_version = 25');

        $this->seeder->migrate();

        $rows = (new EconomyLedgerRepository($this->db))->forSeason(1, 113);
        self::assertSame([[5, 900], [5, 1000]], array_map(
            static fn (array $r): array => [(int) $r['race'], (int) $r['balance_after']],
            $rows,
        ));
        self::assertSame(['Nov 3rd 2026, 21:34:18'], array_values(array_unique(array_column($rows, 'occurred_at'))));
        self::assertCount(1, (new EconomyLedgerRepository($this->db))->forSeason(2, 113));
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $this->legacy(1, 5, 'Nov 3rd 2026, 21:34:18', 'Facility costs', -5, 900);
        $this->db->exec('PRAGMA user_version = 25');
        $this->seeder->migrate();
        $dump = fn (): array => $this->db->query('SELECT * FROM user_economy_ledger')->fetchAll(PDO::FETCH_ASSOC);
        $first = $dump();
        $this->db->exec('PRAGMA user_version = 25');

        $this->seeder->migrate();

        self::assertSame($first, $dump());
    }

    public function testAChoiceTableThatOnlyKnowsTestingAndTrainingIsWidenedWithItsRows(): void
    {
        $this->db->exec('DROP TABLE user_weekend_choice');
        $this->db->exec(
            "CREATE TABLE user_weekend_choice (
                user_id INTEGER NOT NULL, season INTEGER NOT NULL, race INTEGER NOT NULL,
                item TEXT NOT NULL CHECK (item IN ('testing', 'training')),
                choice TEXT NOT NULL CHECK (choice IN ('do', 'skip')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec('CREATE UNIQUE INDEX idx_user_weekend_choice ON user_weekend_choice (user_id, season, race, item)');
        $this->db->exec("INSERT INTO user_weekend_choice (user_id, season, race, item, choice) VALUES (1, 114, 4, 'testing', 'skip')");
        $this->db->exec('PRAGMA user_version = 25');

        $this->seeder->migrate();

        $choices = new WeekendChoiceRepository($this->db);
        $choices->save(1, 114, 4, 'staff', 'do');
        $choices->save(1, 114, 4, 'smoke', 'skip');
        $choices->save(1, 114, 4, 'testing', 'do');
        self::assertEqualsCanonicalizing(
            ['testing' => 'do', 'staff' => 'do', 'smoke' => 'skip'],
            $choices->choices(1, 114, 4),
        );
        self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM user_weekend_choice')->fetchColumn());
    }
}
