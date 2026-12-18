<?php
declare(strict_types=1);
/**
 * Online payments for GCash and card orders, through a hosted payment page.
 * Providers: Xendit (Invoices API) or PayMongo (Checkout Sessions). Settings live in
 * admin/private/payments.php (Apache-denied) or environment variables.
 *
 * Test keys never move real money. Live keys are refused unless 'allow_live' => true.
 * An order is marked paid only after the server reads the payment back from the provider
 * (when the customer returns, or after a verified webhook) and the amount, currency and
 * order reference all match the saved order.
 */
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/shop-error.php';
require_once __DIR__ . '/orders.php';

const PAYMENT_ONLINE_METHODS = ['gcash', 'card'];
const PAYMENT_PROVIDERS = ['xendit' => 'Xendit', 'paymongo' => 'PayMongo'];

/** Payment settings: environment variables win over admin/private/payments.php. Cached per request. */
function payment_settings(): array
{
    static $settings;
    if ($settings !== null) return $settings;
    $file = getenv('KATRIBO_PAYMENTS_FILE') ?: __DIR__ . '/../admin/private/payments.php';
    $stored = is_file($file) ? (require $file) : [];
    if (!is_array($stored)) $stored = [];
    $pick = static fn(string $env, string $key, string $default = ''): string => trim((string) (getenv($env) === false ? ($stored[$key] ?? $default) : getenv($env)));
    $settings = [
        'provider' => strtolower($pick('KATRIBO_PAYMENT_PROVIDER', 'provider', 'xendit')),
        'xendit_secret_key' => $pick('XENDIT_SECRET_KEY', 'xendit_secret_key'),
        'xendit_callback_token' => $pick('XENDIT_CALLBACK_TOKEN', 'xendit_callback_token'),
        'paymongo_secret_key' => $pick('PAYMONGO_SECRET_KEY', 'paymongo_secret_key'),
        'paymongo_webhook_secret' => $pick('PAYMONGO_WEBHOOK_SECRET', 'paymongo_webhook_secret'),
        'site_url' => rtrim($pick('KATRIBO_PUBLIC_URL', 'site_url', 'http://localhost:10000'), '/') . '/',
        'allow_live' => (getenv('KATRIBO_ALLOW_LIVE_PAYMENTS') === false ? (($stored['allow_live'] ?? false) === true) : getenv('KATRIBO_ALLOW_LIVE_PAYMENTS') === '1'),
        // Only the automated tests point these at a local mock server.
        'xendit_api' => rtrim($pick('XENDIT_API_BASE', '', 'https://api.xendit.co'), '/'),
        'paymongo_api' => rtrim($pick('PAYMONGO_API_BASE', '', 'https://api.paymongo.com'), '/'),
    ];
    return $settings;
}

/** 'test', 'live' or null (missing/invalid key) for a provider's configured key. */
function payment_key_mode(string $provider): ?string
{
    $s = payment_settings();
    if ($provider === 'xendit') {
        if (preg_match('/^xnd_development_[A-Za-z0-9]{20,}$/D', $s['xendit_secret_key'])) return 'test';
        if (preg_match('/^xnd_production_[A-Za-z0-9]{20,}$/D', $s['xendit_secret_key'])) return 'live';
    } elseif ($provider === 'paymongo') {
        if (preg_match('/^sk_test_[A-Za-z0-9]{8,}$/D', $s['paymongo_secret_key'])) return 'test';
        if (preg_match('/^sk_live_[A-Za-z0-9]{8,}$/D', $s['paymongo_secret_key'])) return 'live';
    }
    return null;
}

/** True when a provider can be used: a test key, or a live key with explicit opt-in. */
function payment_provider_ready(string $provider): bool
{
    $mode = payment_key_mode($provider);
    return $mode === 'test' || ($mode === 'live' && payment_settings()['allow_live']);
}

/** Provider used for new GCash/card orders, or null to keep "pay at pickup". */
function payment_active_provider(): ?string
{
    $p = payment_settings()['provider'];
    return isset(PAYMENT_PROVIDERS[$p]) && payment_provider_ready($p) ? $p : null;
}

/** What the storefront may know: whether online payment is on, in test mode, and with whom. Never keys. */
function payment_public_status(): array
{
    $p = payment_active_provider();
    return ['online' => $p !== null, 'testMode' => $p !== null && payment_key_mode($p) === 'test', 'provider' => $p ? PAYMENT_PROVIDERS[$p] : null];
}

/** JSON request to a provider API with the secret key as Basic auth. Throws on network or HTTP errors. */
function payment_http(string $provider, string $method, string $path, ?array $body = null): array
{
    $s = payment_settings();
    $base = $provider === 'xendit' ? $s['xendit_api'] : $s['paymongo_api'];
    $key = $provider === 'xendit' ? $s['xendit_secret_key'] : $s['paymongo_secret_key'];
    $curl = curl_init($base . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERPWD => $key . ':', CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_PROXY => '',
    ];
    // XAMPP's php.ini may point curl at a missing CA file; prefer its bundled one.
    $bundle = 'C:/xampp/apache/bin/curl-ca-bundle.crt';
    if (is_file($bundle)) $options[CURLOPT_CAINFO] = $bundle;
    if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    curl_setopt_array($curl, $options);
    $raw = curl_exec($curl);
    if ($raw === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException(PAYMENT_PROVIDERS[$provider] . ' unreachable: ' . $error);
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $data = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        $detail = is_array($data) ? (string) ($data['message'] ?? $data['error_code'] ?? $data['errors'][0]['detail'] ?? '') : '';
        throw new RuntimeException(PAYMENT_PROVIDERS[$provider] . ' HTTP ' . $status . ($detail !== '' ? ': ' . $detail : ''));
    }
    return $data;
}

/** Fetch an order row by reference or provider checkout id, optionally locking it (inside a transaction). */
function payment_order_row(PDO $pdo, string $column, string $value, bool $lock = false): ?array
{
    if (!in_array($column, ['reference', 'payment_checkout_id'], true)) throw new InvalidArgumentException('Invalid lookup.');
    $q = $pdo->prepare("SELECT * FROM orders WHERE $column=?" . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$value]);
    return $q->fetch() ?: null;
}

/**
 * After an order is saved, start (or reuse) its hosted payment page.
 * Returns the confirmation with paymentStatus and, when payment is due, checkoutUrl.
 */
function payment_start(PDO $pdo, array $confirmation): array
{
    $row = payment_order_row($pdo, 'reference', $confirmation['ref']);
    if (!$row) throw new RuntimeException('Saved order not found.');
    $confirmation['paymentStatus'] = $row['payment_status'];
    if ($row['payment_status'] !== 'awaiting_payment') return $confirmation;
    if (!isset(PAYMENT_PROVIDERS[$row['payment_provider'] ?? '']) || !payment_provider_ready($row['payment_provider'])) {
        throw new ShopError(503, 'Online payment is unavailable right now. Choose Cash to pay at pickup, or try again later.');
    }
    $pdo->beginTransaction();
    try {
        // Lock so concurrent retries share one payment page.
        $row = payment_order_row($pdo, 'reference', $confirmation['ref'], true);
        if ($row['payment_status'] === 'awaiting_payment' && !$row['payment_checkout_url']) {
            $checkout = payment_create_checkout($pdo, $row);
            $q = $pdo->prepare('UPDATE orders SET payment_checkout_id=?,payment_checkout_url=?,version=version+1 WHERE id=?');
            $q->execute([$checkout['id'], $checkout['url'], $row['id']]);
            $row['payment_checkout_url'] = $checkout['url'];
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    $confirmation['paymentStatus'] = $row['payment_status'];
    if ($row['payment_status'] === 'awaiting_payment') $confirmation['checkoutUrl'] = $row['payment_checkout_url'];
    return $confirmation;
}

/** Create the provider's hosted payment page for a saved order. Returns ['id' => ..., 'url' => ...]. */
function payment_create_checkout(PDO $pdo, array $row): array
{
    $order = orders_read($pdo, (int) $row['id'])[0];
    $lines = [];
    $sum = 0;
    foreach ($order['lines'] as $line) {
        $details = array_filter([$line['size'] !== 'Regular' ? $line['size'] : '', implode(', ', $line['addons'])]);
        $lines[] = ['name' => mb_substr($line['name'] . ($details ? ' (' . implode('; ', $details) . ')' : ''), 0, 255), 'unit' => $line['unit'], 'qty' => $line['qty']];
        $sum += $line['unit'] * $line['qty'];
    }
    if ($sum !== (int) $row['total'] || $sum < 20) throw new ShopError(422, 'This order total cannot be paid online. Choose Cash to pay at pickup.');
    $return = payment_settings()['site_url'] . 'checkout/status?ref=' . rawurlencode($row['reference']);
    $description = 'KATRIBO pickup order ' . $row['reference'];
    if ($row['payment_provider'] === 'xendit') {
        $body = [
            'external_id' => $row['reference'], 'amount' => (int) $row['total'], 'currency' => 'PHP', 'description' => $description,
            'invoice_duration' => 86400, 'payment_methods' => [$row['payment_method'] === 'gcash' ? 'GCASH' : 'CREDIT_CARD'],
            'items' => array_map(static fn($l) => ['name' => $l['name'], 'quantity' => $l['qty'], 'price' => $l['unit']], $lines),
            'customer' => array_filter(['given_names' => $row['customer_name'], 'mobile_number' => $row['customer_phone'], 'email' => $row['customer_email']]),
            'success_redirect_url' => $return, 'failure_redirect_url' => $return . '&cancelled=1',
        ];
        if ($row['customer_email'] !== '') $body['payer_email'] = $row['customer_email'];
        $data = payment_http('xendit', 'POST', '/v2/invoices', $body);
        $id = $data['id'] ?? null;
        $url = $data['invoice_url'] ?? null;
        if (($data['external_id'] ?? null) !== $row['reference'] || ($data['amount'] ?? null) != $row['total']) throw new RuntimeException('Unexpected Xendit invoice response.');
    } else {
        $body = ['data' => ['attributes' => [
            'line_items' => array_map(static fn($l) => ['name' => $l['name'], 'amount' => $l['unit'] * 100, 'currency' => 'PHP', 'quantity' => $l['qty']], $lines),
            'payment_method_types' => [$row['payment_method']], 'reference_number' => $row['reference'], 'description' => $description,
            'success_url' => $return, 'cancel_url' => $return . '&cancelled=1', 'send_email_receipt' => $row['customer_email'] !== '',
            'show_description' => true, 'show_line_items' => true, 'metadata' => ['order_ref' => $row['reference']],
            'billing' => array_filter(['name' => $row['customer_name'], 'phone' => $row['customer_phone'], 'email' => $row['customer_email']]),
        ]]];
        $data = payment_http('paymongo', 'POST', '/v1/checkout_sessions', $body);
        $id = $data['data']['id'] ?? null;
        $url = $data['data']['attributes']['checkout_url'] ?? null;
    }
    $local = str_starts_with(payment_settings()[$row['payment_provider'] . '_api'], 'http://127.0.0.1');
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{6,64}$/D', $id) || !is_string($url) || (!str_starts_with($url, 'https://') && !$local)) {
        throw new RuntimeException('Unexpected ' . PAYMENT_PROVIDERS[$row['payment_provider']] . ' checkout response.');
    }
    return ['id' => $id, 'url' => $url];
}

/**
 * Ask the provider about this order's payment and mark it paid only on an exact match.
 * Safe to call repeatedly. Returns the order's payment status.
 */
function payment_sync(PDO $pdo, array $row): string
{
    $provider = $row['payment_provider'] ?? '';
    $checkable = $row['payment_status'] === 'awaiting_payment' && $row['payment_checkout_id']
        && isset(PAYMENT_PROVIDERS[$provider]) && payment_provider_ready($provider);
    if (!$checkable) return $row['payment_status'];
    $paymentId = $provider === 'xendit' ? xendit_paid_reference($row) : paymongo_paid_reference($row);
    if ($paymentId === null) return $row['payment_status'];
    $q = $pdo->prepare("UPDATE orders SET payment_status='paid',payment_reference=?,paid_at=UTC_TIMESTAMP(),version=version+1 WHERE id=? AND payment_status='awaiting_payment'");
    $q->execute([$paymentId, $row['id']]);
    return 'paid';
}

/** Xendit payment id when the invoice is paid in full for this order, otherwise null. */
function xendit_paid_reference(array $row): ?string
{
    $inv = payment_http('xendit', 'GET', '/v2/invoices/' . rawurlencode($row['payment_checkout_id']));
    if (($inv['id'] ?? null) !== $row['payment_checkout_id'] || ($inv['external_id'] ?? null) !== $row['reference']) {
        error_log('Katribo Xendit invoice mismatch for ' . $row['reference']);
        return null;
    }
    if (!in_array($inv['status'] ?? '', ['PAID', 'SETTLED'], true)) return null;
    $amount = $inv['paid_amount'] ?? $inv['amount'] ?? null;
    if (!is_numeric($amount) || (float) $amount != (int) $row['total'] || (float) ($inv['amount'] ?? -1) != (int) $row['total']
        || strtoupper((string) ($inv['currency'] ?? '')) !== 'PHP') {
        error_log('Katribo Xendit amount/currency mismatch for ' . $row['reference']);
        return null;
    }
    return (string) ($inv['payment_id'] ?? $inv['id']);
}

/** PayMongo payment id when the checkout session holds a matching paid payment, otherwise null. */
function paymongo_paid_reference(array $row): ?string
{
    $session = payment_http('paymongo', 'GET', '/v1/checkout_sessions/' . rawurlencode($row['payment_checkout_id']))['data'] ?? [];
    $attrs = $session['attributes'] ?? [];
    $live = payment_key_mode('paymongo') === 'live';
    if (($session['id'] ?? null) !== $row['payment_checkout_id'] || ($attrs['reference_number'] ?? null) !== $row['reference'] || (bool) ($attrs['livemode'] ?? false) !== $live) {
        error_log('Katribo PayMongo session mismatch for ' . $row['reference']);
        return null;
    }
    foreach ($attrs['payments'] ?? [] as $payment) {
        $p = $payment['attributes'] ?? [];
        if (($p['status'] ?? null) !== 'paid') continue;
        if (($p['amount'] ?? null) === (int) $row['total'] * 100 && strtoupper((string) ($p['currency'] ?? '')) === 'PHP' && (bool) ($p['livemode'] ?? false) === $live) {
            return (string) ($payment['id'] ?? '');
        }
        error_log('Katribo PayMongo amount/currency mismatch for ' . $row['reference']);
    }
    return null;
}

/** Verify a Paymongo-Signature header (t=...,te=...,li=...) against the raw body. */
function paymongo_signature_valid(string $header, string $body, ?bool &$livemode = null, ?int $now = null): bool
{
    $secret = payment_settings()['paymongo_webhook_secret'];
    if ($secret === '') return false;
    $parts = [];
    foreach (explode(',', $header) as $piece) {
        [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
        $parts[$k] = $v;
    }
    if (!isset($parts['t']) || !ctype_digit($parts['t']) || abs(($now ?? time()) - (int) $parts['t']) > 300) return false;
    $expected = hash_hmac('sha256', $parts['t'] . '.' . $body, $secret);
    foreach (['te' => false, 'li' => true] as $field => $mode) {
        if (($parts[$field] ?? '') !== '' && hash_equals($expected, $parts[$field])) {
            $livemode = $mode;
            return true;
        }
    }
    return false;
}
