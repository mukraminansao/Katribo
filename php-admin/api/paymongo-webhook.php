<?php
declare(strict_types=1);
/**
 * PayMongo webhook (event: checkout_session.payment.paid).
 * The signature is verified, then the session is re-read from PayMongo before the order is marked paid.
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
if (!payment_provider_ready('paymongo') || payment_settings()['paymongo_webhook_secret'] === '') $respond(503, 'Webhook not configured.');
$body = (string) file_get_contents('php://input', false, null, 0, 262145);
if (strlen($body) > 262144) $respond(413, 'Too large.');
$livemode = null;
if (!paymongo_signature_valid((string) ($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? ''), $body, $livemode)) $respond(401, 'Invalid signature.');
if ($livemode !== (payment_key_mode('paymongo') === 'live')) $respond(400, 'Mode mismatch.');
$event = json_decode($body, true);
$type = $event['data']['attributes']['type'] ?? null;
$sessionId = $event['data']['attributes']['data']['id'] ?? null;
if ($type !== 'checkout_session.payment.paid' || !is_string($sessionId) || !preg_match('/^cs_[A-Za-z0-9]+$/D', $sessionId)) $respond(200, 'Ignored.');
try {
    $pdo = db();
    $row = payment_order_row($pdo, 'payment_checkout_id', $sessionId);
    if (!$row || $row['payment_provider'] !== 'paymongo') $respond(200, 'Unknown checkout.');
    if (payment_sync($pdo, $row) === 'paid') $respond(200, 'Order paid.');
    // Not yet confirmed by PayMongo's API: fail so PayMongo redelivers later.
    $respond(500, 'Payment not confirmed yet.');
} catch (Throwable $error) {
    error_log('Katribo PayMongo webhook error: ' . $error->getMessage());
    $respond(500, 'Retry later.'); // PayMongo retries failed deliveries.
}
