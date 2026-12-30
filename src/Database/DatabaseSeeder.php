<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use App\Archive\LedgerProjector;
use App\Security\ApiTokenCrypto;
use App\Support\RacePoints;

class DatabaseSeeder
{
    /**
     * Bump this whenever a migration/seed step is added or changed below — or
     * when data/tracks.csv changes: prod is SFTP-only, so this gate is the only
     * thing that makes a warm database re-run seedTracksFromCsv. The boot path
     * calls migrate() on every request; this version lets a warm database skip
     * the entire DDL + scan + legacy-encryption pass.
     */
    private const int SCHEMA_VERSION = 26;

    /** Race-time facts added to both race tables (see addReplayColumns()). */
    private const array REPLAY_COLUMNS = [
        'replay_laps' => 'INTEGER',
        'race_mistakes' => 'INTEGER',
        'race_mistake_ms' => 'INTEGER',
        'traffic_ahead_laps' => 'INTEGER',
        'traffic_behind_laps' => 'INTEGER',
        'avg_race_pos' => 'REAL',
    ];

    /**
     * @param array<string, string> $statsSchema
     * @param list<string>          $divisions
     * @param array<string, mixed>  $secrets
     */
    public function __construct(
        private readonly PDO $db,
        private readonly array $statsSchema,
        private readonly array $divisions,
        private array $secrets,
        private readonly ApiTokenCrypto $apiTokenCrypto,
    ) {
    }

    public function migrate(): void
    {
        // migrate() runs on every request (see bootstrap.php). Skip the whole
        // sequence once the DB is at the current schema version — turns ~15 DDL
        // statements, the PRAGMA table_info scans, and the per-user legacy-token
        // re-encryption into a single cheap PRAGMA read on the hot path.
        $stmt = $this->db->query('PRAGMA user_version');
        $current = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        // Release the cursor before any DDL runs. SQLite refuses to DROP a
        // table while a statement still holds a read lock on the connection,
        // which made dropDeprecatedTables() fail with "database table is
        // locked" on exactly the upgrade path it exists to serve.
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if ($current >= self::SCHEMA_VERSION) {
            return;
        }

        $this->createUsersTable();
        $this->createVerificationTokensTable();
        $this->createIndexVerificationUser();
        $this->createPersistentTokensTable();
        $this->createPendingRegistrationsTable();
        $this->createAuditLogTable();
        $this->createUserSyncEventsTable();

        $this->createPilotsTable();
        $this->createMetadataTable();
        $this->createTracksTable();
        $this->createTrainingsTable();
        $this->createCarPartCoefficientsTable();
        $this->createGameConstantsTable();
        $this->createRaceTelemetryTable();
        $this->repairPhantomTdFlags();
        $this->createUserRaceHistoryTable();
        $this->recomputeRacePoints();
        $this->createUserApiArchiveTable();
        $this->createProjectionTables();
        $this->dedupeEconomyLedger();
        $this->createSeasonObjectiveTable();
        $this->migrateSeasonObjectiveToStay();
        $this->createSeasonBudgetTable();
        $this->createWeekendChoiceTable();
        $this->widenWeekendChoiceItems();
        $this->dropDeprecatedTables();


        $this->seedTrainings();
        $this->seedCarPartCoefficients();
        $this->seedGameConstants();
        $this->seedTracksFromCsv();


        $this->applyUserMigrations();
        $this->backfillSyncEventsFromUsers();
        $this->purgeUnverifiedUsers();
        $this->hardenUserUniqueIndexes();
        $this->encryptLegacyApiTokens();

        // Stamp the schema version last: if any step above throws, the version
        // stays behind and the next boot retries the full migrate.
        $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    /**
     * Removes tables no longer used by the app. Runs every boot so a
     * fresh checkout converges. Idempotent — DROP TABLE IF EXISTS.
     */
    private function dropDeprecatedTables(): void
    {
        $this->db->exec('DROP TABLE IF EXISTS track_risks');
    }

    /**
     * (Re)seed the tracks table from data/tracks.csv. Runs inside migrate()
     * because prod is SFTP-only shared hosting — there is no shell to run
     * bin/seed_tracks.php, so the first request after a deploy must do it.
     * Idempotent (INSERT OR REPLACE); a missing CSV is a silent no-op so
     * tests and CI (where data/ is gitignored) keep working.
     *
     * @return int number of tracks written
     */
    public function seedTracksFromCsv(?string $csvPath = null): int
    {
        $csvPath ??= dirname(__DIR__, 2) . '/data/tracks.csv';
        if (!is_file($csvPath)) {
            return 0;
        }

        $handle = fopen($csvPath, 'r');
        if ($handle === false) {
            return 0;
        }

        // Row 0 is the sheet title, row 1 the column headers.
        fgetcsv($handle, 0, ';', '"', '');
        fgetcsv($handle, 0, ';', '"', '');

        $stmt = $this->db->prepare("
            INSERT OR REPLACE INTO tracks (
                id, name, lap_length, laps, distance, avg_speed, corners, pit_time,
                base_wings, base_engine, base_brakes, base_gear, base_suspension,
                fuel_consumption, tyre_wear, wing_split, fuel_per_lap, fuel_per_lap_wet, tyre_wear_factor,
                wear_chassis, wear_engine, wear_fwing, wear_rwing, wear_underbody, wear_sidepod,
                wear_cooling, wear_gearbox, wear_brakes, wear_suspension, wear_electronics,
                boost_dry, boost_wet, overtaking, grip, estimated
            ) VALUES (
                :id, :name, :lap_length, :laps, :distance, :avg_speed, :corners, :pit_time,
                :base_wings, :base_engine, :base_brakes, :base_gear, :base_suspension,
                :fuel_consumption, :tyre_wear, :wing_split, :fuel_per_lap, :fuel_per_lap_wet, :tyre_wear_factor,
                :wear_chassis, :wear_engine, :wear_fwing, :wear_rwing, :wear_underbody, :wear_sidepod,
                :wear_cooling, :wear_gearbox, :wear_brakes, :wear_suspension, :wear_electronics,
                :boost_dry, :boost_wet, :overtaking, :grip, :estimated
            )
        ");

        $n = static fn(?string $val): float => (float) str_replace(',', '.', $val ?? '0');

        $count = 0;
        while (($row = fgetcsv($handle, 0, ';', '"', '')) !== false) {
            if (empty($row[0])) {
                continue;
            }

            $stmt->execute([
                ':id' => $count + 1,
                ':name' => trim($row[0]),
                ':lap_length' => $n($row[6] ?? null),
                ':laps' => (int) $n($row[7] ?? null),
                ':distance' => $n($row[8] ?? null),
                ':avg_speed' => $n($row[12] ?? null),
                ':corners' => (int) $n($row[14] ?? null),
                ':pit_time' => $n($row[15] ?? null),

                ':base_wings' => $n($row[18] ?? null),
                ':base_engine' => $n($row[19] ?? null),
                ':base_brakes' => $n($row[20] ?? null),
                ':base_gear' => $n($row[21] ?? null),
                ':base_suspension' => $n($row[22] ?? null),

                ':fuel_consumption' => trim($row[4] ?? ''),
                ':tyre_wear' => trim($row[5] ?? ''),
                ':wing_split' => $n($row[24] ?? null),
                ':fuel_per_lap' => $n($row[26] ?? null),
                ':fuel_per_lap_wet' => $n($row[27] ?? null),
                ':tyre_wear_factor' => $n($row[29] ?? null),

                ':wear_chassis' => $n($row[31] ?? null),
                ':wear_engine' => $n($row[32] ?? null),
                ':wear_fwing' => $n($row[33] ?? null),
                ':wear_rwing' => $n($row[34] ?? null),
                ':wear_underbody' => $n($row[35] ?? null),
                ':wear_sidepod' => $n($row[36] ?? null),
                ':wear_cooling' => $n($row[37] ?? null),
                ':wear_gearbox' => $n($row[38] ?? null),
                ':wear_brakes' => $n($row[39] ?? null),
                ':wear_suspension' => $n($row[40] ?? null),
                ':wear_electronics' => $n($row[41] ?? null),

                // Boost-lap fuel coefficients (Tracks sheet cols AR/AS).
                ':boost_dry' => $n($row[43] ?? null),
                ':boost_wet' => $n($row[44] ?? null),

                ':overtaking' => trim($row[2] ?? ''),
                ':grip' => trim($row[16] ?? ''),
                ':estimated' => strtolower(trim($row[13] ?? '')) === 'estimate' ? 1 : 0,
            ]);
            $count++;
        }

        fclose($handle);

        return $count;
    }

    /**
     * One-shot: re-encrypt any api_token value still stored as plaintext.
     * Safe to run repeatedly — looksEncrypted() short-circuits on ciphertext.
     */
    private function encryptLegacyApiTokens(): void
    {
        $stmt = $this->db->query(
            "SELECT id, api_token FROM users WHERE api_token IS NOT NULL AND api_token != ''"
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        $update = $this->db->prepare("UPDATE users SET api_token = :token WHERE id = :id");

        foreach ($rows as $row) {
            $current = (string)$row['api_token'];
            if ($this->apiTokenCrypto->looksEncrypted($current)) {
                continue;
            }

            $update->execute([
                'token' => $this->apiTokenCrypto->encrypt($current),
                'id' => (int)$row['id'],
            ]);
        }
    }

    private function createUsersTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                email_encrypted TEXT NOT NULL,
                email_hash TEXT NOT NULL UNIQUE,
                is_admin INTEGER NOT NULL DEFAULT 0,
                api_token TEXT DEFAULT NULL,
                verified_at TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ";

        $this->db->exec($sql);
    }

    private function applyUserMigrations(): void
    {
        $stmt = $this->db->query('PRAGMA table_info(users)');
        $cols = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        $existingCols = array_column($cols, 'name');

        if (!in_array('username', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN username TEXT DEFAULT NULL"
            );
            $this->db->exec(
                "UPDATE users SET username = 'User_' || id WHERE username IS NULL"
            );
        }

        if (in_array('is_premium', $existingCols, true)) {
            // Premium tier removed 2026-06-01. SQLite 3.35+ supports DROP COLUMN.
            $this->db->exec("ALTER TABLE users DROP COLUMN is_premium");
        }

        if (!in_array('api_token', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN api_token TEXT DEFAULT NULL"
            );
        }

        if (!in_array('verified_at', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN verified_at TEXT DEFAULT NULL"
            );

            if (in_array('is_verified', $existingCols, true)) {
                $this->db->exec(
                    "UPDATE users
                     SET verified_at = datetime('now')
                     WHERE is_verified = 1"
                );
            }
        }

        if (!in_array('is_admin', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0"
            );
        }

        if (!in_array('email_encrypted', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN email_encrypted TEXT"
            );
        }

        if (!in_array('email_hash', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN email_hash TEXT"
            );
        }

        if (!in_array('last_synced_at', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN last_synced_at TEXT DEFAULT NULL"
            );
        }

        if (!in_array('sync_status', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN sync_status TEXT NOT NULL DEFAULT 'idle'"
            );
        }

        if (!in_array('deleted_at', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE users ADD COLUMN deleted_at TEXT DEFAULT NULL"
            );
        }
    }

    private function createAuditLogTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_id INTEGER NOT NULL,
                action TEXT NOT NULL,
                target_user_id INTEGER,
                metadata_json TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ";
        $this->db->exec($sql);
    }


    /**
     * Anonymous race-telemetry corpus. One row per observed race.
     *
     * DELIBERATELY has no user_id, no username, and no user-derived hash: the
     * dataset must not permit tracing a row back to the account that produced
     * it, so there is nothing here to correlate against. De-duplication rides
     * on the race's own natural key (season/race/track/group/driver/result)
     * instead of a per-user submission token, which would be a pseudonym.
     *
     * Everything stored is sourced from the RaceAnalysis payload the app
     * already fetches, plus the TD profile already warmed by the sync.
     */
    private function createRaceTelemetryTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS race_telemetry (
                id INTEGER PRIMARY KEY AUTOINCREMENT,

                -- Race identity (no user identity).
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                level TEXT NOT NULL,
                group_label TEXT,
                track_id INTEGER,
                track_name TEXT,

                -- Result.
                final_pos INTEGER,
                start_pos INTEGER,
                points INTEGER,
                q1_pos INTEGER,
                q2_pos INTEGER,
                q1_time_ms INTEGER,
                q2_time_ms INTEGER,
                positions_gained INTEGER,
                dnf INTEGER NOT NULL DEFAULT 0,
                laps_completed INTEGER,

                -- Driver attributes at race time.
                driver_id INTEGER,
                driver_oa INTEGER,
                driver_con INTEGER,
                driver_tal INTEGER,
                driver_agg INTEGER,
                driver_exp INTEGER,
                driver_tei INTEGER,
                driver_sta INTEGER,
                driver_cha INTEGER,
                driver_mot INTEGER,
                driver_rep INTEGER,
                driver_wei INTEGER,
                driver_age INTEGER,

                -- Risks.
                q1_risk TEXT,
                q2_risk TEXT,
                start_risk TEXT,
                overtake_risk INTEGER,
                defend_risk INTEGER,
                clear_dry_risk INTEGER,
                clear_wet_risk INTEGER,
                problem_risk INTEGER,

                -- Mistakes / racecraft.
                mistake_seconds REAL,
                ot_attempts INTEGER,
                overtakes INTEGER,
                ot_attempts_on_you INTEGER,
                overtakes_on_you INTEGER,

                -- Technical director (0/1 + attributes when present).
                has_td INTEGER NOT NULL DEFAULT 0,
                td_overall INTEGER,
                td_leadership INTEGER,
                td_mechanics INTEGER,
                td_electronics INTEGER,
                td_aerodynamics INTEGER,
                td_pit_coord INTEGER,
                td_experience INTEGER,
                td_motivation INTEGER,

                -- Tyres.
                race_tyre TEXT,
                tyre_supplier TEXT,
                tyre_peak_temp INTEGER,
                tyre_dry_perf INTEGER,
                tyre_wet_perf INTEGER,
                tyre_durability INTEGER,
                tyre_warmup INTEGER,

                -- Weather.
                was_wet INTEGER NOT NULL DEFAULT 0,
                wet_lap_share REAL,
                avg_temp REAL,
                avg_humidity REAL,
                q1_weather TEXT,
                q2_weather TEXT,

                -- Strategy.
                pit_stops INTEGER,
                start_fuel INTEGER,
                finish_fuel INTEGER,
                finish_tyres INTEGER,
                avg_pit_time REAL,
                boost_laps INTEGER,

                -- Car.
                car_power INTEGER,
                car_handling INTEGER,
                car_accel INTEGER,
                avg_part_level REAL,
                total_wear_gain INTEGER,
                problems_count INTEGER,

                -- Setup actually raced.
                setup_fwing INTEGER,
                setup_rwing INTEGER,
                setup_engine INTEGER,
                setup_brakes INTEGER,
                setup_gear INTEGER,
                setup_susp INTEGER,

                -- Energy.
                race_energy_from INTEGER,
                race_energy_to INTEGER,

                collected_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ";
        $this->db->exec($sql);

        // Natural-key uniqueness: the race's own facts, never a user token.
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_race_telemetry_natural
             ON race_telemetry (
                season, race, track_id, group_label,
                driver_id, final_pos, q1_time_ms, q2_time_ms
             )"
        );

        // Added after the table shipped: the Division Baseline auto-fill needs a
        // driver age, and pilots.age is NOT NULL. Rows collected before this
        // column existed keep a NULL age and are skipped by the auto-fill.
        $stmt = $this->db->query('PRAGMA table_info(race_telemetry)');
        $cols = $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if (!in_array('driver_age', array_column($cols, 'name'), true)) {
            $this->db->exec('ALTER TABLE race_telemetry ADD COLUMN driver_age INTEGER');
        }
        $this->addReplayColumns('race_telemetry');

        // The analytics screen always segments by level first.
        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_race_telemetry_level
             ON race_telemetry (level)"
        );
        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_race_telemetry_level_wet
             ON race_telemetry (level, was_wet)"
        );
    }

    /**
     * A TD is optional (never available in Rookie/Amateur), but the old mapper
     * set has_td = 1 off GPRO's empty placeholder payload. Repair is keyed on
     * the empty stats, never on the division. Idempotent.
     */
    private function repairPhantomTdFlags(): void
    {
        $this->db->exec(
            'UPDATE race_telemetry SET has_td = 0
             WHERE has_td = 1 AND (td_overall IS NULL OR td_overall = 0)'
        );
    }

    /**
     * Rows stored before 1.21.49 carry F1's 25-18-15… points. Rewrites both
     * tables on GPRO's scale from the stored finish; a row with no finish keeps
     * NULL. Idempotent: the result depends only on final_pos.
     */
    private function recomputeRacePoints(): void
    {
        foreach (['race_telemetry', 'user_race_history'] as $table) {
            $update = $this->db->prepare(
                "UPDATE {$table} SET points = :points WHERE final_pos = :finish"
            );
            foreach (RacePoints::TABLE as $finish => $points) {
                $update->execute([':points' => $points, ':finish' => $finish]);
            }
            $this->db->prepare(
                "UPDATE {$table} SET points = 0 WHERE final_pos > :last"
            )->execute([':last' => array_key_last(RacePoints::TABLE)]);
        }
    }

    /**
     * The manager's OWN detailed race archive — the deliberate counterpart to
     * race_telemetry.
     *
     * race_telemetry is anonymous so it can be aggregated across everyone;
     * this table is explicitly keyed to a user so a manager can read their own
     * weekend back in full. The two are never joined, and a row here is never
     * shown to anybody but its owner. Keeping them apart is what lets the
     * shared corpus stay honestly anonymous while still offering a personal
     * history.
     *
     * Variable-width blocks (stints, pits, per-part wear, qualifying runs) are
     * JSON: they are read back whole for a single race and never filtered on.
     * Everything the Bird's Eye View filters or sorts by is a real column.
     */
    private function createUserRaceHistoryTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS user_race_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,

                -- Race identity.
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                track_id INTEGER,
                track_name TEXT,
                group_label TEXT,
                level TEXT,

                -- Result.
                laps_total INTEGER,
                laps_completed INTEGER,
                grid_pos INTEGER,
                final_pos INTEGER,
                points INTEGER,
                positions_gained INTEGER,
                dnf INTEGER NOT NULL DEFAULT 0,
                best_lap_ms INTEGER,
                best_pit_ms INTEGER,

                -- Qualifying.
                q1_pos INTEGER,
                q2_pos INTEGER,
                q1_time_ms INTEGER,
                q2_time_ms INTEGER,

                -- Strategy.
                pit_stops INTEGER,
                start_fuel INTEGER,
                finish_fuel INTEGER,
                finish_tyres INTEGER,
                problems_count INTEGER,

                -- Conditions.
                avg_temp REAL,
                avg_humidity REAL,
                dry_laps INTEGER,
                rain_laps INTEGER,
                mist_laps INTEGER,
                problem_laps INTEGER,
                was_wet INTEGER NOT NULL DEFAULT 0,
                fuel_per_km REAL,
                tyre_per_km REAL,

                -- Tyres.
                race_tyre TEXT,
                tyre_supplier TEXT,

                -- Setup actually raced.
                setup_fwing INTEGER,
                setup_rwing INTEGER,
                setup_engine INTEGER,
                setup_brakes INTEGER,
                setup_gear INTEGER,
                setup_susp INTEGER,

                -- Risks.
                q1_risk TEXT,
                q2_risk TEXT,
                start_risk TEXT,
                overtake_risk INTEGER,
                defend_risk INTEGER,
                clear_dry_risk INTEGER,
                clear_wet_risk INTEGER,
                problem_risk INTEGER,

                -- Boost.
                boost_lap_1 INTEGER,
                boost_lap_2 INTEGER,
                boost_lap_3 INTEGER,

                -- Racecraft.
                ot_attempts INTEGER,
                overtakes INTEGER,
                ot_attempts_on_you INTEGER,
                overtakes_on_you INTEGER,

                -- Car.
                car_power INTEGER,
                car_handling INTEGER,
                car_accel INTEGER,
                energy_from INTEGER,
                energy_to INTEGER,

                -- Variable-width report blocks.
                qualifying_json TEXT,
                stints_json TEXT,
                pits_json TEXT,
                parts_json TEXT,
                driver_json TEXT,
                td_json TEXT,
                staff_json TEXT,
                problems_json TEXT,

                collected_at TEXT NOT NULL DEFAULT (datetime('now')),

                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ";
        $this->db->exec($sql);

        // One row per manager per race; a re-sync of the same race is a no-op.
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_race_history_natural
             ON user_race_history (user_id, season, race)"
        );

        // The Bird's Eye View always scopes to one manager, newest race first.
        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_user_race_history_user
             ON user_race_history (user_id, season DESC, race DESC)"
        );

        // Track History scopes by track across a manager's own races.
        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_user_race_history_track
             ON user_race_history (user_id, track_id)"
        );
        $this->addReplayColumns('user_race_history');
    }

    /**
     * Race-time facts from RaceReplay, which RaceAnalysis lacks. NULL
     * replay_laps means the replay has not been read yet; 0 means it was read
     * and gave nothing usable, so it is not asked for again.
     */
    private function addReplayColumns(string $table): void
    {
        $stmt = $this->db->query("PRAGMA table_info({$table})");
        $have = $stmt === false ? [] : array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'name');
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        foreach (self::REPLAY_COLUMNS as $column => $type) {
            if (!in_array($column, $have, true)) {
                $this->db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$type}");
            }
        }
    }

    /**
     * Raw GPRO API payloads, gzipped, one row per user + token scope +
     * endpoint + params + archive window (the race-start window the row was
     * fetched in). token_scope is GproApiClient::scopeFor() of the token, so
     * a swapped token never reads the previous account's rows. The column is
     * race_window because WINDOW is an SQLite keyword.
     */
    private function createUserApiArchiveTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_api_archive (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_scope TEXT NOT NULL DEFAULT '',
                endpoint TEXT NOT NULL,
                params TEXT NOT NULL DEFAULT '',
                race_window TEXT NOT NULL DEFAULT '',
                season INTEGER,
                race INTEGER,
                fetched_at TEXT NOT NULL,
                payload_gz BLOB NOT NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );

        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_api_archive_natural
             ON user_api_archive (user_id, token_scope, endpoint, params, race_window)"
        );

        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_user_api_archive_race
             ON user_api_archive (user_id, season, race)"
        );

        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_user_api_archive_history
             ON user_api_archive (user_id, endpoint, params, fetched_at)"
        );
    }

    /**
     * Rows projected out of the raw archive (see user_api_archive): one weekend
     * state, one standings row and a de-duplicated money ledger per user. They
     * are derived data, so they can always be rebuilt from the archive;
     * user_projection_state records, per race, which projector version last wrote
     * them and when.
     */
    private function createProjectionTables(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_weekend_state (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                driver_json TEXT,
                td_json TEXT,
                staff_json TEXT,
                facilities_json TEXT,
                car_json TEXT,
                cash INTEGER,
                pts INTEGER,
                pos INTEGER,
                source TEXT NOT NULL CHECK (source IN ('snapshot', 'history')),
                projected_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_weekend_state_natural
             ON user_weekend_state (user_id, season, race)"
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_standings (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                own_pos INTEGER,
                own_pts INTEGER,
                group_label TEXT,
                managers_json TEXT,
                projected_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_standings_natural
             ON user_standings (user_id, season, race)"
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_economy_ledger (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                source TEXT NOT NULL CHECK (source IN ('race', 'economy')),
                occurred_at TEXT,
                description TEXT NOT NULL DEFAULT '',
                amount INTEGER NOT NULL,
                balance_after INTEGER,
                fingerprint TEXT NOT NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_economy_ledger_fingerprint
             ON user_economy_ledger (user_id, fingerprint)"
        );
        $this->db->exec(
            "CREATE INDEX IF NOT EXISTS idx_user_economy_ledger_race
             ON user_economy_ledger (user_id, season, race)"
        );

        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_projection_state (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                version INTEGER NOT NULL,
                projected_at TEXT NOT NULL,
                PRIMARY KEY (user_id, season, race),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
    }

    /**
     * Before version 26 an economy line's fingerprint carried its date as GPRO words it, so one payment was
     * stored again each time "Today" became "Yesterday" and then a full date, and every sum over the ledger
     * counted it up to three times. Rewrites each fingerprint without the date and keeps one row per payment:
     * the fully dated one, filed under the race its header named. A no-op once the fingerprints match.
     */
    private function dedupeEconomyLedger(): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Relative dates carry markup; the full date sorts first, so it is the row kept.
            $rows = $this->db->query(
                "SELECT id, user_id, occurred_at, description, amount, balance_after, fingerprint
                 FROM user_economy_ledger WHERE source = 'economy'
                 ORDER BY user_id, instr(COALESCE(occurred_at, ''), '<') > 0, id DESC"
            );
            $delete = [];
            $update = [];
            $user = null;
            $seen = [];
            foreach ($rows === false ? [] : $rows as $row) {
                if ($row['user_id'] !== $user) {
                    $user = $row['user_id'];
                    $seen = [];
                }
                $fingerprint = LedgerProjector::economyFingerprint(
                    $row['occurred_at'] === null ? null : (string) $row['occurred_at'],
                    (string) $row['description'],
                    (int) $row['amount'],
                    $row['balance_after'] === null ? null : (int) $row['balance_after'],
                );
                if (isset($seen[$fingerprint])) {
                    $delete[] = (int) $row['id'];
                    continue;
                }
                $seen[$fingerprint] = true;
                if ($row['fingerprint'] !== $fingerprint) {
                    $update[(int) $row['id']] = $fingerprint;
                }
            }
            if ($rows !== false) {
                $rows->closeCursor();
            }
            // Deletes first: a duplicate may already hold the fingerprint the kept row is about to take.
            $drop = $this->db->prepare('DELETE FROM user_economy_ledger WHERE id = :id');
            foreach ($delete as $id) {
                $drop->execute([':id' => $id]);
            }
            $set = $this->db->prepare('UPDATE user_economy_ledger SET fingerprint = :f WHERE id = :id');
            foreach ($update as $id => $fingerprint) {
                $set->execute([':f' => $fingerprint, ':id' => $id]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');

            throw $e;
        }
    }

    /**
     * The objective a manager pinned for a season. Not derived from the
     * archive, so unlike the projection tables it cannot be rebuilt.
     */
    private function createSeasonObjectiveTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_season_objective (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                objective TEXT NOT NULL CHECK (objective IN ('promote', 'stay')),
                set_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_season_objective
             ON user_season_objective (user_id, season)"
        );
    }

    /**
     * Hold and Survive merged into Stay: a table still carrying the old CHECK is rebuilt with the new one and its
     * rows mapped across. SQLite cannot alter a CHECK in place. A no-op once the old values are gone.
     */
    private function migrateSeasonObjectiveToStay(): void
    {
        $stmt = $this->db->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user_season_objective'"
        );
        $sql = $stmt === false ? false : $stmt->fetchColumn();
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if (!is_string($sql) || !str_contains($sql, "'hold'")) {
            return;
        }

        $this->db->beginTransaction();
        try {
            $this->db->exec('DROP TABLE IF EXISTS user_season_objective_new');
            $this->db->exec(
                "CREATE TABLE user_season_objective_new (
                    user_id INTEGER NOT NULL,
                    season INTEGER NOT NULL,
                    objective TEXT NOT NULL CHECK (objective IN ('promote', 'stay')),
                    set_at TEXT NOT NULL DEFAULT (datetime('now')),
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                )"
            );
            $this->db->exec(
                "INSERT INTO user_season_objective_new (user_id, season, objective, set_at)
                 SELECT user_id, season, CASE objective WHEN 'promote' THEN 'promote' ELSE 'stay' END, set_at
                 FROM user_season_objective"
            );
            $this->db->exec('DROP TABLE user_season_objective');
            $this->db->exec('ALTER TABLE user_season_objective_new RENAME TO user_season_objective');
            $this->db->exec(
                "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_season_objective
                 ON user_season_objective (user_id, season)"
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * The engineer's latest season plan, kept so the Season screen can show it
     * without the car, calendar and driver inputs the Cockpit computes it from.
     * Derived, so a lost row is rebuilt by the next Cockpit visit.
     */
    private function createSeasonBudgetTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_season_budget (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                plan_json TEXT NOT NULL,
                computed_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_season_budget
             ON user_season_budget (user_id, season)"
        );
    }

    /**
     * What the manager decided for a weekend: testing, driver and staff training, a smoking part. A decision, not
     * derived from the archive, so it cannot be rebuilt.
     */
    private function createWeekendChoiceTable(): void
    {
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS user_weekend_choice (
                user_id INTEGER NOT NULL,
                season INTEGER NOT NULL,
                race INTEGER NOT NULL,
                item TEXT NOT NULL CHECK (item IN ('testing', 'training', 'staff', 'smoke')),
                choice TEXT NOT NULL CHECK (choice IN ('do', 'skip')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_user_weekend_choice
             ON user_weekend_choice (user_id, season, race, item)"
        );
    }

    /**
     * Rebuilds a choice table whose CHECK still only knows testing and training. SQLite cannot alter a CHECK in
     * place. A no-op once the table knows the newer items.
     */
    private function widenWeekendChoiceItems(): void
    {
        $stmt = $this->db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user_weekend_choice'");
        $sql = $stmt === false ? false : $stmt->fetchColumn();
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if (!is_string($sql) || str_contains($sql, "'smoke'")) {
            return;
        }

        $this->db->beginTransaction();
        try {
            $this->db->exec('ALTER TABLE user_weekend_choice RENAME TO user_weekend_choice_old');
            $this->db->exec('DROP INDEX IF EXISTS idx_user_weekend_choice');
            $this->createWeekendChoiceTable();
            $this->db->exec(
                'INSERT INTO user_weekend_choice (user_id, season, race, item, choice, updated_at)
                 SELECT user_id, season, race, item, choice, updated_at FROM user_weekend_choice_old'
            );
            $this->db->exec('DROP TABLE user_weekend_choice_old');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }
    }

    private function createVerificationTokensTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS verification_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                code_hmac TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id)
                    REFERENCES users(id)
                    ON DELETE CASCADE
            )
        ";

        $this->db->exec($sql);
    }

    private function createIndexVerificationUser(): void
    {
        $sql = "
            CREATE INDEX IF NOT EXISTS idx_verification_user
            ON verification_tokens(user_id)
        ";

        $this->db->exec($sql);
    }

    private function createPersistentTokensTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS persistent_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                selector TEXT NOT NULL UNIQUE,
                validator_hash TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id)
                    REFERENCES users(id)
                    ON DELETE CASCADE
            )
        ";

        $this->db->exec($sql);

        $this->db->exec("
            CREATE INDEX IF NOT EXISTS idx_persistent_tokens_selector
            ON persistent_tokens(selector)
        ");

        // Rotation-grace columns. Guarded because first-request init runs
        // against the live database, which already holds issued tokens.
        $stmt = $this->db->query('PRAGMA table_info(persistent_tokens)');
        $cols = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        $existingCols = array_column($cols, 'name');

        if (!in_array('previous_validator_hash', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE persistent_tokens
                 ADD COLUMN previous_validator_hash TEXT DEFAULT NULL"
            );
        }

        if (!in_array('rotated_at', $existingCols, true)) {
            $this->db->exec(
                "ALTER TABLE persistent_tokens ADD COLUMN rotated_at TEXT DEFAULT NULL"
            );
        }
    }

    /**
     * In-flight registrations awaiting email verification. Intentionally carries
     * NO unique constraint on username/email_hash: multiple people may have a
     * pending row for the same name, and the winner is decided at promotion into
     * `users` (where the UNIQUE constraints are the authority). Rows are
     * short-lived — AuthService purges expired ones opportunistically.
     */
    private function createPendingRegistrationsTable(): void
    {
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS pending_registrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL,
                email_encrypted TEXT NOT NULL,
                email_hash TEXT NOT NULL,
                code_hmac TEXT NOT NULL,
                expires_at TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");

        $this->db->exec("
            CREATE INDEX IF NOT EXISTS idx_pending_email_hash
            ON pending_registrations(email_hash)
        ");
        $this->db->exec("
            CREATE INDEX IF NOT EXISTS idx_pending_expires
            ON pending_registrations(expires_at)
        ");
    }

    /**
     * Append-only log of successful data syncs, one row per sync. `users`
     * keeps only the LATEST sync time, which cannot answer "who was active in
     * the period before this one" — a user active in both periods would be
     * counted only in the current one, understating every prior-period figure
     * on the admin dashboard. This table makes that a DISTINCT count.
     *
     * Rows are pruned to a rolling retention window (see
     * UserRepository::pruneSyncEvents) so the table stays small. The backfill
     * is a separate step because it reads users.last_synced_at, which
     * applyUserMigrations() may still have to add to a legacy table.
     */
    private function createUserSyncEventsTable(): void
    {
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS user_sync_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                synced_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE INDEX IF NOT EXISTS idx_sync_events_synced_at
            ON user_sync_events(synced_at, user_id)
        ");
    }

    /**
     * Seed the log from the one sync time the old schema kept, so an existing
     * production database is not blind for its whole first retention window.
     * The backfill is partial by nature (only the latest sync per user
     * survives), so prior-period counts stay conservative until the log fills.
     * Guarded on an empty table: the log is append-only and this must never
     * duplicate rows on a re-run.
     */
    private function backfillSyncEventsFromUsers(): void
    {
        $stmt = $this->db->query('SELECT COUNT(*) FROM user_sync_events');
        $existing = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if ($existing > 0) {
            return;
        }

        $this->db->exec("
            INSERT INTO user_sync_events (user_id, synced_at)
            SELECT id, last_synced_at FROM users WHERE last_synced_at IS NOT NULL
        ");
    }

    /**
     * The new invariant is "a row in `users` is a verified account." Legacy
     * unverified rows (created by the old register-first flow, e.g. a bounced
     * verification email) are incomplete accounts that only squat a username and
     * email. Drop them so the namespace is freed and the invariant holds.
     * verification_tokens cascade via FK; soft-deleted rows are left untouched.
     */
    private function purgeUnverifiedUsers(): void
    {
        $this->db->exec(
            "DELETE FROM users WHERE verified_at IS NULL AND deleted_at IS NULL"
        );
    }

    /**
     * Guarantee the UNIQUE constraints the registration race relies on. A fresh
     * `users` table declares them inline, but a DB whose columns were added by
     * applyUserMigrations() (ALTER TABLE) may lack them. Creating the unique
     * indexes makes the constraint reliable regardless of provenance. Runs after
     * purgeUnverifiedUsers() so the duplicate ghosts are already gone; any real
     * duplicate that remained would (correctly) fail loudly here rather than
     * leave the constraint silently unenforced.
     */
    private function hardenUserUniqueIndexes(): void
    {
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_users_username ON users(username)"
        );
        $this->db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email_hash ON users(email_hash)"
        );
    }

    private function createPilotsTable(): void
    {
        $columns = 'id INTEGER PRIMARY KEY AUTOINCREMENT, division TEXT NOT NULL';

        foreach ($this->statsSchema as $columnName) {
            $columns .= ", {$columnName} INTEGER NOT NULL";
        }

        $sql = "CREATE TABLE IF NOT EXISTS pilots ({$columns})";

        $this->db->exec($sql);

        // Provenance for auto-filled rows: the race_telemetry row a pilot was
        // promoted from. NULL for the hand-entered rows, which is why the
        // uniqueness below is a partial index — many manual pilots may share a
        // NULL source, but one telemetry row can only ever become one pilot.
        // That is what makes the auto-fill safe to re-run on every harvest.
        $stmt = $this->db->query('PRAGMA table_info(pilots)');
        $cols = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        if (!in_array('source_telemetry_id', array_column($cols, 'name'), true)) {
            $this->db->exec('ALTER TABLE pilots ADD COLUMN source_telemetry_id INTEGER');
        }

        $this->db->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_pilots_source_telemetry
             ON pilots (source_telemetry_id)
             WHERE source_telemetry_id IS NOT NULL'
        );
    }

    private function createMetadataTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS division_metadata (
                division TEXT PRIMARY KEY,
                last_retrieved_season INTEGER NOT NULL DEFAULT 0,
                last_retrieved_race INTEGER NOT NULL DEFAULT 1
            )
        ";

        $this->db->exec($sql);

        $stmt = $this->db->prepare(
            "INSERT OR IGNORE INTO division_metadata
             (division, last_retrieved_season, last_retrieved_race)
             VALUES (:div, 0, 1)"
        );

        foreach ($this->divisions as $division) {
            $stmt->execute([':div' => $division]);
        }
    }


    private function createTracksTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT UNIQUE NOT NULL,
                lap_length REAL,
                laps INTEGER,
                distance REAL,
                avg_speed REAL,
                corners INTEGER,
                pit_time REAL,
                base_wings INTEGER,
                base_engine INTEGER,
                base_brakes INTEGER,
                base_gear INTEGER,
                base_suspension INTEGER,
                fuel_consumption TEXT,
                tyre_wear TEXT,
                wing_split REAL,
                fuel_per_lap REAL,
                fuel_per_lap_wet REAL,
                tyre_wear_factor REAL,
                wear_chassis INTEGER,
                wear_engine INTEGER,
                wear_fwing INTEGER,
                wear_rwing INTEGER,
                wear_underbody INTEGER,
                wear_sidepod INTEGER,
                wear_cooling INTEGER,
                wear_gearbox INTEGER,
                wear_brakes INTEGER,
                wear_suspension INTEGER,
                wear_electronics INTEGER,
                boost_dry REAL,
                boost_wet REAL,
                overtaking TEXT,
                grip TEXT
            )
        ";

        $this->db->exec($sql);
        $this->applyTrackMigrations();
    }

    /**
     * Add columns to an already-created tracks table. Tracks data is fully
     * reseeded from data/tracks.csv, but the schema must gain the column
     * before a reseed can populate it.
     */
    private function applyTrackMigrations(): void
    {
        $stmt = $this->db->query('PRAGMA table_info(tracks)');
        $cols = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        $existing = array_column($cols, 'name');

        $added = [
            'boost_dry' => 'REAL',
            'boost_wet' => 'REAL',
            'overtaking' => 'TEXT',
            'grip' => 'TEXT',
            // A new GPRO track's row is a best guess until its races tune it; screens say so.
            'estimated' => 'INTEGER NOT NULL DEFAULT 0',
        ];
        foreach ($added as $col => $type) {
            if (!in_array($col, $existing, true)) {
                $this->db->exec("ALTER TABLE tracks ADD COLUMN {$col} {$type}");
            }
        }
    }

    private function createTrainingsTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS trainings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT UNIQUE NOT NULL,
                cost INTEGER NOT NULL,
                gain_concentration REAL DEFAULT 0,
                gain_talent REAL DEFAULT 0,
                gain_aggressiveness REAL DEFAULT 0,
                gain_experience REAL DEFAULT 0,
                gain_technical_insight REAL DEFAULT 0,
                gain_stamina REAL DEFAULT 0,
                gain_charisma REAL DEFAULT 0,
                gain_motivation REAL DEFAULT 0,
                gain_weight REAL DEFAULT 0
            )
        ";

        $this->db->exec($sql);
    }

    private function createCarPartCoefficientsTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS car_part_coefficients (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                part_name TEXT NOT NULL,
                type TEXT NOT NULL,
                cha REAL DEFAULT 0,
                eng REAL DEFAULT 0,
                f_wing REAL DEFAULT 0,
                r_wing REAL DEFAULT 0,
                und REAL DEFAULT 0,
                side REAL DEFAULT 0,
                cool REAL DEFAULT 0,
                gear REAL DEFAULT 0,
                brake REAL DEFAULT 0,
                susp REAL DEFAULT 0,
                elec REAL DEFAULT 0,
                constant REAL DEFAULT 0
            )
        ";

        $this->db->exec($sql);
    }

    private function createGameConstantsTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS game_constants (
                category TEXT NOT NULL,
                name TEXT NOT NULL,
                value REAL NOT NULL,
                PRIMARY KEY (category, name)
            )
        ";

        $this->db->exec($sql);
    }

    private function seedTrainings(): void
    {
        $trainings = $this->secrets['trainings_seed'] ?? [];

        // Costs are set by GPRO and change between seasons, so the seed must be
        // able to reprice a row that already exists in a live DB — a plain
        // INSERT OR IGNORE would leave the old price in place forever. Only the
        // cost is overwritten: the gains are spreadsheet-verified and a session
        // whose effects we haven't confirmed carries NULL gains we must not
        // stomp on a later run.
        $stmt = $this->db->prepare(
            "INSERT INTO trainings (
                name, cost,
                gain_concentration, gain_talent, gain_aggressiveness,
                gain_experience, gain_technical_insight, gain_stamina,
                gain_charisma, gain_motivation, gain_weight
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(name) DO UPDATE SET cost = excluded.cost"
        );

        foreach ($trainings as $training) {
            $stmt->execute($training);
        }
    }

    private function seedCarPartCoefficients(): void
    {
        $coeffs = $this->secrets['car_part_coeffs_seed'] ?? [];

        $stmt = $this->db->prepare(
            "INSERT OR IGNORE INTO car_part_coefficients (
                part_name, type,
                cha, eng, f_wing, r_wing, und,
                side, cool, gear, brake, susp, elec, constant
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach ($coeffs as $coeff) {
            $stmt->execute($coeff);
        }
    }

    private function seedGameConstants(): void
    {
        // Upsert, not INSERT OR IGNORE: GPRO re-tunes these between seasons
        // (tyre supplier durability especially), and a warm database would
        // otherwise keep the first value it ever saw — the constants here are
        // a snapshot to correct, never user data to preserve.
        $stmt = $this->db->prepare(
            "INSERT INTO game_constants
             (category, name, value)
             VALUES (:cat, :name, :val)
             ON CONFLICT(category, name) DO UPDATE SET value = excluded.value"
        );

        $compounds = $this->secrets['tyre_calc']['tyre_risk_factors'] ?? [];
        foreach ($compounds as $name => $value) {
            $stmt->execute([
                ':cat' => 'tyre_compound',
                ':name' => $name,
                ':val' => $value,
            ]);
        }

        $suppliers = $this->secrets['tyre_suppliers_durabilities'] ?? [];
        foreach ($suppliers as $name => $value) {
            $stmt->execute([
                ':cat' => 'tyre_brand',
                ':name' => $name,
                ':val' => $value,
            ]);
        }

        $wearLevels = $this->secrets['tyre_calc']['track_wear_values'] ?? [];
        foreach ($wearLevels as $name => $value) {
            $stmt->execute([
                ':cat' => 'track_wear_level',
                ':name' => ucfirst(strtolower((string) $name)),
                ':val' => $value,
            ]);
        }
    }
}
