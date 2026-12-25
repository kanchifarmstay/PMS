<?php
// Check-in sheet for one arrival on Today. Collects the guest register exactly as the legacy front
// desk did (fdGuestFromInput rules: name, ID type, ID number, Aadhaar last 4 only, Form C fields for
// foreign nationals) and posts to the legacy frontdesk.php handler. Included once per arrival with $kbStay set.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !isset($kbStay) || !userCan('frontdesk')) return;
$kbId = (int)$kbStay['id'];
$kbIds = fdGuestsForBooking($kbId);
$kbBal = waBalance($kbStay);
$kbLead = ['name' => (string)$kbStay['guest_name'], 'phone' => (string)(($kbStay['whatsapp_number'] ?? '') ?: ($kbStay['guest_phone'] ?? ''))];
?>
<dialog class="kbSheet" id="kbIn<?= $kbId ?>" data-kb-checkin aria-labelledby="kbInT<?= $kbId ?>" data-kb-lead="<?= kbText(json_encode($kbLead, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>"<?= $kbIds ? ' data-kb-has-ids="1"' : '' ?>>
<form method="post" action="frontdesk.php" data-kb-via enctype="multipart/form-data" autocomplete="off">
<?= csrfField() ?><input type="hidden" name="action" value="checkin"><input type="hidden" name="id" value="<?= $kbId ?>"><input type="hidden" name="date" value="<?= kbText($kbToday) ?>">
<div class="kbSheetHead"><h2 id="kbInT<?= $kbId ?>">Check in</h2><button type="button" data-kb-close aria-label="Close">×</button></div>
<div class="kbSheetBody">
<div class="kbSummary"><strong><?= kbText($kbStay['guest_name'] ?: 'Guest') ?></strong>
<small><?= kbText(formatBookingNumber($kbStay)) ?> · <?= kbText(ROOM_IDS[$kbStay['room_id']] ?? $kbStay['room_name']) ?> · <?= kbText(waDateRange($kbStay['check_in'], $kbStay['check_out'])) ?> · <?= kbText(preg_replace('/, 0 children$/', '', kfsGuestLabel($kbStay))) ?></small>
<?php if ($kbBal >= 1): ?><p class="kbDue">Balance due at check-in · ₹<?= kbText(waMoney($kbBal)) ?></p><?php endif ?></div>
<?php if ($kbIds): ?><p class="kbHint">✓ <?= count($kbIds) ?> ID document<?= count($kbIds) > 1 ? 's' : '' ?> already recorded: <?= kbText(implode(', ', array_map(fn($g) => $g['name'], $kbIds))) ?>. Add more guests below if needed.</p><?php endif ?>
<p class="kbHint">Record photo ID for every adult. For Aadhaar only the last 4 digits are stored. Foreign nationals need passport and visa details for Form C within 24 hours.</p>
<div data-kb-guests></div>
<button type="button" class="kbBtn" data-kb-add-guest>＋ Add another guest</button>
</div>
<div class="kbSheetFoot"><small><?= kbText(sourceName($kbStay['source'])) ?></small><button class="kbBtn kbPrimary">Complete check-in →</button></div>
</form>
<?php if ($kbStay['check_in'] <= $kbToday): ?>
<form method="post" action="frontdesk.php" data-kb-via class="kbNoShow" data-kb-confirm="Mark <?= kbText($kbStay['guest_name'] ?: 'this guest') ?> as a no-show?"><?= csrfField() ?>
<input type="hidden" name="id" value="<?= $kbId ?>"><input type="hidden" name="date" value="<?= kbText($kbToday) ?>"><button name="action" value="noshow">Mark no-show</button></form>
<?php endif ?>
<template><fieldset class="kbGuestId"><legend></legend>
<label>Full name<input data-f="name" required maxlength="120"></label>
<div class="kbPair"><label>ID type<select data-f="id_type" required><?php foreach (FD_ID_TYPES as $k => $l): ?><option value="<?= kbText($k) ?>"><?= kbText($l) ?></option><?php endforeach ?></select></label>
<label>ID number<input data-f="id_number" required maxlength="40" autocomplete="off"></label></div>
<div class="kbPair"><label>Nationality<input data-f="nationality" value="Indian" maxlength="60"></label>
<label>Phone<input data-f="phone" inputmode="tel" maxlength="30"></label></div>
<label>ID photo · JPG, PNG or PDF, up to 5 MB<input type="file" data-file accept="image/*,application/pdf" capture="environment"></label>
<div class="kbForeign" hidden><p class="kbHint">Foreign national · Form C details</p>
<div class="kbPair"><label>Passport number<input data-f="passport_no" maxlength="60"></label><label>Passport expiry<input type="date" data-f="passport_expiry"></label></div>
<div class="kbPair"><label>Visa number<input data-f="visa_no" maxlength="60"></label><label>Visa type<input data-f="visa_type" maxlength="60" placeholder="Tourist, e-Visa"></label></div>
<div class="kbPair"><label>Visa expiry<input type="date" data-f="visa_expiry"></label><label>Arrived in India<input type="date" data-f="arrived_india_on"></label></div>
<div class="kbPair"><label>Coming from<input data-f="coming_from" maxlength="60"></label><label>Next destination<input data-f="next_destination" maxlength="60"></label></div>
</div></fieldset></template>
</dialog>
