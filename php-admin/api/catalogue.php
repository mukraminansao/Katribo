<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/catalogue.php';
require_once __DIR__ . '/../includes/products.php';
require_once __DIR__ . '/../includes/payments.php';
/** Mirror of publicImage() in katribo-react/php-backend.mjs. */
function catalogue_public_image(string $image): string
{
    [$path, $query] = array_pad(explode('?', $image, 2), 2, null);
    if (!preg_match('#^(assets/img/drinks/[a-z0-9-]+\.jpg|assets/img/uploads/menu-[a-f0-9]{32}\.jpg|admin/assets/hero-katribo\.jpg)$#D', $path)) throw new RuntimeException('Invalid catalogue image.');
    $name = basename($path);
    if ($name === 'cookies-cream.jpg') $name = 'cookies-cream-milkshake.jpg';
    if (str_starts_with($path, 'assets/img/drinks/') && is_file(__DIR__ . '/../images/drinks/' . $name)) return '/images/drinks/' . $name;
    return '/media/' . $path . ($query !== null ? '?' . $query : '');
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        throw new ShopError(405, 'Method not allowed.');
    }
    $products = array_map(static fn(array $p): array => array_intersect_key($p, array_flip([
        'id', 'name', 'category', 'price', 'image', 'nonCoffee', 'description', 'soldOut', 'featured', 'featuredRank',
    ])), array_values(catalogue_all(db(), true)));
    // Static hosting (no Node bridge): give the React site the same image URLs php-backend.mjs would.
    if (defined('KATRIBO_STATIC_SITE')) $products = array_map(static fn(array $p): array => ['image' => catalogue_public_image($p['image'])] + $p, $products);
    echo json_encode(['ok' => true, 'products' => $products, 'sizes' => SIZES, 'addons' => ADDONS, 'payments' => payment_public_status()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (ShopError $error) {
    http_response_code($error->status);
    echo json_encode(['ok' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('Katribo public catalogue error: ' . get_class($error));
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'The menu is temporarily unavailable. Please try again shortly.']);
}
