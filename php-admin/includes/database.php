<?php
declare(strict_types=1);

/**
 * Database login. Order of precedence: environment variables, then admin/private/database.php
 * (Apache-denied; used on shared hosts without environment variables), then XAMPP defaults.
 */
function db_settings(): array
{
    static $file;
    if ($file === null) {
        $path = getenv('KATRIBO_DATABASE_FILE') ?: __DIR__ . '/../admin/private/database.php';
        $file = is_file($path) ? (require $path) : [];
        if (!is_array($file)) $file = [];
    }
    $pick = static fn(string $env, string $key, string $default): string => getenv($env) !== false ? (string) getenv($env) : (string) ($file[$key] ?? $default);
    return [
        'host' => $pick('KATRIBO_DB_HOST', 'host', '127.0.0.1'), 'port' => $pick('KATRIBO_DB_PORT', 'port', '3306'),
        'name' => $pick('KATRIBO_DB_NAME', 'name', 'katribo'), 'user' => $pick('KATRIBO_DB_USER', 'user', 'root'),
        'password' => $pick('KATRIBO_DB_PASSWORD', 'password', ''),
    ];
}

function db_connect(bool $selectDatabase = true): PDO
{
    $s = db_settings();
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $s['name']) || !ctype_digit($s['port'])) throw new RuntimeException('Invalid database configuration.');
    $dsn = 'mysql:host=' . $s['host'] . ';port=' . $s['port'] . ';charset=utf8mb4';
    if ($selectDatabase) $dsn .= ';dbname=' . $s['name'];
    $pdo = new PDO($dsn, $s['user'], $s['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function db(): PDO
{
    static $pdo;
    return $pdo ??= db_connect();
}

function db_migrate(PDO $pdo, array $seed): void
{
    // DDL is deliberately outside the seed transaction (MySQL implicitly commits DDL).
    $pdo->exec(file_get_contents(__DIR__ . '/../database/schema.sql'));
    $pdo->beginTransaction();
    try {
        $exists = $pdo->query("SELECT version FROM schema_migrations WHERE version = 1 FOR UPDATE")->fetchColumn();
        if (!$exists) {
            $category = $pdo->prepare('INSERT IGNORE INTO menu_categories (name, sort_order) VALUES (?, ?)');
            foreach (['Coffee', 'Milkshake', 'Latte', 'Macchiato', 'Specialty', 'Pastries'] as $i => $name) $category->execute([$name, $i]);
            $insert = $pdo->prepare('INSERT IGNORE INTO menu_items (id, name, category, price, image, non_coffee, description) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($seed as $p) $insert->execute([$p['id'], $p['name'], $p['category'], $p['price'], strtok($p['image'], '?'), (int) $p['nonCoffee'], $p['description']]);
            $pdo->exec('INSERT INTO schema_migrations (version) VALUES (1)');
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    // Additive migration: retain all existing orders and leave old payment preferences unknown.
    if (!$pdo->query('SELECT version FROM schema_migrations WHERE version=2')->fetchColumn()) {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN payment_method VARCHAR(16) NULL AFTER fulfilment');
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (2)');
    }
    if (!$pdo->query('SELECT version FROM schema_migrations WHERE version=3')->fetchColumn()) {
        foreach (['is_sold_out' => 'TINYINT(1) NOT NULL DEFAULT 0', 'is_featured' => 'TINYINT(1) NOT NULL DEFAULT 0', 'featured_rank' => 'INT UNSIGNED NOT NULL DEFAULT 0'] as $column => $definition) {
            if (!$pdo->query("SHOW COLUMNS FROM menu_items LIKE '$column'")->fetch()) $pdo->exec("ALTER TABLE menu_items ADD COLUMN $column $definition");
        }
        // Preserve the customer's existing homepage favorites on first upgrade.
        $favorites = ['caramel-macchiato','iced-latte','spanish-latte','chocolate-milkshake','matcha-latte','strawberry-milkshake','ube-milkshake','cookies-cream'];
        $mark = $pdo->prepare('UPDATE menu_items SET is_featured=1,featured_rank=? WHERE id=? AND deleted_at IS NULL');
        foreach ($favorites as $rank => $id) $mark->execute([$rank + 1, $id]);
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (3)');
    }
    // Online payments. Existing orders keep "pay at pickup".
    if (!$pdo->query('SELECT version FROM schema_migrations WHERE version=4')->fetchColumn()) {
        $columns = [
            'payment_status' => "VARCHAR(20) NOT NULL DEFAULT 'pay_at_pickup' AFTER payment_method",
            'payment_provider' => 'VARCHAR(16) NULL AFTER payment_status',
            'payment_checkout_id' => 'VARCHAR(64) NULL UNIQUE AFTER payment_provider',
            'payment_checkout_url' => 'VARCHAR(500) NULL AFTER payment_checkout_id',
            'payment_reference' => 'VARCHAR(64) NULL AFTER payment_checkout_url',
            'paid_at' => 'DATETIME NULL AFTER payment_reference',
        ];
        foreach ($columns as $column => $definition) {
            if (!$pdo->query("SHOW COLUMNS FROM orders LIKE '$column'")->fetch()) $pdo->exec("ALTER TABLE orders ADD COLUMN $column $definition");
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (4)');
    }
    // Provider-neutral payment columns (an early version of migration 4 used PayMongo-specific names).
    if (!$pdo->query('SELECT version FROM schema_migrations WHERE version=5')->fetchColumn()) {
        $renames = ['paymongo_checkout_id' => 'payment_checkout_id VARCHAR(64) NULL', 'paymongo_checkout_url' => 'payment_checkout_url VARCHAR(500) NULL', 'paymongo_payment_id' => 'payment_reference VARCHAR(64) NULL'];
        foreach ($renames as $old => $definition) {
            if ($pdo->query("SHOW COLUMNS FROM orders LIKE '$old'")->fetch()) $pdo->exec("ALTER TABLE orders CHANGE COLUMN $old $definition");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_provider'")->fetch()) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN payment_provider VARCHAR(16) NULL AFTER payment_status');
            $pdo->exec("UPDATE orders SET payment_provider='paymongo' WHERE payment_checkout_id IS NOT NULL");
        }
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (5)');
    }
    // Anonymous per-device key (hashed IP) for the public order rate limit.
    if (!$pdo->query('SELECT version FROM schema_migrations WHERE version=6')->fetchColumn()) {
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'client_hash'")->fetch()) $pdo->exec('ALTER TABLE orders ADD COLUMN client_hash CHAR(64) NULL AFTER paid_at');
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name='orders_client'")->fetch()) $pdo->exec('CREATE INDEX orders_client ON orders (client_hash, created_at)');
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (6)');
    }
}
