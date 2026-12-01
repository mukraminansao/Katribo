<?php
/**
 * Builds the upload package for shared PHP hosting (e.g. InfinityFree) in deploy/infinityfree/:
 *   htdocs/                 upload the CONTENTS of this folder into the host's htdocs folder
 *   katribo-database.sql   import once with phpMyAdmin (menu only; no orders, no accounts)
 *
 * Never included: .restoration backups, tests, React source, legacy PHP pages, reference images.
 * Included in htdocs/admin/private/ (Apache-denied): your admin login file and payment settings,
 * plus a database settings file to fill in on the host.
 * Run: C:\xampp\php\php.exe tools/build-deploy.php   (rebuild the React site first: npm run build:server)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$out = $root . '/deploy/infinityfree';
$web = $out . '/htdocs';

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
function copy_tree(string $from, string $to, array $skip = []): void
{
    if (!is_dir($from)) throw new RuntimeException("Missing $from");
    @mkdir($to, 0755, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
        foreach ($skip as $pattern) if (fnmatch($pattern, $rel)) continue 2;
        $dest = $to . '/' . $rel;
        $f->isDir() ? @mkdir($dest, 0755, true) : copy($f->getPathname(), $dest);
    }
}
function put(string $path, string $content): void { @mkdir(dirname($path), 0755, true); file_put_contents($path, $content); }

if (!is_file($root . '/katribo-react/dist/index.html')) throw new RuntimeException('Build the React site first (npm run build:server).');
rrmdir($out);
mkdir($web, 0755, true);
put($root . '/deploy/.htaccess', "Require all denied\n"); // never serve the package from local Apache

// 1. Customer website (built React app) at the site root.
copy_tree($root . '/katribo-react/dist', $web);
// 2. PHP API, shared code, admin and product photos.
copy_tree($root . '/api', $web . '/api');
copy_tree($root . '/includes', $web . '/includes');
copy_tree($root . '/admin', $web . '/admin', ['private/*', 'README.md']);
copy_tree($root . '/assets/fonts', $web . '/assets/fonts');
copy_tree($root . '/assets/img/drinks', $web . '/assets/img/drinks');
copy_tree($root . '/assets/img/uploads', $web . '/assets/img/uploads');
put($web . '/includes/.htaccess', "Require all denied\n");

// 3. Private settings (blocked from the web).
put($web . '/admin/private/.htaccess', "Require all denied\n");
put($web . '/admin/private/auth-lock.php', '');
if (is_file($root . '/admin/private/auth-state.php')) copy($root . '/admin/private/auth-state.php', $web . '/admin/private/auth-state.php');
$payments = is_file($root . '/admin/private/payments.php') ? file_get_contents($root . '/admin/private/payments.php') : file_get_contents($root . '/admin/private/payments.php.example');
$liveUrl = rtrim(getenv('KATRIBO_LIVE_URL') ?: 'https://CHANGE-ME.infinityfreeapp.com', '/') . '/';
if (!preg_match('#^https://[a-z0-9.-]+/$#D', $liveUrl)) throw new RuntimeException('KATRIBO_LIVE_URL must look like https://name.infinityfreeapp.com');
$payments = preg_replace("/('site_url'\\s*=>\\s*)'[^']*'/", "\${1}'" . $liveUrl . "'", $payments, 1);
$payments = preg_replace("/('allow_live'\\s*=>\\s*)true/", '$1false', $payments, 1); // the package never enables real money
put($web . '/admin/private/payments.php', $payments);
put($web . '/admin/private/database.php', <<<'PHP'
<?php
/**
 * Database login for the live site. Copy the values from InfinityFree:
 * Control Panel → MySQL Databases (host looks like sqlXXX.infinityfree.com, user/name start with if0_).
 * The password is your hosting account password (Control Panel → Account → Show password).
 */
return [
    'host' => 'CHANGE-ME.infinityfree.com',
    'port' => '3306',
    'name' => 'if0_CHANGE-ME_katribo',
    'user' => 'if0_CHANGE-ME',
    'password' => 'CHANGE-ME',
];
PHP);

// 4. Web server rules: React routes, API routes, photos, and blocked folders.
put($web . '/.htaccess', <<<'HTACCESS'
Options -Indexes
DirectoryIndex index.html index.php
RewriteEngine On

# Never serve internal code, private settings or admin internals directly.
RewriteRule ^(includes|admin/private|admin/includes|admin/views)(/|$) - [F,L]
RewriteRule (^|/)\. - [F,L]

# Website API (the React site calls these addresses).
RewriteRule ^api/catalogue$ api/public-catalogue.php [L,QSA]
RewriteRule ^api/place-order$ api/place-order.php [L,QSA]
RewriteRule ^api/payment-status$ api/payment-status.php [L,QSA]

# Product photos used by the menu.
RewriteRule ^media/(assets/img/drinks/[a-z0-9-]+\.jpg|assets/img/uploads/menu-[a-f0-9]{32}\.jpg|admin/assets/hero-katribo\.jpg)$ $1 [L]

# Everything else is a page of the React site.
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.html [L]
HTACCESS);

// 5. Database file: table structure + menu only (no orders, no customer data).
$dump = 'C:/xampp/mysql/bin/mysqldump.exe';
$db = getenv('KATRIBO_DB_NAME') ?: 'katribo';
$common = '--user=root --skip-add-drop-table --skip-add-locks --skip-comments --skip-triggers --no-tablespaces --default-character-set=utf8mb4';
$structure = shell_exec("\"$dump\" $common --no-data $db");
$data = shell_exec("\"$dump\" $common --no-create-info --skip-extended-insert $db menu_categories menu_items schema_migrations");
if (!$structure || !$data || !str_contains($structure, 'CREATE TABLE `orders`') || !str_contains($data, 'INSERT INTO `menu_items`')) throw new RuntimeException('Database export failed. Is MySQL running?');
$sql = "-- KATRIBO database for the live site: structure + menu. Import ONCE into an empty database.\n"
    . "-- Contains no orders, customers or admin accounts.\nSET FOREIGN_KEY_CHECKS=0;\n" . $structure . "\n" . $data . "\nSET FOREIGN_KEY_CHECKS=1;\n";
// MariaDB-only lines that MySQL 8 rejects, and DEFINER clauses that shared hosts reject.
$sql = preg_replace('#^/\*M?!999999\\\\?- enable the sandbox mode \*/\R#m', '', $sql);
$sql = preg_replace('/DEFINER=`[^`]+`@`[^`]+`/', '', $sql);
$sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
put($out . '/katribo-database.sql', $sql);

// 5b. One-time setup link (admin/install.php) for hosts where phpMyAdmin is unavailable.
$installToken = bin2hex(random_bytes(20));
put($web . '/admin/private/install-token.php', "<?php return '$installToken';
");
copy($out . '/katribo-database.sql', $web . '/admin/private/katribo-database.sql');
put($out . '/INSTALL-LINK.txt', "Open this ONCE after uploading and filling in admin/private/database.php (keep it private):
https://YOUR-SITE/admin/install.php?token=$installToken
");

// 6. One zip of the htdocs contents (hidden .htaccess files included) for the host's File Manager "extract".
$zipPath = $out . '/katribo-htdocs.zip';
if (class_exists('ZipArchive')) {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create zip.');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $f) {
        $zip->addFile($f->getPathname(), str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($web) + 1)));
    }
    $zip->close();
} else {
    // XAMPP ships with the zip extension disabled; Windows' bsdtar writes standard zips with forward slashes.
    $entries = array_map('escapeshellarg', array_diff(scandir($web), ['.', '..']));
    $tar = getenv('SystemRoot') . '\\System32\\tar.exe';
    exec('"' . $tar . '" -a -cf ' . escapeshellarg($zipPath) . ' -C ' . escapeshellarg($web) . ' ' . implode(' ', $entries) . ' 2>&1', $tarOut, $code);
    if ($code !== 0 || !is_file($zipPath)) throw new RuntimeException('Could not create zip: ' . implode(' ', $tarOut));
}

// 7. Report.
$files = 0; $bytes = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $f) { $files++; $bytes += $f->getSize(); }
printf("Package ready: %s\n  htdocs: %d files, %.1f MB\n  database: %s (%.0f KB)\n", str_replace('\\', '/', $out), $files, $bytes / 1048576, 'katribo-database.sql', filesize($out . '/katribo-database.sql') / 1024);
foreach (['.restoration', 'tools', 'katribo-react', 'database', 'assets/img/reference'] as $never) if (file_exists($web . '/' . $never)) throw new RuntimeException("Package must not contain $never");
