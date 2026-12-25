<?php
if (!function_exists('kbText') || empty($_SESSION['admin_logged_in'])) exit;
require_once dirname(__DIR__).'/charges-service.php';
$kbToday=date('Y-m-d');
$kbDate=validYmd($dayDate)&&$dayDate>='1900-01-01'&&$dayDate<='9999-12-23'?$dayDate:$kbToday;
$kbNext=fn(int $days)=>date('Y-m-d', strtotime($kbDate.' '.sprintf('%+d days',$days)));
$kbDay=fdDay($kbDate);
$kbArr=array_filter($kbDay['arrivals'],fn($b)=>fdStayStatus($b)==='expected');
$kbDep=array_filter($kbDay['departures'],fn($b)=>!in_array(fdStayStatus($b),['checked_out','no_show'],true));
$kbFree=[]; $kbPackages=[]; $kbIssue=false;
try {
    foreach (array_keys(ROOM_IDS) as $rid) {
        if (!isInventoryAvailable($rid,$kbDate,$kbNext(1),null,null,null,true)) continue;
        if (isset(INVENTORY_COMPONENTS[$rid]) || $rid===GROUP_INVENTORY_ID) { $kbPackages[]=$rid; continue; }
        $n=1;
        while($n<7 && isInventoryAvailable($rid,$kbDate,$kbNext($n+1),null,null,null,true)) $n++;
        $kbFree[$rid]=$n;
    }
} catch(Throwable $e) { $kbIssue=true; $kbFree=$kbPackages=[]; }
$kbNew='admin.php?section=bookings&quick=new&date='.$kbDate;
function kbGuests($items,$arrival,$date) {
    foreach($items as $b):
      $id=(int)$b['id'];
      $due=max(0,round((float)$b['amount']-(float)$b['amount_paid'],2)) + chargeTotals($id)['unpaid']/100;
      $expected=fdStayStatus($b)==='expected';
      $canAct=userCan('frontdesk') && $date===date('Y-m-d');
?>
<div class="kbGuest">
<button type="button" class="kbName" onclick="showBookingModal(<?= bookingJson($b) ?>)">
<strong><?= kbText($b['guest_name']?:'Guest') ?></strong>
<small><?= kbText(roomShort($b['room_id'])) ?> · <?= kbText(preg_replace('/, 0 children$/','',kfsGuestLabel($b))) ?></small>
</button>
<div class="kbAct">
<?php if($canAct && $arrival): ?><button type="button" class="kbBtn" data-kb-open="kbIn<?= $id ?>">Check in</button>
<?php elseif($canAct && !$expected): ?>
<form method="post" action="frontdesk.php" data-kb-via data-leave="<?= kbText($b['guest_name']) ?>" data-due="<?= kbText($due) ?>"><?= csrfField() ?>
<input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="date" value="<?= $date ?>"><button class="kbBtn" name="action" value="checkout">Check out</button></form>
<?php else: ?><button class="kbBtn" onclick="showBookingModal(<?= bookingJson($b) ?>)">Review</button><?php endif ?>
</div>
<div class="kbMeta">
<?php if(userCan('payments.add')): ?><a class="<?= $due?'kbDue':'' ?>" href="booking-payments.php?id=<?= $id ?>"><?= $due?'₹'.kbText(number_format($due, $due==floor($due)?0:2)).' due':'Payments' ?></a><?php endif ?>
<?php if(userCan('bills')): ?><a href="bill.php?new=1&amp;booking=<?= $id ?>">GST bill</a><?php endif ?>
<span><?= kbText(sourceName($b['source'])) ?></span>
</div></div>
<?php endforeach;
if (!$items) echo '<p class="kbEmpty">No '.($arrival?'arrivals':'departures').' pending.</p>';
} ?>
<section class="kbDesk">
<div class="kbTitle"><h1><?= $kbDate===$kbToday?'Today':date('D, j M',strtotime($kbDate)) ?></h1>
<div class="kbDate"><a aria-label="Previous day" href="?date=<?= $kbNext(-1) ?>">‹</a>
<label><?= date('l, j F Y',strtotime($kbDate)) ?><input type="date" value="<?= $kbDate ?>" aria-label="Choose day" id="kbDate"></label>
<a aria-label="Next day" href="?date=<?= $kbNext(1) ?>">›</a>
<?php if ($kbDate!==$kbToday): ?><a href="admin.php">Today</a><?php endif ?></div>
<?php if (userCan('bookings.edit')): ?><div class="kbQuick"><a class="kbBtn kbPrimary" href="<?= kbText($kbNew) ?>">＋ New booking</a><button type="button" class="kbBtn" data-kb-book="block">Block dates</button><?php if (userCan('bills')): ?><button type="button" class="kbBtn" data-kb-bill>Custom bill</button><?php endif ?></div><?php endif ?></div>
<div class="kbBoard">
<?php foreach(['Arrivals'=>$kbArr,'Departures'=>$kbDep] as $name=>$group): ?>
<section><h2><i><?= $name==='Arrivals'?'↘':'↗' ?></i><?= $name ?><b><?= count($group) ?></b></h2>
<?php kbGuests($group,$name==='Arrivals',$kbDate); ?></section>
<?php endforeach ?>
<section><h2><i>⌂</i><?= $kbDate===$kbToday?'Free tonight':'Free that night' ?><b><?= $kbIssue?'–':count($kbFree) ?></b></h2>
<?php foreach($kbFree as $rid=>$n): ?>
<a class="kbGuest kbRoom" href="<?= kbText($kbNew.'&unit='.urlencode($rid)) ?>">
<?php if(is_file(__DIR__.'/'.basename($rid).'.webp')): ?><img alt="" src="kfs-b/<?= kbText(rawurlencode($rid)) ?>.webp"><?php endif ?>
<span><strong><?= kbText(ROOM_IDS[$rid]) ?></strong><small><?= $n===7?'7+':$n ?> night<?= $n>1?'s':'' ?> available</small></span><b>＋ Book</b></a>
<?php endforeach ?>
<?php if(!$kbFree): ?><p class="kbEmpty"><?= $kbIssue?'Could not verify inventory. Check the calendar.':'No individual rooms free.' ?></p><?php endif ?>
<?php if ($kbPackages): ?><details class="kbPackages"><summary>Available combinations (<?= count($kbPackages) ?>)</summary>
<?php foreach($kbPackages as $rid): ?><a href="<?= kbText($kbNew.'&unit='.urlencode($rid)) ?>"><?= kbText(ROOM_IDS[$rid]) ?> ↗</a><?php endforeach ?></details><?php endif ?>
</section></div>
<?php
// Count physical rooms once. Package availability is already reflected in the underlying rooms.
$kbUnits=array_filter(array_keys(ROOM_IDS),fn($r)=>!isset(INVENTORY_COMPONENTS[$r]) && $r!==GROUP_INVENTORY_ID);
$kbWeek=[];
try {
  for($i=0;$i<7;$i++){
    $start=$kbNext($i); $end=$kbNext($i+1);
    $kbWeek[$start]=count(array_filter($kbUnits,fn($r)=>isInventoryAvailable($r,$start,$end,null,null,null,true)));
  }
} catch(Throwable $e){$kbWeek=[];}
if($kbWeek): ?>
<section class="kbOutlook">
<h2>Rooms available <small>Next 7 nights</small></h2>
<div><?php foreach($kbWeek as $night=>$n): ?>
<a href="?date=<?= kbText($night) ?>"><span><?= date('D j M',strtotime($night)) ?></span><strong><?= $n ?> <small>of <?= count($kbUnits) ?></small></strong>
<meter aria-label="Rooms available" min="0" max="<?= count($kbUnits) ?>" value="<?= $n ?>"></meter></a>
<?php endforeach ?></div></section>
<?php endif ?>
<?php // Audit item 10: the database must never sit inside the website folder, where a browser could fetch it.
$kbDbFile = defined('DB_PATH') ? realpath((string)DB_PATH) : false; $kbWebRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
if (userCan('settings') && $kbDbFile && $kbWebRoot && str_starts_with($kbDbFile, $kbWebRoot.DIRECTORY_SEPARATOR)): ?><p class="kcIssue kcIssueBad" role="alert">The booking database is inside the website folder. Ask whoever runs the hosting to move it outside public_html and update the private setting.</p><?php endif ?>
<?php if (!empty($kbRefundsDue)): ?><a class="kcIssue kbRefundAlert" href="admin.php?section=online-payments"><?= (int)$kbRefundsDue ?> cancelled booking<?= $kbRefundsDue>1?'s are':' is' ?> owed a refund →</a><?php endif ?>
<?php if (!empty($kbPayIssues)): ?><a class="kcIssue kcIssueBad kbPayAlert" href="admin.php?section=online-payments"><?= (int)$kbPayIssues ?> online payment<?= $kbPayIssues>1?'s':'' ?> could not book a room. Refund or add to a booking →</a><?php endif ?>
<div class="kbNotes">
<span><?= count($kbDay['inhouse']) ?> in house<?= count($kbDay['overdue'])?' · <b class="kbDue">'.count($kbDay['overdue']).' overdue check-out</b>':'' ?></span>
<?php if (userCan('settings')): ?><a class="<?= $failedCalendars?'kbDue':'' ?>" href="admin.php?section=channels"><?php
try {
    require_once dirname(__DIR__).'/checkout-service.php';
    $feeds=kfsFeedHealth();
    $healthy=count(array_filter($feeds,fn($f)=>(bool)$f['fresh']));
    echo 'iCal · '.$healthy.'/'.count($feeds).' current · '.(kfsCanSell()?'Razorpay '.kfsCheckoutMode():'Online payment paused');
} catch(Throwable $e) {echo 'Check calendar connections';}
?> →</a><?php endif ?>
<?php if (userCan('bills')): ?><a href="bill.php">Bills / GST invoice →</a><?php endif ?>
<?php if (userCan('whatsapp')): ?><a href="whatsapp-logs.php">WhatsApp logs →</a><?php endif ?>
</div>
<?php if (userCan('frontdesk') && $kbDate===$kbToday) foreach ($kbArr as $kbStay) require __DIR__.'/checkin.php'; ?>
</section>
