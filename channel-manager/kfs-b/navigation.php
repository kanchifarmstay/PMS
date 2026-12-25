<?php
if (!isset($navItems) || empty($_SESSION['admin_logged_in'])) exit;
function kbText($value) { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function kbLink($key) {
    global $navItems,$navActive;
    if (!isset($navItems[$key])) return;
    [, $label, $href, $count] = $navItems[$key];
    // The calendar opens on the room-by-night week board (kfs-b/week.php). Day, month and year stay one tap away.
    if ($key === 'calendar') $href = 'admin.php?section=calendar&view=week';
    $label = ['dashboard'=>'Today','bookings'=>'Reservations','wa_inbox'=>'WhatsApp inbox','wa_logs'=>'WhatsApp logs','bills'=>'Bills / GST invoice'][$key] ?? $label;
    echo '<a href="'.kbText($href).'"'.($key===$navActive?' aria-current="page"':'').'>'.kbText($label);
    if ($count) echo '<b>'.(int)$count.'</b>';
    echo '</a>';
}
?>
<header class="kbNav">
<a href="admin.php" class="kbLogo"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.65"><path d="M20 3C17 7 4 2 4 14a7 7 0 0 0 12 5C21 15 21 8 20 3ZM2 22l13-12"/></svg>Kanchi Farm Stay</a>
<nav><?php foreach (['dashboard','calendar','bookings','channels'] as $k) kbLink($k); ?></nav>
<?php if (userCan('bookings.view')): ?><form class="kbSearch" action="admin.php" method="get" role="search"><input type="hidden" name="section" value="bookings"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" name="q" placeholder="Search guests, rooms, references" aria-label="Search guests, rooms, references" value="<?= kbText(($navActive === 'bookings' ? ($_GET['q'] ?? '') : '')) ?>"></form>
<a class="kbSearchIcon" href="admin.php?section=bookings&amp;find=1" aria-label="Search"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></a><?php endif ?>
<button type="button" data-kb-open="kbMenu" aria-haspopup="dialog"<?= userCan('whatsapp') && $waUnread ? ' title="'.(int)$waUnread.' unread WhatsApp message'.($waUnread > 1 ? 's' : '').' in the inbox (All tools)"' : '' ?>>All tools <span>☰</span><?php if (userCan('whatsapp') && $waUnread): ?><i class="kbDot" aria-label="<?= (int)$waUnread ?> unread"></i><?php endif ?></button>
</header>
<?php
// All tools: every legacy page and sub-view, grouped and described, filtered by the same role
// permissions admin.php uses for its own navigation.
function kbTool(string $perm, string $href, string $label, string $desc, int $badge = 0): void {
    if (!userCan($perm)) return;
    echo '<a href="'.kbText($href).'"><span>'.kbText($label).($badge ? '<b>'.$badge.'</b>' : '').'</span><small>'.kbText($desc).'</small></a>';
}
require_once dirname(__DIR__).'/checkout-service.php';
$kbPayIssues = userCan('payments.add') ? kfsPaymentsAttentionCount() : 0;
$kbRefundsDue = userCan('payments.add') ? kfsRefundsDueCount() : 0;
$kbToolGroups = [
 'Stays' => [
  ['bookings.view','admin.php','Today','Arrivals, departures and rooms free tonight'],
  ['bookings.view','admin.php?section=calendar&view=week','Week board','Every room against seven nights'],
  ['bookings.view','admin.php?section=calendar&view=day','Day calendar','One day in detail, room by room'],
  ['bookings.view','admin.php?section=calendar&view=month','Month calendar','Occupancy across the month'],
  ['bookings.view','admin.php?section=calendar&view=year','Year view','The whole year at a glance'],
  ['bookings.view','admin.php?section=bookings','Reservations','Search, open, edit and cancel stays'],
  ['bookings.view','admin.php?section=bookings&bview=classic','Classic bookings list','The old table and full booking form'],
  ['bookings.view','admin.php?section=bookings&bview=collect','Payments to collect','Stays with a balance due'],
  ['bookings.edit','admin.php?section=blocked','Blocked dates','Maintenance and owner blocks'],
 ],
 'Guests & front desk' => [
  ['frontdesk','frontdesk.php?register=1','Guest register','Photo ID records, searchable and exportable'],
  ['frontdesk','frontdesk.php','Form C & housekeeping','Foreign-guest reports, in-house list, room status'],
 ],
 'Rates & pricing' => [
  ['settings','package-c.php','Review Package C','Hold the shared rooms before accepting an Airbnb request'],
  ['accounts','property-report.php','Property report','Bookings and billing by property'],
  ['settings','admin.php?section=pricing','Pricing','Price calendar for every room and night; suggestions to approve',(int)($navItems['pricing'][3] ?? 0)],
  ['settings','admin.php?section=demand','High-demand dates','Festivals, holidays and long weekends'],
  ['settings','admin.php?section=analytics','Analytics','Occupancy, revenue and AI pricing advice'],
 ],
 'Booking sites' => [
  ['settings','admin.php?section=channels','Channels','Imported calendars, sync status and clashes'],
  ['settings','admin.php?section=export','iCal export','Calendar links to give each booking site'],
  ['settings','channel-dashboard.php','Channel view','All rooms across every site in one grid'],
 ],
 'Guest messages' => [
  ['whatsapp','admin.php?section=wa_inbox','WhatsApp inbox','Guest conversations and enquiries',(int)($navItems['wa_inbox'][3] ?? 0)],
  ['whatsapp','whatsapp-logs.php','WhatsApp logs','Every confirmation and reminder sent'],
 ],
 'Money & GST' => [
  ['payments.add','admin.php?section=online-payments','Online payments','Website payments, and any to refund or match',$kbPayIssues+$kbRefundsDue],
  ['bills','bill.php','Bills / GST invoices','Issued invoices, print and send'],
  ['bills','#kbBill','Custom bill','Bill anything: meals, events, extras, a company'],
  ['bills','bill.php?new=1','Full bill form','The original form, with every field'],
  ['bills','bill.php?profile=1','Invoice details','Business name, GSTIN and address on bills'],
  ['accounts','accounts.php?view=summary','Accounts summary','Monthly income, expenses and net'],
  ['accounts','accounts.php?view=collections','Collections','Payments received by date and method'],
  ['accounts','accounts.php?view=gst','GST register','Tax collected on every invoice'],
  ['accounts','accounts.php?view=gstr','GST return','Figures ready for the monthly return'],
  ['expenses','expenses.php','Expenses','Record and export running costs'],
 ],
 'Reports' => [
  ['bookings.view','admin.php?section=reports','Excel import & export','Reservations, GST, payments and expenses'],
 ],
 'Website' => [
  ['settings','admin.php?section=media','Photos & videos','Upload or remove photos and videos for each stay and the Activities page'],
 ],
 'Administration' => [
  ['staff','staff.php','Staff & roles','Who can sign in and what they can do'],
  ['audit','audit.php','Change history','Every booking, payment and setting change'],
  ['audit','audit.php?action=login_failed','Failed sign-ins','Wrong-password attempts'],
  ['backups','backups.php','Backups','Verified database backups to download'],
  ['bookings.view',rtrim((string)parse_url(SITE_URL, PHP_URL_PATH),'/').'/','Public website','Opens the guest site'],
 ],
];
?>
<dialog id="kbMenu" class="kbDialog kbTools" aria-labelledby="kbToolsTitle">
<div class="kbLine"><h2 id="kbToolsTitle">All tools</h2><button data-kb-close aria-label="Close">×</button></div>
<div class="kbToolBar"><input type="search" placeholder="Find a tool" aria-label="Find a tool" data-kb-filter>
<?php if (userCan('bookings.edit')): ?><button type="button" class="kbBtn kbPrimary" data-kb-book="booking">＋ New booking</button><button type="button" class="kbBtn" data-kb-book="block">Block dates</button><?php endif ?><?php if (userCan('bills')): ?><button type="button" class="kbBtn" data-kb-bill>Custom bill</button><?php endif ?></div>
<div class="kbLinks">
<?php foreach ($kbToolGroups as $title => $tools):
 ob_start(); foreach ($tools as $t) kbTool(...$t); $html = ob_get_clean();
 if ($html === '') continue; ?>
<section><h3><?= kbText($title) ?></h3><?= $html ?></section>
<?php endforeach ?>
<section><h3><?= kbText($me['name'] ?? 'My account') ?><?= isset($me['role']) ? ' · '.kbText(KFS_ROLES[$me['role']] ?? $me['role']) : '' ?></h3>
<a href="staff.php?me=1"><span>My password</span><small>Change your own sign-in password</small></a>
<form action="admin.php" method="post"><?= csrfField() ?><button name="action" value="logout"><span>Sign out</span><small>End this session on this device</small></button></form></section>
</div><p class="kbEmpty" data-kb-none hidden>No tool matches.</p></dialog>
<?php require __DIR__.'/booking.php'; require __DIR__.'/bill-sheet.php'; ?>
<?php
// Phone dock, as in the preview: Today, Calendar, ＋, Reservations, Channels. Every other tool stays in
// "All tools" at the top of the screen (and in this dock's last slot for staff without channel access).
$kbDockIcon = [
 'dashboard' => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z"/>',
 'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/>',
 'bookings' => '<path d="M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2zM22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z"/>',
 'channels' => '<path d="M4.9 19.1a10 10 0 0 1 0-14.2M7.8 16.2a6 6 0 0 1 0-8.4M16.2 7.8a6 6 0 0 1 0 8.4M19.1 4.9a10 10 0 0 1 0 14.2"/><circle cx="12" cy="12" r="2"/>',
 'more' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
];
$kbDockLink = function (string $key, string $label) use ($kbDockIcon) {
    global $navItems, $navActive;
    if (!isset($navItems[$key])) return false;
    $href = $key === 'calendar' ? 'admin.php?section=calendar&view=week' : $navItems[$key][2];
    echo '<a href="'.kbText($href).'"'.($key === $navActive ? ' aria-current="page"' : '').'><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'.$kbDockIcon[$key].'</svg>'.kbText($label).'</a>';
    return true;
};
?>
<nav class="kbDock"><?php $kbDockLink('dashboard', 'Today'); $kbDockLink('calendar', 'Calendar'); ?><a class="kbAdd" href="admin.php?section=bookings&amp;quick=new" aria-label="New booking">+</a><?php $kbDockLink('bookings', 'Reservations');
if (!$kbDockLink('channels', 'Channels')): ?><button data-kb-open="kbMenu"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><?= $kbDockIcon['more'] ?></svg>All tools</button><?php endif ?></nav>
