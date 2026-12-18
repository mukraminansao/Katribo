<?php
declare(strict_types=1);
/** Checkout endpoint: POST a JSON order, receive the saved confirmation (and a payment link for GCash/card). */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/orders.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        throw new ShopError(405, 'Method not allowed.');
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') throw new ShopError(415, 'Send the order as JSON.');

    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        // Same host only. Either scheme is accepted because hosts behind an HTTPS proxy may not report it reliably.
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (!in_array($origin, ['https://' . $host, 'http://' . $host], true)) throw new ShopError(403, 'Please order from the Katribo website.');
    }

    // Read one byte past the limit so an oversized body can be detected without loading all of it.
    $body = (string) file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($body) > 65536) throw new ShopError(413, 'Order too large.');
    try {
        $in = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new ShopError(400, 'Invalid order.');
    }
    if (!is_array($in)) throw new ShopError(400, 'Invalid order.');

    // Validate even if MySQL is down so malformed requests do not reach storage.
    order_input($in);

    // Hashed so raw IP addresses are never stored.
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    // Trust the visitor address only when it was forwarded by the local Node storefront.
    if (in_array($ip, ['127.0.0.1', '::1'], true) && isset($_SERVER['HTTP_X_KATRIBO_CLIENT'])) {
        $ip = substr((string) $_SERVER['HTTP_X_KATRIBO_CLIENT'], 0, 64);
    }
    $client = hash('sha256', 'katribo-order-limit|' . $ip);

    $confirmation = order_place(db(), $in, $client);
    try {
        // Starts (or, on retry, reuses) the hosted payment page for GCash/card orders.
        $confirmation = payment_start(db(), $confirmation);
    } catch (ShopError $error) {
        throw $error;
    } catch (Throwable $error) {
        error_log('Katribo online payment start error: ' . $error->getMessage());
        throw new ShopError(502, 'Your order ' . $confirmation['ref'] . ' is saved, but online payment could not start. Press Place Order again to retry, or pay at pickup.');
    }
    echo json_encode($confirmation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (ShopError $error) {
    http_response_code($error->status);
    echo json_encode(['ok' => false, 'message' => $error->getMessage(), 'fields' => (object) $error->fields]);
} catch (Throwable $error) {
    error_log('Katribo checkout database error: ' . get_class($error));
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'We could not confirm your order. Your cart is kept; please retry without changing the details.']);
}
