<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/checkout-service.php';
try {
    $action=$_GET['action']??'';
    $post=$_SERVER['REQUEST_METHOD']==='POST';
    if ($post && $action==='webhook') {
        if(kfsCheckoutMode()==='off') jsonResponse(['error'=>'Checkout disabled'],503);
        // 200 once the payment is booked or recorded for staff, so Razorpay stops resending it; a
        // database or other unexpected error answers 503 and Razorpay retries later.
        kfsSignedEvent(file_get_contents('php://input'),$_SERVER['HTTP_X_RAZORPAY_SIGNATURE']??'');
        jsonResponse(['received'=>true]);
    }
    if(!$post && $action==='rates') {
        $rates=[];
        foreach(ROOM_IDS as $id=>$name){
            $p=roomPricing($id);
            $rates[$id]=['fromPaise'=>(int)round(100*min($p['weekday'],$p['weekend'])),
             'adults'=>(int)$p['base_adults'],'children'=>(int)$p['base_children'],
             'maxAdults'=>(int)$p['max_adults'],'maxChildren'=>(int)$p['max_children']];
        }
        jsonResponse(['rates'=>$rates]);
    }
    if(!$post||!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')||
       (int)($_SERVER['CONTENT_LENGTH']??0)>8192) jsonResponse(['error'=>'Invalid request'],400);
    $input=readJsonRequest();
    session_name('kfs_guest');startSecureSession();
    if($action==='search') jsonResponse(['rooms'=>kfsOffers($input),'token'=>csrfToken(),'mode'=>kfsCanSell()?kfsCheckoutMode():'off']);
    if(!validateCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN']??null)) jsonResponse(['error'=>'Refresh to check availability again.'],403);
    if($action==='order'){
        $fingerprint=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
        $prior=$_SESSION['last_order']??null;
        if ($prior && hash_equals($prior['fingerprint'],$fingerprint) && kfsCanSell()) {
            $q=getDB()->prepare("SELECT 1 FROM payment_orders p JOIN booking_holds h ON h.token=p.hold_token WHERE p.order_id=? AND h.status='pending' AND h.expires_at>datetime('now')");
            $q->execute([$prior['order']['id']]);
            if($q->fetchColumn()) jsonResponse($prior['order']);
        }
        if(time()-($_SESSION['last_attempt']??0)<8) jsonResponse(['error'=>'Please wait a few seconds.'],429);
        $_SESSION['last_attempt']=time();
        $order=kfsNewOrder($input);
        $_SESSION['last_order']=['fingerprint'=>$fingerprint,'order'=>$order];
        $_SESSION['orders'][$order['id']]=$order['id'];
        jsonResponse($order);
    }
    if($action==='verify' && kfsCheckoutMode()!=='off'){
        $order=$_SESSION['orders'][$input['razorpay_order_id']??'']??'';
        $result=kfsVerifyCheckout($order,$input);
        jsonResponse($result,$result['status']==='booked'?200:202);
    }
    if($action==='status'){
        $order=$_SESSION['orders'][$input['order']??'']??'';
        $result=kfsOrderStatus($order);
        jsonResponse($result,$result['status']==='booked'?200:202);
    }
    jsonResponse(['error'=>'Invalid request'],400);
} catch(KfsTooManyHolds $e) {jsonResponse(['error'=>'Too many booking attempts from here. Try again in an hour, or WhatsApp the farm.'],429);}
catch(InvalidArgumentException $e) {jsonResponse(['error'=>'Check dates, guest counts and contact details.'],422);}
catch(DomainException $e){jsonResponse(['error'=>'Availability or payment status changed. Check with the farm before retrying.'],409);}
catch(Throwable $e){jsonResponse(['error'=>'Could not complete the request. Contact the farm for help.'],503);}
