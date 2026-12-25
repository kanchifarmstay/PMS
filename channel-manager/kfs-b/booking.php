<?php
// New booking / Block dates sheet (Option B design). Posts to admin.php's own add_booking and
// block_date handlers, so availability locking, the ledger, audit log, WhatsApp confirmations and
// the ID-upload step run exactly as before. Prices and availability come from admin.php's existing
// authenticated ajax=edit_room_availability endpoint; the server re-checks everything on save.
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in']) || !userCan('bookings.edit')) return;
$kbRooms = [];
foreach (ROOM_IDS as $rid => $label) {
    try { $p = roomPricing($rid); } catch (Throwable $e) { $p = []; }
    $kbRooms[] = ['id' => (string)$rid, 'name' => (string)$label,
        'maxAdults' => (int)($p['max_adults'] ?? 99), 'maxChildren' => (int)($p['max_children'] ?? 99),
        'unit' => !isset(INVENTORY_COMPONENTS[$rid]) && $rid !== GROUP_INVENTORY_ID];
}
$kbSources = ['phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'walk_in' => 'Walk-in', 'direct' => 'Website',
    'airbnb' => 'Airbnb', 'booking.com' => 'Booking.com', 'agoda' => 'Agoda', 'makemytrip' => 'MakeMyTrip'];
$kbMethods = ['cash' => 'Cash', 'upi' => 'UPI', 'bank_transfer' => 'Bank transfer', 'online' => 'Online'];
$kbJson = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<dialog id="kbBook" class="kbSheet" aria-labelledby="kbBookTitle" data-today="<?= date('Y-m-d') ?>" data-rooms="<?= kbText(json_encode($kbRooms, $kbJson)) ?>">
<form method="post" action="admin.php" autocomplete="off" novalidate data-kb-via>
<?= csrfField() ?><input type="hidden" name="action" value="add_booking"><input type="hidden" name="amount" value="">
<div class="kbSheetHead"><h2 id="kbBookTitle">New booking</h2><button type="button" data-kb-close aria-label="Close">×</button></div>
<div class="kbSheetBody">
<div class="kbSegment" role="group" aria-label="Type"><button type="button" data-kb-mode="booking" aria-pressed="true">New booking</button><button type="button" data-kb-mode="block" aria-pressed="false">Block dates</button></div>
<div class="kbPair">
<label><span data-kb-label="in">Check-in</span><input type="date" name="check_in" required min="<?= date('Y-m-d') ?>"></label>
<label><span data-kb-label="out">Check-out</span><input type="date" name="check_out" required></label>
</div>
<div class="kbNights" role="group" aria-label="Length of stay"><?php for ($n = 1; $n <= 4; $n++): ?><button type="button" data-kb-nights="<?= $n ?>" aria-pressed="false"><?= $n ?> night<?= $n > 1 ? 's' : '' ?></button><?php endfor ?></div>
<fieldset class="kbPair" data-kb-guest>
<div class="kbStep"><span>Adults</span><button type="button" data-kb-step="adults:-1" aria-label="Fewer adults">−</button><output data-kb-count="adults">2</output><button type="button" data-kb-step="adults:1" aria-label="More adults">+</button><input type="hidden" name="adults" value="2"></div>
<div class="kbStep"><span>Children</span><button type="button" data-kb-step="children:-1" aria-label="Fewer children">−</button><output data-kb-count="children">0</output><button type="button" data-kb-step="children:1" aria-label="More children">+</button><input type="hidden" name="children" value="0"></div>
</fieldset>
<p class="kbAlert" role="alert" data-kb-alert hidden></p>
<label><span data-kb-label="room">Room or package</span><select name="room_id" required><option value="">Choose dates first</option></select></label>
<p class="kbHint" data-kb-hint hidden></p>
<fieldset data-kb-guest class="kbGuestFields">
<label>Guest name<input name="guest_name" maxlength="120" required placeholder="Full name"></label>
<div class="kbPair">
<label>Phone<input type="tel" name="guest_phone" inputmode="tel" maxlength="30" placeholder="Optional"></label>
<label>Source<select name="source"><?php foreach ($kbSources as $v => $l): ?><option value="<?= kbText($v) ?>"><?= kbText($l) ?></option><?php endforeach ?></select></label>
</div>
<details><summary>Price, notes &amp; email · advance</summary>
<label>Agreed total (₹)<input type="number" name="kb_agreed" min="0" step="0.01" max="99999999" inputmode="decimal" placeholder="Use list price"></label>
<div class="kbPair">
<label>Paid now (₹)<input type="number" name="amount_paid" min="0" step="0.01" max="10000000" inputmode="decimal" placeholder="0"></label>
<label>Method<select name="payment_method"><?php foreach ($kbMethods as $v => $l): ?><option value="<?= kbText($v) ?>"><?= kbText($l) ?></option><?php endforeach ?></select></label>
</div>
<label>Booking reference<input name="booking_ref" maxlength="80" placeholder="OTA confirmation number"></label>
<label>Notes<textarea name="notes" maxlength="1000" rows="2" placeholder="Early check-in, allergies, occasions…"></textarea></label>
<label>Email<input type="email" name="guest_email" maxlength="160" placeholder="Optional"></label>
</details>
</fieldset>
<p class="kbHint" data-kb-block-note hidden>Blocks every channel for these nights. Packages that share the room close too.</p>
</div>
<div class="kbSheetFoot"><div data-kb-total><b>—</b><small>Choose dates and a room</small></div><button class="kbBtn kbPrimary" data-kb-submit disabled>Save booking →</button></div>
</form></dialog>
