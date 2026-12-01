<?php
/**
 * Online payment checks (Xendit and PayMongo) against a local mock of both APIs.
 * All writes go to a fresh katribo_test_<random> database that is dropped afterwards.
 * No real keys, provider accounts or money are used.
 * Run: C:\xampp\php\php.exe tools/check-payments.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/orders.php';

$root = dirname(__DIR__);
$temp = sys_get_temp_dir() . '/katribo-payments-test-' . bin2hex(random_bytes(8));
mkdir($temp, 0700);
$name = 'katribo_test_' . bin2hex(random_bytes(8));
$key = 'sk_test_' . bin2hex(random_bytes(12));
$webhookSecret = 'whsk_' . bin2hex(random_bytes(12));
$base = getenv();
$base['KATRIBO_DB_NAME'] = $name;
$base['KATRIBO_PAYMENTS_FILE'] = $temp . '/no-config.php'; // never read the real key file
putenv('KATRIBO_DB_NAME=' . $name);
putenv('KATRIBO_PAYMENTS_FILE=' . $base['KATRIBO_PAYMENTS_FILE']);
$processes = []; $created = false; $serverDb = null; $count = 0;

function verify(bool $condition, string $message): void
{
    global $count;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $count++;
}

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    return $port;
}

function waitFor(int $port): int
{
    for ($i = 0; $i < 50; $i++) {
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
        if ($probe) { fclose($probe); return $port; }
        usleep(100000);
    }
    throw new RuntimeException('Test server on port ' . $port . ' did not start.');
}

function startPhp(array $env, ?string $router = null): int
{
    global $temp, $root, $processes;
    $port = freePort();
    $args = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root];
    if ($router) $args[] = $router;
    $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', $temp . '/server.log', 'a'], 2 => ['file', $temp . '/server.log', 'a']], $pipes, $root, $env);
    fclose($pipes[0]); $processes[] = $process;
    return waitFor($port);
}

function startNode(int $backendPort): int
{
    global $temp, $root, $processes, $base;
    $port = freePort();
    $env = $base + []; $env['PORT'] = (string) $port; $env['KATRIBO_BACKEND_URL'] = 'http://127.0.0.1:' . $backendPort . '/';
    unset($env['RENDER'], $env['KATRIBO_DEMO']);
    $node = getenv('ProgramFiles') . '/nodejs/node.exe';
    $process = proc_open([is_file($node) ? $node : 'node', 'server.mjs'], [0 => ['pipe', 'r'], 1 => ['file', $temp . '/node.log', 'a'], 2 => ['file', $temp . '/node.log', 'a']], $pipes, $root . '/katribo-react', $env);
    fclose($pipes[0]); $processes[] = $process;
    return waitFor($port);
}

function http(int $port, string $path, mixed $data = null, array $headers = []): array
{
    $curl = curl_init('http://127.0.0.1:' . $port . $path);
    if ($data !== null) $headers[] = 'Content-Type: application/json';
    // Each test order acts as its own visitor so the per-device order limit only applies where a test asks for it.
    if (str_contains($path, 'place-order')) $headers[] = 'X-Katribo-Client: test-' . bin2hex(random_bytes(6));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers]);
    if ($data !== null) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_string($data) ? $data : json_encode($data)]);
    $body = curl_exec($curl);
    if ($body === false) throw new RuntimeException('HTTP failed: ' . curl_error($curl));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    return ['status' => $status, 'body' => $body, 'data' => json_decode($body, true)];
}

function order(string $method, array $changes = []): array
{
    return array_replace(['requestKey' => bin2hex(random_bytes(24)), 'name' => 'Test Guest', 'phone' => '09171234567', 'email' => 'guest@example.invalid',
        'note' => '', 'fulfilment' => 'pickup', 'paymentMethod' => $method,
        'items' => [['id' => 'iced-latte', 'size' => 'large', 'addons' => ['extra-espresso'], 'qty' => 2], ['id' => 'spanish-latte', 'size' => 'regular', 'addons' => [], 'qty' => 1]]], $changes);
}

function signed(string $body, string $secret, ?int $t = null, string $field = 'te'): array
{
    $t ??= time();
    return ['Paymongo-Signature: t=' . $t . ',' . ($field === 'te' ? 'te=' . hash_hmac('sha256', $t . '.' . $body, $secret) . ',li=' : 'te=,li=' . hash_hmac('sha256', $t . '.' . $body, $secret))];
}

function paidEvent(string $sessionId): string
{
    return json_encode(['data' => ['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => 'event', 'attributes' => [
        'type' => 'checkout_session.payment.paid', 'livemode' => false, 'data' => ['id' => $sessionId, 'type' => 'checkout_session']]]]);
}

function row(string $ref): array
{
    $q = db_connect()->prepare('SELECT * FROM orders WHERE reference=?'); $q->execute([$ref]);
    return $q->fetch();
}

try {
    $serverDb = db_connect(false);
    $serverDb->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); $created = true;
    $pdo = db_connect(); db_migrate($pdo, products_seed()); db_migrate($pdo, products_seed());
    $cols = array_column($pdo->query('SHOW COLUMNS FROM orders')->fetchAll(), 'Field');
    verify(!array_diff(['payment_status', 'payment_provider', 'payment_checkout_id', 'payment_checkout_url', 'payment_reference', 'paid_at'], $cols), 'Migrations 4-5 add the payment columns and is safe to repeat');

    // Mock PayMongo API.
    $mockEnv = $base; $mockEnv['PAYMONGO_MOCK_STATE'] = $temp . '/mock.json'; $mockEnv['PAYMONGO_MOCK_KEY'] = $key; $mockEnv['XENDIT_MOCK_KEY'] = $xkey = 'xnd_development_' . bin2hex(random_bytes(20));
    $mock = startPhp($mockEnv, $root . '/tools/payments-mock.php');
    $mockState = fn() => http($mock, '/__test/state')['data'];

    // 1. No keys configured: behaviour is unchanged (pay at pickup).
    $off = startPhp($base);
    $cat = http($off, '/api/catalogue.php');
    verify($cat['status'] === 200 && $cat['data']['payments'] === ['online' => false, 'testMode' => false, 'provider' => null], 'Without keys the catalogue reports online payments off');
    $r = http($off, '/api/place-order.php', order('gcash'));
    verify($r['status'] === 200 && $r['data']['paymentStatus'] === 'pay_at_pickup' && !isset($r['data']['checkoutUrl']), 'Without keys a GCash order stays pay-at-pickup');

    // 2. Live keys are refused unless explicitly allowed.
    $liveEnv = $base; $liveEnv['KATRIBO_PAYMENT_PROVIDER'] = 'paymongo'; $liveEnv['PAYMONGO_SECRET_KEY'] = 'sk_live_' . bin2hex(random_bytes(12)); $liveEnv['PAYMONGO_API_BASE'] = 'http://127.0.0.1:' . $mock;
    $live = startPhp($liveEnv);
    verify(http($live, '/api/catalogue.php')['data']['payments']['online'] === false, 'A live secret key is ignored without allow_live');
    $r = http($live, '/api/place-order.php', order('card'));
    verify($r['data']['paymentStatus'] === 'pay_at_pickup' && $mockState()['created'] === 0, 'A live key never creates a checkout session by default');

    // 3. Test keys configured.
    $onEnv = $base; $onEnv['KATRIBO_PAYMENT_PROVIDER'] = 'paymongo'; $onEnv['PAYMONGO_SECRET_KEY'] = $key; $onEnv['PAYMONGO_WEBHOOK_SECRET'] = $webhookSecret;
    $onEnv['PAYMONGO_API_BASE'] = 'http://127.0.0.1:' . $mock; $onEnv['KATRIBO_PUBLIC_URL'] = 'http://localhost:10000';
    $on = startPhp($onEnv);
    verify(http($on, '/api/catalogue.php')['data']['payments'] === ['online' => true, 'testMode' => true, 'provider' => 'PayMongo'], 'With a test key the catalogue reports online payments in test mode');

    $r = http($on, '/api/place-order.php', order('cash'));
    verify($r['status'] === 200 && $r['data']['paymentStatus'] === 'pay_at_pickup' && !isset($r['data']['checkoutUrl']) && $mockState()['created'] === 0, 'Cash orders never go to PayMongo');

    $gcash = order('gcash');
    $r = http($on, '/api/place-order.php', $gcash);
    verify($r['status'] === 200 && $r['data']['paymentStatus'] === 'awaiting_payment' && str_contains($r['data']['checkoutUrl'] ?? '', '/pay/cs_'), 'GCash order returns a PayMongo checkout URL');
    $ref = $r['data']['ref']; $total = $r['data']['total']; $url = $r['data']['checkoutUrl'];
    verify($total > 0, 'Server computed the order total');
    $sent = $mockState()['last_request'];
    verify(array_sum(array_map(fn($l) => $l['amount'] * $l['quantity'], $sent['line_items'])) === $total * 100, 'Line items sent to PayMongo add up to the order total in centavos');
    verify($sent['payment_method_types'] === ['gcash'] && $sent['reference_number'] === $ref && $sent['metadata']['order_ref'] === $ref, 'Checkout session carries the method, order reference and metadata');
    verify($sent['success_url'] === 'http://localhost:10000/checkout/status?ref=' . $ref && str_ends_with($sent['cancel_url'], '&cancelled=1'), 'Success and cancel URLs return to the status page');
    $row = row($ref);
    verify($row['payment_status'] === 'awaiting_payment' && str_starts_with($row['payment_checkout_id'], 'cs_') && $row['payment_provider'] === 'paymongo', 'Order is saved as awaiting payment with its session ID');

    $again = http($on, '/api/place-order.php', $gcash);
    verify($again['data']['checkoutUrl'] === $url && $again['data']['ref'] === $ref && $mockState()['created'] === 1, 'A retried request reuses the same order and checkout session');

    $st = http($on, '/api/payment-status.php?ref=' . $ref);
    verify($st['status'] === 200 && $st['data']['paymentStatus'] === 'awaiting_payment' && $st['data']['checkoutUrl'] === $url, 'Returning before paying shows awaiting payment and the pay link');
    verify(http($on, '/api/payment-status.php?ref=KTB-000000-000000000000')['status'] === 404, 'Unknown references are not found');
    verify(http($on, '/api/payment-status.php?ref=' . urlencode("x' OR 1=1"))['status'] === 404, 'Malformed references are rejected');

    // Webhook security.
    $cs = $row['payment_checkout_id']; $event = paidEvent($cs);
    verify(http($on, '/api/paymongo-webhook.php', $event)['status'] === 401, 'Webhook without a signature is rejected');
    verify(http($on, '/api/paymongo-webhook.php', $event, signed($event, 'whsk_wrong'))['status'] === 401, 'Webhook with a forged signature is rejected');
    verify(http($on, '/api/paymongo-webhook.php', $event, signed($event, $webhookSecret, time() - 3600))['status'] === 401, 'Replayed (stale) webhook is rejected');
    verify(http($on, '/api/paymongo-webhook.php', $event, signed($event, $webhookSecret, null, 'li'))['status'] === 400, 'Live-mode signature is rejected while using test keys');
    $w = http($on, '/api/paymongo-webhook.php', $event, signed($event, $webhookSecret));
    verify($w['status'] === 500 && row($ref)['payment_status'] === 'awaiting_payment', 'A valid "paid" event is not trusted until PayMongo confirms the payment');

    // Wrong amount / currency / unpaid status never mark the order paid.
    http($mock, '/__test/pay/' . $cs . '?amount=' . ($total * 100 - 100), '');
    verify(http($on, '/api/payment-status.php?ref=' . $ref)['data']['paymentStatus'] === 'awaiting_payment', 'An underpayment does not mark the order paid');
    http($mock, '/__test/pay/' . $cs . '?amount=' . ($total * 100) . '&currency=USD', '');
    verify(http($on, '/api/payment-status.php?ref=' . $ref)['data']['paymentStatus'] === 'awaiting_payment', 'A payment in another currency does not mark the order paid');
    http($mock, '/__test/pay/' . $cs . '?amount=' . ($total * 100) . '&status=failed', '');
    verify(http($on, '/api/payment-status.php?ref=' . $ref)['data']['paymentStatus'] === 'awaiting_payment', 'A failed payment does not mark the order paid');

    // Correct payment, confirmed by webhook.
    http($mock, '/__test/pay/' . $cs . '?amount=' . ($total * 100), '');
    $w = http($on, '/api/paymongo-webhook.php', $event, signed($event, $webhookSecret));
    $row = row($ref);
    verify($w['status'] === 200 && $row['payment_status'] === 'paid' && str_starts_with($row['payment_reference'], 'pay_') && $row['paid_at'] !== null, 'Signed webhook + confirmed payment marks the order paid');
    $version = (int) $row['version'];
    verify(http($on, '/api/paymongo-webhook.php', $event, signed($event, $webhookSecret))['status'] === 200 && (int) row($ref)['version'] === $version, 'Webhook redelivery is idempotent');
    $st = http($on, '/api/payment-status.php?ref=' . $ref);
    verify($st['data']['paymentStatus'] === 'paid' && $st['data']['checkoutUrl'] === null, 'Status page reports paid and hides the pay link');
    $again = http($on, '/api/place-order.php', $gcash);
    verify($again['data']['paymentStatus'] === 'paid' && !isset($again['data']['checkoutUrl']), 'Retrying a paid order never asks for payment again');
    $read = orders_read(db_connect(), (int) $row['id'])[0];
    verify($read['paymentStatus'] === 'paid' && $read['paidAt'] !== null, 'Admin order data exposes the paid status');

    // Card order confirmed on the customer's return (no webhook, as on localhost).
    $r = http($on, '/api/place-order.php', order('card'));
    $cardRef = $r['data']['ref']; $cardCs = row($cardRef)['payment_checkout_id'];
    verify($mockState()['last_request']['payment_method_types'] === ['card'], 'Card orders open a card-only checkout');
    http($mock, '/__test/pay/' . $cardCs . '?amount=' . ($r['data']['total'] * 100), '');
    verify(http($on, '/api/payment-status.php?ref=' . $cardRef)['data']['paymentStatus'] === 'paid', 'Returning customer is confirmed by a server-side PayMongo lookup');

    // Session in the wrong mode is ignored.
    $r = http($on, '/api/place-order.php', order('gcash'));
    $modeRef = $r['data']['ref']; $modeCs = row($modeRef)['payment_checkout_id'];
    http($mock, '/__test/pay/' . $modeCs . '?amount=' . ($r['data']['total'] * 100), '');
    http($mock, '/__test/livemode/' . $modeCs, '');
    verify(http($on, '/api/payment-status.php?ref=' . $modeRef)['data']['paymentStatus'] === 'awaiting_payment', 'A live-mode session never confirms a test-mode order');

    // PayMongo outage: order is kept, customer told, retry recovers.
    $downEnv = $onEnv; $downEnv['PAYMONGO_API_BASE'] = 'http://127.0.0.1:' . freePort();
    $down = startPhp($downEnv);
    $outage = order('gcash');
    $r = http($down, '/api/place-order.php', $outage);
    verify($r['status'] === 502 && str_contains($r['data']['message'], 'is saved') && row(substr($r['data']['message'], 11, 23))['payment_status'] === 'awaiting_payment', 'PayMongo outage keeps the order and explains how to retry');
    $r = http($on, '/api/place-order.php', $outage);
    verify($r['status'] === 200 && isset($r['data']['checkoutUrl']), 'Retrying after the outage opens the payment page for the same order');
    $bad = $onEnv; $bad['PAYMONGO_SECRET_KEY'] = 'sk_test_' . bin2hex(random_bytes(12));
    $badPort = startPhp($bad);
    verify(http($badPort, '/api/place-order.php', order('card'))['status'] === 502, 'A rejected API key is reported, not treated as success');

    // Webhook without a configured secret is closed.
    $noHook = $onEnv; $noHook['PAYMONGO_WEBHOOK_SECRET'] = '';
    verify(http(startPhp($noHook), '/api/paymongo-webhook.php', $event, signed($event, ''))['status'] === 503, 'Webhook endpoint is disabled without a webhook secret');


    // ---- Xendit (default provider) ----
    $xToken = bin2hex(random_bytes(16));
    $xEnv = $base; $xEnv['XENDIT_SECRET_KEY'] = $xkey; $xEnv['XENDIT_CALLBACK_TOKEN'] = $xToken;
    $xEnv['XENDIT_API_BASE'] = 'http://127.0.0.1:' . $mock; $xEnv['KATRIBO_PUBLIC_URL'] = 'http://localhost:10000';
    $x = startPhp($xEnv);
    verify(http($x, '/api/catalogue.php')['data']['payments'] === ['online' => true, 'testMode' => true, 'provider' => 'Xendit'], 'Xendit is the default provider and reports test mode');
    $liveX = $xEnv; $liveX['XENDIT_SECRET_KEY'] = 'xnd_production_' . bin2hex(random_bytes(20));
    verify(http(startPhp($liveX), '/api/catalogue.php')['data']['payments']['online'] === false, 'A Xendit production key is ignored without allow_live');
    $createdBefore = $mockState()['created'];
    $xg = order('gcash');
    $r = http($x, '/api/place-order.php', $xg);
    verify($r['status'] === 200 && $r['data']['paymentStatus'] === 'awaiting_payment' && str_contains($r['data']['checkoutUrl'] ?? '', '/web/invoices/'), 'Xendit GCash order returns an invoice payment link');
    $xref = $r['data']['ref']; $xtotal = $r['data']['total']; $xurl = $r['data']['checkoutUrl'];
    $sent = $mockState()['last_request'];
    verify($sent['external_id'] === $xref && $sent['amount'] === $xtotal && $sent['currency'] === 'PHP' && $sent['payment_methods'] === ['GCASH'], 'Invoice carries the order reference, amount in pesos, currency and GCash only');
    verify(array_sum(array_map(fn($i) => $i['price'] * $i['quantity'], $sent['items'])) === $xtotal, 'Invoice items add up to the order total');
    verify($sent['success_redirect_url'] === 'http://localhost:10000/checkout/status?ref=' . $xref && str_ends_with($sent['failure_redirect_url'], '&cancelled=1'), 'Invoice returns the customer to the status page');
    $xrow = row($xref); $inv = $xrow['payment_checkout_id'];
    verify($xrow['payment_provider'] === 'xendit' && $xrow['payment_status'] === 'awaiting_payment', 'Order is saved as awaiting a Xendit payment');
    $again = http($x, '/api/place-order.php', $xg);
    verify($again['data']['checkoutUrl'] === $xurl && $mockState()['created'] === $createdBefore + 1, 'A retried Xendit request reuses the same invoice');
    verify(http($x, '/api/payment-status.php?ref=' . $xref)['data']['paymentStatus'] === 'awaiting_payment', 'Unpaid Xendit invoice shows awaiting payment');

    $cb = json_encode(['id' => $inv, 'external_id' => $xref, 'status' => 'PAID', 'amount' => $xtotal, 'paid_amount' => $xtotal, 'currency' => 'PHP']);
    verify(http($x, '/api/xendit-webhook.php', $cb)['status'] === 401, 'Xendit callback without a token is rejected');
    verify(http($x, '/api/xendit-webhook.php', $cb, ['x-callback-token: wrong'])['status'] === 401, 'Xendit callback with a wrong token is rejected');
    verify(http($x, '/api/xendit-webhook.php', $cb, ['x-callback-token: ' . $xToken])['status'] === 500 && row($xref)['payment_status'] === 'awaiting_payment', 'A forged "PAID" callback is not trusted until Xendit confirms it');
    http($mock, '/__test/xpay/' . $inv . '?amount=' . ($xtotal - 1), '');
    verify(http($x, '/api/payment-status.php?ref=' . $xref)['data']['paymentStatus'] === 'awaiting_payment', 'A Xendit underpayment does not mark the order paid');
    http($mock, '/__test/xpay/' . $inv . '?amount=' . $xtotal . '&currency=USD', '');
    verify(http($x, '/api/payment-status.php?ref=' . $xref)['data']['paymentStatus'] === 'awaiting_payment', 'A Xendit payment in another currency does not mark the order paid');
    http($mock, '/__test/xpay/' . $inv . '?amount=' . $xtotal . '&currency=PHP&status=EXPIRED', '');
    verify(http($x, '/api/payment-status.php?ref=' . $xref)['data']['paymentStatus'] === 'awaiting_payment', 'An expired Xendit invoice does not mark the order paid');
    http($mock, '/__test/xpay/' . $inv . '?amount=' . $xtotal . '&status=PAID&external_id=KTB-000000-000000000000', '');
    verify(http($x, '/api/payment-status.php?ref=' . $xref)['data']['paymentStatus'] === 'awaiting_payment', 'An invoice for a different order does not mark this order paid');
    http($mock, '/__test/xpay/' . $inv . '?amount=' . $xtotal . '&status=PAID&external_id=' . $xref, '');
    $w = http($x, '/api/xendit-webhook.php', $cb, ['x-callback-token: ' . $xToken]);
    $xrow = row($xref);
    verify($w['status'] === 200 && $xrow['payment_status'] === 'paid' && str_starts_with($xrow['payment_reference'], 'xpay_') && $xrow['paid_at'] !== null, 'Verified Xendit callback + confirmed invoice marks the order paid');
    $v = (int) $xrow['version'];
    verify(http($x, '/api/xendit-webhook.php', $cb, ['x-callback-token: ' . $xToken])['status'] === 200 && (int) row($xref)['version'] === $v, 'Xendit callback redelivery is idempotent');
    verify(http($x, '/api/place-order.php', $xg)['data']['paymentStatus'] === 'paid', 'Retrying a paid Xendit order never asks for payment again');
    $r = http($x, '/api/place-order.php', order('card'));
    verify($mockState()['last_request']['payment_methods'] === ['CREDIT_CARD'], 'Card orders open a card-only Xendit invoice');
    http($mock, '/__test/xpay/' . row($r['data']['ref'])['payment_checkout_id'] . '?amount=' . $r['data']['total'], '');
    verify(http($x, '/api/payment-status.php?ref=' . $r['data']['ref'])['data']['paymentStatus'] === 'paid', 'Returning Xendit customer is confirmed by a server-side invoice lookup');
    // An order started with PayMongo is still checked with PayMongo after switching providers.
    verify(http($x, '/api/payment-status.php?ref=' . $modeRef)['data']['paymentStatus'] === 'awaiting_payment' && row($modeRef)['payment_provider'] === 'paymongo', 'Orders keep the provider they were created with');
    $badX = $xEnv; $badX['XENDIT_SECRET_KEY'] = 'xnd_development_' . bin2hex(random_bytes(20));
    verify(http(startPhp($badX), '/api/place-order.php', order('gcash'))['status'] === 502, 'A rejected Xendit key is reported, not treated as success');
    $xDown = $xEnv; $xDown['XENDIT_API_BASE'] = 'http://127.0.0.1:' . freePort();
    $outX = order('card');
    verify(http(startPhp($xDown), '/api/place-order.php', $outX)['status'] === 502 && http($x, '/api/place-order.php', $outX)['status'] === 200, 'Xendit outage keeps the order and a retry recovers it');
    $noTok = $xEnv; $noTok['XENDIT_CALLBACK_TOKEN'] = '';
    verify(http(startPhp($noTok), '/api/xendit-webhook.php', $cb, ['x-callback-token: '])['status'] === 503, 'Xendit webhook is disabled without a verification token');


    // ---- Shared-host deployment behaviour ----
    $plain = startPhp($base);
    $host = '127.0.0.1:' . $plain;
    verify(http($plain, '/api/place-order.php', order('cash'), ['Origin: https://' . $host])['status'] === 200, 'An https:// page on the same host can order even when PHP sees plain HTTP (proxy hosts)');
    verify(http($plain, '/api/place-order.php', order('cash'), ['Origin: https://evil.example'])['status'] === 403, 'Orders from another website are still rejected');
    $pub = http($plain, '/api/public-catalogue.php')['data'];
    verify($pub['ok'] === true && count(array_filter($pub['products'], fn($p) => !preg_match('#^/(images|media)/#', $p['image']))) === 0, 'Static-site menu feed gives every photo a public /images or /media address');
    $limitClient = hash('sha256', 'rate-test-' . bin2hex(random_bytes(4)));
    $limitPdo = db_connect(); $codes = [];
    for ($i = 0; $i < 7; $i++) {
        try { order_place($limitPdo, order('cash'), $limitClient); $codes[] = 200; } catch (ShopError $e) { $codes[] = $e->status; }
    }
    verify(array_slice($codes, 0, 6) === [200, 200, 200, 200, 200, 200] && $codes[6] === 429, 'A device is limited to 6 new orders per 10 minutes');
    $again = order('cash');
    try { order_place($limitPdo, $again, hash('sha256', 'other-' . bin2hex(random_bytes(4)))); $otherOk = true; } catch (ShopError $e) { $otherOk = false; }
    verify($otherOk, 'Other devices can still order while one device is limited');
    $retry = order('cash'); $first = order_place($limitPdo, $retry, null);
    $limitPdo->prepare('UPDATE orders SET client_hash=? WHERE reference=?')->execute([$limitClient, $first['ref']]);
    verify(order_place($limitPdo, $retry, $limitClient)['ref'] === $first['ref'], 'Retrying an existing order is never blocked by the limit');
    $cfg = $temp . '/database-settings.php';
    file_put_contents($cfg, "<?php return ['host' => '127.0.0.1', 'name' => 'from_file_db', 'user' => 'file_user'];");
    $probe = $temp . '/settings-probe.php';
    $slash = static fn(string $path): string => str_replace('\\', '/', $path);
    file_put_contents($probe, '<?php putenv("KATRIBO_DB_NAME"); putenv("KATRIBO_DATABASE_FILE=' . $slash($cfg) . '"); require "' . $slash($root) . '/includes/database.php"; echo json_encode(db_settings());');
    $settings = shell_exec('"' . PHP_BINARY . '" "' . $probe . '"');
    $settings = json_decode((string) $settings, true);
    verify(($settings['name'] ?? null) === 'from_file_db' && ($settings['user'] ?? null) === 'file_user' && ($settings['password'] ?? null) === '', 'Database login can come from the private settings file');

    // Through the Node storefront bridge.
    $site = startNode($x);
    $cat = http($site, '/api/catalogue');
    verify($cat['status'] === 200 && $cat['data']['payments']['online'] === true, 'Storefront catalogue passes the online-payment flag through');
    $r = http($site, '/api/place-order', order('gcash'), ['Origin: http://127.0.0.1:' . $site]);
    verify($r['status'] === 200 && isset($r['data']['checkoutUrl']), 'Storefront checkout returns the PayMongo URL');
    verify(http($site, '/api/payment-status?ref=' . $xref)['data']['paymentStatus'] === 'paid', 'Storefront status endpoint reports a paid order');
    verify(http($site, '/api/payment-status?ref=bad')['status'] === 404, 'Storefront status endpoint rejects malformed references');

    echo 'PASS: ' . $count . ' online payment and deployment checks for Xendit and PayMongo (mock APIs, disposable database; no real keys or money).' . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    if (is_file($temp . '/server.log')) fwrite(STDERR, substr((string) file_get_contents($temp . '/server.log'), -3000) . PHP_EOL);
    $failed = true;
} finally {
    foreach ($processes as $process) { proc_terminate($process); proc_close($process); }
    $pdo = null;
    if ($created && $serverDb && preg_match('/^katribo_test_[a-f0-9]{16}$/D', $name)) $serverDb->exec('DROP DATABASE `' . $name . '`');
    foreach (glob($temp . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
    @rmdir($temp);
}
exit(isset($failed) ? 1 : 0);
