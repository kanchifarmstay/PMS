<?php
// The same top menu as admin.php, for the staff pages that stand on their own (Front Desk, Accounts,
// Expenses, Bills, Payments, ID documents, WhatsApp logs, Staff, Change history, Backups).
// Header only: "All tools" opens the full menu on admin.php. Reads nothing and writes nothing.
if (empty($_SESSION['admin_logged_in']) || defined('KB_STANDALONE_NAV')) return;
define('KB_STANDALONE_NAV', true);
require_once dirname(__DIR__) . '/auth.php';
(static function (): void {
$kbSelf = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$kbItems = [
    ['Today', 'admin.php?section=dashboard', 'bookings.view', false],
    ['Calendar', 'admin.php?section=calendar&view=week', 'bookings.view', false],
    ['Reservations', 'admin.php?section=bookings', 'bookings.view', in_array($kbSelf, ['booking-payments.php', 'booking-documents.php', 'booking-whatsapp.php'], true)],
    ['Front desk', 'frontdesk.php', 'frontdesk', $kbSelf === 'frontdesk.php'],
    ['Channels', 'admin.php?section=channels', 'settings', $kbSelf === 'channel-dashboard.php'],
];
$kbE = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<header class="kbNav kbNavStandalone">
<a href="admin.php" class="kbLogo"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.65"><path d="M20 3C17 7 4 2 4 14a7 7 0 0 0 12 5C21 15 21 8 20 3ZM2 22l13-12"/></svg>Kanchi Farm Stay</a>
<nav><?php foreach ($kbItems as [$label, $href, $perm, $on]) if (userCan($perm)) echo '<a href="' . $kbE($href) . '"' . ($on ? ' aria-current="page"' : '') . '>' . $kbE($label) . '</a>'; ?></nav>
<a class="kbNavTools" href="admin.php#kbMenu">All tools <span>☰</span></a>
</header>
<?php })(); ?>
