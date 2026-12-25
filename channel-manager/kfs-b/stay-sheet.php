<?php
// Reservation side sheet, shared by Reservations (reservations.php) and the Calendar (calendar.php).
// Every action opens or posts to the original pages and handlers.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in'])) exit;
if (!function_exists('krState')) {
function krState(array $b): string {
    if (($b['source'] ?? '') === 'blocked') return 'Blocked';
    if (($b['status'] ?? '') === 'cancelled') return 'Cancelled';
    return match (fdStayStatus($b)) {
        'checked_in' => 'In house', 'checked_out' => 'Checked out', 'no_show' => 'No-show', default => 'Confirmed',
    };
}
/** [total, paid, due] in rupees; nothing is due on blocks, cancellations and no-shows. */
function krMoney(array $b): array {
    $total = (float)($b['amount'] ?? 0); $paid = (float)($b['amount_paid'] ?? 0);
    $due = in_array(krState($b), ['Confirmed', 'In house', 'Checked out'], true) ? max(0, round($total - $paid, 2)) : 0;
    return [$total, $paid, $due];
}
function krSource(array $b): string { return krState($b) === 'Blocked' ? 'Staff' : sourceName((string)$b['source']); }
function krStayTemplate(array $b): void {
    $id = (int)$b['id']; $st = krState($b); [$total, $paid, $due] = krMoney($b); $r = ['total' => $total, 'paid' => $paid, 'due' => $due];
    $ref = formatBookingNumber($b); $src = krSource($b);
    $n = nights($b['check_in'], $b['check_out']);
    $nA = kfsGuestCount($b['adults'] ?? null, 1); $nC = kfsGuestCount($b['children'] ?? null);
    $krDay = fn(string $d) => date(substr($d, 0, 4) === date('Y') ? 'j M' : 'j M Y', strtotime($d));
    $krCanEdit = userCan('bookings.edit'); $krToday = date('Y-m-d');
?>
<template id="krStay<?= $id ?>">
<div class="krSheetTop"><h3><?= kbText($b['guest_name'] ?: 'Guest') ?></h3><?php if ($krCanEdit && $st !== 'Blocked'): ?><button type="button" class="krEdit" aria-label="Edit booking" title="Edit booking, change room or dates" onclick="openEditBookingModal(<?= bookingJson($b) ?>)">✎</button><?php endif ?></div>
<p class="krMeta"><?= kbText($ref) ?> · <?= kbText($st) ?> · <?= kbText($src) ?><?= !empty($b['booking_ref']) ? ' · '.kbText($b['booking_ref']) : '' ?></p>
<ul class="krFacts">
<li><i>▦</i><?= $krDay($b['check_in']) ?> – <?= $krDay($b['check_out']) ?> · <?= $n ?> night<?= $n === 1 ? '' : 's' ?></li>
<?php if ($st !== 'Blocked'): ?><li><i>◎</i><?= $nA === null ? 'Adults not recorded' : $nA.' adult'.($nA === 1 ? '' : 's') ?><?= $nC ? ' · '.$nC.' child'.($nC === 1 ? '' : 'ren') : '' ?></li><?php endif ?>
<li><i>⌂</i><?= kbText($b['room_name']) ?></li>
<?php if (!empty($b['guest_phone'])): ?><li><i>☏</i><a href="tel:<?= kbText(preg_replace('/[^\d+]/', '', $b['guest_phone'])) ?>"><?= kbText($b['guest_phone']) ?></a></li><?php endif ?>
<?php if (!empty($b['guest_email'])): ?><li><i>@</i><?= kbText($b['guest_email']) ?></li><?php endif ?>
</ul>
<?php if ($st !== 'Blocked'): ?>
<div class="krMoney"><div><h4><?= $r['due'] > 0 ? 'Balance due' : 'Balance' ?></h4><small>Agreed total · <?= fmt($r['total']) ?><?= $r['paid'] > 0 ? ' · Paid '.fmt($r['paid']) : '' ?></small></div><b><?= $r['due'] > 0 ? fmt($r['due']) : ($r['total'] > 0 ? 'Paid' : '—') ?></b></div>
<?php endif ?>
<div class="krActions">
<?php if ($st === 'Confirmed' && fdStayStatus($b) === 'expected' && $b['check_in'] === $krToday && userCan('frontdesk')): ?><a class="kbBtn kbPrimary" href="admin.php#kbIn<?= $id ?>">→ Check in</a><?php endif ?>
<?php if ($st !== 'Blocked'): ?>
<a class="kbBtn" href="booking-payments.php?id=<?= $id ?>">Record payment</a>
<a class="kbBtn" href="bill.php?new=1&amp;booking=<?= $id ?>" target="_blank">Bills / GST Invoice</a>
<?php endif ?>
</div>
<details class="krMore"><summary>Documents, WhatsApp &amp; more</summary>
<div class="krLinks">
<?php if ($st !== 'Blocked'): ?>
<a href="booking-pdf.php?id=<?= $id ?>" target="_blank">Booking PDF</a>
<?php $idCnt = fdGuestCount($id); ?><a href="booking-documents.php?id=<?= $id ?>"><?= $idCnt > 0 ? 'ID documents · '.$idCnt.' uploaded' : 'Upload ID / Aadhaar' ?></a>
<?php $waNum = ($b['whatsapp_number'] ?? '') ?: ($b['guest_phone'] ?? ''); if ($waNum): ?><a href="https://wa.me/<?= preg_replace('/\D/', '', $waNum) ?>" target="_blank" rel="noopener">Open WhatsApp chat</a><?php endif ?>
<a href="booking-whatsapp.php?id=<?= $id ?>">Send WhatsApp message</a>
<a href="booking-payments.php?id=<?= $id ?>">Payments, refunds &amp; history</a>
<?php endif ?>
<a href="#" onclick="showBookingModal(<?= bookingJson($b) ?>);return false">Full booking details</a>
</div>
<div class="krDanger">
<?php if ($b['status'] === 'confirmed'): ?>
<form method="POST" onsubmit="return confirm('Cancel booking #<?= $id ?> (<?= kbText(addslashes($b['guest_name'])) ?>)?')"><?= csrfField() ?><input type="hidden" name="action" value="cancel_booking"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="return_section" value="bookings"><button type="submit">Cancel reservation</button></form>
<?php endif ?>
<form method="POST" onsubmit="return confirm('Delete booking #<?= $id ?> (<?= kbText(addslashes($b['guest_name'])) ?>) permanently?')"><?= csrfField() ?><input type="hidden" name="action" value="delete_booking"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="return_section" value="bookings"><button type="submit" class="krDelete">Delete permanently</button></form>
</div>
</details>
</template>
<?php
}
function krSheetDialog(): void { ?>
<dialog id="krSheet" class="krSheet" aria-labelledby="krSheetTitle"><div class="kbSheetHead"><h2 id="krSheetTitle">Reservation</h2><button type="button" data-kr-close aria-label="Close">×</button></div><div class="krSheetBody"></div></dialog>
<?php }
}
