<?php
// Calendar (Option B design, as in the preview): every physical room against 7, 14 or 30 nights, or
// "By day", one day room by room. Reads $confirmed exactly as admin.php builds it (bookings, imported
// iCal blocks and package-derived rooms) and writes nothing. A bar opens the reservation side sheet;
// a free night opens the New booking sheet. The legacy Day, Week, Month and Year screens stay
// reachable as view=day, legacy-week, legacy-month and year.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !isset($confirmed)) exit;
require_once __DIR__ . '/stay-sheet.php';

$kvToday = date('Y-m-d');
$kvAdd = fn(string $d, int $n) => date('Y-m-d', strtotime($d.' '.sprintf('%+d days', $n)));
$kvView = in_array($calView ?? '', ['byday', 'month'], true) ? $calView : 'week';
$kvSpan = $kvView === 'month' ? 30 : ($kvView === 'byday' ? 7 : (in_array((int)($_GET['span'] ?? 7), [7, 14, 30], true) ? (int)($_GET['span'] ?? 7) : 7));
if ($kvView === 'week' && $kvSpan === 30) $kvView = 'month';
$kvStart = validYmd((string)($_GET['ws'] ?? '')) ? (string)$_GET['ws'] : $kvAdd($kvToday, -1);
$kvDay = validYmd((string)($_GET['d'] ?? '')) ? (string)$_GET['d'] : ($kvStart <= $kvToday && $kvToday < $kvAdd($kvStart, $kvSpan) ? $kvToday : $kvStart);
if ($kvDay < $kvStart || $kvDay >= $kvAdd($kvStart, $kvSpan)) $kvDay = $kvStart;
$kvFilter = ($_GET['filter'] ?? '') === 'available' ? 'available' : '';
$kvDays = array_map(fn($i) => $kvAdd($kvStart, $i), range(0, $kvSpan - 1));
$kvEnd = $kvAdd($kvStart, $kvSpan);
$kvUnits = array_values(array_filter(array_keys(ROOM_IDS), fn($r) => !isset(INVENTORY_COMPONENTS[$r]) && $r !== GROUP_INVENTORY_ID));
$kvOta = ['airbnb', 'booking', 'booking.com', 'bookingcom', 'agoda', 'makemytrip', 'goibibo', 'mmt'];
$kvById = [];
foreach ($allBookings as $b) $kvById[(int)$b['id']] = $b;
$kvOn = fn(array $b, string $d) => $b['check_in'] <= $d && $d < $b['check_out'];
$kvRooms = []; $kvFree = array_fill_keys($kvDays, 0);
foreach ($kvUnits as $rid) {
    $items = array_values(array_filter($confirmed, fn($b) => ($b['room_id'] ?? '') === $rid
        && validYmd((string)$b['check_in']) && validYmd((string)$b['check_out'])
        && $b['check_in'] < $kvEnd && $b['check_out'] > $kvStart));
    usort($items, fn($a, $b) => strcmp($a['check_in'], $b['check_in']));
    foreach ($kvDays as $d) if (!array_filter($items, fn($b) => $kvOn($b, $d))) $kvFree[$d]++;
    $kvRooms[$rid] = $items;
}
$kvShown = $kvFilter ? array_filter($kvRooms, fn($items) => !array_filter($items, fn($b) => $kvOn($b, $kvDay))) : $kvRooms;
$kvTone = function (array $b) use ($kvOta): string {
    if (($b['source'] ?? '') === 'blocked' || !empty($b['is_external_block']) || !empty($b['is_group_threshold'])) return 'blocked';
    $s = fdStayStatus($b);
    if ($s === 'checked_in') return 'house';
    if (in_array($s, ['checked_out', 'no_show'], true)) return 'past';
    return in_array(strtolower((string)($b['source'] ?? '')), $kvOta, true) || !empty($b['is_sync_imported']) ? 'ota' : 'confirmed';
};
$kvLabel = fn(array $b) => $kvTone($b) === 'blocked' ? (trim((string)($b['guest_name'] ?? '')) ?: (!empty($b['is_external_block']) ? 'Booking site' : 'Blocked')) : ($b['guest_name'] ?: 'Guest');
$kvUrl = function (array $set = []) use ($kvView, $kvSpan, $kvStart, $kvDay, $kvFilter): string {
    $q = array_merge(['section' => 'calendar', 'view' => $kvView, 'span' => $kvView === 'week' && $kvSpan !== 7 ? $kvSpan : null,
        'ws' => $kvStart, 'd' => $kvDay, 'filter' => $kvFilter ?: null], $set);
    return 'admin.php?'.http_build_query(array_filter($q, fn($v) => $v !== null && $v !== ''));
};
$kvCanBook = userCan('bookings.edit');
$kvBook = fn(string $rid, string $d) => 'admin.php?section=bookings&quick=new&unit='.urlencode($rid).'&date='.$d;
$kvSheets = [];
$kvRoomName = fn(string $rid) => (string)(ROOM_IDS[$rid] ?? $rid);
$kvIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 4v16M2 8h18a2 2 0 0 1 2 2v10M2 17h20M6 8v9"/></svg>';
$kvLock = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';
$kvMonth = date('F Y', strtotime($kvView === 'byday' ? $kvDay : $kvStart));
$kvStep = $kvSpan;
?>
<section class="kbDesk kvPage">
<div class="kbTitle"><h1>Calendar</h1>
<?php if ($kvCanBook): ?><div class="kbQuick"><a class="kbBtn kbPrimary" href="admin.php?section=bookings&amp;quick=new">＋ New booking</a><button type="button" class="kbBtn" data-kb-book="block">Block dates</button></div><?php endif ?></div>
<div class="kvTools">
<label class="kvMonth"><?= kbText($kvMonth) ?><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg><input type="date" aria-label="Jump to date" value="<?= kbText($kvDay) ?>" data-kv-jump="<?= kbText($kvUrl(['ws' => 'WS', 'd' => 'WS'])) ?>"></label>
<div class="kvPager"><a aria-label="Previous dates" href="<?= kbText($kvUrl(['ws' => $kvAdd($kvStart, -$kvStep), 'd' => $kvAdd($kvDay, -$kvStep)])) ?>">‹</a><a aria-label="Next dates" href="<?= kbText($kvUrl(['ws' => $kvAdd($kvStart, $kvStep), 'd' => $kvAdd($kvDay, $kvStep)])) ?>">›</a></div>
<a class="kvBtn" href="<?= kbText($kvUrl(['ws' => $kvAdd($kvToday, -1), 'd' => $kvToday])) ?>">Today</a>
<span class="kvPush"></span>
<a class="kvBtn kvWide" href="<?= kbText($kvUrl(['view' => $kvView === 'byday' ? 'week' : 'byday', 'span' => null])) ?>"><?= $kvView === 'byday' ? '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>Timeline' : '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18"/></svg>By day' ?></a>
<?php if ($kvView !== 'byday'): ?><select class="kvWide" aria-label="Days shown" data-kv-go><?php foreach ([7, 14, 30] as $n): ?><option value="<?= kbText($kvUrl(['view' => $n === 30 ? 'month' : 'week', 'span' => $n === 14 ? 14 : null])) ?>"<?= $kvSpan === $n ? ' selected' : '' ?>><?= $n ?> days</option><?php endforeach ?></select><?php endif ?>
<label class="kvBtn kvFilter kvWide"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M3 6h18M7 12h10M10 18h4"/></svg><?= $kvFilter ? 'Free '.date('j M', strtotime($kvDay)) : 'Filters' ?><select aria-label="Filter rooms" data-kv-go><option value="<?= kbText($kvUrl(['filter' => null])) ?>">All rooms</option><option value="<?= kbText($kvUrl(['filter' => 'available'])) ?>"<?= $kvFilter ? ' selected' : '' ?>>Available on <?= date('j M', strtotime($kvDay)) ?></option></select></label>
</div>
<div class="kvSeg" role="tablist" aria-label="Calendar view"><?php foreach (['byday' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $v => $t): ?><a role="tab" aria-selected="<?= ($kvView === $v && ($v !== 'week' || $kvSpan === 7)) ? 'true' : 'false' ?>" href="<?= kbText($kvUrl(['view' => $v, 'span' => null])) ?>"><?= $t ?></a><?php endforeach ?></div>
<?php if ($kvView === 'byday'): ?>
<div class="kvStrip"><?php foreach ($kvDays as $d): ?><a href="<?= kbText($kvUrl(['d' => $d])) ?>" aria-pressed="<?= $d === $kvDay ? 'true' : 'false' ?>"><?= date('D', strtotime($d)) ?><b><?= date('j', strtotime($d)) ?></b><small><?= $kvFree[$d] ?> free</small></a><?php endforeach ?></div>
<div class="kvDayTitle"><h3><?= date('l j M', strtotime($kvDay)) ?></h3><a class="kvBtn" href="<?= kbText($kvUrl(['filter' => $kvFilter ? null : 'available'])) ?>"><?= $kvFilter ? 'Show all' : 'Available only' ?></a></div>
<?php foreach ($kvShown as $rid => $items):
    $b = null; foreach ($items as $x) if ($kvOn($x, $kvDay)) { $b = $x; break; }
    $id = $b ? (int)($b['id'] ?? 0) : 0; $full = $kvById[$id] ?? null;
    if ($full) $kvSheets[$id] = $full;
    $tone = $b ? $kvTone($b) : '';
    $href = !$b ? ($kvCanBook && $kvDay >= $kvToday ? $kvBook($rid, $kvDay) : null) : null;
?>
<<?= $full ? 'button type="button" data-kr-open="krStay'.$id.'"' : ($href ? 'a href="'.kbText($href).'"' : 'div') ?> class="kvDaily">
<span class="kvDailyRoom"><?php if (is_file(__DIR__.'/'.basename($rid).'.webp')): ?><img alt="" src="kfs-b/<?= kbText(rawurlencode($rid)) ?>.webp"><?php endif ?><?= kbText($kvRoomName($rid)) ?></span>
<?php if ($b): [, , $due] = $full ? krMoney($full) : [0, 0, 0]; $st = $full ? krState($full) : 'Blocked'; ?>
<span class="kvEvent <?= $tone ?>"><b><?= kbText($kvLabel($b)) ?></b><small><?= kbText($tone === 'blocked' ? 'Blocked' : $st) ?> · to <?= date('j M', strtotime($b['check_out'])) ?></small></span>
<span class="kvDailySrc"><?= $full && $tone !== 'blocked' ? kbText(krSource($full)) : '' ?></span>
<span class="kvDailyDue"><?= $full && $tone !== 'blocked' ? ($due > 0 ? fmt($due).' due' : 'Paid') : '' ?></span>
<span class="kvDailyGo"><?= $full ? 'View' : '' ?></span>
<?php else: ?>
<span class="kvAvail">＋ Available</span><span class="kvDailySrc"></span><span class="kvDailyDue"></span><span class="kvDailyGo"><?= $href ? 'Book' : '' ?></span>
<?php endif ?>
</<?= $full ? 'button' : ($href ? 'a' : 'div') ?>>
<?php endforeach ?>
<?php else: ?>
<div class="kvScroll"><div class="kvGrid<?= $kvSpan === 7 ? ' kvFit' : '' ?>" style="--n:<?= $kvSpan ?>" role="table" aria-label="Rooms by night">
<div class="kvRow kvHead" role="row"><strong role="columnheader">Rooms <small><?= count($kvShown) ?></small></strong><?php foreach ($kvDays as $d): ?><a role="columnheader" class="<?= $d === $kvToday ? 'kvToday' : '' ?>" href="<?= kbText($kvUrl(['view' => 'byday', 'span' => null, 'ws' => $kvSpan === 7 ? $kvStart : $kvAdd($d, -1), 'd' => $d])) ?>"><?= date('D', strtotime($d)) ?><b><?= date('j', strtotime($d)) ?></b></a><?php endforeach ?></div>
<?php foreach ($kvShown as $rid => $items): ?>
<div class="kvRow kvLane" role="row"><strong role="rowheader"><?= $kvIcon ?><?= kbText($kvRoomName($rid)) ?></strong>
<?php foreach ($kvDays as $i => $d):
    $cls = 'kvCell'.($d === $kvToday ? ' kvToday' : '');
    if (!array_filter($items, fn($b) => $kvOn($b, $d)) && $kvCanBook && $d >= $kvToday): ?><a class="<?= $cls ?>" style="grid-column:<?= $i + 2 ?>" href="<?= kbText($kvBook($rid, $d)) ?>" aria-label="Book <?= kbText($kvRoomName($rid)) ?> on <?= date('j M', strtotime($d)) ?>">＋</a><?php
    else: ?><span class="<?= $cls ?>" style="grid-column:<?= $i + 2 ?>"></span><?php endif;
endforeach;
foreach ($items as $n => $b):
    $from = max(0, (int)round((strtotime($b['check_in']) - strtotime($kvStart)) / 86400));
    $to = min($kvSpan, (int)round((strtotime($b['check_out']) - strtotime($kvStart)) / 86400));
    $tone = $kvTone($b); $id = (int)($b['id'] ?? 0); $full = $kvById[$id] ?? null;
    if ($full) $kvSheets[$id] = $full;
    $clash = false;
    foreach ($items as $m => $o) if ($m !== $n && $o['check_in'] < $b['check_out'] && $b['check_in'] < $o['check_out']) $clash = true;
    $via = !empty($b['is_derived_inventory']) && isset(ROOM_IDS[$b['inventory_origin_room_id'] ?? '']) ? ' · via '.$kvRoomName($b['inventory_origin_room_id']) : '';
    $title = $kvLabel($b).$via.' · '.date('j M', strtotime($b['check_in'])).' – '.date('j M', strtotime($b['check_out'])).($clash ? ' · overlaps another booking' : '');
?>
<button type="button" class="kvBar <?= $tone ?><?= $to - $from === 1 ? ' kvSingle' : '' ?>" style="grid-column:<?= $from + 2 ?> / <?= $to + 2 ?>" title="<?= kbText($title) ?>" aria-label="<?= kbText($title) ?>"<?= $full ? ' data-kr-open="krStay'.$id.'"' : ' disabled' ?>><?= $tone === 'blocked' ? $kvLock : '' ?><b><?= kbText($kvLabel($b)) ?></b><?= $clash ? '<i class="kvClash" title="Overlaps another booking">!</i>' : '' ?></button>
<?php endforeach ?>
</div>
<?php endforeach ?>
<div class="kvRow kvAvailRow" role="row"><strong role="rowheader">Available rooms</strong><?php foreach ($kvDays as $d): ?><a href="<?= kbText($kvUrl(['view' => 'byday', 'span' => null, 'ws' => $kvSpan === 7 ? $kvStart : $kvAdd($d, -1), 'd' => $d, 'filter' => 'available'])) ?>"><b><?= $kvFree[$d] ?></b></a><?php endforeach ?></div>
</div></div>
<div class="kvLegend"><span><i class="confirmed"></i>Confirmed</span><span><i class="house"></i>In house</span><span><i class="ota"></i>OTA booking</span><span><i class="blocked"></i>Blocked</span></div>
<?php endif ?>
<?php if (!$kvShown): ?><p class="krEmpty">No matching rooms. Try another date or clear the filter.</p><?php endif ?>
<?php foreach ($kvSheets as $b) krStayTemplate($b); krSheetDialog(); ?>
</section>
