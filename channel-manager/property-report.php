<?php
/**
 * Property-wise yearly booking & billing report.
 *
 *   property-report.php?year=2026                Calendar year 2026 (default)
 *   property-report.php?mode=fy&fy=2026-27       Indian financial year (Apr–Mar)
 *   property-report.php?year=2026&export=csv     Download all booking rows as CSV
 *
 * Read-only, protected behind the PMS owner/manager 'accounts' permission.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/bill-service.php';
require_once __DIR__ . '/auth.php';

startSecureSession();
if (empty($_SESSION['admin_logged_in'])) { header('Location: admin.php'); exit; }
requirePermission('accounts');

function pr_h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function pr_mapBillRoom(array $bl): string {
    if (!empty($bl['linked_room_id'])) return (string)$bl['linked_room_id'];
    $rn = strtolower(trim((string)($bl['bill_room_name'] ?? '')));
    if (str_contains($rn, '&')) return 'combined-wv-wc';
    if (str_contains($rn, 'full') || str_contains($rn, '1st floor')) return 'white-villa-full-floor';
    if (str_contains($rn, 'white villa 2')) return 'white-villa-room-2';
    if (str_contains($rn, 'white villa')) return 'white-villa';
    if (str_contains($rn, 'wooden villa')) return 'wooden-villa';
    if (str_contains($rn, 'wooden cottage')) return 'wooden-cottage';
    if (str_contains($rn, 'tranquil')) return 'tranquil-retreat';
    if (str_contains($rn, 'nature')) return 'natures-nest';
    if (str_contains($rn, 'pond')) return 'pondside-retreat';
    if (str_contains($rn, 'tree')) return 'tree-house';
    if (str_contains($rn, 'tent')) return 'tent';
    return 'unmapped';
}

function pr_nights(string $checkIn, string $checkOut): ?int {
    $ci = DateTimeImmutable::createFromFormat('!Y-m-d', $checkIn);
    $co = DateTimeImmutable::createFromFormat('!Y-m-d', $checkOut);
    if (!$ci || !$co) return null;
    return (int)$ci->diff($co)->format('%r%a');
}

function pr_csvCell(mixed $value): string {
    $s = (string)$value;
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) return "'" . $s;
    return $s;
}

$mode = ($_GET['mode'] ?? 'cal') === 'fy' ? 'fy' : 'cal';
$year = preg_match('/^20\d{2}$/', (string)($_GET['year'] ?? '')) ? (int)$_GET['year'] : 2026;
$fyParam = (string)($_GET['fy'] ?? '');
$fyStart = preg_match('/^(20\d{2})-(\d{2})$/', $fyParam, $m) ? (int)$m[1] : ($year);
$fyLabel = $fyStart . '-' . substr((string)($fyStart + 1), -2);

if ($mode === 'fy') {
    $rangeStart = sprintf('%04d-04-01', $fyStart);
    $rangeEnd = sprintf('%04d-03-31', $fyStart + 1);
    $periodTitle = 'FY ' . $fyLabel;
    $fileSlug = 'fy-' . $fyLabel;
} else {
    $rangeStart = sprintf('%04d-01-01', $year);
    $rangeEnd = sprintf('%04d-12-31', $year);
    $periodTitle = (string)$year;
    $fileSlug = (string)$year;
}

$db = getDB();

// Available years for selector
$yearsRaw = $db->query("SELECT DISTINCT substr(check_in, 1, 4) AS y FROM bookings WHERE check_in LIKE '20%' ORDER BY y")->fetchAll(PDO::FETCH_COLUMN);
$availableYears = array_values(array_unique(array_merge(array_map('intval', $yearsRaw), [2026])));
sort($availableYears);

// Active food / extra charges by booking_id
$chargesByBooking = [];
foreach ($db->query("SELECT booking_id, COUNT(*) AS cnt, SUM(amount_paise) AS tot, SUM(CASE WHEN trim(method) != '' THEN amount_paise ELSE 0 END) AS paid FROM booking_charges WHERE voided = 0 GROUP BY booking_id")->fetchAll() as $r) {
    $chargesByBooking[(int)$r['booking_id']] = [
        'cnt' => (int)$r['cnt'],
        'tot' => (int)$r['tot'],
        'paid' => (int)$r['paid'],
    ];
}

// Active payments ledger by booking_id
$paymentsByBooking = [];
foreach ($db->query("SELECT booking_id, SUM(amount_paise) AS tot FROM payments WHERE voided = 0 GROUP BY booking_id")->fetchAll() as $r) {
    $paymentsByBooking[(int)$r['booking_id']] = (int)$r['tot'];
}

// All bookings lookup for orphan/bill linking
$allBookingsMap = [];
foreach ($db->query("SELECT id, room_id, room_name, check_in, status FROM bookings")->fetchAll() as $b) {
    $allBookingsMap[(int)$b['id']] = $b;
}

// Fetch bookings in selected period
$stmt = $db->prepare("SELECT id, booking_no, room_id, room_name, check_in, check_out, guest_name, guest_phone, source, booking_ref, status, stay_status, amount, amount_paid, payment_method, payment_status FROM bookings WHERE check_in >= ? AND check_in <= ? ORDER BY room_id, check_in, id");
$stmt->execute([$rangeStart, $rangeEnd]);
$bookings = $stmt->fetchAll();

// Fetch bills in selected period
$bStmt = $db->prepare("SELECT id, invoice_no, fy, series, booking_id, invoice_date, guest_name, total_paise, status, data FROM bills WHERE invoice_date >= ? AND invoice_date <= ? ORDER BY id ASC");
$bStmt->execute([$rangeStart, $rangeEnd]);
$bills = [];
foreach ($bStmt->fetchAll() as $bl) {
    $d = json_decode((string)$bl['data'], true) ?: [];
    $bid = $bl['booking_id'] ? (int)$bl['booking_id'] : null;
    $item = [
        'id' => (int)$bl['id'],
        'invoice_no' => (string)$bl['invoice_no'],
        'series' => (string)$bl['series'],
        'booking_id' => $bid,
        'linked_room_id' => ($bid && isset($allBookingsMap[$bid])) ? (string)$allBookingsMap[$bid]['room_id'] : null,
        'bill_room_name' => (string)($d['stay']['room_name'] ?? ''),
        'check_in' => (string)($d['stay']['check_in'] ?? ''),
        'check_out' => (string)($d['stay']['check_out'] ?? ''),
        'invoice_date' => (string)$bl['invoice_date'],
        'guest_name' => (string)$bl['guest_name'],
        'total_paise' => (int)$bl['total_paise'],
        'paid_paise' => (int)($d['paid'] ?? 0),
        'status' => (string)$bl['status'],
        'igst' => !empty($d['igst']),
    ];
    $item['mapped_room_id'] = pr_mapBillRoom($item);
    $bills[] = $item;
}

// Orphan charges / payments for deleted bookings
$orphanCharges = [];
foreach ($db->query("SELECT booking_id, COUNT(*) AS cnt, SUM(amount_paise) AS tot FROM booking_charges WHERE voided = 0 GROUP BY booking_id")->fetchAll() as $r) {
    if (!isset($allBookingsMap[(int)$r['booking_id']])) {
        $orphanCharges[] = ['booking_id' => (int)$r['booking_id'], 'cnt' => (int)$r['cnt'], 'tot' => (int)$r['tot']];
    }
}
$orphanPayments = [];
foreach ($db->query("SELECT booking_id, COUNT(*) AS cnt, SUM(amount_paise) AS tot FROM payments WHERE voided = 0 GROUP BY booking_id")->fetchAll() as $r) {
    if (!isset($allBookingsMap[(int)$r['booking_id']])) {
        $orphanPayments[] = ['booking_id' => (int)$r['booking_id'], 'cnt' => (int)$r['cnt'], 'tot' => (int)$r['tot']];
    }
}

$roomLabels = ROOM_IDS + [
    'combined-wv-wc' => 'Combined (Wooden Villa & Wooden Cottage — Unlinked)',
    'unmapped' => 'Unmapped Bills',
];

$emptyRoom = fn(string $rid): array => [
    'room_id' => $rid,
    'room_name' => $roomLabels[$rid] ?? $rid,
    'total_rows' => 0, 'confirmed' => 0, 'blocked' => 0, 'cancelled' => 0,
    'checked_out' => 0, 'expected' => 0, 'nights' => 0,
    'room_amt' => 0, 'room_paid' => 0, 'ledger_paid' => 0,
    'food_amt' => 0, 'food_paid' => 0, 'food_cnt' => 0,
    'bill_issued_cnt' => 0, 'bill_issued_amt' => 0,
    'bill_linked_cnt' => 0, 'bill_unlinked_cnt' => 0,
    'bill_cancelled_cnt' => 0, 'bill_cancelled_amt' => 0,
    'sources' => [], 'rows' => [],
];

$rooms = [];
$bySource = [];
$byMonth = [];
$overpaidRows = [];
$cancelledRows = [];
$badDateRows = [];
$zeroAmtRows = [];

$gt = [
    'total_rows' => 0, 'confirmed' => 0, 'blocked' => 0, 'cancelled' => 0,
    'nights' => 0, 'room_amt' => 0, 'room_paid' => 0, 'ledger_paid' => 0,
    'food_amt' => 0, 'food_paid' => 0, 'food_cnt' => 0,
    'bill_issued_cnt' => 0, 'bill_issued_amt' => 0,
    'bill_cancelled_cnt' => 0, 'bill_cancelled_amt' => 0,
];

foreach ($bookings as $b) {
    $rid = (string)$b['room_id'];
    if (!isset($rooms[$rid])) $rooms[$rid] = $emptyRoom($rid);
    if (!empty($b['room_name']) && !isset($roomLabels[$rid])) $rooms[$rid]['room_name'] = (string)$b['room_name'];

    $amt = (int)round((float)$b['amount'] * 100);
    $paid = (int)round((float)$b['amount_paid'] * 100);
    $c = $chargesByBooking[(int)$b['id']] ?? ['cnt' => 0, 'tot' => 0, 'paid' => 0];
    $lp = $paymentsByBooking[(int)$b['id']] ?? 0;
    $nights = pr_nights((string)$b['check_in'], (string)$b['check_out']);

    $b['_amt_p'] = $amt;
    $b['_paid_p'] = $paid;
    $b['_food_p'] = $c['tot'];
    $b['_food_paid_p'] = $c['paid'];
    $b['_food_cnt'] = $c['cnt'];
    $b['_ledger_p'] = $lp;
    $b['_nights'] = $nights;

    $rooms[$rid]['total_rows']++;
    $rooms[$rid]['rows'][] = $b;
    $gt['total_rows']++;

    if ($b['status'] === 'cancelled') {
        $rooms[$rid]['cancelled']++;
        $gt['cancelled']++;
        $cancelledRows[] = $b;
        continue;
    }
    if ($b['source'] === 'blocked') {
        $rooms[$rid]['blocked']++;
        $gt['blocked']++;
        continue;
    }

    $rooms[$rid]['confirmed']++;
    $gt['confirmed']++;
    if (($b['stay_status'] ?? '') === 'checked_out') $rooms[$rid]['checked_out']++;
    else $rooms[$rid]['expected']++;

    if ($nights === null || $nights <= 0) {
        $badDateRows[] = $b;
    } else {
        $rooms[$rid]['nights'] += $nights;
        $gt['nights'] += $nights;
    }
    if ($amt === 0) $zeroAmtRows[] = $b;
    if ($paid > $amt) $overpaidRows[] = $b;

    $rooms[$rid]['room_amt'] += $amt;
    $rooms[$rid]['room_paid'] += $paid;
    $rooms[$rid]['ledger_paid'] += $lp;
    $rooms[$rid]['food_amt'] += $c['tot'];
    $rooms[$rid]['food_paid'] += $c['paid'];
    $rooms[$rid]['food_cnt'] += $c['cnt'];

    $gt['room_amt'] += $amt;
    $gt['room_paid'] += $paid;
    $gt['ledger_paid'] += $lp;
    $gt['food_amt'] += $c['tot'];
    $gt['food_paid'] += $c['paid'];
    $gt['food_cnt'] += $c['cnt'];

    $src = ($b['source'] ?? '') !== '' ? (string)$b['source'] : 'unknown';
    $rooms[$rid]['sources'][$src]['cnt'] = ($rooms[$rid]['sources'][$src]['cnt'] ?? 0) + 1;
    $rooms[$rid]['sources'][$src]['tot'] = ($rooms[$rid]['sources'][$src]['tot'] ?? 0) + $amt + $c['tot'];

    $bySource[$src]['cnt'] = ($bySource[$src]['cnt'] ?? 0) + 1;
    $bySource[$src]['nights'] = ($bySource[$src]['nights'] ?? 0) + (($nights !== null && $nights > 0) ? $nights : 0);
    $bySource[$src]['room_amt'] = ($bySource[$src]['room_amt'] ?? 0) + $amt;
    $bySource[$src]['food_amt'] = ($bySource[$src]['food_amt'] ?? 0) + $c['tot'];
    $bySource[$src]['room_paid'] = ($bySource[$src]['room_paid'] ?? 0) + $paid;

    $ym = substr((string)$b['check_in'], 0, 7);
    $byMonth[$ym]['cnt'] = ($byMonth[$ym]['cnt'] ?? 0) + 1;
    $byMonth[$ym]['nights'] = ($byMonth[$ym]['nights'] ?? 0) + (($nights !== null && $nights > 0) ? $nights : 0);
    $byMonth[$ym]['room_amt'] = ($byMonth[$ym]['room_amt'] ?? 0) + $amt;
    $byMonth[$ym]['food_amt'] = ($byMonth[$ym]['food_amt'] ?? 0) + $c['tot'];
    $byMonth[$ym]['room_paid'] = ($byMonth[$ym]['room_paid'] ?? 0) + $paid;
}

foreach ($bills as $bl) {
    $mrid = $bl['mapped_room_id'];
    if (!isset($rooms[$mrid])) $rooms[$mrid] = $emptyRoom($mrid);
    if ($bl['status'] === 'issued') {
        $rooms[$mrid]['bill_issued_cnt']++;
        $rooms[$mrid]['bill_issued_amt'] += $bl['total_paise'];
        if ($bl['booking_id']) $rooms[$mrid]['bill_linked_cnt']++;
        else $rooms[$mrid]['bill_unlinked_cnt']++;
        $gt['bill_issued_cnt']++;
        $gt['bill_issued_amt'] += $bl['total_paise'];
    } else {
        $rooms[$mrid]['bill_cancelled_cnt']++;
        $rooms[$mrid]['bill_cancelled_amt'] += $bl['total_paise'];
        $gt['bill_cancelled_cnt']++;
        $gt['bill_cancelled_amt'] += $bl['total_paise'];
    }
}

// Separate regular properties vs unlinked-bill-only pseudo rows
$regularRoomIds = array_values(array_filter(array_keys($rooms), fn($id) => !in_array($id, ['combined-wv-wc', 'unmapped'], true)));
usort($regularRoomIds, function (string $a, string $b) use ($rooms): int {
    $ta = $rooms[$a]['room_amt'] + $rooms[$a]['food_amt'];
    $tb = $rooms[$b]['room_amt'] + $rooms[$b]['food_amt'];
    if ($tb !== $ta) return $tb <=> $ta;
    return strcmp($a, $b);
});

$extraBillRoomIds = array_values(array_filter(['combined-wv-wc', 'unmapped'], fn($id) => isset($rooms[$id])));

uasort($bySource, fn($a, $b) => ($b['room_amt'] + $b['food_amt']) <=> ($a['room_amt'] + $a['food_amt']));
ksort($byMonth);

$totalBilled = $gt['room_amt'] + $gt['food_amt'];
$totalCollected = $gt['room_paid'] + $gt['food_paid'];
$netBalance = $totalBilled - $totalCollected;
$maxMonthBilled = 0;
foreach ($byMonth as $m) {
    $maxMonthBilled = max($maxMonthBilled, $m['room_amt'] + $m['food_amt']);
}

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="kfs-property-report-' . $fileSlug . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Room ID', 'Property', 'Booking ID', 'Booking No', 'Check-in', 'Check-out', 'Nights', 'Guest', 'Source', 'Status', 'Stay Status', 'Room Amount', 'Food Charges', 'Total Billed', 'Room Paid', 'Food Paid', 'Total Collected', 'Balance', 'Payment Method']);
    foreach ($regularRoomIds as $rid) {
        foreach ($rooms[$rid]['rows'] as $b) {
            $tot = $b['_amt_p'] + $b['_food_p'];
            $col = $b['_paid_p'] + $b['_food_paid_p'];
            fputcsv($out, array_map('pr_csvCell', [
                $rid,
                $rooms[$rid]['room_name'],
                $b['id'],
                $b['booking_no'] ?? '',
                $b['check_in'],
                $b['check_out'],
                $b['_nights'] ?? '',
                $b['guest_name'],
                $b['source'],
                $b['status'],
                $b['stay_status'] ?? '',
                number_format($b['_amt_p'] / 100, 2, '.', ''),
                number_format($b['_food_p'] / 100, 2, '.', ''),
                number_format($tot / 100, 2, '.', ''),
                number_format($b['_paid_p'] / 100, 2, '.', ''),
                number_format($b['_food_paid_p'] / 100, 2, '.', ''),
                number_format($col / 100, 2, '.', ''),
                number_format(($tot - $col) / 100, 2, '.', ''),
                $b['payment_method'] ?? '',
            ]));
        }
    }
    fclose($out);
    exit;
}

$qsBase = $mode === 'fy' ? ['mode' => 'fy', 'fy' => $fyLabel] : ['mode' => 'cal', 'year' => $year];
$csvUrl = 'property-report.php?' . http_build_query($qsBase + ['export' => 'csv']);
$ledgerDiff = $gt['room_paid'] - $gt['ledger_paid'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= pr_h($periodTitle) ?> Property-Wise Booking &amp; Billing Report — Kanchi Farm Stay</title>
<style>
  :root { --green: #1a5c3a; --green-soft: #ecfdf5; --border: #e5e7eb; --muted: #6b7280; --bg: #f6f7f5; --text: #1f2937; --warn-bg: #fffbeb; --warn-bd: #fcd34d; --danger: #b91c1c; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.45; }
  .wrap { max-width: 1280px; margin: 0 auto; padding: 20px 16px 64px; }
  .top { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 14px; }
  .top h1 { font-size: 21px; margin: 0 auto 0 0; color: var(--green); }
  .sub { font-size: 12px; color: var(--muted); margin: -8px 0 14px; }
  .btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #d1d5db; background: #fff; color: #111827; padding: 7px 12px; border-radius: 8px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; white-space: nowrap; }
  .btn:hover { background: #f9fafb; }
  .btn-primary { background: var(--green); border-color: var(--green); color: #fff; }
  .btn-primary:hover { background: #14482d; }
  .btn-sm { padding: 5px 10px; font-size: 12px; }
  .controls { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 16px; }
  .pill { padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; text-decoration: none; color: #374151; background: #fff; border: 1px solid var(--border); }
  .pill.on { background: var(--green); color: #fff; border-color: var(--green); }
  .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 12px; margin-bottom: 16px; }
  .stat { background: #fff; border: 1px solid var(--border); border-radius: 12px; padding: 14px 16px; }
  .stat.hero { background: var(--green); border-color: var(--green); color: #fff; }
  .stat.hero span { color: rgba(255,255,255,.8); }
  .stat b { display: block; font-size: 20px; font-weight: 800; letter-spacing: -.01em; }
  .stat span { font-size: 12px; color: var(--muted); }
  .stat small { display: block; font-size: 11px; color: var(--muted); margin-top: 2px; }
  .stat.hero small { color: rgba(255,255,255,.75); }
  .card { background: #fff; border: 1px solid var(--border); border-radius: 12px; padding: 16px; margin-bottom: 16px; }
  .card-hd { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
  .card h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .6px; color: var(--green); margin: 0 auto 0 0; }
  .tbl { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 8px 9px; border-top: 1px solid #f0f0f0; white-space: nowrap; }
  th { font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: .3px; border-top: 0; background: #fafafa; }
  td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
  tbody tr:hover { background: #f9fafb; }
  tfoot td { font-weight: 800; border-top: 2px solid var(--green); background: var(--green-soft); }
  tr.cancelled td { color: #9ca3af; text-decoration: line-through; }
  tr.blocked td { color: #6b7280; font-style: italic; }
  tr.zero-row td { color: #9ca3af; }
  .bar-wrap { display: inline-block; width: 72px; height: 7px; background: #e5e7eb; border-radius: 99px; vertical-align: middle; margin-left: 6px; overflow: hidden; }
  .bar { height: 100%; background: var(--green); border-radius: 99px; }
  .badge { display: inline-block; font-size: 11px; font-weight: 600; padding: 2px 7px; border-radius: 999px; background: #f3f4f6; color: #374151; }
  .badge.ok { background: #dcfce7; color: #166534; }
  .badge.warn { background: #fef3c7; color: #92400e; }
  .badge.err { background: #fee2e2; color: #991b1b; }
  .warn-card { background: var(--warn-bg); border-color: var(--warn-bd); }
  .warn-card h2 { color: #92400e; }
  .warn-card ul { margin: 6px 0 0; padding-left: 18px; font-size: 13px; }
  .warn-card li { margin: 4px 0; }
  .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); gap: 16px; }
  .muted { color: var(--muted); }
  .neg { color: var(--danger); font-weight: 600; }
  details.prop { border: 1px solid var(--border); border-radius: 10px; margin-bottom: 10px; background: #fff; overflow: hidden; }
  details.prop summary { cursor: pointer; padding: 11px 14px; font-weight: 700; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; background: #fafafa; list-style: none; }
  details.prop summary::-webkit-details-marker { display: none; }
  details.prop summary .p-name { color: var(--green); margin-right: auto; font-size: 14px; }
  details.prop summary .p-meta { font-size: 12px; font-weight: 600; color: #374151; }
  details.prop[open] summary { border-bottom: 1px solid var(--border); background: var(--green-soft); }
  details.prop .p-body { padding: 10px 12px 12px; }
  .src-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; font-size: 11px; }
  .src-chip { background: #f3f4f6; padding: 2px 8px; border-radius: 999px; color: #374151; }
  input[type=search], select { font: inherit; font-size: 13px; padding: 6px 10px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; }
  .search-row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
  .note { font-size: 12px; color: var(--muted); margin: 8px 0 0; }
  a.inv-link { color: var(--green); font-weight: 600; text-decoration: none; }
  a.inv-link:hover { text-decoration: underline; }
  @media print {
    body { background: #fff; }
    .no-print { display: none !important; }
    .wrap { max-width: none; padding: 0; }
    .card, details.prop { break-inside: avoid; border-color: #ccc; }
    details.prop[open] summary { background: #f3f4f6; }
  }
  @media (max-width: 640px) {
    .grid-2 { grid-template-columns: 1fr; }
    .top h1 { font-size: 18px; }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <h1>📊 <?= pr_h($periodTitle) ?> Property-Wise Booking &amp; Billing Report</h1>
    <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
      <a class="btn" href="admin.php">← Dashboard</a>
      <a class="btn" href="accounts.php">📒 Accounts</a>
      <a class="btn" href="<?= pr_h($csvUrl) ?>">⬇ Export CSV</a>
      <button class="btn btn-primary" type="button" onclick="window.print()">🖨 Print / PDF</button>
    </div>
  </div>
  <div class="sub">
    Live PMS report for <strong><?= pr_h($rangeStart) ?></strong> to <strong><?= pr_h($rangeEnd) ?></strong> (check-in date) · Generated <?= pr_h(date('d M Y, H:i')) ?> IST · Protected (Owner / Manager login)
  </div>

  <div class="controls no-print">
    <?php foreach ($availableYears as $y): ?>
      <a class="pill <?= ($mode === 'cal' && $year === $y) ? 'on' : '' ?>" href="property-report.php?mode=cal&amp;year=<?= $y ?>"><?= $y ?></a>
    <?php endforeach; ?>
    <a class="pill <?= ($mode === 'fy' && $fyStart === 2026) ? 'on' : '' ?>" href="property-report.php?mode=fy&amp;fy=2026-27">FY 2026-27</a>
    <a class="pill" href="#properties">Properties</a>
    <a class="pill" href="#sources">Sources</a>
    <a class="pill" href="#months">Monthly</a>
    <a class="pill" href="#notes">Data Notes</a>
    <a class="pill" href="#bills">GST Bills</a>
    <a class="pill" href="#details">All Bookings</a>
  </div>

  <div class="stats">
    <div class="stat hero">
      <span>Total Billed (Room + Food)</span>
      <b><?= fmtPaise($totalBilled) ?></b>
      <small><?= $gt['confirmed'] ?> confirmed · <?= $gt['nights'] ?> valid nights</small>
    </div>
    <div class="stat">
      <span>Room Amount</span>
      <b><?= fmtPaise($gt['room_amt']) ?></b>
      <small>Paid: <?= fmtPaise($gt['room_paid']) ?></small>
    </div>
    <div class="stat">
      <span>Food / Extra Charges</span>
      <b><?= fmtPaise($gt['food_amt']) ?></b>
      <small><?= $gt['food_cnt'] ?> active items · Paid: <?= fmtPaise($gt['food_paid']) ?></small>
    </div>
    <div class="stat">
      <span>Total Collected</span>
      <b><?= fmtPaise($totalCollected) ?></b>
      <small><?= $totalBilled > 0 ? number_format($totalCollected * 100 / $totalBilled, 1) : '0.0' ?>% of total billed</small>
    </div>
    <div class="stat">
      <span>Net Balance</span>
      <b class="<?= $netBalance > 0 ? 'neg' : '' ?>"><?= fmtPaise($netBalance) ?></b>
      <small><?= $ledgerDiff === 0 ? 'Ledger matches room paid' : 'Ledger diff: ' . fmtPaise($ledgerDiff) ?></small>
    </div>
    <div class="stat">
      <span>GST Invoices Issued</span>
      <b><?= fmtPaise($gt['bill_issued_amt']) ?></b>
      <small><?= $gt['bill_issued_cnt'] ?> issued · <?= $gt['bill_cancelled_cnt'] ?> cancelled</small>
    </div>
  </div>

  <div class="card" id="properties">
    <div class="card-hd">
      <h2>Property-Wise Summary (<?= pr_h($periodTitle) ?>)</h2>
      <span class="muted" style="font-size:12px"><?= $gt['total_rows'] ?> total rows (<?= $gt['confirmed'] ?> confirmed, <?= $gt['blocked'] ?> blocked, <?= $gt['cancelled'] ?> cancelled)</span>
    </div>
    <div class="tbl">
      <table>
        <thead>
          <tr>
            <th>Property</th>
            <th class="num">Conf.</th>
            <th class="num">Blk</th>
            <th class="num">Can</th>
            <th class="num">Nights</th>
            <th class="num">Room Amount</th>
            <th class="num">Food Charges</th>
            <th class="num">Total Billed</th>
            <th class="num">Share</th>
            <th class="num">Collected</th>
            <th class="num">Balance</th>
            <th class="num">GST Bills*</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($regularRoomIds as $rid):
              $r = $rooms[$rid];
              $tot = $r['room_amt'] + $r['food_amt'];
              $col = $r['room_paid'] + $r['food_paid'];
              $bal = $tot - $col;
              $pct = $totalBilled > 0 ? ($tot * 100 / $totalBilled) : 0;
              $rowCls = $tot === 0 ? 'zero-row' : '';
          ?>
          <tr class="<?= $rowCls ?>">
            <td><strong><?= pr_h($r['room_name']) ?></strong><br><span class="muted" style="font-size:11px"><?= pr_h($rid) ?></span></td>
            <td class="num"><?= $r['confirmed'] ?></td>
            <td class="num"><?= $r['blocked'] ?></td>
            <td class="num"><?= $r['cancelled'] ?></td>
            <td class="num"><?= $r['nights'] ?></td>
            <td class="num"><?= fmtPaise($r['room_amt']) ?></td>
            <td class="num"><?= fmtPaise($r['food_amt']) ?></td>
            <td class="num"><strong><?= fmtPaise($tot) ?></strong></td>
            <td class="num"><?= number_format($pct, 1) ?>%<span class="bar-wrap"><span class="bar" style="width:<?= min(100, round($pct)) ?>%"></span></span></td>
            <td class="num"><?= fmtPaise($col) ?></td>
            <td class="num <?= $bal > 0 ? 'neg' : '' ?>"><?= fmtPaise($bal) ?></td>
            <td class="num"><?= $r['bill_issued_cnt'] > 0 ? $r['bill_issued_cnt'] . ' (' . fmtPaise($r['bill_issued_amt']) . ')' : '—' ?></td>
          </tr>
          <?php endforeach; ?>
          <?php foreach ($extraBillRoomIds as $rid):
              $r = $rooms[$rid];
          ?>
          <tr>
            <td><strong><?= pr_h($r['room_name']) ?></strong></td>
            <td class="num">—</td><td class="num">—</td><td class="num">—</td><td class="num">—</td>
            <td class="num">—</td><td class="num">—</td><td class="num">—</td><td class="num">—</td>
            <td class="num">—</td><td class="num">—</td>
            <td class="num"><?= $r['bill_issued_cnt'] ?> (<?= fmtPaise($r['bill_issued_amt']) ?>)</td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <td>TOTAL</td>
            <td class="num"><?= $gt['confirmed'] ?></td>
            <td class="num"><?= $gt['blocked'] ?></td>
            <td class="num"><?= $gt['cancelled'] ?></td>
            <td class="num"><?= $gt['nights'] ?></td>
            <td class="num"><?= fmtPaise($gt['room_amt']) ?></td>
            <td class="num"><?= fmtPaise($gt['food_amt']) ?></td>
            <td class="num"><?= fmtPaise($totalBilled) ?></td>
            <td class="num">100.0%</td>
            <td class="num"><?= fmtPaise($totalCollected) ?></td>
            <td class="num"><?= fmtPaise($netBalance) ?></td>
            <td class="num"><?= $gt['bill_issued_cnt'] ?> (<?= fmtPaise($gt['bill_issued_amt']) ?>)</td>
          </tr>
        </tfoot>
      </table>
    </div>
    <p class="note">*GST Bills include all issued invoices dated within <?= pr_h($rangeStart) ?> to <?= pr_h($rangeEnd) ?> (linked by booking ID or mapped by room name for unlinked bills). Cancelled bills (<?= $gt['bill_cancelled_cnt'] ?>, <?= fmtPaise($gt['bill_cancelled_amt']) ?>) are excluded from totals. Food charges include only non-voided items linked to confirmed non-blocked bookings.</p>
  </div>

  <div class="grid-2">
    <div class="card" id="sources">
      <h2>Source-Wise Summary</h2>
      <div class="tbl">
        <table>
          <thead><tr><th>Source</th><th class="num">Bkgs</th><th class="num">Nights</th><th class="num">Room</th><th class="num">Food</th><th class="num">Total Billed</th><th class="num">Room Paid</th></tr></thead>
          <tbody>
            <?php foreach ($bySource as $src => $s): $st = $s['room_amt'] + $s['food_amt']; ?>
            <tr>
              <td><span class="badge"><?= pr_h($src) ?></span></td>
              <td class="num"><?= $s['cnt'] ?></td>
              <td class="num"><?= $s['nights'] ?></td>
              <td class="num"><?= fmtPaise($s['room_amt']) ?></td>
              <td class="num"><?= fmtPaise($s['food_amt']) ?></td>
              <td class="num"><strong><?= fmtPaise($st) ?></strong></td>
              <td class="num"><?= fmtPaise($s['room_paid']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card" id="months">
      <h2>Month-Wise Summary (by Check-in)</h2>
      <div class="tbl">
        <table>
          <thead><tr><th>Month</th><th class="num">Bkgs</th><th class="num">Nights</th><th class="num">Room</th><th class="num">Food</th><th class="num">Total Billed</th><th class="num">Trend</th></tr></thead>
          <tbody>
            <?php foreach ($byMonth as $ym => $m): $mt = $m['room_amt'] + $m['food_amt']; $w = $maxMonthBilled > 0 ? round($mt * 100 / $maxMonthBilled) : 0; ?>
            <tr>
              <td><?= pr_h(date('M Y', strtotime($ym . '-01'))) ?></td>
              <td class="num"><?= $m['cnt'] ?></td>
              <td class="num"><?= $m['nights'] ?></td>
              <td class="num"><?= fmtPaise($m['room_amt']) ?></td>
              <td class="num"><?= fmtPaise($m['food_amt']) ?></td>
              <td class="num"><strong><?= fmtPaise($mt) ?></strong></td>
              <td class="num"><span class="bar-wrap"><span class="bar" style="width:<?= $w ?>%"></span></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php if ($overpaidRows || $cancelledRows || $badDateRows || $zeroAmtRows || $orphanCharges || $orphanPayments): ?>
  <div class="card warn-card" id="notes">
    <h2>Data Quality Notes &amp; Anomalies</h2>
    <ul>
      <?php if ($overpaidRows): ?>
        <li><strong>Overpaid rows (<code>amount_paid &gt; amount</code>):</strong>
          <?php echo implode('; ', array_map(fn($b) => '#' . (int)$b['id'] . ' ' . pr_h($roomLabels[$b['room_id']] ?? $b['room_id']) . ' (' . pr_h($b['guest_name']) . ', ' . pr_h($b['check_in']) . '): ' . fmtPaise($b['_amt_p']) . ' vs paid ' . fmtPaise($b['_paid_p']), $overpaidRows)); ?>
        </li>
      <?php endif; ?>
      <?php if ($cancelledRows): ?>
        <li><strong>Cancelled bookings (excluded from confirmed totals):</strong>
          <?php echo implode('; ', array_map(fn($b) => '#' . (int)$b['id'] . ' ' . pr_h($roomLabels[$b['room_id']] ?? $b['room_id']) . ' (' . pr_h($b['guest_name']) . ', ' . pr_h($b['check_in']) . '→' . pr_h($b['check_out']) . '): ' . fmtPaise($b['_amt_p']), $cancelledRows)); ?>
        </li>
      <?php endif; ?>
      <?php if ($badDateRows): ?>
        <li><strong>Invalid / same-day date rows (excluded from night count; amounts still included):</strong>
          <?php echo implode('; ', array_map(fn($b) => '#' . (int)$b['id'] . ' ' . pr_h($b['room_id']) . ' (' . pr_h($b['guest_name']) . ', ' . pr_h($b['check_in']) . '→' . pr_h($b['check_out']) . ')', $badDateRows)); ?>
        </li>
      <?php endif; ?>
      <?php if ($zeroAmtRows): ?>
        <li><strong>Confirmed non-blocked rows with ₹0.00 amount (<?= count($zeroAmtRows) ?>):</strong>
          <?php echo implode(', ', array_map(fn($b) => '#' . (int)$b['id'] . ' (' . pr_h($b['guest_name']) . ', ' . pr_h($b['room_id']) . ')', $zeroAmtRows)); ?>
        </li>
      <?php endif; ?>
      <?php if ($orphanPayments || $orphanCharges): ?>
        <li><strong>Leftover rows for deleted bookings (excluded above):</strong>
          <?php
            $parts = [];
            foreach ($orphanPayments as $o) $parts[] = 'payment #' . $o['booking_id'] . ' (' . fmtPaise($o['tot']) . ')';
            foreach ($orphanCharges as $o) $parts[] = 'charge #' . $o['booking_id'] . ' (' . fmtPaise($o['tot']) . ')';
            echo pr_h(implode(', ', $parts));
          ?>
        </li>
      <?php endif; ?>
    </ul>
  </div>
  <?php endif; ?>

  <div class="card" id="bills">
    <div class="card-hd">
      <h2>GST Invoices (<?= count($bills) ?> bills in <?= pr_h($periodTitle) ?>)</h2>
      <span class="muted" style="font-size:12px"><?= $gt['bill_issued_cnt'] ?> issued (<?= fmtPaise($gt['bill_issued_amt']) ?>) · <?= $gt['bill_cancelled_cnt'] ?> cancelled</span>
    </div>
    <div class="tbl">
      <table>
        <thead><tr><th>Invoice No</th><th>Date</th><th>Guest</th><th>Room (Bill)</th><th>Booking</th><th class="num">Total</th><th class="num">Paid in Bill</th><th>Tax</th><th>Status</th></tr></thead>
        <tbody>
          <?php if (!$bills): ?>
            <tr><td colspan="9" class="muted" style="text-align:center;padding:18px">No GST bills dated in this period.</td></tr>
          <?php else: foreach ($bills as $bl): ?>
            <tr class="<?= $bl['status'] === 'cancelled' ? 'cancelled' : '' ?>">
              <td><a class="inv-link" href="bill.php?id=<?= $bl['id'] ?>" target="_blank"><?= pr_h($bl['invoice_no']) ?></a></td>
              <td><?= pr_h($bl['invoice_date']) ?></td>
              <td><?= pr_h($bl['guest_name']) ?></td>
              <td><?= pr_h($bl['bill_room_name'] ?: $bl['mapped_room_id']) ?></td>
              <td><?= $bl['booking_id'] ? '#' . $bl['booking_id'] : '<span class="muted">unlinked</span>' ?></td>
              <td class="num"><?= fmtPaise($bl['total_paise']) ?></td>
              <td class="num"><?= fmtPaise($bl['paid_paise']) ?></td>
              <td><?= $bl['igst'] ? 'IGST' : 'CGST+SGST' ?></td>
              <td><span class="badge <?= $bl['status'] === 'issued' ? 'ok' : 'err' ?>"><?= pr_h($bl['status']) ?></span></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card" id="details">
    <div class="card-hd">
      <h2>Detailed Bookings by Property</h2>
      <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
        <input type="search" id="bkgSearch" placeholder="Search guest, ID, source, room…">
        <button class="btn btn-sm" type="button" onclick="toggleAllProps(true)">Expand all</button>
        <button class="btn btn-sm" type="button" onclick="toggleAllProps(false)">Collapse all</button>
      </div>
    </div>

    <?php foreach ($regularRoomIds as $rid):
        $r = $rooms[$rid];
        $tot = $r['room_amt'] + $r['food_amt'];
        $col = $r['room_paid'] + $r['food_paid'];
    ?>
    <details class="prop" data-room="<?= pr_h($rid) ?>">
      <summary>
        <span class="p-name"><?= pr_h($r['room_name']) ?></span>
        <span class="p-meta"><?= $r['confirmed'] ?> conf. · <?= $r['nights'] ?> nights</span>
        <span class="p-meta">Billed: <strong><?= fmtPaise($tot) ?></strong></span>
        <span class="p-meta">Paid: <?= fmtPaise($col) ?></span>
        <?php if ($tot - $col > 0): ?><span class="p-meta neg">Bal: <?= fmtPaise($tot - $col) ?></span><?php endif; ?>
      </summary>
      <div class="p-body">
        <?php if ($r['sources']): ?>
        <div class="src-chips">
          <?php uasort($r['sources'], fn($a, $b) => $b['tot'] <=> $a['tot']); foreach ($r['sources'] as $s => $sv): ?>
            <span class="src-chip"><strong><?= pr_h($s) ?></strong>: <?= $sv['cnt'] ?> (<?= fmtPaise($sv['tot']) ?>)</span>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="tbl">
          <table>
            <thead>
              <tr>
                <th>ID</th><th>No.</th><th>Check-in</th><th>Check-out</th><th class="num">Nts</th>
                <th>Guest</th><th>Source</th><th>Status</th>
                <th class="num">Room Amt</th><th class="num">Food</th><th class="num">Total</th>
                <th class="num">Room Paid</th><th>Method</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($r['rows'] as $b):
                  $bt = $b['_amt_p'] + $b['_food_p'];
                  $cls = $b['status'] === 'cancelled' ? 'cancelled' : ($b['source'] === 'blocked' ? 'blocked' : '');
              ?>
              <tr class="bkg-row <?= $cls ?>">
                <td>#<?= (int)$b['id'] ?></td>
                <td><?= pr_h($b['booking_no'] ?: '—') ?></td>
                <td><?= pr_h($b['check_in']) ?></td>
                <td><?= pr_h($b['check_out']) ?></td>
                <td class="num"><?= $b['_nights'] !== null ? $b['_nights'] : '—' ?></td>
                <td><?= pr_h($b['guest_name']) ?></td>
                <td><span class="badge"><?= pr_h($b['source']) ?></span></td>
                <td><?= pr_h($b['status'] . '/' . ($b['stay_status'] ?? '')) ?></td>
                <td class="num"><?= fmtPaise($b['_amt_p']) ?></td>
                <td class="num"><?= $b['_food_p'] > 0 ? fmtPaise($b['_food_p']) : '—' ?></td>
                <td class="num"><strong><?= fmtPaise($bt) ?></strong></td>
                <td class="num"><?= fmtPaise($b['_paid_p']) ?></td>
                <td><?= pr_h($b['payment_method'] ?: '—') ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </details>
    <?php endforeach; ?>
  </div>
</div>

<script>
function toggleAllProps(open) {
  document.querySelectorAll('details.prop').forEach(d => { d.open = open; });
}
const searchInput = document.getElementById('bkgSearch');
if (searchInput) {
  searchInput.addEventListener('input', () => {
    const q = searchInput.value.trim().toLowerCase();
    document.querySelectorAll('details.prop').forEach(d => {
      const rows = d.querySelectorAll('tr.bkg-row');
      let visible = 0;
      rows.forEach(tr => {
        const hit = !q || tr.textContent.toLowerCase().includes(q) || (d.dataset.room || '').includes(q);
        tr.style.display = hit ? '' : 'none';
        if (hit) visible++;
      });
      if (q) {
        d.style.display = visible > 0 ? '' : 'none';
        d.open = visible > 0;
      } else {
        d.style.display = '';
      }
    });
  });
}
</script>
</body>
</html>
