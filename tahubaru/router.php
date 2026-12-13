<?php
// Router untuk server PHP -S: tidak membuka konfigurasi/database/source backup ke publik.
$path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
$root = realpath(__DIR__);
$full = realpath(__DIR__ . $path);
if (preg_match('~(?:^|/)\.|(?:^|/)(?:storage|\.git)(?:/|$)|\.(?:sqlite|sqlite3|bak|bak_fix|sql|env|ini|log|docx)$~i', $path)
    || preg_match('~/(?:bootstrap|setup|migrate_sqlite_to_mysql|verify_mysql|tests|tests_midtrans|midtrans|midtrans-config(?:\.example)?|db-config(?:\.example)?|router)\.php$~i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
if ($path !== '/' && $full && is_file($full) && str_starts_with($full, $root . DIRECTORY_SEPARATOR)) {
    if (preg_match('~\.php$~i', $path) && !preg_match('~/(?:index|midtrans-notification)\.php$~i', $path)) {
        http_response_code(403);
        exit('Forbidden');
    }
    return false;
}
require __DIR__ . '/index.php';
