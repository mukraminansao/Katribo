<?php
declare(strict_types=1);
/** Customer return from the payment page: re-checks the payment with the provider before reporting it. */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/payments.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        throw new ShopError(405, 'Method not allowed.');
    }
    $ref = $_GET['ref'] ?? '';
    if (!is_string($ref) || !preg_match('/^KTB-\d{6}-[A-F0-9]{12}$/D', $ref)) throw new ShopError(404, 'Order not found.');

    $pdo = db();
    $row = payment_order_row($pdo, 'reference', $ref);
    if (!$row) throw new ShopError(404, 'Order not found.');

    // A provider outage must not hide the order: fall back to the last saved status.
    $status = $row['payment_status'];
    try {
        $status = payment_sync($pdo, $row);
    } catch (Throwable $error) {
        error_log('Katribo payment status check failed: ' . $error->getMessage());
    }

    $order = orders_read($pdo, (int) $row['id'])[0];
    echo json_encode([
        'ok' => true,
        'ref' => $order['ref'],
        'name' => $order['customer'],
        'total' => $order['total'],
        'paymentMethod' => $order['paymentMethod'],
        'paymentStatus' => $status,
        'checkoutUrl' => $status === 'awaiting_payment' ? $row['payment_checkout_url'] : null,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (ShopError $error) {
    http_response_code($error->status);
    echo json_encode(['ok' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('Katribo payment status error: ' . get_class($error));
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'We could not check your payment right now. Please refresh in a moment.']);
}
