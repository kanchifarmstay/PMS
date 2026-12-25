<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/channel-manager/package-c-service.php';

function pcFixture(): array {
    $db = getDB();
    $db->exec('DELETE FROM package_c_allocations');
    resetAvailabilityData();
    foreach (relatedInventoryIds(KFS_PACKAGE_C) as $room) {
        $db->prepare("INSERT INTO external_calendars(room_id,platform,ical_url,last_status,last_synced)
            VALUES (?,'airbnb',?,'ok',datetime('now'))")->execute([$room,"https://example.test/$room.ics"]);
    }
    return ['id'=>0,'role'=>'owner','username'=>'test'];
}

function pcExpectDenied(callable $action): void {
    try { $action(); } catch (DomainException | InvalidArgumentException $e) { return; }
    throw new RuntimeException('Expected unsafe operation to be rejected');
}

function pcRefresh(): void {
    getDB()->exec("UPDATE booking_holds SET created_at=datetime('now','-2 minutes')");
    getDB()->exec("UPDATE package_c_exports SET served_at=datetime('now','-1 minute')");
    getDB()->exec("UPDATE external_calendars SET last_synced=datetime('now'),last_status='ok'");
}

test('C allocation isolates the destination, stays out of revenue, and releases safely', function (): void {
    $owner = pcFixture();
    $db = getDB();
    $in = '2032-02-01'; $out = '2032-02-03';
    $id = packageCReserve($in, $out, $owner);
    $audit = array_merge(packageCTargets(), ['other-channels']);
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM bookings')->fetchColumn());
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM payment_orders')->fetchColumn());
    foreach (['group-package-a','group-package-b','white-villa','white-villa-room-2','white-villa-full-floor',
              'pondside-retreat','tranquil-retreat','natures-nest','kanchi-farm-stay',KFS_PACKAGE_C] as $room) {
        assertFalse(isInventoryAvailable($room, $in, $out), $room);
        assertTrue(isInventoryAvailable($room, $out, '2032-02-04'), $room);
        assertSame($room === KFS_PACKAGE_C ? [] : [$in],
            array_column(collectAvailabilityEvents($room,'airbnb',$in),'check_in'),$room);
        assertSame([$in],array_column(collectAvailabilityEvents($room,'booking.com',$in),'check_in'),$room);
    }
    foreach (['wooden-villa','wooden-cottage','tent','tree-house'] as $room) {
        assertTrue(isInventoryAvailable($room, $in, $out), $room);
        assertSame([], collectAvailabilityEvents($room,'airbnb',$in));
    }
    pcExpectDenied(fn()=>packageCReserve($in, $out, $owner));
    pcExpectDenied(fn()=>createConfirmedBooking(['room_id'=>'group-package-a','check_in'=>$in,'check_out'=>$out,'source'=>'phone']));
    pcExpectDenied(fn()=>packageCReview($id,'verify',$audit,$owner));
    pcRefresh();
    pcExpectDenied(fn()=>packageCReview($id,'verify',$audit,$owner));
    assertSame([], packageCExportTimes($id));
    recordPackageCExports('group-package-a','airbnb',[]);
    recordPackageCExports('group-package-a','booking.com',collectAvailabilityEvents('group-package-a','booking.com',$in));
    assertSame([], packageCExportTimes($id));
    foreach (packageCTargets() as $room) {
        recordPackageCExports($room,'airbnb',collectAvailabilityEvents($room,'airbnb',$in));
    }
    assertSame(count(packageCTargets()), count(packageCExportTimes($id)));
    pcExpectDenied(fn()=>packageCReview($id,'verify',$audit,$owner));
    pcRefresh();
    pcExpectDenied(fn()=>packageCReview($id,'verify',packageCTargets(),$owner));
    packageCReview($id,'verify',$audit,$owner);
    assertTrue(!empty(packageCActiveHolds()[0]['verified_at']));
    pcExpectDenied(fn()=>packageCReview($id,'release',[],$owner));
    $db->exec("UPDATE package_c_allocations SET verified_at=datetime('now','-1 minute')");
    packageCReview($id,'release',['closed'],$owner);
    assertSame([], packageCActiveHolds());
    assertTrue(isInventoryAvailable('group-package-b',$in,$out));
    pcExpectDenied(fn()=>packageCReview($id,'release',['closed'],$owner));
});

test('C gate refuses bad dates, stale, duplicated, missing and failed calendars', function (): void {
    $owner = pcFixture();
    $db = getDB();
    $make = fn()=>packageCReserve('2032-02-01','2032-02-03',$owner);
    pcExpectDenied(fn()=>packageCReserve('2032-02-01','2032-02-01',$owner));
    foreach (["last_status='error'","last_synced=NULL","last_synced=datetime('now','-6 minutes')","is_active=0"] as $change) {
        $db->exec("UPDATE external_calendars SET $change WHERE room_id='group-package-b'");
        pcExpectDenied($make);
        $db->exec("UPDATE external_calendars SET last_status='ok',last_synced=datetime('now'),is_active=1");
    }
    $db->exec("INSERT INTO external_calendars (room_id,platform,ical_url,last_status,last_synced)
        VALUES ('natures-nest','airbnb','https://example.test/second.ics','ok',datetime('now'))");
    pcExpectDenied($make);
    assertSame([], packageCActiveHolds());
});

test('C refuses reused calendars, a busy sync lock and a real pre-existing booking', function (): void {
    $owner = pcFixture();
    $db = getDB();
    $make = fn()=>packageCReserve('2032-02-01','2032-02-03',$owner);
    $db->exec("UPDATE external_calendars SET ical_url='https://example.test/group-package-a.ics'
        WHERE room_id='group-package-c'");
    pcExpectDenied($make);
    pcFixture();
    $busy = false;
    try {
        withSyncLock($make, true);
    } catch (RuntimeException $e) {
        $busy = str_contains($e->getMessage(), 'sync is already running');
    }
    assertTrue($busy);
    createConfirmedBooking(['room_id'=>'pondside-retreat','check_in'=>'2032-02-02','check_out'=>'2032-02-04',
        'source'=>'direct','guest_name'=>'Test Guest']);
    pcExpectDenied($make);
    assertSame([],packageCActiveHolds());
});

test('a conflicting reservation during review keeps C locked and an accepted C cannot be released', function (): void {
    $owner = pcFixture();
    $db = getDB();
    $id = packageCReserve('2032-02-01','2032-02-03',$owner);
    foreach (packageCTargets() as $room) {
        recordPackageCExports($room,'airbnb',collectAvailabilityEvents($room,'airbnb','2032-02-01'));
    }
    pcRefresh();
    $feed = $db->query("SELECT * FROM external_calendars WHERE room_id='group-package-b'")->fetch();
    $block = ['external_uid'=>'reserved','summary'=>'Reserved','check_in'=>'2032-02-02','check_out'=>'2032-02-04'];
    applyIcalSnapshot($feed,[$block]);
    pcExpectDenied(fn()=>packageCReview($id,'verify',array_merge(packageCTargets(),['other-channels']),$owner));
    assertSame(null, packageCActiveHolds()[0]['verified_at']);
    applyIcalSnapshot($feed,[]);
    $c = $db->query("SELECT * FROM external_calendars WHERE room_id='group-package-c'")->fetch();
    applyIcalSnapshot($c,[$block]);
    pcExpectDenied(fn()=>packageCReview($id,'release',['closed'],$owner));
    assertSame([], collectAvailabilityEvents(KFS_PACKAGE_C,'airbnb','2032-02-01'));
    assertSame(['2032-02-01'], array_column(collectAvailabilityEvents('group-package-b','airbnb','2032-02-01'),'check_in'));
    assertSame(1,count(packageCActiveHolds()));
    $db->exec("UPDATE booking_holds SET expires_at=datetime('now','-1 second')");
    assertSame([],packageCActiveHolds());
    assertFalse(isInventoryAvailable('group-package-b','2032-02-02','2032-02-04'));
    pcFixture();
    resetAvailabilityData();
});

test('two suites still permit the whole farm until another distinct room is taken', function (): void {
    $base = ['check_in'=>'2032-02-01','check_out'=>'2032-02-03'];
    $rows = [$base + ['room_id'=>'group-package-b'], $base + ['room_id'=>'natures-nest']];
    assertSame([], groupThresholdRangesFromRows($rows,'2032-02-01'));
    $rows[] = $base + ['room_id'=>'pondside-retreat'];
    assertSame([$base],groupThresholdRangesFromRows($rows,'2032-02-01'));
});

test('C request and imported closures require exact dates, feed proof and individual attribution', function (): void {
    $owner = pcFixture();
    $db = getDB();
    $in = '2032-02-01'; $out = '2032-02-03';
    $feeds = array_column(getExternalCalendars(),null,'room_id');
    $echo = ['external_uid'=>'closed','summary'=>'Airbnb (Not available)','check_in'=>$in,'check_out'=>$out];
    $suite = $feeds['natures-nest'];
    $c = $feeds[KFS_PACKAGE_C];
    $make = fn()=>packageCReserve($in,$out,$owner,true);
    applyIcalSnapshot($suite,[$echo]);
    pcExpectDenied($make);
    applyIcalSnapshot($suite,[]);
    applyIcalSnapshot($c,[['summary'=>'Reserved'] + $echo]);
    pcExpectDenied($make);
    applyIcalSnapshot($c,[$echo]);
    pcExpectDenied(fn()=>packageCReserve($in,$out,$owner));
    $id = $make();
    $hold = packageCActiveHolds()[0];
    $check = fn()=>packageCReviewBlocks($in,$out,$hold['token'],packageCExportTimes($id),$db);
    applyIcalSnapshot($suite,[$echo]);
    assertSame(null,$check());
    applyIcalSnapshot($suite,[]);
    foreach (packageCTargets() as $room) {
        recordPackageCExports($room,'airbnb',collectAvailabilityEvents($room,'airbnb',$in));
    }
    pcRefresh();
    applyIcalSnapshot($suite,[$echo]);
    assertSame([KFS_PACKAGE_C,'natures-nest'],$check());
    $audit = array_merge(packageCTargets(), ['other-channels','attributed-group-package-c']);
    pcExpectDenied(fn()=>packageCReview($id,'verify',$audit,$owner));
    $audit[] = 'attributed-natures-nest';
    packageCReview($id,'verify',$audit,$owner);
    assertFalse(isInventoryAvailable(KFS_PACKAGE_C,$in,$out));
    assertFalse(isInventoryAvailable('natures-nest',$in,$out));
    foreach ([['summary'=>'Reserved'],['check_out'=>'2032-02-04'],['check_in'=>'2032-02-02']] as $change) {
        applyIcalSnapshot($suite,[$change + $echo]);
        pcExpectDenied(fn()=>packageCReview($id,'verify',$audit,$owner));
    }
    applyIcalSnapshot($suite,[$echo, ['external_uid'=>'second'] + $echo]);
    assertSame(null,$check());
    applyIcalSnapshot($suite,[$echo]);
    $db->exec("UPDATE external_blocks SET platform='agoda' WHERE room_id='natures-nest'");
    assertSame(null,$check());
    pcFixture();
    resetAvailabilityData();
});
