<?php
// Mount point for the shared Pricing / Analytics / Excel pages (kfs-b/pages.js). Included by admin.php
// with $kpPage set. The page's API calls carry this CSRF token; kfs-b/api.php checks it and the role.
if (empty($_SESSION['admin_logged_in']) || !function_exists('csrfToken') || !isset($kpPage)) return;
?>
<link rel="stylesheet" href="kfs-b/pages.css">
<div id="kfsPage" class="kfsPages" data-page="<?= htmlspecialchars($kpPage, ENT_QUOTES) ?>" data-token="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>"
 data-today="<?= (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d') ?>" data-import="<?= userCan('bookings.edit') ? '1' : '0' ?>"><p>Loading…</p></div>
<script defer src="kfs-b/pages.js"></script>
