<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Database\DatabaseSeeder;
use App\Repository\EconomyLedgerRepository;
use App\Security\ApiTokenCrypto;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EconomyLedgerRepository::class)]
final class EconomyLedgerRepositoryTest extends TestCase
{
    private EconomyLedgerRepository $repo;

    protected function setUp(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        (new DatabaseSeeder(
            $db,
            ['Concentration' => 'concentration'],
            ['Rookie', 'Amateur', 'Pro', 'Master', 'Elite'],
            [],
            new ApiTokenCrypto('read-test-secret'),
        ))->migrate();

        $this->repo = new EconomyLedgerRepository($db);
    }

    private function save(int $user, int $season, int $race, string $at, string $fp, int $amount = 10): void
    {
        $this->repo->save([
            'user_id' => $user, 'season' => $season, 'race' => $race, 'source' => 'economy',
            'occurred_at' => $at, 'description' => $fp, 'amount' => $amount,
            'balance_after' => null, 'fingerprint' => $fp,
        ]);
    }

    public function testForRaceIsOrderedByOccurredAtThenIdAndScoped(): void
    {
        $this->save(1, 107, 5, '2026-01-02 10:00:00', 'late');
        $this->save(1, 107, 5, '2026-01-01 10:00:00', 'tie-a');
        $this->save(1, 107, 5, '2026-01-01 10:00:00', 'tie-b');
        $this->save(1, 107, 6, '2026-01-01 09:00:00', 'other-race');
        $this->save(1, 108, 5, '2026-01-01 09:00:00', 'other-season');
        $this->save(2, 107, 5, '2026-01-01 09:00:00', 'other-user');

        $rows = $this->repo->forRace(1, 107, 5);

        $this->assertSame(
            ['tie-a', 'tie-b', 'late'],
            array_map(static fn (array $r): string => (string) $r['fingerprint'], $rows)
        );
        $this->assertSame([], $this->repo->forRace(1, 99, 1));
    }

    public function testForSeasonIsOrderedByRaceThenOccurredAtThenId(): void
    {
        $this->save(1, 107, 6, '2026-01-01 09:00:00', 'r6');
        $this->save(1, 107, 5, '2026-01-03 10:00:00', 'r5-late');
        $this->save(1, 107, 5, '2026-01-02 10:00:00', 'r5-a');
        $this->save(1, 107, 5, '2026-01-02 10:00:00', 'r5-b');
        $this->save(1, 108, 1, '2026-01-01 09:00:00', 'other-season');
        $this->save(2, 107, 5, '2026-01-01 09:00:00', 'other-user');

        $rows = $this->repo->forSeason(1, 107);

        $this->assertSame(
            ['r5-a', 'r5-b', 'r5-late', 'r6'],
            array_map(static fn (array $r): string => (string) $r['fingerprint'], $rows)
        );
    }

    private function saveRow(int $race, string $source, string $description, int $amount, ?int $balance = null): void
    {
        $this->repo->save([
            'user_id' => 1, 'season' => 107, 'race' => $race, 'source' => $source,
            'occurred_at' => null, 'description' => $description, 'amount' => $amount,
            'balance_after' => $balance, 'fingerprint' => $source . $race . $description,
        ]);
    }

    /** The analysis repeats a race's payments without a balance; the economy page is the same money. */
    public function testTheAnalysisLinesAreLeftOutOnceTheEconomyPageCoversTheRace(): void
    {
        $this->saveRow(5, 'race', 'Driver race position (11)', 9_000_000);
        $this->saveRow(5, 'race', 'Facility costs', -500_000);
        $this->saveRow(5, 'economy', 'Race 5 finish position (11)', 9_000_000, 20_000_000);
        $this->saveRow(5, 'economy', 'Facility costs', -500_000, 19_500_000);
        $this->saveRow(6, 'race', 'Driver race position (9)', 9_300_000);
        $this->saveRow(6, 'economy', 'Practice lap costs', -50_000, 19_450_000);

        $expected = [
            [5, 'economy', 9_000_000],
            [5, 'economy', -500_000],
            // Race 6 has no finish payment on the economy page, so its analysis still counts.
            [6, 'race', 9_300_000],
            [6, 'economy', -50_000],
        ];
        $shape = static fn (array $r): array => [(int) $r['race'], $r['source'], (int) $r['amount']];

        $this->assertEqualsCanonicalizing($expected, array_map($shape, $this->repo->forSeason(1, 107)));
        $this->assertCount(2, $this->repo->forRace(1, 107, 5));
        $this->assertCount(2, $this->repo->forRace(1, 107, 6));
    }

    public function testARelativeDateNeverReplacesAStoredFullDate(): void
    {
        $row = [
            'user_id' => 1, 'season' => 107, 'race' => 5, 'source' => 'economy', 'occurred_at' => null,
            'description' => 'Facility costs', 'amount' => -1, 'balance_after' => 9, 'fingerprint' => 'x',
        ];
        $this->repo->save(['occurred_at' => '<b>Today</b> at 21:00:00'] + $row);
        $this->repo->save(['occurred_at' => 'Nov 3rd 2026, 21:00:00'] + $row);
        $this->repo->save(['occurred_at' => '<b>Yesterday</b> at 21:00:00'] + $row);

        $rows = $this->repo->forRace(1, 107, 5);
        $this->assertCount(1, $rows);
        $this->assertSame('Nov 3rd 2026, 21:00:00', $rows[0]['occurred_at']);
    }
}
