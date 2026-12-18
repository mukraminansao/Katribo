<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/shop-error.php';
require_once __DIR__ . '/catalogue.php';
require_once __DIR__ . '/products.php';
require_once __DIR__ . '/payments.php';

const ORDER_LIMIT_PER_CLIENT = 6;     // new orders per device per 10 minutes
const ORDER_LIMIT_SITE_HOURLY = 120;  // new orders for the whole site per hour

/** Allowed status changes. Completed and cancelled orders are final. */
const ORDER_STATUS_TRANSITIONS = [
    'Pending'    => ['Processing', 'Cancelled'],
    'Processing' => ['Completed', 'Cancelled'],
    'Completed'  => [],
    'Cancelled'  => [],
];

/**
 * Validate and normalise a checkout request.
 *
 * The returned array is hashed to detect a reused request key with different details,
 * so its key order (and the optional keys) must stay stable.
 */
function order_input(array $in): array
{
    foreach (['name', 'phone', 'email', 'note', 'fulfilment', 'requestKey'] as $key) {
        if (isset($in[$key]) && !is_string($in[$key])) throw new ShopError(422, 'Invalid customer details.');
    }
    $name = trim($in['name'] ?? '');
    $phone = preg_replace('/[\s\-()]/', '', $in['phone'] ?? '');
    $email = trim($in['email'] ?? '');
    $note = trim($in['note'] ?? '');
    $fulfilment = $in['fulfilment'] ?? 'pickup';

    $errors = [];
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) $errors['name'] = 'Please enter your full name.';
    if (!preg_match('/^(\+639|09)\d{9}$/D', $phone)) $errors['phone'] = 'Enter a valid PH mobile number.';
    if (strlen($email) > 254 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) $errors['email'] = 'Enter a valid email address.';
    if ($fulfilment !== 'pickup') $errors['fulfilment'] = 'Only pickup is available.';
    if (mb_strlen($note) > 300) throw new ShopError(422, 'Keep special instructions within 300 characters.');
    if ($errors) throw new ShopError(422, 'Please check the highlighted fields.', $errors);

    // Store mobile numbers in international form: 09171234567 -> +639171234567.
    if (str_starts_with($phone, '09')) $phone = '+63' . substr($phone, 1);

    $requestKey = $in['requestKey'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $requestKey)) throw new ShopError(422, 'Please reload checkout and try again.');

    $items = $in['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 50) {
        throw new ShopError(422, 'Your cart must contain between 1 and 50 items.');
    }
    $normalized = [];
    foreach ($items as $item) $normalized[] = order_input_item($item);

    $result = [
        'name' => $name, 'phone' => $phone, 'email' => $email, 'note' => $note,
        'fulfilment' => $fulfilment, 'requestKey' => $requestKey, 'items' => $normalized,
    ];
    // Optional keys keep historical PHP checkout request hashes compatible.
    if (array_key_exists('paymentMethod', $in)) {
        if (!is_string($in['paymentMethod']) || !in_array($in['paymentMethod'], ['cash', 'gcash', 'card'], true)) {
            throw new ShopError(422, 'Choose a valid payment method.');
        }
        $result['paymentMethod'] = $in['paymentMethod'];
    }
    if (array_key_exists('expectedTotal', $in)) {
        if (!is_int($in['expectedTotal']) || $in['expectedTotal'] < 0) throw new ShopError(422, 'Invalid order total.');
        $result['expectedTotal'] = $in['expectedTotal'];
    }
    return $result;
}

/** Validate one cart line. Add-ons are sorted so the same choice always hashes the same way. */
function order_input_item(mixed $item): array
{
    if (!is_array($item) || !is_string($item['id'] ?? null) || !preg_match(MENU_ITEM_ID_PATTERN, $item['id'])) {
        throw new ShopError(422, 'Invalid menu item in your cart.');
    }
    $qty = $item['qty'] ?? null;
    if (!is_int($qty) || $qty < 1 || $qty > 99) throw new ShopError(422, 'Invalid quantity.');

    $size = $item['size'] ?? 'regular';
    if (!is_string($size) || !in_array($size, array_column(SIZES, 'id'), true)) throw new ShopError(422, 'Invalid size selected.');

    $addons = $item['addons'] ?? [];
    if (!is_array($addons) || !array_is_list($addons) || count($addons) > count(ADDONS)) throw new ShopError(422, 'Invalid add-ons selected.');
    foreach ($addons as $addon) {
        if (!is_string($addon) || !in_array($addon, array_column(ADDONS, 'id'), true)) throw new ShopError(422, 'Invalid add-on selected.');
    }
    if (count($addons) !== count(array_unique($addons))) throw new ShopError(422, 'Choose each add-on only once.');
    sort($addons);

    return ['id' => $item['id'], 'qty' => $qty, 'size' => $size, 'addons' => $addons];
}

/** MySQL DATETIME (stored in UTC) to an ISO-8601 string the browser can parse. */
function order_iso_date(string $datetime): string
{
    return str_replace(' ', 'T', $datetime) . 'Z';
}

/** All orders (newest first) with their lines, or just one order when $id is given. */
function orders_read(PDO $pdo, ?int $id = null): array
{
    $q = $pdo->prepare('SELECT * FROM orders' . ($id !== null ? ' WHERE id=?' : '') . ' ORDER BY created_at DESC,id DESC');
    $q->execute($id !== null ? [$id] : []);
    $list = [];
    foreach ($q->fetchAll() as $row) {
        $list[(int) $row['id']] = [
            'id'              => (int) $row['id'],
            'ref'             => $row['reference'],
            'customer'        => $row['customer_name'],
            'customerKey'     => $row['customer_phone'],
            'phone'           => $row['customer_phone'],
            'email'           => $row['customer_email'],
            'note'            => $row['note'],
            'paymentMethod'   => $row['payment_method'],
            'paymentStatus'   => $row['payment_status'] ?? 'pay_at_pickup',
            'paymentProvider' => $row['payment_provider'] ?? null,
            'paidAt'          => isset($row['paid_at']) ? order_iso_date($row['paid_at']) : null,
            'date'            => order_iso_date($row['created_at']),
            'status'          => $row['status'],
            'version'         => (int) $row['version'],
            'total'           => (int) $row['total'],
            'lines'           => [],
        ];
    }
    if (!$list) return [];

    $q = $pdo->prepare('SELECT * FROM order_items' . ($id !== null ? ' WHERE order_id=?' : '') . ' ORDER BY id');
    $q->execute($id !== null ? [$id] : []);
    foreach ($q->fetchAll() as $row) {
        $orderId = (int) $row['order_id'];
        if (!isset($list[$orderId])) continue;
        $list[$orderId]['lines'][] = [
            'id'       => $row['product_id'],
            'name'     => $row['product_name'],
            'category' => $row['category'],
            'image'    => asset($row['image']),
            'size'     => $row['size_label'],
            'addons'   => json_decode($row['addons_json'], true, 512, JSON_THROW_ON_ERROR),
            'qty'      => (int) $row['qty'],
            'unit'     => (int) $row['unit_price'],
        ];
    }
    return array_values($list);
}

/** Response for a retried request: the saved order, but only if the details are unchanged. */
function order_confirmation(PDO $pdo, array $row, string $hash): array
{
    if (!hash_equals($row['request_hash'], $hash)) {
        throw new ShopError(409, 'This checkout request was already used for different details. Refresh checkout before placing a different order.');
    }
    $order = orders_read($pdo, (int) $row['id'])[0];
    return ['ok' => true, 'ref' => $order['ref'], 'name' => $order['customer'], 'total' => $order['total'], 'lines' => $order['lines']];
}

/** Reject floods of new orders. Retries of an existing order never reach this check. */
function order_rate_limit(PDO $pdo, ?string $client): void
{
    if ($client === null) return;
    $q = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE client_hash=? AND created_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE');
    $q->execute([$client]);
    if ((int) $q->fetchColumn() >= ORDER_LIMIT_PER_CLIENT) {
        throw new ShopError(429, 'Too many orders from this device. Please wait a few minutes and try again.');
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM orders WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR')->fetchColumn() >= ORDER_LIMIT_SITE_HOURLY) {
        throw new ShopError(429, 'The shop is receiving a lot of orders right now. Please try again later.');
    }
}

/**
 * Save a checkout. Prices always come from the database, never from the browser.
 * The same requestKey returns the same order, so a lost response never creates a duplicate.
 * Deadlocks are retried up to three times.
 */
function order_place(PDO $pdo, array $raw, ?string $client = null): array
{
    $in = order_input($raw);
    $hash = hash('sha256', json_encode($in, JSON_THROW_ON_ERROR));
    $lookup = $pdo->prepare('SELECT id,request_hash FROM orders WHERE request_key=?');
    $lookup->execute([$in['requestKey']]);
    if ($existing = $lookup->fetch()) return order_confirmation($pdo, $existing, $hash);
    order_rate_limit($pdo, $client);

    for ($attempt = 0; $attempt < 3; $attempt++) {
        try {
            $pdo->beginTransaction();
            [$lines, $total] = order_price_lines($pdo, $in['items']);
            if (isset($in['expectedTotal']) && $in['expectedTotal'] !== $total) {
                throw new ShopError(409, 'Menu prices changed. Refresh this page to review your updated total before ordering.');
            }

            $ref = 'KTB-' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
            $provider = in_array($in['paymentMethod'] ?? '', PAYMENT_ONLINE_METHODS, true) ? payment_active_provider() : null;

            $q = $pdo->prepare('INSERT INTO orders (reference,request_key,request_hash,customer_name,customer_phone,customer_email,note,fulfilment,payment_method,payment_status,payment_provider,total,client_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([
                $ref, $in['requestKey'], $hash, $in['name'], $in['phone'], $in['email'], $in['note'], $in['fulfilment'],
                $in['paymentMethod'] ?? null, $provider ? 'awaiting_payment' : 'pay_at_pickup', $provider, $total, $client,
            ]);
            $id = (int) $pdo->lastInsertId();

            $insertLine = $pdo->prepare('INSERT INTO order_items (order_id,product_id,product_name,category,image,size_label,addons_json,qty,unit_price) VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($lines as $l) {
                $insertLine->execute([$id, $l['id'], $l['name'], $l['category'], $l['image'], $l['size'], json_encode($l['addons'], JSON_THROW_ON_ERROR), $l['qty'], $l['unit']]);
            }
            $pdo->prepare("INSERT INTO order_status_history (order_id,to_status) VALUES (?,'Pending')")->execute([$id]);
            $pdo->commit();
            return ['ok' => true, 'ref' => $ref, 'name' => $in['name'], 'total' => $total, 'lines' => $lines];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof PDOException) {
                // A concurrent retry of the same request may have saved it first.
                $lookup->execute([$in['requestKey']]);
                if ($existing = $lookup->fetch()) return order_confirmation($pdo, $existing, $hash);
                $deadlock = $error->getCode() === '40001' || (int) ($error->errorInfo[1] ?? 0) === 1213;
                if ($deadlock && $attempt < 2) continue;
            }
            throw $error;
        }
    }
    throw new RuntimeException('Could not save order.');
}

/**
 * Lock the ordered menu rows and price every line from the database.
 * Must run inside a transaction. Returns [lines, total].
 */
function order_price_lines(PDO $pdo, array $items): array
{
    $ids = array_values(array_unique(array_column($items, 'id')));
    sort($ids); // consistent lock order avoids deadlocks between concurrent checkouts
    $q = $pdo->prepare('SELECT * FROM menu_items WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE');
    $q->execute($ids);
    $catalogue = array_column($q->fetchAll(), null, 'id');
    $sizes = array_column(SIZES, null, 'id');
    $addons = array_column(ADDONS, null, 'id');

    $lines = [];
    $total = 0;
    foreach ($items as $item) {
        $p = $catalogue[$item['id']] ?? null;
        if (!$p || $p['deleted_at'] !== null || !$p['is_available'] || $p['price'] === null) {
            throw new ShopError(422, 'An item in your cart is no longer available. Please refresh the menu.');
        }
        if ($p['is_sold_out'] ?? false) throw new ShopError(422, $p['name'] . ' is sold out. Remove it from your cart or choose another drink.');
        if ($p['category'] === 'Pastries' && ($item['size'] !== 'regular' || $item['addons'])) {
            throw new ShopError(422, 'Pastries are sold without size changes or drink add-ons.');
        }

        $size = $sizes[$item['size']];
        $unit = (int) $p['price'] + $size['add'];
        $chosen = [];
        foreach ($item['addons'] as $addonId) {
            $unit += $addons[$addonId]['price'];
            $chosen[] = $addons[$addonId]['label'];
        }
        $lines[] = [
            'id' => $p['id'], 'name' => $p['name'], 'category' => $p['category'], 'image' => $p['image'],
            'size' => $size['label'], 'addons' => $chosen, 'qty' => $item['qty'], 'unit' => $unit,
        ];
        $total += $unit * $item['qty'];
    }
    return [$lines, $total];
}

/** Move an order to its next status and record who changed it. */
function order_update_status(PDO $pdo, array $in, string $adminId): array
{
    $id = $in['id'] ?? null;
    $version = $in['version'] ?? null;
    $status = $in['status'] ?? null;
    if (!is_int($id) || $id < 1 || !is_int($version) || $version < 1 || !is_string($status)) throw new ShopError(422, 'Invalid order update.');

    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT status,version FROM orders WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $row = $q->fetch();
        if (!$row) throw new ShopError(404, 'Order not found.');
        if ((int) $row['version'] !== $version) throw new ShopError(409, 'This order changed elsewhere. Reload it before saving.');

        if ($status !== $row['status']) {
            if (!in_array($status, ORDER_STATUS_TRANSITIONS[$row['status']] ?? [], true)) {
                throw new ShopError(422, 'Choose the next order status. Completed and cancelled orders cannot be reopened.');
            }
            $pdo->prepare('UPDATE orders SET status=?,version=version+1 WHERE id=?')->execute([$status, $id]);
            $pdo->prepare('INSERT INTO order_status_history (order_id,from_status,to_status,admin_id) VALUES (?,?,?,?)')
                ->execute([$id, $row['status'], $status, $adminId]);
        }
        $pdo->commit();
        return orders_read($pdo, $id)[0];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
