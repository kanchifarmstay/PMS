<?php
// Reservations (Option B design, as in the preview): summary, search, status filters and one row per
// stay. A row opens a side sheet with the stay's details and every action the legacy Bookings table
// had; those actions post to or open the same original handlers and pages. The legacy Bookings page
// (with its full "Log Direct Booking" form) stays reachable as section=bookings&bview=classic.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in'])) exit;

$krToday = date('Y-m-d');
require_once __DIR__ . '/stay-sheet.php';
$krRows = [];
foreach ($allBookings as $b) {
    $st = krState($b);
    [$total, $paid, $due] = krMoney($b);
    $krRows[] = ['b' => $b, 'state' => $st, 'total' => $total, 'paid' => $paid, 'due' => $due];
}
// Keep getAllBookings() order, newest check-in first.
$krStages = ['All', 'Confirmed', 'In house', 'Blocked', 'Checked out', 'No-show', 'Cancelled'];
$krCount = array_fill_keys($krStages, 0);
$krCount['All'] = count($krRows);
foreach ($krRows as $r) $krCount[$r['state']]++;
$krUpcoming = count(array_filter($krRows, fn($r) => $r['state'] === 'Confirmed' && $r['b']['check_in'] >= $krToday));
$krDue = array_sum(array_column($krRows, 'due'));
$krYear = date('Y');
$krDay = fn(string $d) => date(substr($d, 0, 4) === $krYear ? 'j M' : 'j M Y', strtotime($d));
$krCanEdit = userCan('bookings.edit');
?>
<section class="kbDesk krPage">
<div class="kbTitle"><h1>Reservations</h1>
<?php if ($krCanEdit): ?><div class="kbQuick"><a class="kbBtn kbPrimary" href="admin.php?section=bookings&amp;quick=new">＋ New booking</a><button type="button" class="kbBtn" data-kb-book="block">Block dates</button></div><?php endif ?></div>
<div class="krSummary"><span><b><?= $krCount['All'] ?></b>Reservations</span><span><b><?= $krCount['In house'] ?></b>In house</span><span><b><?= $krUpcoming ?></b>Upcoming</span><button type="button" class="krCollect" data-kr-stage="To collect" aria-pressed="false"><b><?= fmt($krDue) ?></b>To collect</button></div>
<div class="krBar"><input type="search" id="krSearch" aria-label="Search reservations" placeholder="Guest, room, phone or reference" autocomplete="off">
<div class="krFilters" role="group" aria-label="Status"><?php foreach ($krStages as $s) if ($s === 'All' || $krCount[$s]): ?><button type="button" data-kr-stage="<?= kbText($s) ?>" aria-pressed="<?= $s === 'All' ? 'true' : 'false' ?>"><?= kbText($s) ?><small><?= $krCount[$s] ?></small></button><?php endif ?></div>
<select id="krStage" aria-label="Status"><?php foreach ($krStages as $s) if ($s === 'All' || $krCount[$s]): ?><option value="<?= kbText($s) ?>"><?= kbText($s) ?> (<?= $krCount[$s] ?>)</option><?php endif ?></select></div>
<p class="krCount" aria-live="polite">Showing <b data-kr-shown><?= $krCount['All'] ?></b> of <?= $krCount['All'] ?> reservations, latest check-in first.</p>
<div class="krTable" role="table" aria-label="Reservations">
<div class="krRow krHead" role="row"><?php foreach (['Guest', 'Stay', 'Dates', 'Nights', 'Source', 'Status', 'Balance'] as $h): ?><span role="columnheader"><?= $h ?></span><?php endforeach ?><span></span></div>
<?php foreach ($krRows as $r):
    $b = $r['b']; $id = (int)$b['id']; $st = $r['state'];
    $ref = formatBookingNumber($b);
    $n = nights($b['check_in'], $b['check_out']);
    $nA = kfsGuestCount($b['adults'] ?? null, 1); $nC = kfsGuestCount($b['children'] ?? null);
    $guests = ($nA ?? 0) + ($nC ?? 0);
    $src = krSource($b);
    $balance = $st === 'Blocked' ? '—' : ($r['due'] > 0 ? fmt($r['due']) : ($r['total'] > 0 && in_array($st, ['Confirmed', 'In house', 'Checked out'], true) ? 'Paid' : '—'));
    $search = strtolower(implode(' ', [$ref, $b['guest_name'], $b['room_name'], $b['guest_phone'] ?? '', $b['guest_email'] ?? '', $b['booking_ref'] ?? '', $src]));
?>
<button type="button" class="krRow" role="row" data-kr-open="krStay<?= $id ?>" data-state="<?= kbText($st) ?>"<?= $r['due'] > 0 ? ' data-owed="1"' : '' ?> data-search="<?= kbText($search) ?>">
<span class="krGuest"><b><?= kbText($b['guest_name'] ?: ($st === 'Blocked' ? 'Blocked' : 'Guest')) ?></b><small><?= kbText($ref) ?></small></span>
<span class="krStay"><?= kbText($b['room_name']) ?></span>
<span class="krDates"><?= $krDay($b['check_in']) ?> – <?= $krDay($b['check_out']) ?></span>
<span class="krNights"><?= $n ?><?= $guests ? ' · '.$guests.' guest'.($guests === 1 ? '' : 's') : '' ?></span>
<span class="krSource"><?= kbText($src) ?></span>
<span class="krState"><i data-state="<?= kbText($st) ?>"><?= kbText($st) ?></i><?php if ($r['due'] > 0): ?><small class="krMobDue"><?= fmt($r['due']) ?> due</small><?php endif ?></span>
<span class="krDue<?= $r['due'] > 0 ? ' krOwed' : '' ?>"><?= $balance ?></span><span class="krChev" aria-hidden="true">›</span>
</button>
<?php krStayTemplate($b); ?>
<?php endforeach ?>
<p class="krEmpty" hidden>No results. Try another name, room or reference.</p>
<?php if (!$krRows): ?><p class="krEmpty">No reservations yet.</p><?php endif ?>
</div>
</section>
<?php krSheetDialog(); ?>
