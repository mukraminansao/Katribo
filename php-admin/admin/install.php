<?php
/**
 * One-time database setup for shared hosts where phpMyAdmin is unavailable.
 * Works only when admin/private/install-token.php exists (created by tools/build-deploy.php),
 * the ?token= matches it, and the database has no KATRIBO tables yet. It then imports
 * admin/private/katribo-database.sql (structure + menu, no orders) and deletes the token,
 * so it can never run again or overwrite live orders.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$tokenFile = __DIR__ . '/private/install-token.php';
$sqlFile = __DIR__ . '/private/katribo-database.sql';
$page = static function (int $status, string $title, string $message): never {
    http_response_code($status);
    echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . '</title>'
        . '<body style="font-family:system-ui,sans-serif;max-width:560px;margin:48px auto;padding:0 16px;line-height:1.5">'
        . '<h1 style="font-size:22px">' . e($title) . '</h1><p>' . $message . '</p></body>';
    exit;
};
if (!is_file($tokenFile)) $page(404, 'Not found', 'Setup is already complete.');
$expected = (string) (require $tokenFile);
$given = (string) ($_GET['token'] ?? '');
if (strlen($expected) < 32 || !hash_equals($expected, $given)) $page(403, 'Not allowed', 'This setup link is not valid.');
if (!is_file($sqlFile)) $page(500, 'Setup file missing', 'Upload admin/private/katribo-database.sql and try again.');
try {
    $pdo = db_connect();
} catch (Throwable $error) {
    $page(500, 'Cannot reach the database', 'Check the host, name, user and password in <code>admin/private/database.php</code>, then reload this page.<br><small>' . e(get_class($error)) . '</small>');
}
if ($pdo->query("SHOW TABLES LIKE 'orders'")->fetch()) {
    @unlink($tokenFile);
    $page(409, 'Already set up', 'The database already has KATRIBO tables, so nothing was changed. This setup link is now disabled.');
}
// The SQL file ends every statement with ";" at the end of a line (mysqldump format).
$statements = preg_split('/;\s*\R/', (string) file_get_contents($sqlFile));
$count = 0;
try {
    foreach ($statements as $statement) {
        $statement = trim(preg_replace('/^--.*$/m', '', $statement));
        if ($statement === '') continue;
        $pdo->exec($statement);
        $count++;
    }
} catch (Throwable $error) {
    $page(500, 'Setup stopped', 'The database import failed after ' . $count . ' steps: <code>' . e($error->getMessage()) . '</code>. Empty the database and reload this page.');
}
$items = (int) $pdo->query('SELECT COUNT(*) FROM menu_items')->fetchColumn();
@unlink($tokenFile);
@unlink($sqlFile);
$page(200, 'KATRIBO is set up', "Created the tables and loaded <b>$items</b> menu items. This link is now disabled. <a href=\"../\">Open the website</a> · <a href=\"./\">Open the admin</a>");
