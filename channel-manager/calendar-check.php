<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/checkout-service.php';
$feeds=kfsFeedHealth();
printf("Active feeds %d, export token %s, checkout %s\n",count($feeds),ICAL_TOKEN!==''?'set':'missing',kfsCheckoutMode());
foreach ($feeds as $f) printf("%-24s %-18s %s UTC %s\n",$f['room_id'],$f['platform'],$f['last_synced']??'never',$f['fresh']?'OK':'CHECK');
$map=kfsCalendarMap($feeds);
printf("KFS_CALENDAR_MAP=%s\n",$map);
$wrong=getenv('KFS_CALENDAR_MAP') && !hash_equals($map,getenv('KFS_CALENDAR_MAP'));
if ($wrong) echo "Room/channel list changed. Review the mapping before accepting payments.\n";
exit($wrong||!$feeds||ICAL_TOKEN===''||in_array(0,array_column($feeds,'fresh'))?1:0);
