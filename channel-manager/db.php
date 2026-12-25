<?php
require_once __DIR__ . '/config.php';

function getDB(): PDO {
    static $db = null;
    if ($db === null) {
        $db = new PDO('sqlite:' . DB_PATH);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('PRAGMA busy_timeout = 5000');
        _initSchema($db);
    }
    return $db;
}

/**
 * Transaction helpers.
 *
 * PDO::inTransaction() does NOT see a transaction opened with exec('BEGIN
 * IMMEDIATE') on PHP 8.1, which is what production runs; on PHP 8.5, which the
 * tests run on, it does. Every "roll back if we are in a transaction" guard in
 * this codebase was therefore a no-op in production, and every nested-BEGIN
 * guard was blind - a sync that opened its own transaction and then called
 * applyIcalSnapshot() died with "cannot start a transaction within a
 * transaction". Depth is tracked here instead of being asked of the driver.
 *
 * BEGIN IMMEDIATE rather than PDO::beginTransaction(): the write lock is taken
 * up front, so a second writer fails fast instead of deadlocking on upgrade.
 */
function kfsBeginTransaction(PDO $db): bool {
    if (kfsTransactionDepth() > 0) return false;
    $db->exec('BEGIN IMMEDIATE');
    kfsTransactionDepth(1);
    return true;
}

function kfsCommitTransaction(PDO $db, bool $owned = true): void {
    if (!$owned || kfsTransactionDepth() === 0) return;
    $db->exec('COMMIT');
    kfsTransactionDepth(0);
}

function kfsRollbackTransaction(PDO $db, bool $owned = true): void {
    if (!$owned || kfsTransactionDepth() === 0) return;
    try { $db->exec('ROLLBACK'); } catch (Throwable) { /* already unwound */ }
    kfsTransactionDepth(0);
}

function kfsTransactionDepth(?int $set = null): int {
    static $depth = 0;
    if ($set !== null) $depth = $set;
    return $depth;
}

/**
 * SQLite writes datetime('now') in UTC while the app runs in Asia/Kolkata, so
 * strtotime() on a stored timestamp read it as local and every sync time in the
 * admin showed 5h30m stale - permanently, which also meant the "x minutes ago"
 * branch could never fire.
 */
function kfsDbTimestamp(?string $stored): ?int {
    $stored = trim((string)$stored);
    if ($stored === '') return null;
    $parsed = strtotime($stored . ' UTC');
    return $parsed === false ? null : $parsed;
}

/**
 * A guest count as stored: NULL means "not recorded" (OTA imports, bookings made
 * before the columns existed), which is different from 0. Adults below 1 are
 * treated as not recorded, because a stay always has at least one adult.
 */
function kfsGuestCount(mixed $value, int $min = 0): ?int {
    if ($value === null || trim((string)$value) === '' || !is_numeric($value)) return null;
    $n = (int)$value;
    return $n < $min ? null : min($n, 99);
}

/** "2 adults, 1 child" - or '' when neither count is recorded. */
function kfsGuestLabel(array $b): string {
    $adults = kfsGuestCount($b['adults'] ?? null, 1);
    $children = kfsGuestCount($b['children'] ?? null);
    if ($adults === null && $children === null) return '';
    $parts = [];
    if ($adults !== null) $parts[] = $adults . ' adult' . ($adults === 1 ? '' : 's');
    if ($children !== null) $parts[] = $children . ' ' . ($children === 1 ? 'child' : 'children');
    return implode(', ', $parts);
}

function _initSchema(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS bookings (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id          TEXT    NOT NULL,
            room_name        TEXT    NOT NULL,
            check_in         DATE    NOT NULL,
            check_out        DATE    NOT NULL,
            guest_name       TEXT    DEFAULT 'Blocked',
            guest_email      TEXT    DEFAULT '',
            guest_phone      TEXT    DEFAULT '',
            whatsapp_number  TEXT    DEFAULT '',
            source           TEXT    DEFAULT 'direct',
            booking_ref      TEXT    DEFAULT '',
            booking_no       TEXT    DEFAULT '',
            amount           REAL    DEFAULT 0,
            amount_paid      REAL    DEFAULT 0,
            payment_method   TEXT    DEFAULT 'cash',
            payment_status   TEXT    DEFAULT 'unpaid',
            status           TEXT    DEFAULT 'confirmed',
            uid              TEXT    UNIQUE,
            notes            TEXT    DEFAULT '',
            created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS external_calendars (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id      TEXT NOT NULL,
            platform     TEXT NOT NULL,
            ical_url     TEXT NOT NULL,
            last_synced  DATETIME,
            is_active    INTEGER DEFAULT 1,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS room_rates (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id      TEXT NOT NULL UNIQUE,
            base_price   REAL NOT NULL DEFAULT 0,
            updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS platform_rates (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id      TEXT NOT NULL,
            platform     TEXT NOT NULL,
            rate         REAL NOT NULL DEFAULT 0,
            updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(room_id, platform)
        );

        CREATE TABLE IF NOT EXISTS discount_rules (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id      TEXT NOT NULL DEFAULT '__all__',
            rule_type    TEXT NOT NULL,
            label        TEXT NOT NULL DEFAULT '',
            value        REAL NOT NULL DEFAULT 0,
            unit         TEXT NOT NULL DEFAULT 'pct',
            min_nights   INTEGER DEFAULT 1,
            days_ahead   INTEGER DEFAULT 0,
            enabled      INTEGER NOT NULL DEFAULT 1,
            updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(room_id, rule_type)
        );

        CREATE TABLE IF NOT EXISTS demand_events (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            event_date   DATE NOT NULL,
            event_name   TEXT NOT NULL,
            event_type   TEXT NOT NULL,
            demand_level TEXT NOT NULL DEFAULT 'high',
            notes        TEXT DEFAULT '',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS rate_overrides (
            room_id       TEXT NOT NULL,
            night         DATE NOT NULL,
            price         REAL NOT NULL,
            source        TEXT DEFAULT 'suggestion',
            suggestion_id INTEGER,
            updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (room_id, night)
        );
        CREATE TABLE IF NOT EXISTS pricing_suggestions (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id         TEXT NOT NULL,
            date_from       DATE NOT NULL,
            date_to         DATE NOT NULL,
            current_price   REAL DEFAULT 0,
            suggested_price REAL DEFAULT 0,
            suggestion_pct  INTEGER DEFAULT 0,
            reason          TEXT NOT NULL,
            demand_level    TEXT DEFAULT 'high',
            status          TEXT DEFAULT 'pending',
            approved_price  REAL,
            approved_at     DATETIME,
            notes           TEXT DEFAULT '',
            generated_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS price_history (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            room_id      TEXT NOT NULL,
            date_from    DATE NOT NULL,
            date_to      DATE NOT NULL,
            old_price    REAL,
            new_price    REAL NOT NULL,
            reason       TEXT NOT NULL,
            changed_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS wa_conversations (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            phone            TEXT NOT NULL UNIQUE,
            guest_name       TEXT DEFAULT 'Unknown Guest',
            country_flag     TEXT DEFAULT '🇮🇳',
            status           TEXT DEFAULT 'new_inquiry',
            last_message     TEXT DEFAULT '',
            last_message_time DATETIME DEFAULT CURRENT_TIMESTAMP,
            unread_count     INTEGER DEFAULT 0,
            booking_id       INTEGER,
            created_at       DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS settings (
            key        TEXT PRIMARY KEY,
            value      TEXT NOT NULL DEFAULT '',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS external_blocks (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            calendar_id   INTEGER NOT NULL,
            room_id       TEXT NOT NULL,
            platform      TEXT NOT NULL,
            external_uid  TEXT NOT NULL,
            check_in      DATE NOT NULL,
            check_out     DATE NOT NULL,
            summary       TEXT DEFAULT '',
            status        TEXT DEFAULT 'CONFIRMED',
            raw_hash      TEXT DEFAULT '',
            first_seen_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(calendar_id, external_uid),
            FOREIGN KEY(calendar_id) REFERENCES external_calendars(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS booking_holds (
            token          TEXT PRIMARY KEY,
            room_id        TEXT NOT NULL,
            check_in       DATE NOT NULL,
            check_out      DATE NOT NULL,
            guest_name     TEXT NOT NULL,
            guest_email    TEXT NOT NULL,
            guest_phone    TEXT NOT NULL,
            adults         INTEGER NOT NULL DEFAULT 1,
            children       INTEGER NOT NULL DEFAULT 0,
            amount         REAL NOT NULL,
            status         TEXT NOT NULL DEFAULT 'pending',
            expires_at     DATETIME NOT NULL,
            created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at     DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS package_c_allocations (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            hold_token   TEXT NOT NULL UNIQUE REFERENCES booking_holds(token) ON DELETE RESTRICT,
            created_by   INTEGER NOT NULL,
            verified_at  DATETIME,
            verified_by  INTEGER,
            released_at  DATETIME,
            released_by  INTEGER
        );

        CREATE TABLE IF NOT EXISTS package_c_exports (
            allocation_id INTEGER NOT NULL REFERENCES package_c_allocations(id) ON DELETE CASCADE,
            room_id       TEXT NOT NULL,
            served_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (allocation_id, room_id)
        );

        CREATE TABLE IF NOT EXISTS payment_orders (
            order_id          TEXT PRIMARY KEY,
            hold_token        TEXT NOT NULL UNIQUE,
            payment_id        TEXT DEFAULT '',
            amount_paise      INTEGER NOT NULL,
            currency          TEXT NOT NULL DEFAULT 'INR',
            status            TEXT NOT NULL DEFAULT 'created',
            signature_verified INTEGER NOT NULL DEFAULT 0,
            booking_id        INTEGER,
            last_error        TEXT DEFAULT '',
            created_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(hold_token) REFERENCES booking_holds(token) ON DELETE RESTRICT,
            FOREIGN KEY(booking_id) REFERENCES bookings(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS wa_messages (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id     INTEGER NOT NULL,
            sender              TEXT NOT NULL DEFAULT 'guest',
            body                TEXT NOT NULL,
            timestamp           DATETIME DEFAULT CURRENT_TIMESTAMP,
            is_inquiry          INTEGER DEFAULT 0,
            extracted_check_in  TEXT DEFAULT '',
            extracted_check_out TEXT DEFAULT '',
            extracted_guests    INTEGER DEFAULT 0,
            extracted_room      TEXT DEFAULT '',
            meta_message_id     TEXT DEFAULT '',
            FOREIGN KEY(conversation_id) REFERENCES wa_conversations(id)
        );

        -- GST tax invoices. data is the full bill as JSON, including a snapshot
        -- of the business profile at issue; UNIQUE(series, seq) guarantees a
        -- serial number is never reused within a series.
        CREATE TABLE IF NOT EXISTS bills (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_no    TEXT    NOT NULL UNIQUE,
            fy            TEXT    NOT NULL,
            series        TEXT    NOT NULL DEFAULT '',
            seq           INTEGER NOT NULL,
            booking_id    INTEGER,
            invoice_date  DATE    NOT NULL,
            guest_name    TEXT    DEFAULT '',
            total_paise   INTEGER DEFAULT 0,
            data          TEXT    NOT NULL,
            status        TEXT    DEFAULT 'issued',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(series, seq)
        );

        -- Guest register: photo ID for every guest checked in (see frontdesk-service.php).
        -- Aadhaar numbers are stored as the last four digits only.
        CREATE TABLE IF NOT EXISTS guest_ids (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id          INTEGER NOT NULL,
            name                TEXT NOT NULL,
            id_type             TEXT NOT NULL,
            id_number           TEXT NOT NULL,
            id_photo            TEXT DEFAULT '',
            nationality         TEXT DEFAULT 'Indian',
            is_foreign          INTEGER DEFAULT 0,
            phone               TEXT DEFAULT '',
            passport_no         TEXT DEFAULT '',
            passport_expiry     TEXT DEFAULT '',
            visa_no             TEXT DEFAULT '',
            visa_type           TEXT DEFAULT '',
            visa_expiry         TEXT DEFAULT '',
            arrived_india_on    TEXT DEFAULT '',
            coming_from         TEXT DEFAULT '',
            next_destination    TEXT DEFAULT '',
            form_c_submitted_at TEXT DEFAULT '',
            form_c_reference    TEXT DEFAULT '',
            created_at          DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- The payment ledger (see accounts-service.php). bookings.amount_paid is
        -- kept equal to its net total. Entries are voided, never deleted.
        CREATE TABLE IF NOT EXISTS payments (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id   INTEGER NOT NULL,
            kind         TEXT NOT NULL,
            amount_paise INTEGER NOT NULL,
            method       TEXT NOT NULL DEFAULT 'cash',
            reference    TEXT DEFAULT '',
            paid_on      DATE NOT NULL,
            note         TEXT DEFAULT '',
            voided       INTEGER NOT NULL DEFAULT 0,
            void_reason  TEXT DEFAULT '',
            voided_at    DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Staff accounts (see auth.php). The KFS_ADMIN_PASSWORD_HASH login is a
        -- built-in owner and is not a row here.
        CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            name          TEXT NOT NULL,
            username      TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            role          TEXT NOT NULL DEFAULT 'frontdesk',
            active        INTEGER NOT NULL DEFAULT 1,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_login_at DATETIME
        );

        -- Who did what (see auth.php kfsAudit()).
        CREATE TABLE IF NOT EXISTS audit_log (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER,
            username   TEXT DEFAULT '',
            action     TEXT NOT NULL,
            entity     TEXT DEFAULT '',
            entity_id  TEXT,
            detail     TEXT DEFAULT '',
            ip         TEXT DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Housekeeping state of each physical room.
        CREATE TABLE IF NOT EXISTS room_status (
            room_id    TEXT PRIMARY KEY,
            status     TEXT NOT NULL DEFAULT 'ready',
            note       TEXT DEFAULT '',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Every WhatsApp template sent (see wa-templates.php). dedupe_key is
        -- claimed BEFORE an automatic send so it can only ever go out once;
        -- manual sends have no key and are only logged.
        CREATE TABLE IF NOT EXISTS wa_template_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            dedupe_key  TEXT UNIQUE,
            booking_id  INTEGER,
            template    TEXT NOT NULL,
            recipient   TEXT DEFAULT '',
            status      TEXT NOT NULL,
            detail      TEXT DEFAULT '',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Food and other extras on a stay (see charges-service.php). Separate
        -- from bookings.amount, which stays the room tariff the ledger is
        -- measured against. method '' = not collected yet. Voided, never deleted.
        CREATE TABLE IF NOT EXISTS booking_charges (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id   INTEGER NOT NULL,
            kind         TEXT NOT NULL DEFAULT 'food',
            description  TEXT DEFAULT '',
            amount_paise INTEGER NOT NULL,
            charged_on   DATE NOT NULL,
            method       TEXT DEFAULT '',
            import_ref   TEXT DEFAULT '',
            voided       INTEGER NOT NULL DEFAULT 0,
            void_reason  TEXT DEFAULT '',
            created_by   TEXT DEFAULT '',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        -- Money spent running the farm stay (groceries, gas, wages...). Not
        -- `expenses`: live databases still carry an empty legacy table of that
        -- name with other columns, from an older version of this app.
        CREATE TABLE IF NOT EXISTS farm_expenses (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            spent_on     DATE NOT NULL,
            category     TEXT NOT NULL,
            description  TEXT DEFAULT '',
            amount_paise INTEGER NOT NULL,
            method       TEXT NOT NULL DEFAULT 'cash',
            note         TEXT DEFAULT '',
            import_ref   TEXT DEFAULT '',
            voided       INTEGER NOT NULL DEFAULT 0,
            void_reason  TEXT DEFAULT '',
            created_by   TEXT DEFAULT '',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // Safe schema migrations for existing installs (SQLite ignores duplicates)
    $migrations = [
        "ALTER TABLE bookings ADD COLUMN whatsapp_number TEXT DEFAULT ''",
        "ALTER TABLE bookings ADD COLUMN amount_paid REAL DEFAULT 0",
        "ALTER TABLE bookings ADD COLUMN payment_method TEXT DEFAULT 'cash'",
        "ALTER TABLE bookings ADD COLUMN payment_status TEXT DEFAULT 'unpaid'",
        // is_sync_imported = 1 means the row was auto-imported by iCal sync.
        // Only these rows may be deleted by the stale-booking cleanup.
        // Manually logged bookings (even with source='airbnb') stay = 0.
        "ALTER TABLE bookings ADD COLUMN is_sync_imported INTEGER DEFAULT 0",
        // When the WhatsApp admin alert went out (UTC); '' = not sent. See admin-alerts.php.
        "ALTER TABLE bookings ADD COLUMN admin_alert_sent_at TEXT DEFAULT ''",
        // When the guest's WhatsApp confirmation went out (UTC); '' = not sent. See guest-whatsapp.php.
        "ALTER TABLE bookings ADD COLUMN guest_confirm_sent_at TEXT DEFAULT ''",
        // What happened at the gate; separate from `status`, never affects availability.
        "ALTER TABLE bookings ADD COLUMN stay_status TEXT DEFAULT 'expected'",
        "ALTER TABLE bookings ADD COLUMN checked_in_at DATETIME",
        "ALTER TABLE bookings ADD COLUMN checked_out_at DATETIME",
        // Guest counts. NULL = not recorded (OTA imports and older bookings), never guessed.
        "ALTER TABLE bookings ADD COLUMN adults INTEGER",
        "ALTER TABLE bookings ADD COLUMN children INTEGER",
        // Villa-wise booking serial (e.g. WV-001) starting from Nov 2026 check-ins.
        "ALTER TABLE bookings ADD COLUMN booking_no TEXT DEFAULT ''",
    ];
    foreach ($migrations as $sql) {
        try {
            $db->exec($sql);
            // First run only: website bookings already carry the counts on their payment hold.
            if (str_ends_with($sql, 'children INTEGER')) {
                $db->exec("UPDATE bookings SET
                        adults   = (SELECT h.adults   FROM payment_orders p JOIN booking_holds h ON h.token = p.hold_token WHERE p.booking_id = bookings.id),
                        children = (SELECT h.children FROM payment_orders p JOIN booking_holds h ON h.token = p.hold_token WHERE p.booking_id = bookings.id)
                    WHERE adults IS NULL
                      AND EXISTS (SELECT 1 FROM payment_orders p JOIN booking_holds h ON h.token = p.hold_token WHERE p.booking_id = bookings.id)");
            }
        } catch (PDOException) { /* column already exists */ }
    }

    $rateMigrations = [
        // A saved rate used to overwrite weekday AND weekend with one number,
        // silently destroying every weekend uplift in ROOM_PRICING.
        "ALTER TABLE room_rates ADD COLUMN weekend_price REAL NOT NULL DEFAULT 0",
    ];
    foreach ($rateMigrations as $sql) {
        try { $db->exec($sql); } catch (PDOException) { /* column already exists */ }
    }

    $calendarMigrations = [
        "ALTER TABLE external_calendars ADD COLUMN last_error TEXT DEFAULT ''",
        "ALTER TABLE external_calendars ADD COLUMN last_status TEXT DEFAULT 'never'",
    ];
    foreach ($calendarMigrations as $sql) {
        try { $db->exec($sql); } catch (PDOException) { /* column already exists */ }
    }

    $waLogMigrations = [
        // Why a message went out: 'automatic', 'manual', or e.g. 'Bill KFS/26-27/0003'.
        "ALTER TABLE wa_template_log ADD COLUMN context TEXT DEFAULT ''",
    ];
    foreach ($waLogMigrations as $sql) {
        try { $db->exec($sql); } catch (PDOException) { /* column already exists */ }
    }
    $db->exec("CREATE INDEX IF NOT EXISTS idx_wa_template_log_created ON wa_template_log(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_booking ON payments(booking_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_created ON audit_log(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_login ON audit_log(action, username, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_paid_on ON payments(paid_on)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_booking_charges_booking ON booking_charges(booking_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_farm_expenses_spent_on ON farm_expenses(spent_on)");
    // The Google Sheet import may be re-run: one row per sheet reference, ever.
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_booking_charges_import ON booking_charges(import_ref) WHERE import_ref <> ''");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_farm_expenses_import ON farm_expenses(import_ref) WHERE import_ref <> ''");

    $billMigrations = [
        // Last WhatsApp send of the invoice (UTC), who it went to, and the last error.
        "ALTER TABLE bills ADD COLUMN wa_sent_at TEXT DEFAULT ''",
        "ALTER TABLE bills ADD COLUMN wa_sent_to TEXT DEFAULT ''",
        "ALTER TABLE bills ADD COLUMN wa_last_error TEXT DEFAULT ''",
    ];
    foreach ($billMigrations as $sql) {
        try { $db->exec($sql); } catch (PDOException) { /* column already exists */ }
    }

    // Move legacy FY-based bills (UNIQUE(fy, seq)) to UNIQUE(series, seq) so the new
    // continuous KFS-001 series can start at 1 without touching previously issued bills.
    $billsDdl = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='bills'")->fetchColumn();
    if ($billsDdl !== '' && (!str_contains($billsDdl, 'series') || str_contains($billsDdl, 'UNIQUE(fy, seq)'))) {
        $owned = kfsBeginTransaction($db);
        try {
            $db->exec("
                CREATE TABLE bills_new (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    invoice_no    TEXT    NOT NULL UNIQUE,
                    fy            TEXT    NOT NULL,
                    series        TEXT    NOT NULL DEFAULT '',
                    seq           INTEGER NOT NULL,
                    booking_id    INTEGER,
                    invoice_date  DATE    NOT NULL,
                    guest_name    TEXT    DEFAULT '',
                    total_paise   INTEGER DEFAULT 0,
                    data          TEXT    NOT NULL,
                    status        TEXT    DEFAULT 'issued',
                    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                    wa_sent_at    TEXT DEFAULT '',
                    wa_sent_to    TEXT DEFAULT '',
                    wa_last_error TEXT DEFAULT '',
                    UNIQUE(series, seq)
                )
            ");
            $db->exec("
                INSERT INTO bills_new
                    (id, invoice_no, fy, series, seq, booking_id, invoice_date, guest_name, total_paise, data, status, created_at, updated_at, wa_sent_at, wa_sent_to, wa_last_error)
                SELECT
                    id, invoice_no, fy, fy, seq, booking_id, invoice_date, guest_name, total_paise, data, status, created_at, updated_at,
                    COALESCE(wa_sent_at, ''), COALESCE(wa_sent_to, ''), COALESCE(wa_last_error, '')
                FROM bills
            ");
            $db->exec("DROP TABLE bills");
            $db->exec("ALTER TABLE bills_new RENAME TO bills");
            kfsCommitTransaction($db, $owned);
        } catch (Throwable $e) {
            kfsRollbackTransaction($db, $owned);
            throw $e;
        }
    }

    $paymentMigrations = [
        "ALTER TABLE payment_orders ADD COLUMN booking_id INTEGER",
        "ALTER TABLE payment_orders ADD COLUMN last_error TEXT DEFAULT ''",
    ];
    foreach ($paymentMigrations as $sql) {
        try { $db->exec($sql); } catch (PDOException) { /* column already exists */ }
    }

    $db->exec("CREATE INDEX IF NOT EXISTS idx_bookings_availability ON bookings(room_id, status, check_in, check_out)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_external_blocks_availability ON external_blocks(room_id, check_in, check_out)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_booking_holds_availability ON booking_holds(room_id, status, expires_at, check_in, check_out)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_external_blocks_echo ON external_blocks(platform, external_uid, check_in, check_out)");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_bookings_no ON bookings(booking_no) WHERE booking_no <> ''");

    $serialSince = (string)$db->query("SELECT value FROM settings WHERE key = 'booking_no_since'")->fetchColumn();
    if ($serialSince !== BOOKING_SERIAL_START_DATE) {
        $owned = kfsBeginTransaction($db);
        try {
            $db->exec("UPDATE bookings SET booking_no = '' WHERE COALESCE(booking_no, '') <> ''");
            backfillBookingNumbers($db);
            $db->prepare("INSERT INTO settings (key, value) VALUES ('booking_no_since', ?)
                ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([BOOKING_SERIAL_START_DATE]);
            kfsCommitTransaction($db, $owned);
        } catch (Throwable $e) {
            kfsRollbackTransaction($db, $owned);
            throw $e;
        }
    }
}

function nextBookingNo(PDO $db, string $roomId): string {
    $prefix = roomShortCode($roomId);
    $prefixDash = $prefix . '-';
    $start = strlen($prefixDash) + 1;
    $stmt = $db->prepare("SELECT COALESCE(MAX(CAST(substr(booking_no, ?) AS INTEGER)), 0) + 1
        FROM bookings
        WHERE booking_no LIKE ?");
    $stmt->execute([$start, $prefixDash . '%']);
    $seq = max(1, (int)$stmt->fetchColumn());
    return $prefixDash . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
}

/** Assign per-villa serial numbers (e.g. WV-001) to Dec 2026+ non-blocked bookings missing one. */
function backfillBookingNumbers(PDO $db): void {
    $owned = kfsBeginTransaction($db);
    try {
        $rows = $db->prepare("SELECT id, room_id FROM bookings
            WHERE COALESCE(booking_no, '') = ''
              AND check_in >= ?
              AND lower(COALESCE(source, '')) <> 'blocked'
            ORDER BY check_in ASC, id ASC");
        $rows->execute([BOOKING_SERIAL_START_DATE]);
        $upd = $db->prepare("UPDATE bookings SET booking_no = ? WHERE id = ?");
        foreach ($rows->fetchAll() as $r) {
            $upd->execute([nextBookingNo($db, (string)$r['room_id']), (int)$r['id']]);
        }
        kfsCommitTransaction($db, $owned);
    } catch (Throwable $e) {
        kfsRollbackTransaction($db, $owned);
        throw $e;
    }
}

/** Look up formatted booking reference ("WV-001" or "#0523") from a booking ID. */
function formatBookingRefById(int $bookingId, ?PDO $db = null): string {
    if ($bookingId <= 0) return '';
    $db ??= getDB();
    $stmt = $db->prepare("SELECT id, booking_no FROM bookings WHERE id = ?");
    $stmt->execute([$bookingId]);
    $row = $stmt->fetch();
    if ($row) return formatBookingNumber($row);
    return '#' . str_pad((string)$bookingId, 4, '0', STR_PAD_LEFT);
}

// ---- Bookings ------------------------------------------------

function addBooking(array $data): int|false {
    $db  = getDB();

    // ── Duplicate guard ───────────────────────────────────────────
    // For iCal imports the UID column (UNIQUE) handles deduplication via
    // INSERT OR IGNORE.  For manual bookings there is no canonical UID, so
    // we check explicitly: same room + same check-in + same check-out and
    // still confirmed → treat as duplicate and return the existing ID.
    $isSyncImported = (int)($data['is_sync_imported'] ?? 0);
    if ($isSyncImported === 0) {
        $dup = $db->prepare("
            SELECT id FROM bookings
            WHERE room_id   = ?
              AND check_in  = ?
              AND check_out = ?
              AND status    = 'confirmed'
            LIMIT 1
        ");
        $dup->execute([$data['room_id'], $data['check_in'], $data['check_out']]);
        if ($row = $dup->fetch()) {
            return false; // already exists — silently skip
        }
    }

    $uid  = $data['uid'] ?? ('bk-' . bin2hex(random_bytes(8)) . '@kanchifarmstay.com');
    $owned = kfsBeginTransaction($db);
    try {
        $source = (string)($data['source'] ?? 'direct');
        $bookingNo = trim((string)($data['booking_no'] ?? ''));
        if ($bookingNo === '' && strtolower($source) !== 'blocked' && (string)$data['check_in'] >= BOOKING_SERIAL_START_DATE) {
            $bookingNo = nextBookingNo($db, (string)$data['room_id']);
        }
        $stmt = $db->prepare("
            INSERT OR IGNORE INTO bookings
                (room_id, room_name, check_in, check_out,
                 guest_name, guest_email, guest_phone, whatsapp_number,
                 source, booking_ref, booking_no, amount, amount_paid, payment_method, payment_status,
                 status, uid, notes, is_sync_imported, adults, children)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([
            $data['room_id'],
            $data['room_name'],
            $data['check_in'],
            $data['check_out'],
            $data['guest_name']       ?? 'Guest',
            $data['guest_email']      ?? '',
            $data['guest_phone']      ?? '',
            $data['whatsapp_number']  ?? '',
            $source,
            $data['booking_ref']      ?? '',
            $bookingNo,
            $data['amount']           ?? 0,
            $data['amount_paid']      ?? 0,
            $data['payment_method']   ?? 'cash',
            $data['payment_status']   ?? 'unpaid',
            $data['status']           ?? 'confirmed',
            $uid,
            $data['notes']            ?? '',
            $isSyncImported,
            kfsGuestCount($data['adults'] ?? null, 1),
            kfsGuestCount($data['children'] ?? null),
        ]);
        $newId = $stmt->rowCount() ? (int)$db->lastInsertId() : false;
        kfsCommitTransaction($db, $owned);
        return $newId;
    } catch (Throwable $e) {
        kfsRollbackTransaction($db, $owned);
        throw $e;
    }
}

function getBookingById(int $id): ?array {
    $stmt = getDB()->prepare("SELECT * FROM bookings WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getAllBookings(array $filters = []): array {
    $db     = getDB();
    $where  = ['1=1'];
    $params = [];
    if (!empty($filters['room_id'])) { $where[] = 'room_id = ?'; $params[] = $filters['room_id']; }
    if (!empty($filters['source']))  { $where[] = 'source = ?';  $params[] = $filters['source']; }
    $w    = implode(' AND ', $where);
    $stmt = $db->prepare("SELECT * FROM bookings WHERE $w ORDER BY check_in DESC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getUpcomingBookings(): array {
    $stmt = getDB()->prepare("
        SELECT * FROM bookings
        WHERE status = 'confirmed' AND check_out >= date('now')
        ORDER BY check_in
    ");
    $stmt->execute();
    return $stmt->fetchAll();
}

// getBlockedRanges() was removed on 2026-09-12. It read only `bookings`, so it
// saw neither OTA blocks nor payment holds - one letter away from the correct
// getBlockedRangesForRoom() in booking-service.php and an oversell if called.

function deleteBooking(int $id): void {
    $stmt = getDB()->prepare("DELETE FROM bookings WHERE id = ?");
    $stmt->execute([$id]);
}

function updateBooking(int $id, array $data): bool {
    $db = getDB();
    $cur = getBookingById($id);
    $source = (string)($data['source'] ?? 'direct');
    $bookingNo = trim((string)($data['booking_no'] ?? ($cur['booking_no'] ?? '')));
    if ($bookingNo === '' && strtolower($source) !== 'blocked' && (string)$data['check_in'] >= BOOKING_SERIAL_START_DATE) {
        $bookingNo = nextBookingNo($db, (string)$data['room_id']);
    }
    $stmt = $db->prepare("
        UPDATE bookings SET
            room_id = ?,
            room_name = ?,
            check_in = ?,
            check_out = ?,
            guest_name = ?,
            guest_email = ?,
            guest_phone = ?,
            whatsapp_number = ?,
            source = ?,
            booking_ref = ?,
            booking_no = ?,
            amount = ?,
            amount_paid = ?,
            payment_method = ?,
            payment_status = ?,
            status = ?,
            notes = ?,
            adults = ?,
            children = ?,
            updated_at = datetime('now')
        WHERE id = ?
    ");
    return $stmt->execute([
        $data['room_id'],
        $data['room_name'],
        $data['check_in'],
        $data['check_out'],
        $data['guest_name'] ?? 'Guest',
        $data['guest_email'] ?? '',
        $data['guest_phone'] ?? '',
        $data['whatsapp_number'] ?? '',
        $source,
        $data['booking_ref'] ?? '',
        $bookingNo,
        $data['amount'] ?? 0,
        $data['amount_paid'] ?? 0,
        $data['payment_method'] ?? 'cash',
        $data['payment_status'] ?? 'unpaid',
        $data['status'] ?? 'confirmed',
        $data['notes'] ?? '',
        kfsGuestCount($data['adults'] ?? null, 1),
        kfsGuestCount($data['children'] ?? null),
        $id,
    ]);
}

function cancelBooking(int $id): void {
    $stmt = getDB()->prepare("UPDATE bookings SET status='cancelled', updated_at=datetime('now') WHERE id=?");
    $stmt->execute([$id]);
}

// ---- Revenue analytics ----------------------------------------

function getRevenueByPeriod(string $period = 'monthly'): array {
    $db = getDB();
    $commissions = OTA_COMMISSIONS;
    $rows = $db->query("
        SELECT source, amount, check_in
        FROM bookings
        WHERE status='confirmed' AND amount > 0
        ORDER BY check_in
    ")->fetchAll();

    $grouped = [];
    foreach ($rows as $r) {
        $key = match($period) {
            'daily'     => $r['check_in'],
            'weekly'    => 'W' . date('W', strtotime($r['check_in'])) . ' ' . date('Y', strtotime($r['check_in'])),
            'monthly'   => substr($r['check_in'], 0, 7),
            'quarterly' => 'Q' . ceil((int)date('n', strtotime($r['check_in'])) / 3) . ' ' . date('Y', strtotime($r['check_in'])),
            'yearly'    => date('Y', strtotime($r['check_in'])),
            default     => substr($r['check_in'], 0, 7),
        };
        $pct = ($commissions[strtolower($r['source'])] ?? 0) / 100;
        $gross = (float)$r['amount'];
        $commission = round($gross * $pct, 2);
        $net = $gross - $commission;
        if (!isset($grouped[$key])) $grouped[$key] = ['gross'=>0,'commission'=>0,'net'=>0,'count'=>0];
        $grouped[$key]['gross']      += $gross;
        $grouped[$key]['commission'] += $commission;
        $grouped[$key]['net']        += $net;
        $grouped[$key]['count']++;
    }
    ksort($grouped);
    return $grouped;
}

function getRevenueProjection(): array {
    $db = getDB();
    $rooms = ROOM_IDS;
    $roomCount = count($rooms);

    // Historical occupancy: past 90 days
    $stmt = $db->prepare("
        SELECT check_in, check_out FROM bookings
        WHERE status='confirmed'
          AND check_in >= date('now','-90 days')
          AND check_in < date('now')
    ");
    $stmt->execute();
    $past = $stmt->fetchAll();
    $totalHistNights = 0;
    foreach ($past as $b) {
        $totalHistNights += max(0, (int)ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400));
    }
    $histOccupancy = $roomCount > 0 ? min(1, $totalHistNights / ($roomCount * 90)) : 0.3;

    // Confirmed future revenue
    $stmt2 = $db->prepare("SELECT SUM(amount) as rev FROM bookings WHERE status='confirmed' AND check_in >= date('now')");
    $stmt2->execute();
    $confirmedFutureRev = (float)($stmt2->fetch()['rev'] ?? 0);

    // Average nightly rate from past bookings
    $stmt3 = $db->prepare("
        SELECT AVG(amount / MAX(1, CAST((julianday(check_out)-julianday(check_in)) AS INTEGER))) as avg_rate
        FROM bookings
        WHERE status='confirmed' AND amount > 0 AND check_in >= date('now','-90 days')
    ");
    $stmt3->execute();
    $avgNightlyRate = (float)($stmt3->fetch()['avg_rate'] ?? 2500);

    // Remaining days this year
    $today = new DateTime('today');
    $yearEnd = new DateTime(date('Y') . '-12-31');
    $remainingDays = (int)$today->diff($yearEnd)->days;

    // Demand event premium: count gold/high demand days remaining in year
    $stmt4 = $db->prepare("
        SELECT COUNT(*) as cnt, demand_level FROM demand_events
        WHERE event_date >= date('now') AND event_date <= date('now', '+365 days')
        GROUP BY demand_level
    ");
    $stmt4->execute();
    $demandCounts = ['gold'=>0,'high'=>0,'medium'=>0];
    foreach ($stmt4->fetchAll() as $row) $demandCounts[$row['demand_level']] = (int)$row['cnt'];

    $premiumRevenue = ($demandCounts['gold'] * $avgNightlyRate * 0.40 * $roomCount)
                    + ($demandCounts['high'] * $avgNightlyRate * 0.25 * $roomCount);

    $projectedUnconfirmed = $remainingDays * $histOccupancy * $roomCount * $avgNightlyRate;
    $totalProjected = $confirmedFutureRev + $projectedUnconfirmed + $premiumRevenue;

    return [
        'hist_occupancy_pct'   => round($histOccupancy * 100, 1),
        'avg_nightly_rate'     => round($avgNightlyRate, 0),
        'confirmed_future_rev' => $confirmedFutureRev,
        'projected_unconfirmed'=> round($projectedUnconfirmed, 0),
        'demand_premium'       => round($premiumRevenue, 0),
        'total_projected'      => round($totalProjected, 0),
        'remaining_days'       => $remainingDays,
        'gold_dates'           => $demandCounts['gold'],
        'high_dates'           => $demandCounts['high'],
    ];
}

// ---- Room Rates -----------------------------------------------

function getRoomRates(): array {
    return getDB()->query("SELECT * FROM room_rates")->fetchAll();
}

function upsertRoomRate(string $roomId, float $price, ?float $weekendPrice = null): void {
    $db = getDB();
    // A weekday price alone must never overwrite the weekend one: passing null
    // leaves whatever weekend rate is already stored (0 = "use ROOM_PRICING").
    if ($weekendPrice === null) {
        $stmt = $db->prepare("
            INSERT INTO room_rates (room_id, base_price, updated_at)
            VALUES (?, ?, datetime('now'))
            ON CONFLICT(room_id) DO UPDATE SET base_price=excluded.base_price, updated_at=datetime('now')
        ");
        $stmt->execute([$roomId, $price]);
        return;
    }
    $stmt = $db->prepare("
        INSERT INTO room_rates (room_id, base_price, weekend_price, updated_at)
        VALUES (?, ?, ?, datetime('now'))
        ON CONFLICT(room_id) DO UPDATE SET
            base_price=excluded.base_price,
            weekend_price=excluded.weekend_price,
            updated_at=datetime('now')
    ");
    $stmt->execute([$roomId, $price, $weekendPrice]);
}

/** Per-night price overrides, as applied by an approved pricing suggestion. */
function getRateOverrides(string $roomId, string $fromNight, string $toNight): array {
    $stmt = getDB()->prepare('SELECT night, price FROM rate_overrides WHERE room_id=? AND night >= ? AND night < ?');
    $stmt->execute([$roomId, $fromNight, $toNight]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) $out[(string)$row['night']] = (float)$row['price'];
    return $out;
}

function getRateOverrideRows(?string $fromNight = null): array {
    $sql = 'SELECT room_id, night, price, source, suggestion_id FROM rate_overrides';
    $params = [];
    if ($fromNight !== null) { $sql .= ' WHERE night >= ?'; $params[] = $fromNight; }
    $stmt = getDB()->prepare($sql . ' ORDER BY night, room_id');
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getRoomBasePrice(string $roomId): float {
    $stmt = getDB()->prepare("SELECT base_price FROM room_rates WHERE room_id=?");
    $stmt->execute([$roomId]);
    return (float)($stmt->fetchColumn() ?: 0);
}

// ---- Platform Rates ------------------------------------------

function getPlatformRates(): array {
    $rows = getDB()->query("SELECT * FROM platform_rates ORDER BY room_id, platform")->fetchAll();
    $out = [];
    foreach ($rows as $r) $out[$r['room_id']][$r['platform']] = (float)$r['rate'];
    return $out;
}

function upsertPlatformRate(string $roomId, string $platform, float $rate): void {
    getDB()->prepare("
        INSERT INTO platform_rates (room_id, platform, rate, updated_at)
        VALUES (?, ?, ?, datetime('now'))
        ON CONFLICT(room_id, platform) DO UPDATE SET rate=excluded.rate, updated_at=datetime('now')
    ")->execute([$roomId, $platform, $rate]);
}

// ---- Discount Rules ------------------------------------------

function getDiscountRules(): array {
    return getDB()->query("SELECT * FROM discount_rules ORDER BY room_id, rule_type")->fetchAll();
}

function upsertDiscountRule(string $roomId, string $ruleType, string $label, float $value, string $unit, int $minNights, int $daysAhead, int $enabled): void {
    getDB()->prepare("
        INSERT INTO discount_rules (room_id, rule_type, label, value, unit, min_nights, days_ahead, enabled, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
        ON CONFLICT(room_id, rule_type) DO UPDATE SET
            label=excluded.label, value=excluded.value, unit=excluded.unit,
            min_nights=excluded.min_nights, days_ahead=excluded.days_ahead,
            enabled=excluded.enabled, updated_at=datetime('now')
    ")->execute([$roomId, $ruleType, $label, $value, $unit, $minNights, $daysAhead, $enabled]);
}

// ---- Demand Events -------------------------------------------

function getDemandEvents(?string $from = null, ?string $to = null): array {
    $db = getDB();
    $from = $from ?? date('Y-m-d');
    $to   = $to   ?? date('Y-m-d', strtotime('+365 days'));
    $stmt = $db->prepare("SELECT * FROM demand_events WHERE event_date BETWEEN ? AND ? ORDER BY event_date");
    $stmt->execute([$from, $to]);
    return $stmt->fetchAll();
}

function getDemandEventsByDate(): array {
    $events = getDemandEvents();
    $byDate = [];
    foreach ($events as $e) $byDate[$e['event_date']][] = $e;
    return $byDate;
}

function upsertDemandEvent(string $date, string $name, string $type, string $level, string $notes = ''): void {
    $db = getDB();
    $existing = $db->prepare("SELECT id FROM demand_events WHERE event_date=? AND event_name=?");
    $existing->execute([$date, $name]);
    if ($existing->fetchColumn()) return;
    $stmt = $db->prepare("INSERT INTO demand_events (event_date, event_name, event_type, demand_level, notes) VALUES (?,?,?,?,?)");
    $stmt->execute([$date, $name, $type, $level, $notes]);
}

function clearAndReSeedDemandEvents(): void {
    getDB()->exec("DELETE FROM demand_events WHERE event_type IN ('muhuratham','festival','holiday','bridge_holiday')");
}

// ---- Pricing Suggestions ------------------------------------

function getPricingSuggestions(string $status = 'pending'): array {
    $stmt = getDB()->prepare("SELECT * FROM pricing_suggestions WHERE status=? ORDER BY date_from");
    $stmt->execute([$status]);
    return $stmt->fetchAll();
}

function getAllPricingSuggestions(): array {
    return getDB()->query("SELECT * FROM pricing_suggestions ORDER BY generated_at DESC, date_from")->fetchAll();
}

function addPricingSuggestion(array $d): void {
    $db = getDB();
    // Avoid duplicates for same room+date_from
    $chk = $db->prepare("SELECT id FROM pricing_suggestions WHERE room_id=? AND date_from=? AND status='pending'");
    $chk->execute([$d['room_id'], $d['date_from']]);
    if ($chk->fetchColumn()) return;
    $stmt = $db->prepare("
        INSERT INTO pricing_suggestions
            (room_id, date_from, date_to, current_price, suggested_price, suggestion_pct, reason, demand_level)
        VALUES (?,?,?,?,?,?,?,?)
    ");
    $stmt->execute([
        $d['room_id'], $d['date_from'], $d['date_to'],
        $d['current_price'], $d['suggested_price'], $d['suggestion_pct'],
        $d['reason'], $d['demand_level'],
    ]);
}

function approveSuggestion(int $id, float $approvedPrice, string $notes = ''): void {
    $db = getDB();
    $row = $db->prepare("SELECT * FROM pricing_suggestions WHERE id=?");
    $row->execute([$id]);
    $s = $row->fetch();
    if (!$s) return;

    $db->prepare("
        UPDATE pricing_suggestions
        SET status='approved', approved_price=?, approved_at=datetime('now'), notes=?
        WHERE id=?
    ")->execute([$approvedPrice, $notes, $id]);

    // Apply it. Until 2026-09-12 approval only moved a status and wrote a
    // history row, so an approved suggestion changed nothing a guest was ever
    // charged. A suggestion is date-ranged and room_rates is a single undated
    // number, so the price lands in rate_overrides, one row per night.
    $applied = applySuggestionOverrides(
        (string)$s['room_id'], (string)$s['date_from'], (string)$s['date_to'], $approvedPrice, $id, $db
    );

    // Log to price history
    $db->prepare("
        INSERT INTO price_history (room_id, date_from, date_to, old_price, new_price, reason)
        VALUES (?,?,?,?,?,?)
    ")->execute([
        $s['room_id'], $s['date_from'], $s['date_to'],
        $s['current_price'], $approvedPrice,
        'Approved (' . $applied . ' night(s) repriced): ' . $s['reason']
    ]);
}

/**
 * Write one override row per night of an approved suggestion. The range is
 * inclusive of date_to, because a suggestion names the event DATES and a night
 * is identified by the date it starts on.
 */
function applySuggestionOverrides(string $roomId, string $from, string $to, float $price, int $suggestionId, ?PDO $db = null): int {
    $db ??= getDB();
    if ($price <= 0) return 0;
    $stmt = $db->prepare("INSERT INTO rate_overrides (room_id, night, price, source, suggestion_id, updated_at)
        VALUES (?,?,?,'suggestion',?,datetime('now'))
        ON CONFLICT(room_id, night) DO UPDATE SET
            price=excluded.price, source=excluded.source,
            suggestion_id=excluded.suggestion_id, updated_at=datetime('now')");
    $night = $from;
    $applied = 0;
    $guard = 0;
    while ($night <= $to && $guard++ < 400) {
        $stmt->execute([$roomId, $night, $price, $suggestionId]);
        $applied++;
        $night = (new DateTimeImmutable($night))->modify('+1 day')->format('Y-m-d');
    }
    return $applied;
}

/** Undo an approval: drop its override rows and put it back in the queue. */
function unapplySuggestion(int $id): int {
    $db = getDB();
    $stmt = $db->prepare('DELETE FROM rate_overrides WHERE suggestion_id=?');
    $stmt->execute([$id]);
    $removed = $stmt->rowCount();
    $db->prepare("UPDATE pricing_suggestions SET status='pending', approved_price=NULL, approved_at=NULL WHERE id=?")
       ->execute([$id]);
    return $removed;
}

function dismissSuggestion(int $id, string $notes = ''): void {
    getDB()->prepare("UPDATE pricing_suggestions SET status='dismissed', notes=? WHERE id=?")->execute([$notes, $id]);
}

function getPriceHistory(): array {
    return getDB()->query("SELECT * FROM price_history ORDER BY changed_at DESC LIMIT 100")->fetchAll();
}

// ---- External Calendars -------------------------------------

function getExternalCalendars(): array {
    return getDB()->query("SELECT * FROM external_calendars ORDER BY room_id, platform")->fetchAll();
}

function addExternalCalendar(string $roomId, string $platform, string $url): int {
    $db = getDB();
    $owned = kfsBeginTransaction($db);
    try {
        $find = $db->prepare('SELECT id FROM external_calendars WHERE room_id=? AND platform=? ORDER BY id');
        $find->execute([$roomId, $platform]);
        $ids = array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $id = array_shift($ids);
            $db->prepare("UPDATE external_calendars SET ical_url=?, is_active=1, last_synced=NULL, last_status='never', last_error='' WHERE id=?")
                ->execute([$url, $id]);
            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $db->prepare("DELETE FROM external_calendars WHERE id IN ({$placeholders})")->execute($ids);
            }
        } else {
            $stmt = $db->prepare("INSERT INTO external_calendars (room_id, platform, ical_url) VALUES (?,?,?)");
            $stmt->execute([$roomId, $platform, $url]);
            $id = (int)$db->lastInsertId();
        }
        kfsCommitTransaction($db, $owned);
        return $id;
    } catch (Throwable $e) {
        kfsRollbackTransaction($db, $owned);
        throw $e;
    }
}

function deleteExternalCalendar(int $id): void {
    $stmt = getDB()->prepare("DELETE FROM external_calendars WHERE id = ?");
    $stmt->execute([$id]);
}

function touchLastSynced(int $calendarId): void {
    $stmt = getDB()->prepare("UPDATE external_calendars SET last_synced = datetime('now') WHERE id = ?");
    $stmt->execute([$calendarId]);
}

// ── WhatsApp Conversations ─────────────────────────────────────

function getWAConversations(): array {
    return getDB()->query("
        SELECT * FROM wa_conversations ORDER BY last_message_time DESC
    ")->fetchAll();
}

function getWAConversation(int $id): ?array {
    $stmt = getDB()->prepare("SELECT * FROM wa_conversations WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getOrCreateConversation(string $phone, string $guestName = 'Unknown Guest'): array {
    $db   = getDB();
    $phone = preg_replace('/\D/', '', $phone);
    $stmt = $db->prepare("SELECT * FROM wa_conversations WHERE phone = ?");
    $stmt->execute([$phone]);
    $row  = $stmt->fetch();
    if ($row) return $row;

    $ins = $db->prepare("INSERT INTO wa_conversations (phone, guest_name) VALUES (?,?)");
    $ins->execute([$phone, $guestName]);
    $id = (int)$db->lastInsertId();
    return getWAConversation($id);
}

function updateConversation(int $id, array $data): void {
    $db   = getDB();
    $sets = [];
    $vals = [];
    foreach (['guest_name','status','last_message','last_message_time','unread_count','booking_id'] as $f) {
        if (array_key_exists($f, $data)) { $sets[] = "$f = ?"; $vals[] = $data[$f]; }
    }
    if (!$sets) return;
    $vals[] = $id;
    $db->prepare("UPDATE wa_conversations SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
}

function markConversationRead(int $id): void {
    getDB()->prepare("UPDATE wa_conversations SET unread_count = 0 WHERE id = ?")->execute([$id]);
}

function getWAUnreadTotal(): int {
    return (int)(getDB()->query("SELECT SUM(unread_count) FROM wa_conversations")->fetchColumn() ?? 0);
}

// ── WhatsApp Messages ─────────────────────────────────────────

function getWAMessages(int $conversationId): array {
    $stmt = getDB()->prepare("
        SELECT * FROM wa_messages WHERE conversation_id = ? ORDER BY timestamp ASC
    ");
    $stmt->execute([$conversationId]);
    return $stmt->fetchAll();
}

function addWAMessage(int $conversationId, string $sender, string $body, array $opts = []): int {
    $db   = getDB();
    $stmt = $db->prepare("
        INSERT INTO wa_messages
            (conversation_id, sender, body, is_inquiry,
             extracted_check_in, extracted_check_out, extracted_guests, extracted_room, meta_message_id)
        VALUES (?,?,?,?,?,?,?,?,?)
    ");
    $stmt->execute([
        $conversationId,
        $sender,
        $body,
        $opts['is_inquiry']          ?? 0,
        $opts['extracted_check_in']  ?? '',
        $opts['extracted_check_out'] ?? '',
        $opts['extracted_guests']    ?? 0,
        $opts['extracted_room']      ?? '',
        $opts['meta_message_id']     ?? '',
    ]);
    $msgId = (int)$db->lastInsertId();

    // Update conversation last message
    $db->prepare("
        UPDATE wa_conversations
        SET last_message = ?, last_message_time = datetime('now'),
            unread_count = unread_count + ?
        WHERE id = ?
    ")->execute([
        mb_substr($body, 0, 120),
        $sender === 'guest' ? 1 : 0,
        $conversationId,
    ]);

    return $msgId;
}

// ── Inquiry parser (server-side mirror of JS parser) ──────────

function parseWAInquiry(string $text): array {
    $result = [];
    $year   = (int)date('Y');
    $monthMap = [
        'jan'=>'01','feb'=>'02','mar'=>'03','apr'=>'04','may'=>'05','jun'=>'06',
        'jul'=>'07','aug'=>'08','sep'=>'09','oct'=>'10','nov'=>'11','dec'=>'12',
    ];
    $dates = [];

    // DD/MM or DD/MM/YYYY
    preg_match_all('/(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?/', $text, $dmy, PREG_SET_ORDER);
    foreach ($dmy as $m) {
        $y = isset($m[3]) && $m[3] ? (strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3]) : $year;
        $d = DateTime::createFromFormat('Y-m-d', "$y-{$m[2]}-{$m[1]}");
        if ($d) $dates[] = $d;
    }

    // "21 april" or "april 21"
    preg_match_all('/(\d{1,2})(?:st|nd|rd|th)?\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/i', $text, $named, PREG_SET_ORDER);
    foreach ($named as $m) {
        $mon = $monthMap[strtolower($m[2])] ?? null;
        if ($mon) {
            $d = DateTime::createFromFormat('Y-m-d', "$year-$mon-" . str_pad($m[1], 2, '0', STR_PAD_LEFT));
            if ($d) $dates[] = $d;
        }
    }

    if (count($dates) >= 2) {
        usort($dates, fn($a, $b) => $a <=> $b);
        $result['check_in']  = $dates[0]->format('Y-m-d');
        $result['check_out'] = $dates[1]->format('Y-m-d');
    } elseif (count($dates) === 1) {
        $result['check_in'] = $dates[0]->format('Y-m-d');
    }

    if (preg_match('/(\d+)\s*(?:people|person|guests?|adults?|pax|of us)/i', $text, $gm) ||
        preg_match('/family\s+of\s+(\d+)/i', $text, $gm)) {
        $result['guests'] = (int)$gm[1];
    }

    if (preg_match('/cottage/i', $text))   $result['room'] = 'Cottage';
    if (preg_match('/villa/i',   $text))   $result['room'] = 'Villa';
    if (preg_match('/suite/i',   $text))   $result['room'] = 'Suite';
    if (preg_match('/deluxe/i',  $text))   $result['room'] = 'Deluxe Room';

    return $result;
}

// ── Settings ──────────────────────────────────────────────────

function getSetting(string $key, string $default = ''): string {
    $stmt = getDB()->prepare("SELECT value FROM settings WHERE key = ?");
    $stmt->execute([$key]);
    return (string)($stmt->fetchColumn() ?: $default);
}

function setSetting(string $key, string $value): void {
    getDB()->prepare("
        INSERT INTO settings (key, value, updated_at) VALUES (?, ?, datetime('now'))
        ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = datetime('now')
    ")->execute([$key, $value]);
}

function isBookingInquiry(string $text): bool {
    $keywords = ['book','reserv','available','availab','check.?in','check.?out','stay','nights?','weekend','how much','rate','price','cost'];
    $l = strtolower($text);
    foreach ($keywords as $kw) {
        if (preg_match('/' . $kw . '/', $l)) return true;
    }
    return (bool)preg_match('/\d{1,2}[\/\-]\d{1,2}|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/i', $text);
}
