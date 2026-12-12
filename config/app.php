<?php
declare(strict_types=1);

define('APP_NAME', 'HUNARR');
define('APP_TAGLINE', 'Bring the hunar. Lock the milestone. Unlock the cash.');
define('APP_ENV', 'demo');
define('APP_TIMEZONE', 'UTC');
define('APP_ROOT', dirname(__DIR__));
define('STORAGE_PRIVATE_DIR', APP_ROOT . '/storage/private');
define('MAX_UPLOAD_BYTES', 10 * 1024 * 1024);

define('ALLOWED_UPLOAD_MIMES', [
    'application/pdf',
    'image/png',
    'image/jpeg',
    'image/webp',
    'application/zip',
    'text/plain',
    'text/csv',
]);

(static function (): void {
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $baseUrl = '';

    foreach (['/public/', '/actions/'] as $segment) {
        $pos = strpos($scriptName, $segment);
        if ($pos !== false) {
            $baseUrl = substr($scriptName, 0, $pos);
            break;
        }
    }

    if ($baseUrl === '' && $scriptName !== '') {
        $dir = rtrim(dirname($scriptName), '/');
        if ($dir !== '' && $dir !== '.') {
            $baseUrl = $dir;
        }
    }

    define('APP_BASE_URL', rtrim($baseUrl, '/'));
    define('PUBLIC_URL', APP_BASE_URL . '/public');
    define('ACTIONS_URL', APP_BASE_URL . '/actions');
})();
