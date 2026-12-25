<?php
// Records what staff did about an online payment that could not book a room: the refund made in
// Razorpay, or adding it to a booking's payments. POST only, CSRF token, payments.refund permission,
// one action per payment, an audit row each time. Moves no money.
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../security.php';
startSecureSession();
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../checkout-service.php';

$back = static function (string $key, string $msg): never {
    header('Location: ../admin.php?section=online-payments&' . $key . '=' . rawurlencode($msg), true, 303);
    exit;
};
if (empty($_SESSION['admin_logged_in']) || !currentUser()) { header('Location: ../admin.php', true, 303); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
if (!validateCsrfToken($_POST['csrf_token'] ?? null)) $back('kperr', 'This page was out of date. Try again.');
if (!userCan('payments.refund')) $back('kperr', 'Your role cannot refund or match payments.');
try {
    $msg = kfsResolvePayment((string)($_POST['payment'] ?? ''), (string)($_POST['action'] ?? ''), (string)($_POST['ref'] ?? ''));
    $back('kpok', $msg);
} catch (InvalidArgumentException $e) {
    $back('kperr', $e->getMessage());
} catch (Throwable $e) {
    error_log('kfs-b/payments-action.php: ' . $e->getMessage());
    $back('kperr', 'Could not save that. Nothing was changed.');
}
