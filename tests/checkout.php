<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/channel-manager/checkout-service.php';

function checkoutSample(string $order, string $day): array {
    $data = ['checkIn'=>$day, 'checkOut'=>date('Y-m-d',strtotime($day.' +1 day')), 'adults'=>2,
        'children'=>0, 'roomId'=>'pondside-retreat', 'guestName'=>'Test Guest',
        'guestEmail'=>'guest@example.test', 'guestPhone'=>'0000000000'];
    $offers = array_column(kfsOffers($data),null,'room_id');
    $data['expectedPaise'] = (int)round($offers['pondside-retreat']['total'] * 100);
    $res = kfsNewOrder($data, static fn($payload) => ['id'=>$order]);
    assertFalse(isset($res['holdToken']));
    return ['id'=>'pay_'.substr($order,6), 'order_id'=>$order, 'amount'=>$res['amount'],
        'currency'=>'INR', 'status'=>'captured', 'captured'=>true, 'method'=>'upi'];
}

function checkoutEvent(array $p, string $name='payment.captured'): ?array {
    $raw = json_encode(['event'=>$name,'payload'=>['payment'=>['entity'=>$p]]],JSON_THROW_ON_ERROR);
    return kfsSignedEvent($raw,hash_hmac('sha256',$raw,RAZORPAY_WEBHOOK_SECRET));
}

test('new checkout requires a healthy feed map and protects package availability during payment', function (): void {
    resetAvailabilityData();
    putenv('KFS_CHECKOUT=test');
    putenv('KFS_CALENDAR_MAP');
    assertSame('test',kfsCheckoutMode());
    $db=getDB();
    $db->exec("INSERT INTO external_calendars(room_id,platform,ical_url,last_status,last_synced)
        VALUES ('pondside-retreat','airbnb','https://example.test/mock.ics','ok',datetime('now'))");
    putenv('KFS_CALENDAR_MAP='.kfsCalendarMap(kfsFeedHealth()));
    assertTrue(kfsCanSell());
    $db->exec("UPDATE external_calendars SET last_synced=datetime('now','-2 hours')");
    assertFalse(kfsCanSell());
    $db->exec("UPDATE external_calendars SET last_synced=datetime('now'),room_id='natures-nest'");
    assertFalse(kfsCanSell());
    $db->exec("UPDATE external_calendars SET room_id='pondside-retreat'");
    $day = date('Y-m-d',strtotime('+121 days'));
    $next = date('Y-m-d',strtotime('+122 days'));
    $p = checkoutSample('order_SampleA',$day);
    $rooms=array_column(expandCalendarEntriesToRelatedInventory(activeInventoryHoldEntries()),'room_id');
    foreach (['pondside-retreat','group-package-a','group-package-c'] as $id) {
        assertTrue(in_array($id,$rooms,true));
        assertFalse(isInventoryAvailable($id,$day,$next));
    }
    assertTrue(isInventoryAvailable('group-package-b',$day,$next));
    $callback = ['razorpay_order_id'=>$p['order_id'],'razorpay_payment_id'=>$p['id'],
        'razorpay_signature'=>hash_hmac('sha256',$p['order_id'].'|'.$p['id'],RAZORPAY_KEY_SECRET)];
    $first = kfsVerifyCheckout($p['order_id'],$callback,static fn($id)=>$p);
    assertSame('booked',$first['status']);
    assertSame($first,checkoutEvent($p));
    assertSame($first,checkoutEvent($p,'order.paid'));
    assertSame($first,kfsOrderStatus($p['order_id']));
    assertSame(1,(int)$db->query("SELECT count(*) FROM bookings")->fetchColumn());
    assertSame($p['amount'],acctNetPaise($first['booking']));
    assertSame('duplicate',checkoutEvent(['id'=>'pay_RepeatA']+$p)['reason']);
    assertSame([],activeInventoryHoldEntries());
});

test('late or wrong amount captures go to review without reopening expired holds',function (): void {
    $day = date('Y-m-d',strtotime('+124 days'));
    $p = checkoutSample('order_SampleB',$day);
    getDB()->exec("UPDATE booking_holds SET expires_at=datetime('now','-1 second') WHERE status='pending'");
    assertSame('late',checkoutEvent($p)['reason']);
    assertSame('review',kfsOrderStatus($p['order_id'])['status']);
    assertTrue(isInventoryAvailable('pondside-retreat',$day,date('Y-m-d',strtotime('+125 days'))));
    $p = checkoutSample('order_SampleC',date('Y-m-d',strtotime('+126 days')));
    assertSame('wrong_amount',checkoutEvent(['amount'=>1]+$p)['reason']);
    assertSame(1,(int)getDB()->query("SELECT count(*) FROM bookings")->fetchColumn());
    pcExpectDenied(fn()=>kfsSignedEvent('{}','invalid'));
    putenv('KFS_CHECKOUT');
    putenv('KFS_CALENDAR_MAP');
    assertFalse(kfsCanSell());
});

test('direct cancellation refund cutoff includes exactly 48 hours before local check-in',function (): void {
    $cutoff = strtotime('2032-07-01 11:00 Asia/Kolkata')-48*3600;
    assertSame(5000,kfsCancelRefundPaise('2032-07-01',10000,$cutoff));
    assertSame(0,kfsCancelRefundPaise('2032-07-01',10000,$cutoff+1));
});
