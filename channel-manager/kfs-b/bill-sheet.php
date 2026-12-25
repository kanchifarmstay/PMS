<?php
// Custom bill sheet (Option B design): a GST invoice for anything, with or without a booking: walk-in
// meals, an event, extra services, a corporate stay. It posts to bill.php's own save_bill handler, so
// the invoice number, GST arithmetic, validation, audit entry and printable invoice are exactly the
// legacy ones. The total shown here is a preview; bill.php recomputes everything on save.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !userCan('bills')) return;
// Mirrors BILL_ITEM_PRESETS and BILL_GST_RATES in bill-service.php (a check compares them). Staff can
// change any line's GST; the server only accepts rates the law has.
$kbBillKinds = [
    'room'  => ['label' => 'Room tariff',        'sac' => '996311', 'gst' => 5],
    'extra' => ['label' => 'Extra guest charge', 'sac' => '996311', 'gst' => 5],
    'food'  => ['label' => 'Food & beverages',   'sac' => '996331', 'gst' => 5],
    'other' => ['label' => 'Other service',      'sac' => '999799', 'gst' => 18],
];
$kbBillRates = [0, 5, 12, 18, 28];
$kbBillMethods = ['' => 'Not paid yet', 'cash' => 'Cash', 'upi' => 'UPI', 'bank_transfer' => 'Bank transfer', 'online' => 'Online / Card', 'ota' => 'Paid via OTA'];
$kbJson = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<dialog id="kbBill" class="kbSheet kbBillSheet" aria-labelledby="kbBillTitle" data-kinds="<?= kbText(json_encode($kbBillKinds, $kbJson)) ?>">
<form method="post" action="bill.php" autocomplete="off">
<?= csrfField() ?><input type="hidden" name="action" value="save_bill">
<div class="kbSheetHead"><h2 id="kbBillTitle">Custom bill</h2><button type="button" data-kb-close aria-label="Close">×</button></div>
<div class="kbSheetBody">
<div class="kbPair">
<label>Bill to<input name="guest_name" maxlength="120" required placeholder="Guest or company name"></label>
<label>Invoice date<input type="date" name="invoice_date" required value="<?= date('Y-m-d') ?>"></label>
</div>
<div class="kbPair">
<label>Phone<input type="tel" name="guest_phone" inputmode="tel" maxlength="40" placeholder="Optional"></label>
<label>Email<input type="email" name="guest_email" maxlength="120" placeholder="Optional"></label>
</div>
<details><summary>Company GSTIN &amp; address</summary>
<label>GSTIN<input name="guest_gstin" maxlength="15" placeholder="Leave blank for an individual" autocapitalize="characters" pattern="[0-9A-Za-z]{15}"></label>
<label>Address<input name="guest_address" maxlength="300" placeholder="Needed on a business invoice"></label>
</details>
<details><summary>Link to a stay · room, dates, reference</summary>
<label>Room or property<input name="room_name" maxlength="120" list="kbBillRooms" placeholder="Optional"></label>
<datalist id="kbBillRooms"><?php foreach (ROOM_IDS as $label): ?><option value="<?= kbText($label) ?>"><?php endforeach ?></datalist>
<div class="kbPair">
<label>Check-in<input type="date" name="check_in"></label>
<label>Check-out<input type="date" name="check_out"></label>
</div>
<label>Booking reference<input name="booking_ref" maxlength="80" placeholder="Optional"></label>
</details>
<h3 class="kbBillHead">What you are billing</h3>
<div class="kbBillAdd" role="group" aria-label="Add a line"><?php foreach ($kbBillKinds as $k => $p): ?><button type="button" data-kb-line="<?= kbText($k) ?>">＋ <?= kbText($p['label']) ?></button><?php endforeach ?></div>
<div class="kbBillLines" data-kb-lines></div>
<template id="kbBillLine"><fieldset class="kbBillLine">
<label class="kbBillDesc">Description<input data-f="desc" maxlength="200" placeholder="What it is for"></label>
<label>Qty<input data-f="qty" type="number" min="0.01" step="0.01" value="1" inputmode="decimal"></label>
<label>Rate ₹<input data-f="rate" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0"></label>
<label>GST<select data-f="gst"><?php foreach ($kbBillRates as $r): ?><option value="<?= $r ?>"><?= $r ?>%</option><?php endforeach ?></select></label>
<input type="hidden" data-f="sac">
<output data-kb-line-total>₹0</output>
<button type="button" class="kbBillRemove" data-kb-remove aria-label="Remove line">×</button>
</fieldset></template>
<div class="kbPair">
<label class="kbCheck"><input type="checkbox" name="inclusive" value="1" checked> Rates include GST</label>
<label>Tax<select name="tax_type"><option value="cgst_sgst">CGST + SGST (Tamil Nadu)</option><option value="igst">IGST (other state)</option></select></label>
</div>
<div class="kbPair">
<label>Received (₹)<input type="number" name="paid" min="0" step="0.01" inputmode="decimal" placeholder="0"></label>
<label>Method<select name="payment_method"><?php foreach ($kbBillMethods as $v => $l): ?><option value="<?= kbText($v) ?>"><?= kbText($l) ?></option><?php endforeach ?></select></label>
</div>
<label>Notes on the bill<textarea name="notes" maxlength="1000" rows="2" placeholder="Optional"></textarea></label>
<p class="kbHint">Saving issues the next invoice number and opens the printable bill. Room tariffs over ₹7,500 a night before tax take 18% GST.</p>
</div>
<div class="kbSheetFoot"><div data-kb-bill-total><b>₹0</b><small>Add a line</small></div><button class="kbBtn kbPrimary" data-kb-bill-submit disabled>Issue bill →</button></div>
</form></dialog>
