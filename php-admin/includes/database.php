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
    $pick = static fn(string $env, string $key, string $default): string =>
        getenv($env) !== false ? (string) getenv($env) : (string) ($file[$key] ?? $default);

    return [
        'host'     => $pick('KATRIBO_DB_HOST', 'host', '127.0.0.1'),
        'port'     => $pick('KATRIBO_DB_PORT', 'port', '3306'),
        'name'     => $pick('KATRIBO_DB_NAME', 'name', 'katribo'),
        'user'     => $pick('KATRIBO_DB_USER', 'user', 'root'),
        'password' => $pick('KATRIBO_DB_PASSWORD', 'password', ''),
    ];
}

/** Open a new PDO connection. Pass false to connect to the server without selecting the database. */
function db_connect(bool $selectDatabase = true): PDO
{
    $s = db_settings();
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $s['name']) || !ctype_digit($s['port'])) {
        throw new RuntimeException('Invalid database configuration.');
    }
    $dsn = 'mysql:host=' . $s['host'] . ';port=' . $s['port'] . ';charset=utf8mb4';
    if ($selectDatabase) $dsn .= ';dbname=' . $s['name'];

    $pdo = new PDO($dsn, $s['user'], $s['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 3,
    ]);
    // All timestamps are stored in UTC; the API appends "Z" when it returns them.
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/** Shared connection for the current request. */
function db(): PDO
{
    static $pdo;
    return $pdo ??= db_connect();
}

function db_migration_applied(PDO $pdo, int $version): bool
{
    return (bool) $pdo->query('SELECT version FROM schema_migrations WHERE version=' . $version)->fetchColumn();
}

function db_record_migration(PDO $pdo, int $version): void
{
    $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (' . $version . ')');
}

/** $table and $column are always hard-coded identifiers from this file, never user input. */
function db_column_exists(PDO $pdo, string $table, string $column): bool
{
    return (bool) $pdo->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch();
}

/**
 * Create the tables, seed the menu once and apply every additive migration.
 * Safe to run repeatedly: each step checks schema_migrations (and the live columns) first,
 * and no step deletes orders, prices or menu items.
 */
function db_migrate(PDO $pdo, array $seed): void
{
    // DDL is deliberately outside the seed transaction (MySQL implicitly commits DDL).
    $pdo->exec(file_get_contents(__DIR__ . '/../database/schema.sql'));
    db_migrate_seed_menu($pdo, $seed);

    // 2. Payment preference. Existing orders keep an unknown (NULL) preference.
    if (!db_migration_applied($pdo, 2)) {
        if (!db_column_exists($pdo, 'orders', 'payment_method')) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN payment_method VARCHAR(16) NULL AFTER fulfilment');
        }
        db_record_migration($pdo, 2);
    }

    // 3. Sold-out and homepage-favorite controls.
    if (!db_migration_applied($pdo, 3)) {
        $columns = [
            'is_sold_out'   => 'TINYINT(1) NOT NULL DEFAULT 0',
            'is_featured'   => 'TINYINT(1) NOT NULL DEFAULT 0',
            'featured_rank' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ];
        foreach ($columns as $column => $definition) {
            if (!db_column_exists($pdo, 'menu_items', $column)) $pdo->exec("ALTER TABLE menu_items ADD COLUMN $column $definition");
        }
        // Preserve the customer's existing homepage favorites on first upgrade.
        $favorites = ['caramel-macchiato', 'iced-latte', 'spanish-latte', 'chocolate-milkshake', 'matcha-latte', 'strawberry-milkshake', 'ube-milkshake', 'cookies-cream'];
        $mark = $pdo->prepare('UPDATE menu_items SET is_featured=1,featured_rank=? WHERE id=? AND deleted_at IS NULL');
        foreach ($favorites as $rank => $id) $mark->execute([$rank + 1, $id]);
        db_record_migration($pdo, 3);
    }

    // 4. Online payments. Existing orders keep "pay at pickup".
    if (!db_migration_applied($pdo, 4)) {
        $columns = [
            'payment_status'       => "VARCHAR(20) NOT NULL DEFAULT 'pay_at_pickup' AFTER payment_method",
            'payment_provider'     => 'VARCHAR(16) NULL AFTER payment_status',
            'payment_checkout_id'  => 'VARCHAR(64) NULL UNIQUE AFTER payment_provider',
            'payment_checkout_url' => 'VARCHAR(500) NULL AFTER payment_checkout_id',
            'payment_reference'    => 'VARCHAR(64) NULL AFTER payment_checkout_url',
            'paid_at'              => 'DATETIME NULL AFTER payment_reference',
        ];
        foreach ($columns as $column => $definition) {
            if (!db_column_exists($pdo, 'orders', $column)) $pdo->exec("ALTER TABLE orders ADD COLUMN $column $definition");
        }
        db_record_migration($pdo, 4);
    }

    // 5. Provider-neutral payment columns (an early version of migration 4 used PayMongo-specific names).
    if (!db_migration_applied($pdo, 5)) {
        $renames = [
            'paymongo_checkout_id'  => 'payment_checkout_id VARCHAR(64) NULL',
            'paymongo_checkout_url' => 'payment_checkout_url VARCHAR(500) NULL',
            'paymongo_payment_id'   => 'payment_reference VARCHAR(64) NULL',
        ];
        foreach ($renames as $old => $definition) {
            if (db_column_exists($pdo, 'orders', $old)) $pdo->exec("ALTER TABLE orders CHANGE COLUMN $old $definition");
        }
        if (!db_column_exists($pdo, 'orders', 'payment_provider')) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN payment_provider VARCHAR(16) NULL AFTER payment_status');
            $pdo->exec("UPDATE orders SET payment_provider='paymongo' WHERE payment_checkout_id IS NOT NULL");
        }
        db_record_migration($pdo, 5);
    }

    // 6. Anonymous per-device key (hashed IP) for the public order rate limit.
    if (!db_migration_applied($pdo, 6)) {
        if (!db_column_exists($pdo, 'orders', 'client_hash')) {
            $pdo->exec('ALTER TABLE orders ADD COLUMN client_hash CHAR(64) NULL AFTER paid_at');
        }
        if (!$pdo->query("SHOW INDEX FROM orders WHERE Key_name='orders_client'")->fetch()) {
            $pdo->exec('CREATE INDEX orders_client ON orders (client_hash, created_at)');
        }
        db_record_migration($pdo, 6);
    }
}

/** 1. Initial categories and menu, inserted once inside a locked transaction. */
function db_migrate_seed_menu(PDO $pdo, array $seed): void
{
    $pdo->beginTransaction();
    try {
        $exists = $pdo->query('SELECT version FROM schema_migrations WHERE version = 1 FOR UPDATE')->fetchColumn();
        if (!$exists) {
            $category = $pdo->prepare('INSERT IGNORE INTO menu_categories (name, sort_order) VALUES (?, ?)');
            foreach (['Coffee', 'Milkshake', 'Latte', 'Macchiato', 'Specialty', 'Pastries'] as $i => $name) {
                $category->execute([$name, $i]);
            }
            $insert = $pdo->prepare('INSERT IGNORE INTO menu_items (id, name, category, price, image, non_coffee, description) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($seed as $p) {
                $insert->execute([$p['id'], $p['name'], $p['category'], $p['price'], strtok($p['image'], '?'), (int) $p['nonCoffee'], $p['description']]);
            }
            $pdo->exec('INSERT INTO schema_migrations (version) VALUES (1)');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
