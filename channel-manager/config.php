<?php
declare(strict_types=1);

require_once __DIR__ . '/env-loader.php';
$kfsEnvFileOverride = getenv('KFS_ENV_FILE');
$kfsPrivateConfigRequired = ($kfsEnvFileOverride !== false && trim($kfsEnvFileOverride) !== '')
    || getenv('KFS_DB_PATH') === false;
loadKfsEnvFile(kfsEnvFilePath(__DIR__), $kfsPrivateConfigRequired);
unset($kfsEnvFileOverride, $kfsPrivateConfigRequired);

/** Runtime configuration. Secrets come from the hosting environment. */
function kfsEnv(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value === false ? $default : trim((string)$value);
}

define('APP_ENV', kfsEnv('KFS_APP_ENV', 'production'));
$propertyTimezone = kfsEnv('KFS_PROPERTY_TIMEZONE', 'Asia/Kolkata');
if (!in_array($propertyTimezone, DateTimeZone::listIdentifiers(), true)) $propertyTimezone = 'Asia/Kolkata';
define('PROPERTY_TIMEZONE', $propertyTimezone);
date_default_timezone_set(PROPERTY_TIMEZONE);
define('DB_PATH', kfsEnv('KFS_DB_PATH', __DIR__ . '/calendar.db'));
define('SITE_URL', rtrim(kfsEnv('KFS_SITE_URL', 'https://kanchifarmstay.com'), '/'));
define('ADMIN_PASSWORD_HASH', kfsEnv('KFS_ADMIN_PASSWORD_HASH'));
define('ICAL_TOKEN', kfsEnv('KFS_ICAL_TOKEN'));
define('DOCUMENT_SIGNING_SECRET', kfsEnv('KFS_DOCUMENT_SIGNING_SECRET'));
define('CRON_SECRET', kfsEnv('KFS_CRON_SECRET'));
define('RAZORPAY_KEY_ID', kfsEnv('KFS_RAZORPAY_KEY_ID'));
define('RAZORPAY_KEY_SECRET', kfsEnv('KFS_RAZORPAY_KEY_SECRET'));
define('RAZORPAY_WEBHOOK_SECRET', kfsEnv('KFS_RAZORPAY_WEBHOOK_SECRET'));
define('WHATSAPP_PROVIDER', kfsEnv('KFS_WHATSAPP_PROVIDER', 'none'));
define('WHATSAPP_PHONE', kfsEnv('KFS_WHATSAPP_PHONE'));
define('CALLMEBOT_API_KEY', kfsEnv('KFS_CALLMEBOT_API_KEY'));
define('META_WA_TOKEN', kfsEnv('KFS_META_WA_TOKEN'));
define('META_WA_PHONE_ID', kfsEnv('KFS_META_WA_PHONE_ID'));
define('META_WA_VERIFY_TOKEN', kfsEnv('KFS_META_WA_VERIFY_TOKEN'));
// Admin alert on a direct booking: an approved template sent from the property's
// own WhatsApp API number (see admin-alerts.php). Falls back to the Meta inbox token.
define('ADMIN_ALERT_WA_TOKEN', kfsEnv('KFS_WA_TOKEN', META_WA_TOKEN));
define('ADMIN_ALERT_WA_PHONE_ID', kfsEnv('KFS_WA_PHONE_ID', META_WA_PHONE_ID));
define('ADMIN_ALERT_WA_NUMBERS', kfsEnv('KFS_ADMIN_WA_NUMBERS'));
define('ADMIN_ALERT_TEMPLATE', kfsEnv('KFS_ADMIN_BOOKING_TEMPLATE', 'kfs_direct_booking_alert'));
define('ADMIN_PMS_ALERT_TEMPLATE', kfsEnv('KFS_ADMIN_PMS_BOOKING_TEMPLATE', ADMIN_ALERT_TEMPLATE));
define('ADMIN_ALERT_TEMPLATE_LANG', kfsEnv('KFS_ADMIN_BOOKING_TEMPLATE_LANG', 'en'));
// Bill page "Send on WhatsApp": approved template sent to the guest from the same API number.
define('INVOICE_WA_TEMPLATE', kfsEnv('KFS_INVOICE_TEMPLATE', 'kfs_invoice_ready'));
// Guest confirmation on a new direct/admin booking (see guest-whatsapp.php).
define('GUEST_CONFIRM_TEMPLATE', kfsEnv('KFS_GUEST_CONFIRM_TEMPLATE', 'kfs_booking_confirmed'));
define('BANK_NAME', kfsEnv('KFS_BANK_NAME'));
define('BANK_ACCOUNT_NAME', kfsEnv('KFS_BANK_ACCOUNT_NAME'));
define('BANK_ACCOUNT_NO', kfsEnv('KFS_BANK_ACCOUNT_NO'));
define('BANK_IFSC', kfsEnv('KFS_BANK_IFSC'));
define('UPI_ID', kfsEnv('KFS_UPI_ID'));

define('OTA_COMMISSIONS', [
    'airbnb'=>15, 'booking.com'=>15, 'booking'=>15, 'agoda'=>15,
    'makemytrip'=>11, 'razorpay'=>2, 'direct'=>0, 'manual'=>0, 'blocked'=>0,
]);

define('ROOM_IDS', [
    'wooden-villa'=>'Wooden Villa',
    'white-villa'=>'White Villa — Room 1',
    'white-villa-room-2'=>'White Villa — Room 2',
    'white-villa-full-floor'=>'White Villa — Full 1st Floor',
    'natures-nest'=>"Nature's Nest",
    'tranquil-retreat'=>'Tranquil Retreat',
    'wooden-cottage'=>'Wooden Cottage',
    'kanchi-farm-stay'=>'KanchiFarmStay (Group Booking)',
    'tent'=>'Tent',
    'tree-house'=>'Tree House',
    'pondside-retreat'=>'Pondside Retreat',
    'group-package-a'=>'Group Package A (4 Villas, 10–18 Guests)',
    'group-package-b'=>'Group Package B (2 Suites, 8–14 Guests)',
    'group-package-c'=>'Group Package C (4 Villas, 14–24 Guests)',
]);

define('ROOM_PRICING', [
    'wooden-villa'=>['weekday'=>3300,'weekend'=>3800,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'white-villa'=>['weekday'=>2300,'weekend'=>2800,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'white-villa-room-2'=>['weekday'=>1300,'weekend'=>1300,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'white-villa-full-floor'=>['weekday'=>2800,'weekend'=>3300,'base_adults'=>4,'base_children'=>2,'max_adults'=>6,'max_children'=>3],
    'natures-nest'=>['weekday'=>2800,'weekend'=>3300,'base_adults'=>4,'base_children'=>2,'max_adults'=>5,'max_children'=>3],
    'tranquil-retreat'=>['weekday'=>2800,'weekend'=>3300,'base_adults'=>4,'base_children'=>2,'max_adults'=>5,'max_children'=>3],
    'wooden-cottage'=>['weekday'=>3300,'weekend'=>3800,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'kanchi-farm-stay'=>['weekday'=>9000,'weekend'=>10000,'base_adults'=>10,'base_children'=>4,'max_adults'=>25,'max_children'=>6],
    'tent'=>['weekday'=>800,'weekend'=>800,'base_adults'=>2,'base_children'=>0,'max_adults'=>2,'max_children'=>1],
    'tree-house'=>['weekday'=>1800,'weekend'=>1800,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'pondside-retreat'=>['weekday'=>2500,'weekend'=>3000,'base_adults'=>2,'base_children'=>1,'max_adults'=>4,'max_children'=>2],
    'group-package-a'=>['weekday'=>13000,'weekend'=>13000,'base_adults'=>10,'base_children'=>4,'max_adults'=>18,'max_children'=>6],
    'group-package-b'=>['weekday'=>6000,'weekend'=>6000,'base_adults'=>8,'base_children'=>4,'max_adults'=>14,'max_children'=>6],
    'group-package-c'=>['weekday'=>12000,'weekend'=>12000,'base_adults'=>14,'base_children'=>4,'max_adults'=>24,'max_children'=>6],
]);

define('EXTRA_ADULT_RATE', 800);
define('EXTRA_CHILD_RATE', 500);
define('WEEKEND_ISO_DAYS', [5, 6]);
define('PAYMENT_HOLD_MINUTES', 15);
define('INVENTORY_COMPONENTS', [
    'white-villa-full-floor'=>['white-villa', 'white-villa-room-2'],
    'group-package-a'=>['wooden-villa', 'white-villa', 'white-villa-room-2', 'white-villa-full-floor', 'wooden-cottage', 'pondside-retreat'],
    'group-package-b'=>['tranquil-retreat', 'natures-nest'],
    'group-package-c'=>['white-villa', 'white-villa-room-2', 'white-villa-full-floor', 'pondside-retreat', 'tranquil-retreat', 'natures-nest'],
    'kanchi-farm-stay'=>array_values(array_filter(array_keys(ROOM_IDS), static fn(string $id): bool => $id !== 'kanchi-farm-stay')),
]);
define('GROUP_INVENTORY_ID', 'kanchi-farm-stay');
define('GROUP_BOOKING_THRESHOLD', 3);
define('SUPPORTED_ICAL_PLATFORMS', ['airbnb', 'booking.com', 'agoda', 'makemytrip']);

define('ROOM_SHORT_CODES', [
    'wooden-villa'           => 'WV',
    'wooden-cottage'         => 'WC',
    'white-villa'            => 'WV1',
    'white-villa-room-2'     => 'WV2',
    'white-villa-full-floor' => 'WVF',
    'natures-nest'           => 'NN',
    'tranquil-retreat'       => 'TR',
    'pondside-retreat'       => 'PR',
    'tree-house'             => 'TH',
    'tent'                   => 'TNT',
    'kanchi-farm-stay'       => 'KFS',
    'group-package-a'        => 'GPA',
    'group-package-b'        => 'GPB',
    'group-package-c'        => 'GPC',
]);
define('BOOKING_SERIAL_START_DATE', '2026-11-01');

function roomShortCode(string $roomId): string {
    if (isset(ROOM_SHORT_CODES[$roomId])) return ROOM_SHORT_CODES[$roomId];
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $roomId));
    return substr($clean, 0, 3) ?: 'KFS';
}

/** Display code for a booking: "WV-001" for Nov 2026+ bookings, or "#0520" for legacy ones. */
function formatBookingNumber(array $b): string {
    $no = trim((string)($b['booking_no'] ?? ''));
    if ($no !== '') return $no;
    $id = (int)($b['id'] ?? 0);
    return $id > 0 ? '#' . str_pad((string)$id, 4, '0', STR_PAD_LEFT) : '';
}

/** Parameter value for WhatsApp templates whose text already includes "#" before the booking variable. */
function formatBookingParam(array $b): string {
    $no = trim((string)($b['booking_no'] ?? ''));
    if ($no !== '') return $no;
    return str_pad((string)($b['id'] ?? 0), 4, '0', STR_PAD_LEFT);
}
