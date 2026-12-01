<?php
/**
 * Minimal local stand-in for the Xendit Invoices and PayMongo Checkout Sessions APIs,
 * used only by tools/check-payments.php. Run with: php -S 127.0.0.1:<port> tools/payments-mock.php
 * (state file in PAYMONGO_MOCK_STATE; accepted keys in PAYMONGO_MOCK_KEY and XENDIT_MOCK_KEY).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$stateFile = getenv('PAYMONGO_MOCK_STATE');
$expectedKey = getenv('PAYMONGO_MOCK_KEY');
$fp = fopen($stateFile, 'c+'); flock($fp, LOCK_EX);
$state = json_decode(stream_get_contents($fp) ?: '{"sessions":{},"created":0}', true);
$save = function () use (&$state, $fp) { ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($state)); fflush($fp); };
$out = function (int $status, array $data) { http_response_code($status); header('Content-Type: application/json'); echo json_encode($data); };
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (str_starts_with($path, '/v1/') && $auth !== 'Basic ' . base64_encode($expectedKey . ':')) { $out(401, ['errors' => [['code' => 'unauthorized', 'detail' => 'Bad key']]]); exit; }
if (str_starts_with($path, '/v2/') && $auth !== 'Basic ' . base64_encode(getenv('XENDIT_MOCK_KEY') . ':')) { $out(401, ['error_code' => 'INVALID_API_KEY', 'message' => 'Bad key']); exit; }
$state['invoices'] ??= [];
// Xendit Invoices API.
if ($method === 'POST' && $path === '/v2/invoices') {
    $a = json_decode(file_get_contents('php://input'), true);
    $id = bin2hex(random_bytes(12));
    $state['invoices'][$id] = $a + ['id' => $id, 'status' => 'PENDING', 'invoice_url' => 'http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/web/invoices/' . $id];
    $state['created']++; $state['last_request'] = $a; $save();
    $out(200, $state['invoices'][$id]); exit;
}
if ($method === 'GET' && preg_match('#^/v2/invoices/([a-f0-9]+)$#', $path, $m)) {
    if (!isset($state['invoices'][$m[1]])) { $out(404, ['error_code' => 'INVOICE_NOT_FOUND_ERROR']); exit; }
    $out(200, $state['invoices'][$m[1]]); exit;
}
if ($method === 'POST' && preg_match('#^/__test/xpay/([a-f0-9]+)$#', $path, $m) && isset($state['invoices'][$m[1]])) {
    $q = []; parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
    $inv = &$state['invoices'][$m[1]];
    $inv['status'] = $q['status'] ?? 'PAID'; $inv['paid_amount'] = (int) $q['amount']; $inv['payment_id'] = 'xpay_' . bin2hex(random_bytes(6));
    if (isset($q['currency'])) $inv['currency'] = $q['currency'];
    if (isset($q['external_id'])) $inv['external_id'] = $q['external_id'];
    unset($inv); $save(); $out(200, ['ok' => true]); exit;
}
if ($method === 'POST' && $path === '/v1/checkout_sessions') {
    $body = json_decode(file_get_contents('php://input'), true);
    $a = $body['data']['attributes'] ?? [];
    $id = 'cs_' . bin2hex(random_bytes(12));
    $state['sessions'][$id] = ['id' => $id, 'type' => 'checkout_session', 'attributes' => $a + [
        'checkout_url' => 'http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/pay/' . $id, 'livemode' => false, 'status' => 'active', 'payments' => [],
    ]];
    $state['created']++; $state['last_request'] = $a; $save();
    $out(200, ['data' => $state['sessions'][$id]]); exit;
}
if ($method === 'GET' && preg_match('#^/v1/checkout_sessions/(cs_[a-f0-9]+)$#', $path, $m)) {
    if (!isset($state['sessions'][$m[1]])) { $out(404, ['errors' => [['code' => 'resource_not_found']]]); exit; }
    $out(200, ['data' => $state['sessions'][$m[1]]]); exit;
}
// Test controls (not part of PayMongo): simulate the customer paying, or tamper with the session.
if ($method === 'POST' && preg_match('#^/__test/(pay|livemode)/(cs_[a-f0-9]+)$#', $path, $m) && isset($state['sessions'][$m[2]])) {
    $q = []; parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
    if ($m[1] === 'pay') {
        $state['sessions'][$m[2]]['attributes']['payments'] = [['id' => 'pay_' . bin2hex(random_bytes(8)), 'type' => 'payment', 'attributes' => [
            'amount' => (int) $q['amount'], 'currency' => $q['currency'] ?? 'PHP', 'status' => $q['status'] ?? 'paid', 'livemode' => false]]];
    } else {
        $state['sessions'][$m[2]]['attributes']['livemode'] = true;
    }
    $save(); $out(200, ['ok' => true]); exit;
}
if ($method === 'GET' && $path === '/__test/state') { $out(200, $state); exit; }
$out(404, ['errors' => [['code' => 'not_found']]]);
