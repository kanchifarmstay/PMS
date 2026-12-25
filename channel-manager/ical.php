<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/booking-service.php';

function parseIcalEvents(string $raw): array
{
    if (!preg_match('/BEGIN:VCALENDAR/i', $raw) || !preg_match('/END:VCALENDAR/i', $raw)) {
        throw new UnexpectedValueException('Response is not a complete iCalendar document.');
    }
    $raw = preg_replace("/\r\n|\r/", "\n", $raw);
    $raw = preg_replace("/\n[ \t]/", '', (string)$raw);
    $events = [];
    $current = null;

    foreach (explode("\n", (string)$raw) as $line) {
        $line = rtrim($line);
        if (strcasecmp($line, 'BEGIN:VEVENT') === 0) { $current = []; continue; }
        if (strcasecmp($line, 'END:VEVENT') === 0) {
            if (is_array($current)) $events[] = $current;
            $current = null;
            continue;
        }
        if (!is_array($current) || !str_contains($line, ':')) continue;
        [$lhs, $value] = explode(':', $line, 2);
        $segments = explode(';', $lhs);
        $name = strtoupper(array_shift($segments));
        $params = [];
        foreach ($segments as $segment) {
            if (!str_contains($segment, '=')) continue;
            [$key, $paramValue] = explode('=', $segment, 2);
            $params[strtoupper($key)] = trim($paramValue, '"');
        }
        $current[$name] = ['value'=>$value, 'params'=>$params];
    }
    return $events;
}

function icalUnescapeText(string $value): string
{
    return str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $value);
}

function icalPropertyDate(array $property, string $propertyTimezone = 'Asia/Kolkata'): ?string
{
    $value = trim((string)($property['value'] ?? ''));
    $params = $property['params'] ?? [];
    if (preg_match('/^\d{8}$/', $value)) {
        $dt = DateTimeImmutable::createFromFormat('!Ymd', $value, new DateTimeZone($propertyTimezone));
        return $dt ? $dt->format('Y-m-d') : null;
    }
    if (!preg_match('/^\d{8}T\d{6}Z?$/', $value)) return null;
    try {
        $isUtc = str_ends_with($value, 'Z');
        $sourceTimezone = $isUtc ? 'UTC' : (string)($params['TZID'] ?? $propertyTimezone);
        $format = $isUtc ? '!Ymd\THis\Z' : '!Ymd\THis';
        $dt = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone($sourceTimezone));
        return $dt ? $dt->setTimezone(new DateTimeZone($propertyTimezone))->format('Y-m-d') : null;
    } catch (Throwable) {
        return null;
    }
}

const IGNORED_EXTERNAL_UIDS = [
    // 2026-10-24: Airbnb whole-property/same-day block fanned out across all listings when none are booked
    '7f662ec65913-fe6225c1ad164429bd7e859f969988ee@airbnb.com',
    // 2026-10-30: Airbnb whole-property echo block from deleted Nature's Nest booking #525
    '7f662ec65913-c9c37f3f041ea4694d0764b4b1dbf3d5@airbnb.com',
    '7f662ec65913-fc72dc4e5cf7e6f0cd4773a1e32cf265@airbnb.com',
    // 2026-12-03: Airbnb whole-property echo block (Dec 4-5) fanned across all listings after Nature's Nest #538 was deleted
    '7f662ec65913-e90c73e27bd79b14730c1a3721260173@airbnb.com',
    // 2026-12-18: Airbnb whole-property echo block (Dec 31 - Jan 1) fanned across all listings after Wooden Villa #553 was cancelled
    '7f662ec65913-db22407c8b91f445505381b7614efd86@airbnb.com',
];

function normalizeIcalBlocks(string $raw, array $calendar, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    $normalized = [];
    foreach (parseIcalEvents($raw) as $event) {
        $checkIn = isset($event['DTSTART']) ? icalPropertyDate($event['DTSTART']) : null;
        $checkOut = isset($event['DTEND']) ? icalPropertyDate($event['DTEND']) : null;
        if (!$checkIn || !$checkOut || $checkOut <= $checkIn || $checkOut < $today) continue;
        $status = strtoupper(trim((string)($event['STATUS']['value'] ?? 'CONFIRMED')));
        $transparent = strtoupper(trim((string)($event['TRANSP']['value'] ?? 'OPAQUE'))) === 'TRANSPARENT';
        if ($status === 'CANCELLED' || $transparent) continue;
        $summary = trim(icalUnescapeText((string)($event['SUMMARY']['value'] ?? 'Unavailable')));
        $uid = trim((string)($event['UID']['value'] ?? ''));
        if ($uid === '') {
            $uid = 'generated-' . hash('sha256', implode('|', [
                $calendar['room_id'], $calendar['platform'], $checkIn, $checkOut, $summary,
            ]));
        }
        if (in_array($uid, IGNORED_EXTERNAL_UIDS, true)) continue;
        $normalized[$uid] = [
            'calendar_id'=>(int)$calendar['id'],
            'room_id'=>(string)$calendar['room_id'],
            'platform'=>strtolower((string)$calendar['platform']),
            'external_uid'=>$uid,
            'check_in'=>$checkIn,
            'check_out'=>$checkOut,
            'summary'=>$summary,
            'status'=>$status,
            'raw_hash'=>hash('sha256', json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];
    }
    return array_values($normalized);
}

function applyIcalSnapshot(array $calendar, array $blocks, ?PDO $db = null): void
{
    $db ??= getDB();
    $ownTransaction = kfsBeginTransaction($db);
    try {
        $calendarId = (int)$calendar['id'];
        $db->prepare('DELETE FROM external_blocks WHERE calendar_id=?')->execute([$calendarId]);
        $insert = $db->prepare("INSERT INTO external_blocks
            (calendar_id, room_id, platform, external_uid, check_in, check_out, summary, status, raw_hash)
            VALUES (?,?,?,?,?,?,?,?,?)");
        foreach ($blocks as $block) {
            $insert->execute([
                $calendarId, $calendar['room_id'], strtolower((string)$calendar['platform']),
                $block['external_uid'], $block['check_in'], $block['check_out'],
                $block['summary'] ?? '', $block['status'] ?? 'CONFIRMED', $block['raw_hash'] ?? '',
            ]);
        }
        $db->prepare("DELETE FROM bookings WHERE room_id=? AND source=? AND is_sync_imported=1")
           ->execute([$calendar['room_id'], strtolower((string)$calendar['platform'])]);
        $db->prepare("UPDATE external_calendars SET last_synced=datetime('now'), last_status='ok', last_error='' WHERE id=?")
           ->execute([$calendarId]);
        kfsCommitTransaction($db, $ownTransaction);
    } catch (Throwable $e) {
        kfsRollbackTransaction($db, $ownTransaction);
        throw $e;
    }
}

/**
 * Remove Airbnb calendar echoes - copies of one block that Airbnb has fanned
 * out across linked listing feeds.
 *
 * Airbnb labels both a host-set block and an imported/linked one "Airbnb (Not
 * available)" and reuses the same UID across every linked feed, so the wording
 * cannot tell the two apart. Until 2026-09-12 this deleted EVERY copy whenever
 * a copy existed on another room, leaving the dates sellable on all of them. A
 * live instance: Airbnb blocked 2027-09-12 on Nature's Nest, Tranquil Retreat
 * and White Villa, all three copies were deleted, and the site quoted and took
 * payment for all three.
 *
 * A copy is only an echo if something else already accounts for those nights:
 * one of our own confirmed bookings (which we publish to every listing, which
 * is what makes Airbnb fan it out), or a genuine Airbnb reservation - those
 * carry a different summary and are never touched here. Every night of the
 * block must be accounted for; a two-night block explained by a one-night
 * booking is not an echo, and deleting it would sell the other night.
 *
 * With no such evidence the copies stay, and the rooms stay blocked. Over-
 * blocking costs a booking we might have taken; over-selling costs a guest who
 * arrives to no room.
 *
 * A block on PARENT inventory needs no twin, because it does not get one. When
 * a component room is taken, Airbnb marks the whole-property listing
 * unavailable and exports that as a single MERGED range under its own UID -
 * nothing on any other feed shares those dates, so the twin test above can
 * never fire and the block closes all ten rooms indefinitely. The live
 * instance: on 2026-09-19 one Airbnb reservation on Wooden Cottage (19th) and
 * one phone booking on Wooden Villa (20th) produced a group block of 19-21,
 * and the whole farm read as sold out for two nights with eight rooms free.
 *
 * The safety that the twin provided is replaced, not dropped. A parent block is
 * only removed when every one of its nights is explained by occupancy on that
 * parent's OWN components - not, as the flattened set above would allow, by a
 * booking on some unrelated room. A genuine whole-property reservation is
 * labelled `Reserved` and is never a candidate here at all.
 */
function removeSharedAirbnbEchoBlocks(?PDO $db = null, ?string $today = null): int
{
    $db ??= getDB();
    $today ??= (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    if (IGNORED_EXTERNAL_UIDS !== []) {
        $phIgnored = implode(',', array_fill(0, count(IGNORED_EXTERNAL_UIDS), '?'));
        $db->prepare("DELETE FROM external_blocks WHERE external_uid IN ({$phIgnored})")->execute(IGNORED_EXTERNAL_UIDS);
    }
    $rows = $db->query("SELECT id, room_id, platform, external_uid, check_in, check_out, summary
        FROM external_blocks WHERE lower(platform) = 'airbnb'")->fetchAll();

    $nightsBetween = static function (string $from, string $to): array {
        $nights = [];
        $night = $from;
        $guard = 0;
        while ($night < $to && $guard++ < 800) {
            $nights[] = $night;
            $night = (new DateTimeImmutable($night))->modify('+1 day')->format('Y-m-d');
        }
        return $nights;
    };

    // Nights we can already account for, from our own confirmed bookings and
    // from genuine Airbnb reservations on any listing.
    $accounted = [];
    // The same evidence kept per room, so a parent block can be tested against
    // its own components instead of against occupancy anywhere on the farm.
    $occupiedByRoom = [];

    foreach ($db->query("SELECT room_id, check_in, check_out FROM bookings WHERE status='confirmed'")->fetchAll() as $row) {
        foreach ($nightsBetween((string)$row['check_in'], (string)$row['check_out']) as $night) {
            $accounted[$night] = true;
            $occupiedByRoom[(string)$row['room_id']][$night] = true;
        }
    }
    foreach ($rows as $row) {
        if (icalIsAirbnbEchoSummary((string)$row['summary'])) continue;
        foreach ($nightsBetween((string)$row['check_in'], (string)$row['check_out']) as $night) {
            $accounted[$night] = true;
        }
    }
    // Component occupancy also counts a room closed on another platform.
    // booking.com and agoda do not label a reservation distinguishably, but a
    // room closed by either is still a room Airbnb can see is gone - and it is
    // only ever read as evidence FOR a parent, never as a reason to delete a
    // block belonging to those platforms.
    foreach ($db->query("SELECT room_id, platform, check_in, check_out, summary FROM external_blocks")->fetchAll() as $row) {
        if (strtolower((string)$row['platform']) === 'airbnb'
            && icalIsAirbnbEchoSummary((string)$row['summary'])) continue;
        foreach ($nightsBetween((string)$row['check_in'], (string)$row['check_out']) as $night) {
            $occupiedByRoom[(string)$row['room_id']][$night] = true;
        }
    }

    $twinCounts = [];
    foreach ($rows as $r) {
        $key = $r['external_uid'] . '|' . $r['check_in'] . '|' . $r['check_out'];
        $twinCounts[$key] = ($twinCounts[$key] ?? 0) + 1;
    }

    $doomed = [];
    foreach ($rows as $row) {
        if (!icalIsAirbnbEchoSummary((string)$row['summary'])) continue;

        $key = $row['external_uid'] . '|' . $row['check_in'] . '|' . $row['check_out'];
        $twinCount = $twinCounts[$key] ?? 1;
        $hasTwin = ($twinCount > 1);

        $components = INVENTORY_COMPONENTS[(string)$row['room_id']] ?? [];
        if (!$hasTwin && $components === []) continue;

        $nights = $nightsBetween((string)$row['check_in'], (string)$row['check_out']);
        if ($nights === []) continue;

        $covered = true;
        foreach ($nights as $night) {
            if ($hasTwin) {
                if (isset($accounted[$night])) continue;

                // Same-day Airbnb cutoff safeguard:
                // When Airbnb's same-day booking cutoff (e.g. 11 AM) passes, Airbnb
                // automatically fans out an "Airbnb (Not available)" block across linked listings.
                // If check-in is today (or past) and fanned across multiple rooms (>= GROUP_BOOKING_THRESHOLD)
                // without any real reservation in PMS or Airbnb, this is an Airbnb platform cutoff,
                // not a physical guest booking. Clear it so direct bookings stay open.
                if ($night <= $today && $twinCount >= GROUP_BOOKING_THRESHOLD) {
                    continue;
                }

                $covered = false;
                break;
            }
            $explained = isset($occupiedByRoom[(string)$row['room_id']][$night]);
            if (!$explained) {
                foreach ($components as $component) {
                    if (isset($occupiedByRoom[$component][$night])) { $explained = true; break; }
                }
            }
            if (!$explained) { $covered = false; break; }
        }
        if ($covered) $doomed[] = (int)$row['id'];
    }

    if ($doomed === []) return 0;
    $ph = implode(',', array_fill(0, count($doomed), '?'));
    $db->prepare("DELETE FROM external_blocks WHERE id IN ({$ph})")->execute($doomed);
    return count($doomed);
}

/** Airbnb's wording for a block it cannot attribute to a reservation. */
function icalIsAirbnbEchoSummary(string $summary): bool
{
    return strtolower(trim($summary)) === 'airbnb (not available)';
}

/**
 * Remove OTA blocks that are echoes of one of our own bookings.
 *
 * A confirmed booking is published to every OTA listing that contains the room.
 * The OTA imports that block and re-exports it under its own UID, so it returns
 * to us as an "unavailable" block - and Airbnb, whose listings are calendar
 * linked, returns it on EVERY listing feed including the whole-property one.
 * That listing id is the parent of all ten rooms, so one component booking
 * imported onto it closes the entire property.
 *
 * A block is our own echo when its dates match, exactly, a confirmed booking on
 * a related room that did not itself come from that platform. Those dates are
 * already held by the booking, so dropping the echo cannot oversell them.
 *
 * This is deliberately independent of removeSharedAirbnbEchoBlocks(): that sweep
 * only fires when a twin copy is present, so its result depended on how many
 * feeds happened to answer in a given run. When only the whole-property feed
 * returned the event there was no twin, the copy survived, and the site showed
 * every room as booked - which is why availability flickered between "whole
 * property closed" and "nothing blocked" every fifteen minutes.
 */
/**
 * Drop an imported block sitting on parent inventory when the same block is also
 * present on one of that parent's own components.
 *
 * A parent id - `kanchi-farm-stay`, `white-villa-full-floor` - is an expansion of
 * its components, and relatedInventoryIds() maps every component up to it, so a
 * block imported onto a parent closes every room underneath it. When an OTA
 * returns the same UID and dates on both a parent listing feed and a component
 * feed, the component copy is the specific one and the parent copy merely widens
 * it to the whole property. Dropping the parent copy leaves the room that is
 * actually taken blocked and the rest sellable.
 *
 * This reads no summary text, unlike removeSharedAirbnbEchoBlocks(), so it holds
 * for every platform: booking.com and agoda do not use Airbnb's "Airbnb (Not
 * available)" wording, and their reservations cannot be told from their blocks by
 * wording at all, so that sweep can never be pointed at them.
 *
 * A parent block with NO component twin is deliberately left in place. On those
 * listings it may be a real whole-property reservation, and there is no evidence
 * here to say otherwise - over-blocking is the safe direction, and
 * removeOwnBookingEchoBlocks() already covers the case where the dates are ones
 * we published ourselves.
 */
function removeParentInventoryEchoBlocks(?PDO $db = null): int
{
    $db ??= getDB();
    $removed = 0;
    foreach (INVENTORY_COMPONENTS as $parent => $components) {
        if ($components === []) continue;
        $ph = implode(',', array_fill(0, count($components), '?'));
        $stmt = $db->prepare("DELETE FROM external_blocks
            WHERE room_id = ?
              AND EXISTS (
                  SELECT 1
                  FROM external_blocks AS component
                  WHERE lower(component.platform) = lower(external_blocks.platform)
                    AND component.external_uid = external_blocks.external_uid
                    AND component.check_in = external_blocks.check_in
                    AND component.check_out = external_blocks.check_out
                    AND component.room_id IN ({$ph})
              )");
        $stmt->execute(array_merge([$parent], $components));
        $removed += $stmt->rowCount();
    }
    return $removed;
}

function removeOwnBookingEchoBlocks(?PDO $db = null): int
{
    $db ??= getDB();
    $rows = $db->query('SELECT id, room_id, platform, check_in, check_out FROM external_blocks')->fetchAll();
    $echoes = [];
    foreach ($rows as $row) {
        $rooms = relatedInventoryIds((string)$row['room_id']);
        if ($rooms === []) continue;
        $ph = implode(',', array_fill(0, count($rooms), '?'));
        $stmt = $db->prepare("SELECT 1 FROM bookings
            WHERE status='confirmed'
              AND lower(source) != ?
              AND check_in = ?
              AND check_out = ?
              AND room_id IN ({$ph})
            LIMIT 1");
        $stmt->execute(array_merge([
            strtolower((string)$row['platform']),
            (string)$row['check_in'],
            (string)$row['check_out'],
        ], $rooms));
        if ($stmt->fetchColumn()) $echoes[] = (int)$row['id'];
    }
    if ($echoes === []) return 0;
    $ph = implode(',', array_fill(0, count($echoes), '?'));
    $db->prepare("DELETE FROM external_blocks WHERE id IN ({$ph})")->execute($echoes);
    return count($echoes);
}

function icalEscapeText(string $value): string
{
    return str_replace(['\\', ';', ',', "\r\n", "\r", "\n"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], $value);
}

function foldIcalLine(string $line): string
{
    $parts = [];
    $remaining = $line;
    $limit = 75;
    while (strlen($remaining) > $limit) {
        $cut = $limit;
        while ($cut > 0 && (ord($remaining[$cut]) & 0xC0) === 0x80) $cut--;
        $parts[] = substr($remaining, 0, $cut);
        $remaining = substr($remaining, $cut);
        $limit = 74;
    }
    $parts[] = $remaining;
    return implode("\r\n ", $parts);
}

function icalLines(array $lines): string
{
    return implode("\r\n", array_map('foldIcalLine', $lines)) . "\r\n";
}

function collectAvailabilityEvents(string $roomId, string $destination, ?string $today = null, ?PDO $db = null): array
{
    if (!isValidRoomId($roomId)) throw new InvalidArgumentException('Unknown room.');
    if ($destination !== 'generic' && !in_array($destination, SUPPORTED_ICAL_PLATFORMS, true)) {
        throw new InvalidArgumentException('Unsupported calendar destination.');
    }
    $today ??= date('Y-m-d');
    if (!validYmd($today)) throw new InvalidArgumentException('Invalid starting date.');
    $db ??= getDB();
    if ($roomId === GROUP_INVENTORY_ID) {
        return array_map(static fn(array $range): array => [
            'uid'=>'kfs-' . hash('sha256', GROUP_INVENTORY_ID . '|' . $range['check_in'] . '|' . $range['check_out']) . '@kanchifarmstay.com',
            'check_in'=>$range['check_in'], 'check_out'=>$range['check_out'],
            'summary'=>'Unavailable', 'origin'=>'group-threshold',
        ], groupBlockedRanges(
            $today, null, null, null, $destination === 'generic' ? null : $destination, $db
        ));
    }
    $rooms = relatedInventoryIds($roomId);
    $ph = implode(',', array_fill(0, count($rooms), '?'));
    $events = [];

    $bookingSql = "SELECT room_id, check_in, check_out, source FROM bookings
        WHERE room_id IN ({$ph}) AND status='confirmed' AND check_out >= ?";
    $params = array_merge($rooms, [$today]);
    if ($destination !== 'generic') {
        // Never send an OTA-origin booking back to that OTA through a related
        // listing. OTAs re-export imported blocks, creating a feedback loop.
        $bookingSql .= ' AND lower(source) != ?';
        $params[] = $destination;
    }
    $stmt = $db->prepare($bookingSql . ' ORDER BY check_in, check_out');
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $row) {
        $key = $row['check_in'] . '|' . $row['check_out'];
        $events[$key] ??= [
            'uid'=>'kfs-' . hash('sha256', $roomId . '|' . $key) . '@kanchifarmstay.com',
            'check_in'=>$row['check_in'], 'check_out'=>$row['check_out'],
            'summary'=>'Unavailable', 'origin'=>strtolower((string)$row['source']),
        ];
    }

    $blockSql = "SELECT room_id, check_in, check_out, platform FROM external_blocks
        WHERE room_id IN ({$ph}) AND check_out >= ?";
    $params = array_merge($rooms, [$today]);
    if ($destination !== 'generic') {
        $blockSql .= ' AND lower(platform) != ?';
        $params[] = $destination;
    }
    $stmt = $db->prepare($blockSql . ' ORDER BY check_in, check_out');
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $row) {
        $key = $row['check_in'] . '|' . $row['check_out'];
        $events[$key] ??= [
            'uid'=>'kfs-' . hash('sha256', $roomId . '|' . $key) . '@kanchifarmstay.com',
            'check_in'=>$row['check_in'], 'check_out'=>$row['check_out'],
            'summary'=>'Unavailable', 'origin'=>strtolower((string)$row['platform']),
        ];
    }

    $holdSql = "SELECT check_in, check_out FROM booking_holds
        WHERE room_id IN ({$ph}) AND status='pending' AND expires_at > datetime('now') AND check_out >= ?";
    // A pre-acceptance PMS allocation reserves the rooms FOR Airbnb C. Do
    // not close the very listing receiving the request. Payment holds and
    // every actual reservation still follow the normal availability rules.
    if ($roomId === 'group-package-c' && $destination === 'airbnb') {
        $holdSql .= " AND NOT EXISTS (SELECT 1 FROM package_c_allocations a
            WHERE a.hold_token = booking_holds.token AND a.released_at IS NULL)";
    }
    $holdSql .= ' ORDER BY check_in, check_out';
    $stmt = $db->prepare($holdSql);
    $stmt->execute(array_merge($rooms, [$today]));
    foreach ($stmt->fetchAll() as $row) {
        $key = $row['check_in'] . '|' . $row['check_out'];
        $events[$key] ??= [
            'uid'=>'kfs-' . hash('sha256', $roomId . '|' . $key) . '@kanchifarmstay.com',
            'check_in'=>$row['check_in'], 'check_out'=>$row['check_out'],
            'summary'=>'Unavailable', 'origin'=>'hold',
        ];
    }
    ksort($events);
    return array_values($events);
}

/** Only called by the authenticated calendar endpoint, never by internal
 * previews. This records a GET with the closure, not remote acceptance. */
function recordPackageCExports(string $roomId, string $destination, array $events): void
{
    if ($destination !== 'airbnb' || $roomId === 'group-package-c'
        || !in_array($roomId, relatedInventoryIds('group-package-c'), true)) return;
    $db = getDB();
    $holds = $db->query("SELECT a.id, h.check_in, h.check_out
        FROM package_c_allocations a JOIN booking_holds h ON h.token=a.hold_token
        WHERE a.released_at IS NULL AND h.room_id='group-package-c'
          AND h.status='pending' AND h.expires_at > datetime('now')")->fetchAll();
    if (!$holds) return;
    $record = $db->prepare('INSERT OR IGNORE INTO package_c_exports (allocation_id,room_id) VALUES (?,?)');
    foreach ($holds as $hold) {
        foreach ($events as $event) {
            if ($event['check_in'] <= $hold['check_in'] && $event['check_out'] >= $hold['check_out']) {
                $record->execute([$hold['id'], $roomId]);
                break;
            }
        }
    }
}

function renderAvailabilityCalendar(
    string $roomId,
    string $roomName,
    array $events,
    ?DateTimeImmutable $generatedAt = null
): string {
    $generatedAt ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $stamp = $generatedAt->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0',
        'PRODID:-//Kanchi Farm Stay//Availability Calendar 2.0//EN',
        'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'X-WR-CALNAME:' . icalEscapeText('Kanchi Farm Stay - ' . $roomName),
        'X-PUBLISHED-TTL:PT1H',
    ];
    if ($events === []) {
        $lines = array_merge($lines, [
            'BEGIN:VEVENT',
            'UID:kfs-calendar-active-' . preg_replace('/[^a-z0-9-]/', '-', strtolower($roomId)) . '@kanchifarmstay.com',
            'DTSTAMP:' . $stamp,
            'DTSTART;VALUE=DATE:20200101', 'DTEND;VALUE=DATE:20200102',
            'SUMMARY:Calendar Active', 'STATUS:CONFIRMED', 'TRANSP:TRANSPARENT', 'END:VEVENT',
        ]);
    }
    foreach ($events as $event) {
        $uid = preg_replace('/[\r\n]/', '', (string)$event['uid']);
        $checkIn = str_replace('-', '', (string)$event['check_in']);
        $checkOut = str_replace('-', '', (string)$event['check_out']);
        $summary = icalEscapeText((string)($event['summary'] ?? 'Unavailable'));
        $lines = array_merge($lines, [
            'BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:' . $stamp,
            'DTSTART;VALUE=DATE:' . $checkIn, 'DTEND;VALUE=DATE:' . $checkOut,
            'SUMMARY:' . $summary, 'STATUS:CONFIRMED', 'TRANSP:OPAQUE', 'END:VEVENT',
        ]);
    }
    $lines[] = 'END:VCALENDAR';
    return icalLines($lines);
}
