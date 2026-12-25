<?php
// Week board: every physical room against seven nights (Week) or thirty (Month, scrolling sideways with
// the room names pinned, the same timeline as the preview). Replaces the legacy "Week at a Glance" strip,
// which listed check-ins only and scrolled sideways on phones. Reads $confirmed exactly as admin.php
// builds it (bookings, imported iCal blocks and package-derived rooms). Writes nothing.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !isset($confirmed)) exit;
$kwMonth = ($calView ?? '') === 'month';
$kwSpan = $kwMonth ? 30 : 7;
$kwStart = validYmd((string)($_GET['ws'] ?? '')) ? $_GET['ws'] : date('Y-m-d');
$kwDay = fn(int $n) => date('Y-m-d', strtotime($kwStart.' '.sprintf('%+d days', $n)));
$kwDays = array_map($kwDay, range(0, $kwSpan - 1));
$kwEnd = $kwDay($kwSpan);
$kwToday = date('Y-m-d');
$kwUnits = array_values(array_filter(array_keys(ROOM_IDS), fn($r) => !isset(INVENTORY_COMPONENTS[$r]) && $r !== GROUP_INVENTORY_ID));
$kwOta = ['airbnb', 'booking', 'booking.com', 'bookingcom', 'agoda', 'makemytrip', 'goibibo', 'mmt'];
$kwRows = []; $kwFree = array_fill_keys($kwDays, 0);
foreach ($kwUnits as $rid) {
    $items = array_values(array_filter($confirmed, fn($b) => ($b['room_id'] ?? '') === $rid
        && validYmd((string)$b['check_in']) && validYmd((string)$b['check_out'])
        && $b['check_in'] < $kwEnd && $b['check_out'] > $kwStart));
    usort($items, fn($a, $b) => strcmp($a['check_in'], $b['check_in']));
    foreach ($kwDays as $d) {
        $taken = false;
        foreach ($items as $b) if ($b['check_in'] <= $d && $d < $b['check_out']) { $taken = true; break; }
        if (!$taken) $kwFree[$d]++;
    }
    $kwRows[$rid] = $items;
}
$kwLink = fn(string $ws) => 'admin.php?section=calendar&view='.($kwMonth ? 'month' : 'week').'&ws='.$ws;
$kwCanBook = userCan('bookings.edit');
?>
<section class="kbWeek<?= $kwMonth ? ' kbMonth' : '' ?>" aria-labelledby="kbWeekTitle" style="--n:<?= $kwSpan ?>">
<div class="kbWeekNav">
<h2 id="kbWeekTitle"><?= kbText(date('j M', strtotime($kwStart))) ?> – <?= kbText(date('j M Y', strtotime($kwDay($kwSpan - 1)))) ?></h2>
<a class="kbWeekStep" aria-label="Earlier dates" href="<?= kbText($kwLink($kwDay(-$kwSpan))) ?>">‹</a>
<a class="kbWeekStep" aria-label="Later dates" href="<?= kbText($kwLink($kwDay($kwSpan))) ?>">›</a>
<?php if ($kwStart !== $kwToday): ?><a class="kbWeekToday" href="<?= kbText($kwLink($kwToday)) ?>">Today</a><?php endif ?>
<?php if ($kwMonth): ?><a class="kbMonthClassic" href="admin.php?section=calendar&amp;view=legacy-month">Classic month grid</a><?php endif ?>
<label class="kbWeekJump">Go to<input type="date" value="<?= kbText($kwStart) ?>" aria-label="Week starting" data-kb-week></label>
</div>
<div class="kbWeekScroll"><div class="kbWeekGrid" role="table" aria-describedby="kbWeekKey">
<div class="kbWeekRow kbWeekHead" role="row"><span role="columnheader">Room</span>
<?php foreach ($kwDays as $d): ?><span role="columnheader" class="<?= $d === $kwToday ? 'kbIsToday' : '' ?>"><small><?= date('D', strtotime($d)) ?></small><b><?= date('j', strtotime($d)) ?></b><i><?= $kwFree[$d] ?> free</i></span><?php endforeach ?>
</div>
<?php foreach ($kwRows as $rid => $items): ?>
<div class="kbWeekRow" role="row"><span class="kbWeekRoom" role="rowheader"><?= kbText(roomShort($rid)) ?></span>
<?php foreach ($kwDays as $i => $d):
    $taken = false;
    foreach ($items as $b) if ($b['check_in'] <= $d && $d < $b['check_out']) { $taken = true; break; }
    if ($taken) continue;
    if ($kwCanBook && $d >= $kwToday): ?>
<a class="kbWeekFree" role="cell" style="grid-column:<?= $i + 2 ?>" href="admin.php?section=bookings&amp;quick=new&amp;unit=<?= kbText(urlencode($rid)) ?>&amp;date=<?= $d ?>" aria-label="Book <?= kbText(roomShort($rid)) ?> on <?= date('j M', strtotime($d)) ?>">＋</a>
<?php else: ?><span class="kbWeekFree" role="cell" style="grid-column:<?= $i + 2 ?>"></span><?php endif;
endforeach;
foreach ($items as $n => $b):
    $from = max(0, (int)round((strtotime($b['check_in']) - strtotime($kwStart)) / 86400));
    $to = min($kwSpan, (int)round((strtotime($b['check_out']) - strtotime($kwStart)) / 86400));
    $blocked = ($b['source'] ?? '') === 'blocked' || !empty($b['is_external_block']) || !empty($b['is_group_threshold']);
    $tone = $blocked ? 'kbToneBlock' : (($b['stay_status'] ?? '') === 'checked_in' ? 'kbToneHouse'
        : (in_array(strtolower((string)($b['source'] ?? '')), $kwOta, true) || !empty($b['is_sync_imported']) ? 'kbToneOta' : 'kbToneStay'));
    $clash = false;
    foreach ($items as $m => $o) if ($m !== $n && $o['check_in'] < $b['check_out'] && $b['check_in'] < $o['check_out']) $clash = true;
    $label = $blocked && empty($b['is_external_block']) ? 'Blocked' : ($b['guest_name'] ?: 'Guest');
    $via = !empty($b['is_derived_inventory']) && isset(ROOM_IDS[$b['inventory_origin_room_id'] ?? '']) ? ' · via '.roomShort($b['inventory_origin_room_id']) : '';
    $title = $label.$via.' · '.date('j M', strtotime($b['check_in'])).' – '.date('j M', strtotime($b['check_out'])).($clash ? ' · overlaps another booking' : '');
?>
<button type="button" role="cell" class="kbWeekBar <?= $tone ?><?= $via ? ' kbDerived' : '' ?><?= $clash ? ' kbClash' : '' ?><?= $b['check_in'] < $kwStart ? ' kbFromBefore' : '' ?><?= $b['check_out'] > $kwEnd ? ' kbToAfter' : '' ?>"
 style="grid-column:<?= $from + 2 ?> / <?= $to + 2 ?>" title="<?= kbText($title) ?>" aria-label="<?= kbText($title) ?>"
 <?php if ((int)($b['id'] ?? 0) > 0): ?>onclick="showBookingModal(<?= bookingJson($b) ?>)"<?php else: ?>disabled<?php endif ?>><?= kbText($label) ?></button>
<?php endforeach ?>
</div>
<?php endforeach ?>
</div></div>
<p class="kbWeekKey" id="kbWeekKey"><span class="kbToneStay">Booked</span><span class="kbToneHouse">In house</span><span class="kbToneOta">Booking site</span><span class="kbToneBlock">Blocked</span><span>＋ Free night: tap to book</span></p>
</section>
