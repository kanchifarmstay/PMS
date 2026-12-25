<?php
// Online payments (admin.php?section=online-payments): every website payment Razorpay captured. A
// payment that could not book a room (late, duplicate, wrong amount, room taken) waits at the top
// until a manager records the refund made in Razorpay or adds it to a booking (kfs-b/payments-action.php).
// No money moves from here: refunds are made in the Razorpay dashboard.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in'])) return;
if (!userCan('payments.add')) { echo '<p class="kbEmpty">Your role cannot see online payments.</p>'; return; }
require_once dirname(__DIR__).'/checkout-service.php';
kfsPaymentsTable();
$kpDb = getDB();
$kpOpen = kfsPaymentsNeedingAttention();
$kpCanFix = userCan('payments.refund');
$kpMoney = fn($paise) => '₹'.number_format($paise / 100, $paise % 100 ? 2 : 0);
$kpWhen = fn($utc) => ($t = strtotime((string)$utc.' UTC')) ? date('j M, g:i a', $t) : '';
$kpRoom = fn($id) => $id ? (ROOM_IDS[$id] ?? $id) : '';
$kpDays = fn($in, $out) => $in ? date('j M', strtotime($in)).' – '.date('j M', strtotime($out)) : '';
$kpPaid = $kpDb->query("SELECT op.*, b.guest_name, b.room_id, b.check_in, b.check_out FROM online_payments op
    JOIN bookings b ON b.id = op.booking_id WHERE op.outcome = 'booked' ORDER BY op.created_at DESC LIMIT 40")->fetchAll();
$kpDone = $kpDb->query("SELECT * FROM online_payments WHERE resolution <> '' ORDER BY resolved_at DESC LIMIT 20")->fetchAll();
// Guests who started paying and stopped: their hold ran out with no payment. For a call back, if wanted.
$kpLeft = $kpDb->query("SELECT h.guest_name, h.guest_phone, h.room_id, h.check_in, h.check_out, h.amount, h.created_at
    FROM booking_holds h JOIN payment_orders po ON po.hold_token = h.token
    WHERE po.status <> 'paid' AND h.expires_at <= datetime('now') AND h.created_at >= datetime('now','-7 days')
      AND NOT EXISTS (SELECT 1 FROM online_payments op WHERE op.order_id = po.order_id)
    ORDER BY h.created_at DESC LIMIT 30")->fetchAll();
$kpMonth = $kpDb->query("SELECT COUNT(*) n, COALESCE(SUM(amount_paise),0) s FROM online_payments
    WHERE outcome = 'booked' AND created_at >= datetime('now','start of month')")->fetch();
$kpMode = kfsCheckoutMode();
$kpRefunds = kfsRefundsDue();
?>
<section class="kbChannels kpPay">
<div class="kcHead"><div><h1>Online payments</h1>
<p>Payments guests made on the website through Razorpay<?= $kpMode === 'test' ? ' · <b>test mode, no real money</b>' : ($kpMode === 'off' ? ' · online payment is off' : '') ?>. Refunds are made in the Razorpay dashboard, then recorded here.</p></div></div>
<?php if (isset($_GET['kpok'])): ?><p class="kpFlash" role="status"><?= kbText(mb_substr((string)$_GET['kpok'], 0, 120)) ?></p><?php endif ?>
<?php if (isset($_GET['kperr'])): ?><p class="kcIssue kcIssueBad" role="alert"><?= kbText(mb_substr((string)$_GET['kperr'], 0, 160)) ?></p><?php endif ?>
<div class="kcStats">
<span><b><?= count($kpOpen) ?></b>Need attention</span>
<span><b><?= count($kpRefunds) ?></b>Refunds due</span>
<span><b><?= (int)$kpMonth['n'] ?></b>Booked online this month</span>
<span><b><?= $kpMoney((int)$kpMonth['s']) ?></b>Received this month</span>
<span><b><?= count($kpLeft) ?></b>Started, not paid (7 days)</span>
</div>

<h2 class="kpH">Need attention</h2>
<?php if (!$kpOpen): ?><p class="kbEmpty">Nothing to sort out. Every payment became a booking.</p><?php endif ?>
<?php foreach ($kpOpen as $p): $pid = (string)$p['payment_id']; ?>
<article class="kpCard">
<div class="kpTop"><strong><?= $kpMoney((int)$p['amount_paise']) ?><?= $p['currency'] !== 'INR' ? ' '.kbText($p['currency']) : '' ?></strong>
<span class="kcChip kcBad"><?= kbText(KFS_PAYMENT_PROBLEMS[$p['outcome']] ?? $p['outcome']) ?></span></div>
<p><?= kbText(trim(($p['guest_name'] ?? '') . ($p['guest_phone'] ? ' · '.$p['guest_phone'] : ''), ' ·')) ?: 'Guest unknown' ?>
<?= $p['room_id'] ? ' · '.kbText($kpRoom($p['room_id']).', '.$kpDays($p['check_in'], $p['check_out'])) : '' ?></p>
<p class="kpMeta">Paid <?= kbText($kpWhen($p['created_at'])) ?> · <?= kbText($pid) ?><?= $p['method'] ? ' · '.kbText($p['method']) : '' ?>
<?= $p['booking_id'] ? ' · <a href="booking-payments.php?id='.(int)$p['booking_id'].'">Booking #'.(int)$p['booking_id'].'</a>' : '' ?><br><?= kbText($p['detail']) ?></p>
<?php if ($kpCanFix): ?>
<div class="kpActs">
<form method="post" action="kfs-b/payments-action.php"><?= csrfField() ?><input type="hidden" name="payment" value="<?= kbText($pid) ?>">
<label>Refund reference<input name="ref" required placeholder="rfnd_…" pattern="rfnd_[A-Za-z0-9]{6,40}" autocomplete="off"></label>
<button class="kbBtn" name="action" value="refunded">Mark refunded</button></form>
<form method="post" action="kfs-b/payments-action.php"><?= csrfField() ?><input type="hidden" name="payment" value="<?= kbText($pid) ?>">
<label>Booking number<input name="ref" required inputmode="numeric" value="<?= $p['booking_id'] ? (int)$p['booking_id'] : '' ?>" placeholder="e.g. 128"></label>
<button class="kbBtn" name="action" value="attach">Add to booking</button></form>
</div>
<?php else: ?><p class="kpMeta">A manager or the owner must refund this in Razorpay or add it to a booking.</p><?php endif ?>
</article>
<?php endforeach ?>

<h2 class="kpH">Refunds due after cancellation</h2>
<p class="kpMeta">Direct guests who cancelled 48 hours or more before check-in get half of what they paid back; later, nothing. Booking-site guests follow that site's rules. Pay the refund in Razorpay (online payments) or in cash or by bank, then record it on the booking's payments page.</p>
<?php if (!$kpRefunds): ?><p class="kbEmpty">No refunds due.</p><?php endif ?>
<?php foreach ($kpRefunds as $r): ?>
<article class="kpCard kpRefund">
<div class="kpTop"><strong><?= $kpMoney((int)$r['due']) ?> to refund</strong><span class="kcChip">Half of <?= $kpMoney((int)$r['paid']) ?> paid</span></div>
<p><?= kbText(trim($r['guest_name'].($r['guest_phone'] ? ' · '.$r['guest_phone'] : ''), ' ·')) ?> · <?= kbText($kpRoom($r['room_id']).', '.$kpDays($r['check_in'], $r['check_out'])) ?></p>
<p class="kpMeta">Cancelled <?= kbText(date('j M, g:i a', (int)$r['cancelled_ts'])) ?><?= (int)$r['refunded'] ? ' · '.$kpMoney((int)$r['refunded']).' already refunded' : '' ?> ·
<a href="booking-payments.php?id=<?= (int)$r['id'] ?>">Record the refund on booking #<?= (int)$r['id'] ?></a></p>
</article>
<?php endforeach ?>

<h2 class="kpH">Paid online</h2>
<?php if (!$kpPaid): ?><p class="kbEmpty">No online payments yet.</p><?php else: ?>
<div class="kpTable" role="table" aria-label="Paid online">
<div class="kpRow kcLabels" role="row"><span role="columnheader">Paid</span><span role="columnheader">Guest</span><span role="columnheader">Stay</span><span role="columnheader">Amount</span><span role="columnheader">Booking</span></div>
<?php foreach ($kpPaid as $p): ?>
<div class="kpRow" role="row"><span role="cell"><?= kbText($kpWhen($p['created_at'])) ?></span><span role="cell"><?= kbText($p['guest_name']) ?></span>
<span role="cell"><?= kbText($kpRoom($p['room_id']).', '.$kpDays($p['check_in'], $p['check_out'])) ?></span><span role="cell"><?= $kpMoney((int)$p['amount_paise']) ?></span>
<span role="cell"><a href="booking-payments.php?id=<?= (int)$p['booking_id'] ?>">#<?= (int)$p['booking_id'] ?></a></span></div>
<?php endforeach ?></div><?php endif ?>

<?php if ($kpDone): ?><details class="kbManage"><summary>Sorted out (<?= count($kpDone) ?>)</summary>
<?php foreach ($kpDone as $p): ?><p class="kpMeta"><?= $kpMoney((int)$p['amount_paise']) ?> · <?= kbText($p['payment_id']) ?> ·
<?= $p['resolution'] === 'refunded' ? 'Refunded '.kbText($p['resolution_ref']) : 'Added to booking #'.(int)$p['booking_id'] ?> by <?= kbText($p['resolved_by']) ?>, <?= kbText($kpWhen($p['resolved_at'])) ?></p><?php endforeach ?>
</details><?php endif ?>

<?php if ($kpLeft): ?><details class="kbManage"><summary>Started, not paid (<?= count($kpLeft) ?>)</summary>
<p class="kpMeta">These guests opened checkout but did not pay before their room hold ended. Nothing was charged.</p>
<?php foreach ($kpLeft as $h): ?><p class="kpMeta"><?= kbText($h['guest_name']) ?> · <?= kbText($h['guest_phone']) ?> · <?= kbText($kpRoom($h['room_id']).', '.$kpDays($h['check_in'], $h['check_out'])) ?> · ₹<?= kbText(number_format((float)$h['amount'])) ?> · <?= kbText($kpWhen($h['created_at'])) ?></p><?php endforeach ?>
</details><?php endif ?>
</section>
