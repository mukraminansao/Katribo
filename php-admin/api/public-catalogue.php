<?php
declare(strict_types=1);
/** Menu feed for the static (Apache-only) deployment: /api/catalogue is rewritten here by .htaccess. */
const KATRIBO_STATIC_SITE = true;
require __DIR__ . '/catalogue.php';
