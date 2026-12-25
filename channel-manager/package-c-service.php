<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ical.php';
require_once __DIR__ . '/sync.php';

const KFS_PACKAGE_C = 'group-package-c';

// The PMS is authoritative for holds. A calendar fetch is evidence of inbound
// freshness only. Confirmation of OTA-side closures is a separate human step.
function packageCTargets(): array
{
    return array_values(array_diff(relatedInventoryIds(KFS_PACKAGE_C), [KFS_PACKAGE_C]));
}

function packageCFeedProblems(?string $after = null): array
{
    $required = array_fill_keys(relatedInventoryIds(KFS_PACKAGE_C), true);
    $urls = $seen = $problems = [];
    $now = time();
    foreach (getExternalCalendars() as $feed) {
        $room = $feed['room_id'];
        if (!isset($required[$room]) || !$feed['is_active']) continue;
        $platform = strtolower($feed['platform']);
        $label = ROOM_IDS[$room] . ' · ' . $platform;
        if ($platform === 'airbnb') {
            $seen[$room] = ($seen[$room] ?? 0) + 1;
            if ($seen[$room] > 1) $problems[] = "$label has duplicate feeds.";
            $url = trim((string)$feed['ical_url']);
            if ($url === '' || isset($urls[$url])) $problems[] = "$label needs its own calendar URL.";
            $urls[$url] = true;
        }
        $last = kfsDbTimestamp($feed['last_synced']);
        if ($feed['last_status'] !== 'ok' || !$last || $last > $now || $now - $last > 300
            || ($after !== null && $feed['last_synced'] <= $after)) {
            $problems[] = "$label needs a fresh sync.";
        }
    }
    foreach (array_diff_key($required, $seen) as $room => $_) {
        $problems[] = ROOM_IDS[$room] . ' needs an active Airbnb feed.';
    }
    return $problems;
}

function packageCActiveHolds(): array
{
    return getDB()->query("SELECT a.id, a.verified_at, h.token, h.check_in, h.check_out, h.created_at
        FROM package_c_allocations a JOIN booking_holds h ON h.token = a.hold_token
        WHERE a.released_at IS NULL AND h.room_id='group-package-c'
          AND h.status='pending' AND h.expires_at > datetime('now')
        ORDER BY h.check_in, a.id")->fetchAll();
}

function packageCExportTimes(int $id): array
{
    $stmt = getDB()->prepare('SELECT room_id, served_at FROM package_c_exports WHERE allocation_id=?');
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// The only two paused parent listings in the current Kanchi mapping.
// Staff must re-confirm that they are unlisted if there is no feed request.
function packageCNeedsExport(string $room): bool
{
    return !in_array($room, [GROUP_INVENTORY_ID, 'white-villa-full-floor'], true);
}

function packageCRequireFreshFeeds(?string $after = null): void
{
    $problems = packageCFeedProblems($after);
    if ($problems) throw new DomainException($problems[0] . ' Run Sync Now and check the Channels page.');
}

function packageCWrite(callable $work): int
{
    // Never check availability between the download and apply phases of a sync.
    return withSyncLock(static function () use ($work): int {
        $db = getDB();
        $owned = kfsBeginTransaction($db);
        try {
            $result = $work($db);
            kfsCommitTransaction($db, $owned);
            return $result;
        } catch (Throwable $e) {
            kfsRollbackTransaction($db, $owned);
            throw $e;
        }
    }, true);
}

// Read-only exception for staff reviewing one request. Never remove these
// blocks or change availability for direct sales or other channels. Airbnb
// labels both linked closures and manual blocks "Airbnb (Not available)".
// Return null for a hard conflict, or rooms requiring explicit attribution.
function packageCReviewBlocks(string $from, string $to, ?string $token, array $served, PDO $db): ?array
{
    $rooms = relatedInventoryIds(KFS_PACKAGE_C);
    $ph = implode(',', array_fill(0, count($rooms), '?'));
    $overlap = "room_id IN ($ph) AND check_in < ? AND check_out > ?";
    $args = array_merge($rooms, [$to, $from]);
    $stmt = $db->prepare("SELECT 1 FROM bookings WHERE status='confirmed' AND $overlap LIMIT 1");
    $stmt->execute($args);
    if ($stmt->fetchColumn()) return null;
    $stmt = $db->prepare("SELECT 1 FROM booking_holds WHERE status='pending'
        AND expires_at > datetime('now') AND $overlap AND token <> ? LIMIT 1");
    $stmt->execute(array_merge($args, [$token ?? '']));
    if ($stmt->fetchColumn()) return null;

    $stmt = $db->prepare("SELECT room_id, platform, check_in, check_out, summary, first_seen_at
        FROM external_blocks WHERE $overlap ORDER BY room_id");
    $stmt->execute($args);
    $review = [];
    foreach ($stmt as $block) {
        $room = $block['room_id'];
        if (strtolower($block['platform']) !== 'airbnb'
            || !icalIsAirbnbEchoSummary((string)$block['summary'])
            || $block['check_in'] !== $from || $block['check_out'] !== $to
            || isset($review[$room])) return null;
        // C itself can be closed by the pending request. Other listings
        // must have fetched the allocation before the matching closure.
        if ($room !== KFS_PACKAGE_C && (!$token || !isset($served[$room])
            || $block['first_seen_at'] < $served[$room])) return null;
        $review[$room] = true;
    }
    return array_keys($review);
}

function packageCReserve(string $from, string $to, array $user, bool $pendingOnly = false): int
{
    validateStay(KFS_PACKAGE_C, $from, $to);
    return packageCWrite(static function (PDO $db) use ($from, $to, $user, $pendingOnly): int {
        packageCRequireFreshFeeds();
        if (!isInventoryAvailable(KFS_PACKAGE_C, $from, $to, null, null, $db)
            && (!$pendingOnly || packageCReviewBlocks($from,$to,null,[],$db) !== [KFS_PACKAGE_C])) {
            throw new DomainException('These nights overlap a stay, hold or calendar block. Do not accept the request.');
        }

        // A separate allocation, not a payment or an imported OTA booking.
        // Retain it through checkout, even if a feed goes offline after acceptance.
        $token = bin2hex(random_bytes(24));
        $expires = (new DateTimeImmutable($to, new DateTimeZone(PROPERTY_TIMEZONE)))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $db->prepare("INSERT INTO booking_holds
            (token,room_id,check_in,check_out,guest_name,guest_email,guest_phone,amount,expires_at)
            VALUES (?,?,?,?,'Package C allocation','','',0,?)")
            ->execute([$token,KFS_PACKAGE_C,$from,$to,$expires]);
        $db->prepare('INSERT INTO package_c_allocations (hold_token,created_by) VALUES (?,?)')
            ->execute([$token,$user['id']]);
        $id = (int)$db->lastInsertId();
        kfsAudit('allocation_created', 'package_c', $id, "$from to $to", $user);
        return $id;
    });
}

function packageCReview(int $id, string $action, array $checked, array $user): int
{
    return packageCWrite(static function (PDO $db) use ($id, $action, $checked, $user): int {
        $hold = array_column(packageCActiveHolds(), null, 'id')[$id] ?? null;
        if (!$hold) throw new DomainException('This allocation is no longer active.');
        $from = $hold['check_in'];
        $to = $hold['check_out'];
        $token = $hold['token'];
        if ($action === 'verify') {
            validateStay(KFS_PACKAGE_C, $from, $to);
            $served = packageCExportTimes($id);
            packageCRequireFreshFeeds(max(array_merge([$hold['created_at']], array_values($served))));
            if (array_diff(packageCTargets(), $checked) || !in_array('other-channels', $checked, true)) {
                throw new DomainException('Check every affected listing and sales channel first.');
            }
            $blocks = packageCReviewBlocks($from,$to,$token,$served,$db);
            if ($blocks === null) {
                throw new DomainException('A conflicting block or reservation appeared. Keep the hold and reconcile the calendars.');
            }
            foreach ($blocks as $room) {
                if (!in_array('attributed-' . $room, $checked, true)) {
                    throw new DomainException('Verify the reason for each Airbnb closure before accepting.');
                }
            }
            foreach (packageCTargets() as $room) {
                if (!isset($served[$room]) && (packageCNeedsExport($room) || !in_array('unlisted-' . $room, $checked, true))) {
                    throw new DomainException(ROOM_IDS[$room] . ' has no recorded feed request for this hold.');
                }
                $events = collectAvailabilityEvents($room, 'airbnb', $from, $db);
                $covered = false;
                foreach ($events as $event) {
                    if ($event['check_in'] <= $from && $event['check_out'] >= $to) $covered = true;
                }
                if (!$covered) throw new DomainException('A room feed is missing the allocation. Do not accept.');
            }
            $db->prepare("UPDATE package_c_allocations SET verified_at=datetime('now'), verified_by=? WHERE id=?")
                ->execute([$user['id'], $id]);
        } elseif ($action === 'release') {
            if (!in_array('closed', $checked, true)) throw new DomainException('Confirm the request is closed on Airbnb.');
            packageCRequireFreshFeeds($hold['verified_at'] ?? $hold['created_at']);
            $stmt = $db->prepare("SELECT 1 FROM external_blocks WHERE room_id=? AND lower(platform)='airbnb'
                AND check_in < ? AND check_out > ? LIMIT 1");
            $stmt->execute([KFS_PACKAGE_C, $to, $from]);
            if ($stmt->fetchColumn()) throw new DomainException('Airbnb still reports C as occupied. Reconcile it before releasing.');
            releaseBookingHold($token);
            $db->prepare("UPDATE package_c_allocations SET released_at=datetime('now'), released_by=? WHERE id=?")
                ->execute([$user['id'], $id]);
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }
        $detail = !empty($blocks) ? ' attributed ' . implode(',', $blocks) : '';
        kfsAudit('allocation_' . $action, 'package_c', $id, "$from to $to" . $detail, $user);
        return $id;
    });
}
