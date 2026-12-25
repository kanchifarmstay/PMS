<?php
// JSON endpoint for the Pricing calendar, Analytics and Excel pages (kfs-b/pages.js).
// Staff session + CSRF token on every call, a role check per action, an audit row for every change
// and every export. Prices are written where the website already reads them: room_rates for the usual
// weekday/weekend price and rate_overrides for single nights (calculateQuote applies both).
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../booking-service.php';
require_once __DIR__ . '/../charges-service.php';
require_once __DIR__ . '/../accounts-service.php';
require_once __DIR__ . '/../bill-service.php';
startSecureSession();
require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function kaOut(array $body, int $code = 200): never { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function kaFail(string $message, int $code = 400): never { kaOut(['error' => $message], $code); }
function kaNeed(string $perm): void { if (!userCan($perm)) kaFail('Your role cannot do that.', 403); }
function kaDate(mixed $v): string {
    $s = (string)$v;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || DateTimeImmutable::createFromFormat('!Y-m-d', $s)?->format('Y-m-d') !== $s) kaFail('Dates must look like 2027-01-14.');
    return $s;
}
function kaNext(string $d, int $n = 1): string { return (new DateTimeImmutable($d))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d'); }
function kaPeriod(array $in, int $max = 800): array {
    $from = kaDate($in['from'] ?? ''); $to = kaDate($in['to'] ?? '');
    if ($to <= $from) kaFail('The end date must be after the start date.');
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > $max) kaFail("Choose at most {$max} days.");
    return [$from, $to];
}
function kaWeekend(string $d): bool { return in_array((int)(new DateTimeImmutable($d))->format('N'), WEEKEND_ISO_DAYS, true); }
/** Rooms guests can book, in the site's order, with the usual prices after any saved change. */
function kaRooms(): array {
    $out = [];
    foreach (ROOM_IDS as $id => $name) {
        if ($id === GROUP_INVENTORY_ID || !isset(ROOM_PRICING[$id])) continue;
        $p = roomPricing($id);
        $out[] = ['id' => $id, 'name' => $name, 'weekday' => (float)$p['weekday'], 'weekend' => (float)$p['weekend'], 'package' => isset(INVENTORY_COMPONENTS[$id])];
    }
    return $out;
}
/** Physical rooms: the units occupancy is measured against. A package occupies its components. */
function kaUnits(): array { return array_values(array_filter(array_keys(ROOM_IDS), fn($id) => $id !== GROUP_INVENTORY_ID && !isset(INVENTORY_COMPONENTS[$id]))); }
function kaUnitsOf(string $roomId): array {
    if ($roomId === GROUP_INVENTORY_ID) return kaUnits();
    // Whole-floor aliases share the same physical rooms as White Villa 1 and 2.
    return array_values(array_intersect(INVENTORY_COMPONENTS[$roomId] ?? [$roomId], kaUnits()));
}

if (empty($_SESSION['admin_logged_in']) || !currentUser()) kaFail('Your session has ended. Sign in again.', 401);
if (!validateCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) kaFail('This page is out of date. Reload it and try again.', 403);
$method = $_SERVER['REQUEST_METHOD'];
$action = (string)($_GET['action'] ?? '');
$in = $method === 'POST' ? json_decode((string)file_get_contents('php://input'), true) : $_GET;
if (!is_array($in)) kaFail('Unreadable request.');
$writes = ['nights', 'usual', 'ask', 'import_reservations', 'import_expenses'];
if (in_array($action, $writes, true) !== ($method === 'POST')) kaFail('Wrong method.', 405);
$db = getDB();

try {
switch ($action) {

case 'rooms':
    kaNeed('bookings.view');
    kaOut(['rooms' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name']], kaRooms())]);

case 'categories':
    kaNeed('expenses');
    kaOut(['categories' => EXPENSE_CATEGORIES]);

case 'calendar': {
    kaNeed('settings');
    [$from, $to] = kaPeriod($in, 120);
    $rooms = kaRooms();
    $days = [];
    $holds = activeInventoryHoldEntries();
    foreach ($rooms as $r) {
        $related = relatedInventoryIds($r['id']);
        $ph = implode(',', array_fill(0, count($related), '?'));
        $q = $db->prepare("SELECT check_in, check_out, guest_name, source FROM bookings WHERE room_id IN ($ph) AND status='confirmed' AND check_in < ? AND check_out > ?");
        $q->execute([...$related, $to, $from]);
        $taken = $q->fetchAll();
        foreach ($holds as $hold) if (in_array($hold['room_id'], $related, true)) $taken[] = $hold;
        $q = $db->prepare("SELECT check_in, check_out, platform FROM external_blocks WHERE room_id IN ($ph) AND check_in < ? AND check_out > ?");
        $q->execute([...$related, $to, $from]);
        foreach ($q->fetchAll() as $b) $taken[] = ['check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'guest_name' => ucfirst((string)$b['platform']) . ' booking', 'source' => 'ota'];
        $set = getRateOverrides($r['id'], $from, $to);
        $row = [];
        for ($d = $from; $d < $to; $d = kaNext($d)) {
            $hit = null;
            foreach ($taken as $b) if ($b['check_in'] <= $d && $b['check_out'] > $d) { $hit = $b; break; }
            $row[$d] = ['price' => $set[$d] ?? (kaWeekend($d) ? $r['weekend'] : $r['weekday']), 'set' => isset($set[$d]),
                'state' => !$hit ? '' : ($hit['source'] === 'blocked' ? 'blocked' : 'booked'), 'who' => $hit ? (string)$hit['guest_name'] : null];
        }
        $days[$r['id']] = $row;
    }
    kaOut(['rooms' => $rooms, 'days' => $days]);
}

case 'nights': {
    kaNeed('settings');
    $rooms = array_values(array_unique(array_map('strval', (array)($in['rooms'] ?? []))));
    $dates = array_values(array_unique(array_map('kaDate', (array)($in['dates'] ?? []))));
    $price = $in['price'] ?? null;
    if (!$rooms || !$dates) kaFail('Choose at least one night.');
    if (count($rooms) * count($dates) > 2000) kaFail('Choose fewer nights at a time.');
    foreach ($rooms as $id) if (!isset(ROOM_PRICING[$id]) || $id === GROUP_INVENTORY_ID) kaFail('Unknown room.');
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    foreach ($dates as $d) if ($d < $today) kaFail('Past nights cannot be repriced.');
    if ($price !== null && (!is_numeric($price) || (float)$price < 1 || (float)$price > 1000000)) kaFail('Enter a price between ₹1 and ₹10,00,000.');
    sort($dates);
    $db->beginTransaction();
    try {
        foreach ($rooms as $id) {
            $usual = roomPricing($id, $db);
            $old = getRateOverrides($id, $dates[0], kaNext(end($dates)));
            if ($price === null) {
                $ph = implode(',', array_fill(0, count($dates), '?'));
                $db->prepare("DELETE FROM rate_overrides WHERE room_id=? AND night IN ($ph)")->execute([$id, ...$dates]);
            } else {
                $up = $db->prepare("INSERT INTO rate_overrides (room_id, night, price, source, suggestion_id, updated_at) VALUES (?,?,?,'calendar',NULL,datetime('now'))
                    ON CONFLICT(room_id, night) DO UPDATE SET price=excluded.price, source='calendar', suggestion_id=NULL, updated_at=datetime('now')");
                foreach ($dates as $d) $up->execute([$id, $d, round((float)$price, 2)]);
            }
            $before = array_unique(array_map(fn($d) => $old[$d] ?? (kaWeekend($d) ? $usual['weekend'] : $usual['weekday']), $dates));
            $db->prepare('INSERT INTO price_history (room_id, date_from, date_to, old_price, new_price, reason) VALUES (?,?,?,?,?,?)')
               ->execute([$id, $dates[0], end($dates), count($before) === 1 ? (float)reset($before) : null, $price === null ? (float)$usual['weekday'] : (float)$price,
                   ($price === null ? 'Back to usual price' : 'Price calendar') . ' · ' . count($dates) . ' night(s) · ' . (currentUser()['username'] ?? '')]);
            kfsAudit('rates_calendar', 'room', $id, ($price === null ? 'usual price' : 'Rs. ' . $price) . ' · ' . count($dates) . ' night(s) ' . $dates[0] . '…' . end($dates));
        }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $n = count($rooms) * count($dates);
    kaOut(['message' => $price === null ? "{$n} night" . ($n === 1 ? '' : 's') . ' back to the usual price' : '₹' . number_format((float)$price) . " set for {$n} night" . ($n === 1 ? '' : 's')]);
}

case 'usual': {
    kaNeed('settings');
    $id = (string)($in['room'] ?? '');
    if (!isset(ROOM_PRICING[$id]) || $id === GROUP_INVENTORY_ID) kaFail('Unknown room.');
    $wd = $in['weekday'] ?? null; $we = $in['weekend'] ?? null;
    if (!is_numeric($wd) || !is_numeric($we) || $wd < 1 || $we < 1 || $wd > 1000000 || $we > 1000000) kaFail('Enter both prices.');
    $old = roomPricing($id);
    upsertRoomRate($id, (float)$wd, max((float)$we, (float)$wd));
    $db->prepare('INSERT INTO price_history (room_id, date_from, date_to, old_price, new_price, reason) VALUES (?,?,?,?,?,?)')
       ->execute([$id, date('Y-m-d'), date('Y-m-d'), (float)$old['weekday'], (float)$wd, 'Usual prices · weekend Rs. ' . max((float)$we, (float)$wd)]);
    kfsAudit('rates_updated', 'room', $id, "weekday Rs. {$old['weekday']} → {$wd}, weekend Rs. {$old['weekend']} → " . max((float)$we, (float)$wd));
    kaOut(['message' => 'Usual prices saved']);
}

case 'stats':
    kaNeed('settings');
    kaOut(kaStats(...kaPeriod($in)));

case 'ask': {
    kaNeed('settings');
    [$from, $to] = kaPeriod($in);
    $q = trim((string)($in['question'] ?? ''));
    if ($q === '' || mb_strlen($q) > 600) kaFail('Ask a question of up to 600 characters.');
    require_once __DIR__ . '/ai.php';
    $answer = kfsAskAdviser($q, kaStats($from, $to), array_map(fn($r) => ['name' => $r['name'], 'weekday' => $r['weekday'], 'weekend' => $r['weekend']], kaRooms()));
    kfsAudit('ai_question', 'analytics', null, mb_substr($q, 0, 200));
    kaOut(['answer' => $answer]);
}

case 'export': {
    $kind = (string)($in['kind'] ?? '');
    [$from, $to] = kaPeriod($in, 1100);
    kaNeed(['reservations' => 'bookings.view', 'invoices' => 'accounts', 'gst' => 'accounts', 'payments' => 'accounts', 'expenses' => 'expenses'][$kind] ?? kaFail('Unknown export.'));
    $rows = kaExport($kind, $from, $to);
    kfsAudit('excel_export', 'report', $kind, "{$from} → {$to} · " . (count($rows) - 1) . ' rows');
    kaOut(['rows' => $rows]);
}

case 'import_reservations': {
    kaNeed('bookings.edit');
    $rows = array_slice((array)($in['rows'] ?? []), 0, 500);
    $commit = !empty($in['commit']);
    $byName = [];
    foreach (kaRooms() as $r) { $byName[mb_strtolower($r['name'])] = $r['id']; $byName[mb_strtolower($r['id'])] = $r['id']; }
    $sources = ['phone', 'direct', 'walk-in', 'whatsapp', 'airbnb', 'booking.com', 'agoda', 'makemytrip', 'other'];
    $accepted = [];
    $results = [];
    foreach ($rows as $n => $r) {
        try {
            $id = $byName[mb_strtolower(trim((string)($r['room'] ?? '')))] ?? throw new InvalidArgumentException('Room “' . mb_substr((string)($r['room'] ?? ''), 0, 40) . '” not found');
            $in1 = kaDate($r['checkIn'] ?? ''); $out1 = kaDate($r['checkOut'] ?? '');
            $guest = trim((string)($r['guest'] ?? ''));
            if ($guest === '') throw new InvalidArgumentException('Guest name missing');
            $adults = max(1, (int)($r['adults'] ?? 1)); $children = max(0, (int)($r['children'] ?? 0));
            $source = mb_strtolower(trim((string)($r['source'] ?? '')));
            if (!in_array($source, $sources, true)) $source = $source === '' ? 'phone' : 'other';
            // Rows earlier in this same sheet count as taken, so a sheet can't double-book itself.
            foreach ($accepted as $a) if (array_intersect(kaUnitsOf($a[0]), kaUnitsOf($id)) && $a[1] < $out1 && $a[2] > $in1) throw new DomainException('Clashes with row ' . ($a[3] + 2) . ' of this sheet');
            if (!isInventoryAvailable($id, $in1, $out1, null, null, $db)) throw new DomainException('Those dates clash with a booking, block or hold');
            $total = (float)($r['total'] ?? 0);
            if ($total <= 0) $total = calculateQuote($id, $in1, $out1, $adults, $children, $db)['total'];
            $paid = max(0.0, (float)($r['paid'] ?? 0));
            if (!$commit) { $accepted[] = [$id, $in1, $out1, $n]; $results[] = ['row' => $n, 'ok' => true, 'message' => 'Ready · ' . ROOM_IDS[$id] . ' · ₹' . number_format($total)]; continue; }
            $bid = createConfirmedBooking([
                'room_id' => $id, 'check_in' => $in1, 'check_out' => $out1, 'guest_name' => mb_substr($guest, 0, 120),
                'guest_email' => mb_substr(trim((string)($r['email'] ?? '')), 0, 160), 'guest_phone' => mb_substr(trim((string)($r['phone'] ?? '')), 0, 20),
                'whatsapp_number' => mb_substr(trim((string)($r['phone'] ?? '')), 0, 20), 'source' => $source,
                'booking_ref' => mb_substr(trim((string)($r['reference'] ?? '')), 0, 60), 'amount' => $total, 'amount_paid' => $paid,
                'payment_method' => acctMethod((string)($r['method'] ?? '') ?: 'cash'),
                'payment_status' => $paid >= $total && $total > 0 ? 'paid' : ($paid > 0 ? 'deposit_only' : 'unpaid'),
                'notes' => mb_substr(trim((string)($r['notes'] ?? '')), 0, 500), 'adults' => $adults, 'children' => $children,
            ]);
            acctSyncFromBooking($bid, 'Recorded when the booking was imported from Excel');
            kfsAudit('booking_imported', 'booking', $bid, ROOM_IDS[$id] . " {$in1}→{$out1} · {$guest} · Rs. {$total}");
            $accepted[] = [$id, $in1, $out1, $n];
            // Imported bookings send no WhatsApp: they are usually past or already confirmed elsewhere.
            $results[] = ['row' => $n, 'ok' => true, 'message' => 'Added as booking #' . $bid];
        } catch (InvalidArgumentException | DomainException $e) {
            $results[] = ['row' => $n, 'ok' => false, 'message' => $e->getMessage()];
        }
    }
    kaOut(['results' => $results]);
}

case 'import_expenses': {
    kaNeed('expenses');
    $rows = array_slice((array)($in['rows'] ?? []), 0, 500);
    $commit = !empty($in['commit']);
    $labels = array_change_key_case(array_flip(array_map('mb_strtolower', EXPENSE_CATEGORIES)));
    $today = date('Y-m-d');
    $results = [];
    foreach ($rows as $n => $r) {
        try {
            $date = (string)($r['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('Date missing');
            if ($date > $today) throw new InvalidArgumentException('Date is in the future');
            $c = mb_strtolower(trim((string)($r['category'] ?? '')));
            $cat = isset(EXPENSE_CATEGORIES[$c]) ? $c : ($labels[$c] ?? throw new InvalidArgumentException('Category “' . mb_substr($c, 0, 40) . '” not found'));
            $amount = (float)($r['amount'] ?? 0);
            if ($amount <= 0) throw new InvalidArgumentException('Amount missing');
            $method = trim((string)($r['method'] ?? '')) ?: 'cash';
            $ref = 'excel:' . substr(hash('sha256', $date . '|' . $cat . '|' . $amount . '|' . ($r['description'] ?? '')), 0, 16);
            $dup = $db->prepare('SELECT 1 FROM farm_expenses WHERE import_ref = ? AND voided = 0');
            $dup->execute([$ref]);
            if ($dup->fetchColumn()) throw new DomainException('Already imported');
            if (!$commit) { $results[] = ['row' => $n, 'ok' => true, 'message' => 'Ready']; continue; }
            $eid = expenseAdd($date, $cat, (string)($r['description'] ?? ''), $amount, $method, (string)($r['note'] ?? ''), $ref);
            kfsAudit('expense_imported', 'expense', $eid, EXPENSE_CATEGORIES[$cat] . " Rs. {$amount}");
            $results[] = ['row' => $n, 'ok' => true, 'message' => 'Added'];
        } catch (InvalidArgumentException | DomainException $e) {
            $results[] = ['row' => $n, 'ok' => false, 'message' => $e->getMessage()];
        }
    }
    kaOut(['results' => $results]);
}

default:
    kaFail('Unknown action.', 404);
}
} catch (InvalidArgumentException | DomainException $e) {
    kaFail($e->getMessage());
} catch (Throwable $e) {
    error_log('kfs-b/api.php ' . $action . ': ' . $e->getMessage());
    kaFail('Something went wrong on the server. Nothing was changed.', 500);
}

/** Same figures as computeStats() in pms-lab/backend.ts. Revenue is spread evenly over each stay's nights. */
function kaStats(string $from, string $to): array {
    $units = kaUnits();
    $names = ROOM_IDS;
    $nights = [];
    for ($d = $from; $d < $to; $d = kaNext($d)) $nights[] = $d;
    $sellable = count($units) * count($nights);
    $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    $month = []; $week = array_map(fn($d) => ['day' => $d, 'sold' => 0, 'sellable' => 0], $days);
    foreach ($nights as $d) {
        $m = substr($d, 0, 7);
        $month[$m] ??= ['month' => $m, 'revenue' => 0.0, 'sold' => 0, 'sellable' => 0];
        $month[$m]['sellable'] += count($units);
        $week[(int)(new DateTimeImmutable($d))->format('N') - 1]['sellable'] += count($units);
    }
    $room = []; foreach ($units as $u) $room[$u] = ['name' => $names[$u], 'sold' => 0, 'sellable' => count($nights), 'revenue' => 0.0];
    $source = [];
    $q = getDB()->prepare("SELECT room_id, check_in, check_out, amount, source, created_at FROM bookings WHERE status='confirmed' AND source <> 'blocked' AND check_in < ? AND check_out > ?");
    $q->execute([$to, $from]);
    $sold = 0; $revenue = 0.0; $bookings = 0; $stayNights = 0; $lead = 0; $leads = 0;
    foreach ($q->fetchAll() as $b) {
        $len = max(1, (new DateTimeImmutable($b['check_in']))->diff(new DateTimeImmutable($b['check_out']))->days);
        $per = (float)$b['amount'] / $len;
        $u = kaUnitsOf((string)$b['room_id']);
        $inside = 0;
        for ($d = max($b['check_in'], $from); $d < min($b['check_out'], $to); $d = kaNext($d)) {
            $inside++;
            $m = substr($d, 0, 7); $month[$m]['revenue'] += $per; $month[$m]['sold'] += count($u);
            $week[(int)(new DateTimeImmutable($d))->format('N') - 1]['sold'] += count($u);
            foreach ($u as $x) if (isset($room[$x])) { $room[$x]['sold']++; $room[$x]['revenue'] += $per / count($u); }
        }
        if (!$inside) continue;
        $bookings++; $stayNights += $len; $sold += $inside * count($u); $revenue += $per * $inside;
        $s = ucfirst((string)$b['source']);
        $source[$s] ??= ['source' => $s, 'bookings' => 0, 'revenue' => 0.0];
        $source[$s]['bookings']++; $source[$s]['revenue'] += $per * $inside;
        if (!empty($b['created_at'])) { $l = (strtotime($b['check_in']) - strtotime(substr((string)$b['created_at'], 0, 10))) / 86400; if ($l >= 0) { $lead += $l; $leads++; } }
    }
    usort($source, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $r = fn($n) => (int)round($n);
    return ['period' => ['from' => $from, 'to' => $to], 'nights' => count($nights), 'units' => count($units), 'sellable' => $sellable, 'sold' => $sold,
        'revenue' => $r($revenue), 'bookings' => $bookings, 'occupancy' => $sellable ? $sold / $sellable : 0, 'adr' => $sold ? $r($revenue / $sold) : 0,
        'revpar' => $sellable ? $r($revenue / $sellable) : 0, 'avgStay' => $bookings ? round($stayNights / $bookings, 1) : 0, 'avgLead' => $leads ? $r($lead / $leads) : 0,
        'byMonth' => array_values(array_map(fn($m) => [...$m, 'revenue' => $r($m['revenue'])], $month)), 'byWeekday' => $week,
        'byRoom' => array_values(array_map(fn($x) => [...$x, 'revenue' => $r($x['revenue'])], $room)),
        'bySource' => array_map(fn($s) => [...$s, 'revenue' => $r($s['revenue'])], $source)];
}

/** Rows for one Excel sheet, header first. Money in rupees. */
function kaExport(string $kind, string $from, string $to): array {
    $db = getDB();
    $rs = fn($paise) => round((int)$paise / 100, 2);
    switch ($kind) {
    case 'reservations':
        $q = $db->prepare("SELECT * FROM bookings WHERE source <> 'blocked' AND check_in < ? AND check_out > ? ORDER BY check_in, id");
        $q->execute([$to, $from]);
        $rows = [['Booking no', 'Room', 'Check in', 'Check out', 'Nights', 'Guest', 'Phone', 'Email', 'Source', 'Reference', 'Status', 'Total (₹)', 'Paid (₹)', 'Balance (₹)', 'Payment status', 'Notes', 'Created']];
        foreach ($q->fetchAll() as $b) {
            $paid = acctNetPaise((int)$b['id']) / 100;
            $rows[] = [function_exists('formatBookingNumber') ? formatBookingNumber($b) : ((string)($b['booking_no'] ?? '') ?: '#' . $b['id']), $b['room_name'], $b['check_in'], $b['check_out'], (new DateTimeImmutable($b['check_in']))->diff(new DateTimeImmutable($b['check_out']))->days,
                $b['guest_name'], $b['guest_phone'], $b['guest_email'], ucfirst((string)$b['source']), $b['booking_ref'], $b['status'], (float)$b['amount'], $paid,
                round((float)$b['amount'] - $paid, 2), $b['payment_status'], $b['notes'], $b['created_at']];
        }
        return $rows;
    case 'payments':
        $rows = [['Date', 'Booking no', 'Guest', 'Room', 'Kind', 'Method', 'Reference', 'Amount (₹)', 'Note']];
        foreach (acctCollections($from, kaNext($to, -1)) as $p) $rows[] = [$p['paid_on'], $p['booking_id'], $p['guest_name'], $p['room_name'], $p['kind'], $p['method'], $p['reference'], $rs($p['amount_paise']), $p['note']];
        return $rows;
    case 'expenses':
        $q = $db->prepare('SELECT * FROM farm_expenses WHERE voided = 0 AND spent_on >= ? AND spent_on < ? ORDER BY spent_on, id');
        $q->execute([$from, $to]);
        $rows = [['Date', 'Category', 'Description', 'Method', 'Amount (₹)', 'Note']];
        foreach ($q->fetchAll() as $e) $rows[] = [$e['spent_on'], EXPENSE_CATEGORIES[$e['category']] ?? $e['category'], $e['description'], $e['method'], $rs($e['amount_paise']), $e['note']];
        return $rows;
    case 'invoices':
    case 'gst':
        $inv = [['Invoice', 'Date', 'Billed to', 'GSTIN', 'GST rates', 'Taxable (₹)', 'CGST (₹)', 'SGST (₹)', 'IGST (₹)', 'Total (₹)', 'Status']];
        $sum = [['Month', 'GST rate', 'SAC', 'Taxable (₹)', 'CGST (₹)', 'SGST (₹)', 'IGST (₹)']];
        for ($m = substr($from, 0, 7); $m <= substr(kaNext($to, -1), 0, 7); $m = (new DateTimeImmutable($m . '-01'))->modify('+1 month')->format('Y-m')) {
            $g = acctGstReport($m);
            foreach ($g['invoices'] as $i) if ($i['date'] >= $from && $i['date'] < $to)
                $inv[] = [$i['invoice_no'], $i['date'], $i['customer'], $i['gstin'], $i['rates'], $rs($i['taxable']), $rs($i['cgst']), $rs($i['sgst']), $rs($i['igst']), $rs($i['total']), $i['status']];
            foreach ($g['by_rate'] as $s) $sum[] = [$m, $s['gst'] . '%', $s['sac'], $rs($s['taxable']), $rs($s['cgst']), $rs($s['sgst']), $rs($s['igst'])];
        }
        return $kind === 'gst' ? $sum : $inv;
    }
    kaFail('Unknown export.');
}
