<?php
declare(strict_types=1);
require_once __DIR__.'/payment-service.php';
require_once __DIR__.'/accounts-service.php';
require_once __DIR__.'/guest-whatsapp.php';
require_once __DIR__.'/auth.php';

// What each kind of payment that could not book a room means, for staff and for the guest.
const KFS_PAYMENT_PROBLEMS = [
    'late'          => 'Paid after the room hold ended',
    'conflict'      => 'Paid, but the room was taken by then',
    'duplicate'     => 'A second payment for a stay already paid',
    'wrong_amount'  => 'Amount differs from the booking total',
    'unknown_order' => 'Not from the website booking page',
    'review'        => 'Could not be matched to a booking',
];

function kfsCheckoutMode(): string {
    $mode = (string)getenv('KFS_CHECKOUT');
    if (!paymentIsConfigured() || !defined('RAZORPAY_WEBHOOK_SECRET') || RAZORPAY_WEBHOOK_SECRET==='' ||
        !str_starts_with(SITE_URL,'https://') || !function_exists('curl_init')) return 'off';
    [$provider,$keyMode,$account] = array_pad(explode('_',RAZORPAY_KEY_ID,3),3,'');
    if ($provider !== 'rzp' || $account === '' || $keyMode !== $mode) return 'off';
    if ($mode==='test' && in_array(APP_ENV,['test','staging'],true)) return 'test';
    if ($mode==='live' && APP_ENV==='production') return 'live';
    return 'off';
}
function kfsFeedHealth(): array {
    $q = getDB()->query("SELECT room_id, platform, last_synced,
        CASE WHEN last_status='ok' AND datetime(last_synced) BETWEEN datetime('now','-1 hour') AND datetime('now','+1 minute')
        THEN 1 ELSE 0 END AS fresh FROM external_calendars WHERE is_active=1 ORDER BY room_id,platform");
    return $q->fetchAll();
}
// A removed or disabled mapping must not silently reopen sales.
function kfsCalendarMap(array $feeds): string {
    return hash('sha256',json_encode(array_map(static fn($f)=>[$f['room_id'],$f['platform']],$feeds),JSON_THROW_ON_ERROR));
}
function kfsCanSell(): bool {
    if(kfsCheckoutMode()==='off') return false;
    $feeds=kfsFeedHealth();
    if (!$feeds) return kfsCheckoutMode()==='test' && !getenv('KFS_CALENDAR_MAP');
    $expected=trim((string)getenv('KFS_CALENDAR_MAP'));
    if(kfsCheckoutMode()==='live' && (ICAL_TOKEN==='' || $expected==='')) return false;
    if($expected!=='' && !hash_equals(kfsCalendarMap($feeds),$expected))return false;
    foreach($feeds as $feed) if(!(int)$feed['fresh'] || !isValidRoomId($feed['room_id']) ||
        !in_array($feed['platform'],SUPPORTED_ICAL_PLATFORMS,true)) return false;
    return true;
}
function kfsDates(array $d): array {
    $in=$d['checkIn']??''; $out=$d['checkOut']??'';
    $a=$d['adults']??null; $c=$d['children']??null;
    if(!is_string($in)||!is_string($out)||!validYmd($in)||!validYmd($out)||$in<date('Y-m-d')||
       $in>date('Y-m-d',strtotime('+548 days'))||$out<=$in||$out>date('Y-m-d',strtotime($in.' +30 days'))||
       !is_int($a)||!is_int($c)||$a<1||$a>25||$c<0||$c>10) throw new InvalidArgumentException();
    return [$in,$out,$a,$c];
}
function kfsOffers(array $d): array {
    $args=kfsDates($d);
    $rows=[];
    foreach (ROOM_IDS as $id=>$name) {
        if ($id===GROUP_INVENTORY_ID) continue; // family must agree the room allocation
        $price=roomPricing($id);
        if($args[2]>$price['max_adults'] || $args[3]>$price['max_children']) continue;
        if(isInventoryAvailable($id,$args[0],$args[1])) $rows[]=calculateQuote($id,...$args);
    }
    return $rows;
}
function kfsNewOrder(array $d, ?callable $client=null): array {
    if(!kfsCanSell()) throw new DomainException();
    $args=kfsDates($d);
    $id=$d['roomId']??'';
    if(!is_string($id)||$id===GROUP_INVENTORY_ID||!isValidRoomId($id)) throw new InvalidArgumentException();
    foreach(['guestName','guestEmail','guestPhone'] as $key)
        if(!is_string($d[$key]??null)||strlen($d[$key])>254) throw new InvalidArgumentException();
    if(!preg_match('/^[0-9]{7,15}$/',preg_replace('/[^0-9]/','',$d['guestPhone']))) throw new InvalidArgumentException();
    $quote=calculateQuote($id,...$args);
    if((int)round($quote['total']*100)!==($d['expectedPaise']??0)) throw new DomainException();
    kfsHoldAllowed((string)($_SERVER['REMOTE_ADDR']??''));
    $order=createRazorpayBookingOrder($d,$client);
    if ($order['amount']!==$d['expectedPaise']) {
        releaseBookingHold($order['holdToken']);
        throw new DomainException();
    }
    unset($order['holdToken'],$order['quote']);
    return $order;
}

// Anyone can hold a room for 15 minutes while paying, so one visitor (one address, or one IPv6 /64
// network) may start at most this many holds an hour. Stops someone blocking rooms without paying.
const KFS_HOLDS_PER_HOUR = 5;
final class KfsTooManyHolds extends RuntimeException {}
function kfsHoldAllowed(string $ip): void {
    if ($ip==='') return;
    if (str_contains($ip,':') && ($bin=inet_pton($ip))!==false) $ip=bin2hex(substr($bin,0,8)).'/64';
    $db=getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS checkout_attempts (ip TEXT NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("DELETE FROM checkout_attempts WHERE at < datetime('now','-1 day')");
    $q=$db->prepare("SELECT COUNT(*) FROM checkout_attempts WHERE ip=? AND at > datetime('now','-1 hour')");
    $q->execute([$ip]);
    if((int)$q->fetchColumn()>=KFS_HOLDS_PER_HOUR) throw new KfsTooManyHolds();
    $db->prepare("INSERT INTO checkout_attempts (ip) VALUES (?)")->execute([$ip]);
}

/**
 * Every captured Razorpay payment we hear about, whether or not it became a booking. Money that could
 * not book a room is never lost: it stays here, flagged, until staff refund it in Razorpay or add it
 * to a booking. Rows are never deleted.
 */
function kfsPaymentsTable(): void {
    static $done = false;
    if ($done) return;
    getDB()->exec("CREATE TABLE IF NOT EXISTS online_payments (
        payment_id     TEXT PRIMARY KEY,
        order_id       TEXT NOT NULL DEFAULT '',
        amount_paise   INTEGER NOT NULL,
        currency       TEXT NOT NULL DEFAULT 'INR',
        method         TEXT NOT NULL DEFAULT '',
        outcome        TEXT NOT NULL DEFAULT 'pending',
        booking_id     INTEGER,
        detail         TEXT NOT NULL DEFAULT '',
        resolution     TEXT NOT NULL DEFAULT '',
        resolution_ref TEXT NOT NULL DEFAULT '',
        resolved_by    TEXT NOT NULL DEFAULT '',
        resolved_at    DATETIME,
        created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at     DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE INDEX IF NOT EXISTS online_payments_open ON online_payments(outcome, resolution);
    CREATE INDEX IF NOT EXISTS online_payments_order ON online_payments(order_id);");
    $done = true;
}
/** One row, with the statement finished at once: an open read would hold SQLite's shared lock while we wait to write. */
function kfsOne(string $sql, array $args): ?array {
    $q=getDB()->prepare($sql); $q->execute($args);
    $rows=$q->fetchAll(); $q->closeCursor();
    return $rows[0] ?? null;
}
function kfsPaymentRow(string $payment): ?array {
    kfsPaymentsTable();
    return kfsOne("SELECT * FROM online_payments WHERE payment_id=?",[$payment]);
}
function kfsPaymentResult(array $row): array {
    if ($row['outcome']==='booked') {
        $b=getBookingById((int)$row['booking_id']);
        return ['status'=>'booked','booking'=>(int)$row['booking_id'],'number'=>$b?formatBookingNumber($b):'','payment'=>$row['payment_id']];
    }
    return ['status'=>'review','reason'=>$row['outcome'],'payment'=>$row['payment_id'],'amountPaise'=>(int)$row['amount_paise']];
}
function kfsFlagPayment(string $payment, string $outcome, string $detail, ?int $booking=null): array {
    getDB()->prepare("UPDATE online_payments SET outcome=?, detail=?, booking_id=?, updated_at=datetime('now')
        WHERE payment_id=? AND outcome='pending'")->execute([$outcome,mb_substr($detail,0,300),$booking,$payment]);
    error_log('Online payment '.$payment.' needs staff attention: '.$outcome);
    return kfsPaymentResult(kfsPaymentRow($payment));
}

/**
 * Turn a captured payment, as Razorpay itself reported it (fetched with our key, or in a signed
 * webhook), into a booking, or record why it could not become one. Safe to call any number of times
 * for the same payment, in any order, from the browser callback and the webhook.
 * @return array{status:string}
 */
function kfsCheckCaptured(array $p,string $order,string $payment): array {
    if(!$payment||!preg_match('/^pay_[A-Za-z0-9]+$/D',$payment)||($p['id']??'')!==$payment||($p['order_id']??'')!==$order||
       ($p['status']??'')!=='captured'||($p['captured']??false)!==true||!is_int($p['amount']??null)||$p['amount']<=0) throw new DomainException();
    kfsPaymentsTable();
    $db=getDB();
    $db->prepare("INSERT OR IGNORE INTO online_payments (payment_id, order_id, amount_paise, currency, method) VALUES (?,?,?,?,?)")
       ->execute([$payment,$order,$p['amount'],mb_substr((string)($p['currency']??''),0,3),mb_substr((string)($p['method']??''),0,20)]);
    $row=kfsPaymentRow($payment);
    if($row['outcome']!=='pending') return kfsPaymentResult($row);

    $po=kfsOne("SELECT po.*, h.status AS hold_status, h.expires_at, h.check_in FROM payment_orders po
        JOIN booking_holds h ON h.token=po.hold_token WHERE po.order_id=?",[$order]);
    if(!$po) return kfsFlagPayment($payment,'unknown_order','Order '.$order.' was not made by the booking page.');
    if($p['amount']!==(int)$po['amount_paise']||($p['currency']??'')!=='INR'||$po['currency']!=='INR'||($p['amount_refunded']??0)!==0)
        return kfsFlagPayment($payment,'wrong_amount','Expected Rs. '.number_format($po['amount_paise']/100,2).' INR on '.$order.'.',
            $po['status']==='paid'?(int)$po['booking_id']:null);
    if($po['status']==='paid' && $po['payment_id']!==$payment)
        return kfsFlagPayment($payment,'duplicate','Booking already paid by '.$po['payment_id'].'.',(int)$po['booking_id']);

    $now=gmdate('Y-m-d H:i:s');
    $late=$po['hold_status']!=='pending'||$po['expires_at']<=$now;
    if($late && $po['status']!=='paid'){
        return kfsFlagPayment($payment,'late','Hold ended '.$po['expires_at'].' UTC. Review before taking any action.');
    }
    $owned=kfsBeginTransaction($db);
    try {
        // Read again inside the write lock: the webhook and the guest's browser can arrive together.
        $first=(kfsOne("SELECT status FROM payment_orders WHERE order_id=?",[$order])['status']??'')!=='paid';
        $booking=finalizeVerifiedRazorpayPayment($order,$payment);
        acctSyncFromBooking($booking,'Paid online (Razorpay order '.$order.')',$payment);
        $db->prepare("UPDATE online_payments SET outcome='booked', booking_id=?, detail=?, updated_at=datetime('now') WHERE payment_id=?")
           ->execute([$booking,'',$payment]);
        kfsCommitTransaction($db,$owned);
    } catch (DomainException $e) {
        kfsRollbackTransaction($db,$owned);
        if(str_contains($e->getMessage(),'does not match the order')){
            $paid=kfsOne("SELECT payment_id, booking_id FROM payment_orders WHERE order_id=?",[$order]);
            return kfsFlagPayment($payment,'duplicate','Booking already paid by '.$paid['payment_id'].'.',(int)$paid['booking_id']);
        }
        $conflict=str_contains($e->getMessage(),'Inventory conflict');
        return kfsFlagPayment($payment,$conflict?'conflict':(str_contains($e->getMessage(),'hold has expired')?'late':'review'),$e->getMessage());
    } catch (Throwable $e) {
        kfsRollbackTransaction($db,$owned);
        throw $e;
    }
    if($first){
        $b=getBookingById($booking);
        kfsAudit('booking_added','booking',$booking,($b['room_name']??'').' '.($b['check_in']??'').'→'.($b['check_out']??'').
            ' · paid online Rs. '.number_format($p['amount']/100,2).' '.$payment,['id'=>null,'username'=>'website']);
        deferGuestBookingConfirmation($booking);
        deferAdminBookingAlert($booking);
    }
    return kfsPaymentResult(kfsPaymentRow($payment));
}
function kfsFetchPayment(string $id): array {
    if(!preg_match('/^pay_[a-zA-Z0-9]+$/D',$id)) throw new InvalidArgumentException();
    $ch=curl_init('https://api.razorpay.com/v1/payments/'.$id);
    curl_setopt_array($ch,[CURLOPT_USERPWD=>RAZORPAY_KEY_ID.':'.RAZORPAY_KEY_SECRET,
       CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_SSL_VERIFYPEER=>true]);
    $raw=curl_exec($ch);
    if(!$raw||curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) throw new RuntimeException();
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
function kfsVerifyCheckout(string $order, array $data, ?callable $fetch=null): array {
    $id=$data['razorpay_payment_id']??'';
    if (!$order||($data['razorpay_order_id']??null)!==$order||!is_string($id)||
        !verifyRazorpayPaymentSignature($order,$id,(string)($data['razorpay_signature']??''))) throw new DomainException();
    $fetch??='kfsFetchPayment';
    return kfsCheckCaptured($fetch($id),$order,$id);
}
/** Where an order stands, for a guest whose own confirmation call failed (the webhook may have booked it). */
function kfsOrderStatus(string $order): array {
    if($order==='') throw new InvalidArgumentException();
    kfsPaymentsTable();
    $row=kfsOne("SELECT * FROM online_payments WHERE order_id=? ORDER BY outcome='booked' DESC, created_at LIMIT 1",[$order]);
    return $row&&$row['outcome']!=='pending'?kfsPaymentResult($row):['status'=>'pending'];
}
/**
 * A signed Razorpay webhook. Captured payments (payment.captured, order.paid) are booked or recorded;
 * a refund made in Razorpay for a flagged payment closes it. Every other event is acknowledged and ignored.
 */
function kfsSignedEvent(string $raw,string $signature): ?array {
    if(!verifyRazorpayWebhookSignature($raw,$signature)) throw new InvalidArgumentException();
    $event=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    $name=$event['event']??'';
    if(in_array($name,['payment.captured','order.paid'],true)){
        $p=$event['payload']['payment']['entity']??[];
        return kfsCheckCaptured($p,(string)($p['order_id']??''),(string)($p['id']??''));
    }
    if(in_array($name,['refund.processed'],true)){
        $r=$event['payload']['refund']['entity']??[];
        $row=kfsPaymentRow((string)($r['payment_id']??''));
        if(($r['status']??'')==='processed'&&$row&&!in_array($row['outcome'],['booked','pending'],true)&&$row['resolution']===''&&($r['amount']??0)===(int)$row['amount_paise']&&
           preg_match('/^rfnd_[A-Za-z0-9]+$/D',(string)($r['id']??''))){
            getDB()->prepare("UPDATE online_payments SET resolution='refunded', resolution_ref=?, resolved_by='Razorpay',
                resolved_at=datetime('now'), updated_at=datetime('now') WHERE payment_id=? AND resolution=''")->execute([$r['id'],$row['payment_id']]);
            kfsAudit('online_payment_refunded','payment',$row['payment_id'],'Refund '.$r['id'].' reported by Razorpay',['id'=>null,'username'=>'razorpay']);
        }
    }
    return null;
}

// ---- Staff: Online payments (kfs-b/payments.php) -----------------------------------------------------

/** Captured payments that booked nothing and are not yet refunded or matched. */
function kfsPaymentsNeedingAttention(): array {
    kfsPaymentsTable();
    return getDB()->query("SELECT op.*, h.guest_name, h.guest_phone, h.room_id, h.check_in, h.check_out
        FROM online_payments op LEFT JOIN payment_orders po ON po.order_id=op.order_id
        LEFT JOIN booking_holds h ON h.token=po.hold_token
        WHERE op.outcome NOT IN ('booked','pending') AND op.resolution='' ORDER BY op.created_at")->fetchAll();
}
// Cancellation rule: a guest who booked with us directly and cancels 48 hours or
// more before check-in (11 AM on the arrival day, farm time) gets half of what they paid back; later,
// nothing. Booking-site guests follow that site's own rules, so they are left out.
const KFS_CHECK_IN_TIME = '11:00';
const KFS_REFUND_NOTICE_HOURS = 48;
function kfsCancelRefundPaise(string $checkIn, int $paidPaise, int $cancelledAt): int {
    $arrive=(new DateTimeImmutable($checkIn.' '.KFS_CHECK_IN_TIME,new DateTimeZone(PROPERTY_TIMEZONE)))->getTimestamp();
    return $arrive-$cancelledAt>=KFS_REFUND_NOTICE_HOURS*3600 ? intdiv(max(0,$paidPaise),2) : 0;
}
/** Booking sites, whose own cancellation rules apply. */
function kfsOtaSources(): array {
    $ota=SUPPORTED_ICAL_PLATFORMS;
    if(defined('OTA_COMMISSIONS')) foreach(OTA_COMMISSIONS as $src=>$pct) if($pct>0&&$src!=='razorpay') $ota[]=$src;
    return array_values(array_unique(array_map('strtolower',$ota)));
}
/**
 * Direct bookings cancelled in the last 90 days that are still owed money under the rule: the refund
 * due is half of what was paid, less refunds already recorded. A refund recorded on the booking's
 * payments page (after paying it back in Razorpay, cash or bank) takes it off the list.
 */
function kfsRefundsDue(): array {
    $ota=kfsOtaSources();
    $ph=implode(',',array_fill(0,count($ota),'?'));
    $q=getDB()->prepare("SELECT b.id, b.guest_name, b.guest_phone, b.room_id, b.check_in, b.check_out, b.source,
        COALESCE((SELECT MAX(a.created_at) FROM audit_log a WHERE a.action='booking_cancelled' AND a.entity='booking' AND a.entity_id=CAST(b.id AS TEXT)), b.updated_at) cancelled_at,
        COALESCE((SELECT SUM(amount_paise) FROM payments p WHERE p.booking_id=b.id AND p.voided=0 AND p.kind='payment'),0) paid,
        COALESCE((SELECT SUM(amount_paise) FROM payments p WHERE p.booking_id=b.id AND p.voided=0 AND p.kind='refund'),0) refunded
        FROM bookings b WHERE b.status='cancelled' AND lower(COALESCE(b.source,'')) NOT IN ($ph)
        AND b.updated_at >= datetime('now','-90 days') ORDER BY b.check_in");
    $q->execute($ota);
    $due=[];
    foreach($q->fetchAll() as $b){
        $at=strtotime((string)$b['cancelled_at'].' UTC')?:time();
        $owed=kfsCancelRefundPaise((string)$b['check_in'],(int)$b['paid'],$at)-(int)$b['refunded'];
        if($owed>0) $due[]=$b+['due'=>$owed,'cancelled_ts'=>$at];
    }
    return $due;
}
function kfsRefundsDueCount(): int {
    try { return count(kfsRefundsDue()); } catch (Throwable $e) { return 0; }
}
function kfsPaymentsAttentionCount(): int {
    try { kfsPaymentsTable();
        return (int)getDB()->query("SELECT COUNT(*) FROM online_payments WHERE outcome NOT IN ('booked','pending') AND resolution=''")->fetchColumn();
    } catch (Throwable $e) { return 0; }
}
/**
 * Close a flagged payment: 'refunded' once the money went back in Razorpay (with its rfnd_ reference),
 * or 'attach' to add it to a booking's ledger. One staff action per payment; audited.
 */
function kfsResolvePayment(string $payment, string $action, string $ref, ?array $user=null): string {
    $user??=currentUser();
    $db=getDB();
    $owned=kfsBeginTransaction($db);
    try {
        $row=kfsPaymentRow($payment);
        if(!$row||in_array($row['outcome'],['booked','pending'],true)) throw new InvalidArgumentException('That payment does not need attention.');
        if($row['resolution']!=='') throw new InvalidArgumentException('That payment was already dealt with.');
        $by=mb_substr((string)($user['name']??$user['username']??'staff'),0,60);
        if($action==='refunded'){
            $ref=trim($ref);
            if(!preg_match('/^rfnd_[A-Za-z0-9]{6,40}$/D',$ref)) throw new InvalidArgumentException('Enter the Razorpay refund reference, which starts with rfnd_.');
            $db->prepare("UPDATE online_payments SET resolution='refunded', resolution_ref=?, resolved_by=?, resolved_at=datetime('now'),
                updated_at=datetime('now') WHERE payment_id=?")->execute([$ref,$by,$payment]);
            $msg='Marked as refunded.';
        } elseif($action==='attach'){
            $id=(int)preg_replace('/\D/','',$ref);
            $b=$id?getBookingById($id):null;
            if(!$b||($b['source']??'')==='blocked') throw new InvalidArgumentException('No booking with that number.');
            if(($row['currency']??'')!=='INR') throw new InvalidArgumentException('Only rupee payments can be added to a booking.');
            $on=date('Y-m-d',strtotime($row['created_at'].' UTC'));
            acctRecord($id,'payment',number_format($row['amount_paise']/100,2,'.',''),'online',$payment,min($on,date('Y-m-d')),
                'Online payment matched by '.$by.' ('.(KFS_PAYMENT_PROBLEMS[$row['outcome']]??$row['outcome']).')');
            $db->prepare("UPDATE online_payments SET resolution='attached', resolution_ref=?, booking_id=?, resolved_by=?,
                resolved_at=datetime('now'), updated_at=datetime('now') WHERE payment_id=?")->execute([(string)$id,$id,$by,$payment]);
            $msg='Added to booking '.formatBookingNumber($b).'.';
        } else throw new InvalidArgumentException('Unknown action.');
        kfsCommitTransaction($db,$owned);
    } catch (Throwable $e) { kfsRollbackTransaction($db,$owned); throw $e; }
    kfsAudit('online_payment_'.$action,'payment',$payment,$msg.' '.$ref,$user);
    return $msg;
}
