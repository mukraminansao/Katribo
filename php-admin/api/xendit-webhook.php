<?php
declare(strict_types=1);
/**
 * Xendit invoice callback. The x-callback-token header must match the verification token
 * from the Xendit dashboard; the invoice is then re-read from Xendit before the order is marked paid.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/payments.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$respond = static function (int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['message' => $message]);
    exit;
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    $respond(405, 'Method not allowed.');
}
$token = payment_settings()['xendit_callback_token'];
if (!payment_provider_ready('xendit') || $token === '') $respond(503, 'Webhook not configured.');
if (!hash_equals($token, (string) ($_SERVER['HTTP_X_CALLBACK_TOKEN'] ?? ''))) $respond(401, 'Invalid callback token.');
$body = (string) file_get_contents('php://input', false, null, 0, 262145);
if (strlen($body) > 262144) $respond(413, 'Too large.');
$event = json_decode($body, true);
$invoiceId = $event['id'] ?? null;
if (!is_string($invoiceId) || !preg_match('/^[A-Za-z0-9_-]{6,64}$/D', $invoiceId) || !in_array($event['status'] ?? '', ['PAID', 'SETTLED'], true)) $respond(200, 'Ignored.');
try {
    $pdo = db();
    $row = payment_order_row($pdo, 'payment_checkout_id', $invoiceId);
    if (!$row || $row['payment_provider'] !== 'xendit') $respond(200, 'Unknown invoice.');
    // Not yet confirmed by Xendit's API: fail so Xendit retries the callback.
    if (payment_sync($pdo, $row) === 'paid') $respond(200, 'Order paid.');
    $respond(500, 'Payment not confirmed yet.');
} catch (Throwable $error) {
    error_log('Katribo Xendit webhook error: ' . $error->getMessage());
    $respond(500, 'Retry later.');
}
