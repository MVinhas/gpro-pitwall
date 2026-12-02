<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;
use App\Security\EmailCrypto;
use App\Security\ApiTokenCrypto;

class UserRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly EmailCrypto $crypto,
        private readonly ApiTokenCrypto $apiTokenCrypto,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT * FROM users WHERE email_hash = :hash AND deleted_at IS NULL LIMIT 1
        ");

        $stmt->execute([
            'hash' => $this->crypto->hash($email)
        ]);

        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        return $this->hydrate($user);
    }


    /** @return array<string, mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM users WHERE username = :username AND deleted_at IS NULL LIMIT 1"
        );
        $stmt->execute(['username' => $username]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $this->hydrate($result) : null;
    }

    /**
     * Whether a new account may not take this username: a soft-deleted row
     * still holds it in the UNIQUE index, so it counts as taken too.
     */
    public function usernameIsTaken(string $username): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM users WHERE username = :username LIMIT 1");
        $stmt->execute(['username' => $username]);

        return $stmt->fetchColumn() !== false;
    }

    public function emailBelongsToDeletedAccount(string $email): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM users WHERE email_hash = :hash AND deleted_at IS NOT NULL LIMIT 1"
        );
        $stmt->execute(['hash' => $this->crypto->hash($email)]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM users WHERE id = :id AND deleted_at IS NULL LIMIT 1"
        );
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $this->hydrate($result) : null;
    }

    /**
     * Like findById but also returns soft-deleted rows. Used by admin restore
     * — a normal findById can't see a deleted user.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdIncludingDeleted(int $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $this->hydrate($result) : null;
    }

    public function findEncryptedEmailById(int $id): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT email_encrypted FROM users WHERE id = :id LIMIT 1"
        );
        $stmt->execute(['id' => $id]);

        $email = $stmt->fetchColumn();
        return is_string($email) ? $email : null;
    }

    /** @return array<string, mixed>|null */
    public function create(string $username, string $email): ?array
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO users (username, email_encrypted, email_hash, created_at)
            VALUES (:u, :e, :h, :now)
        ");

        $stmt->execute([
            'u' => $username,
            'e' => $this->crypto->encrypt($email),
            'h' => $this->crypto->hash($email),
            'now' => date('Y-m-d H:i:s')
        ]);

        return $this->findByEmail($email);
    }

    public function markVerified(int $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE users SET verified_at = :now WHERE id = :id");
        $stmt->execute([
            'now' => date('Y-m-d H:i:s'),
            'id' => $id
        ]);
    }

    public function updateApiToken(int $userId, string $token): void
    {
        $stored = $token === '' ? '' : $this->apiTokenCrypto->encrypt($token);
        $stmt = $this->pdo->prepare("UPDATE users SET api_token = :token WHERE id = :id");
        $stmt->execute(['token' => $stored, 'id' => $userId]);
    }

    /**
     * Decrypts api_token in-place on a freshly-fetched user row so callers
     * keep seeing plaintext. Leaves the row untouched if the column is empty
     * or already plaintext (pre-migration data, removed by applyUserMigrations).
     */
    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function hydrate(array $user): array
    {
        if (!array_key_exists('api_token', $user) || $user['api_token'] === null || $user['api_token'] === '') {
            return $user;
        }

        try {
            $user['api_token'] = $this->apiTokenCrypto->decrypt($user['api_token']);
        } catch (\RuntimeException) {
            // Not ciphertext — treat as legacy plaintext and leave as-is.
            // DatabaseSeeder migrates these to ciphertext on next boot.
        }

        return $user;
    }

    /**
     * Paginated list of users for the admin screen. Excludes soft-deleted
     * rows. Returns rows ordered by id DESC (newest first) plus a total
     * count for pagination.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function paginate(int $page, int $perPage): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        $totalStmt = $this->pdo->query("SELECT COUNT(*) FROM users");
        $total = $totalStmt === false ? 0 : (int) $totalStmt->fetchColumn();

        // Includes soft-deleted users so the admin can see and restore them;
        // deleted_at distinguishes them in the view.
        $stmt = $this->pdo->prepare(
            "SELECT id, username, is_admin, api_token,
                    verified_at, last_synced_at, sync_status, created_at, deleted_at,
                    (deleted_at IS NOT NULL AND email_encrypted = '') AS erased
             FROM users
             ORDER BY id DESC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['rows' => $rows, 'total' => $total];
    }

    public function updateAdmin(int $userId, bool $isAdmin): void
    {
        $stmt = $this->pdo->prepare("UPDATE users SET is_admin = :v WHERE id = :id");
        $stmt->execute(['v' => $isAdmin ? 1 : 0, 'id' => $userId]);
    }

    /**
     * Rename a user. The UNIQUE index on username is the authority on
     * collisions — a caller's availability check can always lose a race to a
     * concurrent registration, so the PDOException it throws is the real guard.
     */
    public function rename(int $userId, string $username): void
    {
        $stmt = $this->pdo->prepare("UPDATE users SET username = :u WHERE id = :id");
        $stmt->execute(['u' => $username, 'id' => $userId]);
    }

    public function softDelete(int $userId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users SET deleted_at = :now WHERE id = :id AND deleted_at IS NULL"
        );
        $stmt->execute(['now' => date('Y-m-d H:i:s'), 'id' => $userId]);
    }

    /**
     * What a manager's own account deletion removes. Race history, weekend
     * snapshots and the money ledger are not here: they feed the app's models
     * and stay, attached to a row that no longer identifies anyone.
     */
    private const array ERASE_STATEMENTS = [
        'DELETE FROM user_api_archive WHERE user_id = :id',
        'DELETE FROM user_standings WHERE user_id = :id',
        'DELETE FROM user_projection_state WHERE user_id = :id',
        'DELETE FROM user_season_objective WHERE user_id = :id',
        'DELETE FROM user_season_budget WHERE user_id = :id',
        'DELETE FROM user_weekend_choice WHERE user_id = :id',
        'DELETE FROM user_sync_events WHERE user_id = :id',
        'DELETE FROM persistent_tokens WHERE user_id = :id',
        'DELETE FROM verification_tokens WHERE user_id = :id',
        'UPDATE audit_log SET metadata_json = NULL WHERE target_user_id = :id',
    ];

    /**
     * Erases a live account for good: its identity, its credentials and every
     * per-user table that does not feed the models. Unlike softDelete() this
     * cannot be restored, and the username and email are free to register
     * again. A row that is already deleted is left as it is.
     */
    public function erase(int $userId): void
    {
        $this->pdo->beginTransaction();
        try {
            $placeholder = 'deleted-' . $userId;
            $stmt = $this->pdo->prepare(
                "UPDATE users
                    SET username = :username, email_encrypted = '', email_hash = :hash,
                        api_token = NULL, is_admin = 0, deleted_at = :now
                  WHERE id = :id AND deleted_at IS NULL"
            );
            $stmt->execute([
                'username' => $placeholder,
                'hash' => $placeholder,
                'now' => date('Y-m-d H:i:s'),
                'id' => $userId,
            ]);

            if ($stmt->rowCount() === 1) {
                foreach (self::ERASE_STATEMENTS as $sql) {
                    $this->pdo->prepare($sql)->execute(['id' => $userId]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** True for a row erase() has been through: it has no email left to restore to. */
    public function isErased(int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM users WHERE id = :id AND deleted_at IS NOT NULL AND email_encrypted = ''"
        );
        $stmt->execute(['id' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    public function restore(int $userId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users SET deleted_at = NULL WHERE id = :id AND deleted_at IS NOT NULL"
        );
        $stmt->execute(['id' => $userId]);
    }

    public function countAll(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM users");
        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * "Active user" telemetry definition: at least one successful data sync
     * within the last N days. last_synced_at is set by markSynced() in UTC,
     * matching SQLite's datetime('now').
     */
    public function countActiveSince(int $days): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users
             WHERE deleted_at IS NULL
               AND last_synced_at IS NOT NULL
               AND last_synced_at >= datetime('now', :cutoff)"
        );
        $stmt->execute(['cutoff' => sprintf('-%d days', max(0, $days))]);
        return (int) $stmt->fetchColumn();
    }

    public function countWithApiToken(): int
    {
        $stmt = $this->pdo->query(
            "SELECT COUNT(*) FROM users
             WHERE api_token IS NOT NULL AND api_token != '' AND deleted_at IS NULL"
        );
        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * Live (non-deleted) account count. The headline "how many real users".
     */
    public function countLive(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL");
        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * Accounts created within the last N days (non-deleted). Feeds the signup
     * growth trend on the admin dashboard.
     */
    public function countCreatedSince(int $days): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users
             WHERE deleted_at IS NULL
               AND created_at >= datetime('now', :cutoff)"
        );
        $stmt->execute(['cutoff' => sprintf('-%d days', max(0, $days))]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Accounts created in the window [olderDays, newerDays) ago — the prior
     * period the current window is compared against. With olderDays = 2*window
     * and newerDays = window, this is the immediately preceding equal-length
     * period.
     */
    public function countCreatedBetween(int $olderDays, int $newerDays): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users
             WHERE deleted_at IS NULL
               AND created_at >= datetime('now', :older)
               AND created_at <  datetime('now', :newer)"
        );
        $stmt->execute([
            'older' => sprintf('-%d days', max(0, $olderDays)),
            'newer' => sprintf('-%d days', max(0, $newerDays)),
        ]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Users who synced at least once in the window [olderDays, newerDays) ago —
     * the prior-period counterpart of countActiveSince() for the activity trend.
     *
     * Reads the append-only user_sync_events log, not users.last_synced_at:
     * that column holds only the most recent sync, so a user active in both the
     * prior and the current window would be missing from the prior count and
     * every trend would read as growth. DISTINCT keeps repeat syncers at one.
     */
    public function countActiveBetween(int $olderDays, int $newerDays): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT e.user_id)
             FROM user_sync_events e
             JOIN users u ON u.id = e.user_id
             WHERE u.deleted_at IS NULL
               AND e.synced_at >= datetime('now', :older)
               AND e.synced_at <  datetime('now', :newer)"
        );
        $stmt->execute([
            'older' => sprintf('-%d days', max(0, $olderDays)),
            'newer' => sprintf('-%d days', max(0, $newerDays)),
        ]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Drop sync-log rows older than the retention window. The log only feeds
     * period-over-period trends over TREND_WINDOWS, so anything beyond twice
     * the longest window is dead weight.
     *
     * @return int rows removed
     */
    public function pruneSyncEvents(int $retentionDays): int
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM user_sync_events
             WHERE synced_at < datetime('now', :cutoff)"
        );
        $stmt->execute(['cutoff' => sprintf('-%d days', max(0, $retentionDays))]);
        return $stmt->rowCount();
    }

    public function updateSyncStatus(int $userId, string $status): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users SET sync_status = :status WHERE id = :id"
        );
        $stmt->execute([
            'status' => $status,
            'id' => $userId,
        ]);
    }

    /**
     * Stamps the latest sync on `users` (what the app reads) and appends to the
     * sync log (what period-over-period activity trends read).
     */
    public function markSynced(int $userId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users
            SET last_synced_at = datetime('now'),
                sync_status = 'idle'
            WHERE id = :id"
        );
        $stmt->execute(['id' => $userId]);

        $log = $this->pdo->prepare(
            "INSERT INTO user_sync_events (user_id, synced_at)
             VALUES (:id, datetime('now'))"
        );
        $log->execute(['id' => $userId]);
    }
}
