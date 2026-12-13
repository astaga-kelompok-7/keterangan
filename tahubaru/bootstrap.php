<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}
date_default_timezone_set('Asia/Jakarta');
const BASE = __DIR__;
const DISTRICTS = ['Bangkalan','Arosbaya','Blega','Burneh','Galis','Geger','Kamal','Klampis','Kokop','Konang','Kwanyar','Labang','Modung','Sepulu','Socah','Tanah Merah','Tanjung Bumi','Tragah'];

function dbConfig(): array {
    $default = [
        'host' => '127.0.0.1',
        'port' => 3306,
        'dbname' => 'tahu_kriuk',
        'user' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
    ];
    $cfgFile = BASE . '/db-config.php';
    if (is_file($cfgFile)) {
        $custom = require $cfgFile;
        if (is_array($custom)) {
            return array_merge($default, $custom);
        }
    }
    return $default;
}

function db(): PDO {
    static $db;
    if ($db) return $db;
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('Aktifkan ekstensi pdo_mysql di php.ini.');
    }
    $c = dbConfig();
    $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['dbname']};charset={$c['charset']}";
    $db = new PDO($dsn, $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$c['charset']} COLLATE {$c['charset']}_unicode_ci"
    ]);
    return $db;
}

function q(string $sql, array $params = []): PDOStatement {
    $s = db()->prepare($sql);
    $s->execute($params);
    return $s;
}

function one(string $sql, array $p = []): ?array {
    $v = q($sql, $p)->fetch();
    return $v ?: null;
}

function all(string $sql, array $p = []): array {
    return q($sql, $p)->fetchAll();
}

function e(mixed $x): string {
    return htmlspecialchars((string)$x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $route = '', array $args = []): string {
    return 'index.php?' . http_build_query(array_merge(['page' => $route ?: 'home'], $args));
}

function go(string $route = 'home', array $args = []): never {
    header('Location: ' . url($route, $args));
    exit;
}

function money(int|float $n): string {
    return 'Rp ' . number_format($n, 0, ',', '.');
}

function csrf(): string {
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function token(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
}

function flash(string $msg, string $type = 'ok'): void {
    $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
}

function user(): ?array {
    return isset($_SESSION['uid']) ? one('SELECT id,name,email,role FROM users WHERE id=?', [(int)$_SESSION['uid']]) : null;
}

function requireLogin(?string $role = null): array {
    $u = user();
    if (!$u) {
        flash('Silakan masuk ke akun terlebih dahulu.', 'err');
        go('login');
    }
    if ($role && $u['role'] !== $role) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    return $u;
}

function postOnly(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Permintaan tidak valid (CSRF).');
    }
}

function discountPrice(array $p): int {
    $price = max(0, (int)$p['price']);
    $discount = max(0, min(100, (int)$p['discount']));
    return (int)round($price * (100 - $discount) / 100);
}

function cart(): array {
    $c = $_SESSION['cart'] ?? [];
    if (!is_array($c)) $c = [];
    $rows = [];
    $cleanCart = [];
    foreach ($c as $id => $qty) {
        if (!is_numeric($id) || (int)$id < 1 || (int)$qty < 1) continue;
        $p = one('SELECT * FROM products WHERE id=? AND active=1', [(int)$id]);
        if (!$p || (int)$p['stock'] <= 0) continue;
        $p['qty'] = min((int)$qty, (int)$p['stock']);
        $cleanCart[(int)$p['id']] = $p['qty'];
        $rows[] = $p;
    }
    $_SESSION['cart'] = $cleanCart;
    return $rows;
}

function cartTotals(array $rows): array {
    $gross = 0;
    $net = 0;
    foreach ($rows as $r) {
        $gross += $r['price'] * $r['qty'];
        $net += discountPrice($r) * $r['qty'];
    }
    return [$gross, $gross - $net, $net];
}

function isFreeShipping(string $district, string $village): bool {
    return strcasecmp(trim($district), 'Kamal') === 0
        && (bool)preg_match('/^(?:(?:desa|ds\.|kelurahan|kel\.)\s+)?telang$/ui', trim($village));
}

function shipping(string $district, string $village): int {
    if (isFreeShipping($district, $village)) return 0;
    return 8000;
}

function setting(string $key, string $default = ''): string {
    $v = one('SELECT `value` FROM settings WHERE `key`=?', [$key]);
    return $v['value'] ?? $default;
}

function setSetting(string $key, string $value): void {
    q('INSERT INTO settings(`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)', [$key, $value]);
}

function validDate(string $date): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    return checkdate($m, $d, $y);
}

function preorderMinDays(): int {
    return max(0, (int)setting('preorder_min_days', '1'));
}

function preorderMinDate(): string {
    $days = preorderMinDays();
    return date('Y-m-d', strtotime("+$days day"));
}

function preorderMaxDate(): string {
    return date('Y-m-d', strtotime('+30 days'));
}

function saveUpload(string $field, bool $required = false): ?string {
    if (empty($_FILES[$field]['name'])) {
        if ($required) throw new RuntimeException('File wajib diunggah.');
        return null;
    }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 3 * 1024 * 1024) {
        throw new RuntimeException('Ukuran berkas maksimal 3MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) throw new RuntimeException('Hanya JPG, PNG, WEBP yang diizinkan.');
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], BASE . '/uploads/' . $name)) {
        throw new RuntimeException('Gagal menyimpan gambar.');
    }
    return 'uploads/' . $name;
}

/**
 * Otorisasi status kurir di sisi SERVER; jangan mengandalkan tombol disabled.
 * COD untuk pesanan lama yang terlanjur "delivered" tapi masih belum dibayar
 * tetap dapat direkonsiliasi, TANPA otomatis menganggap uang sudah diterima.
 */
function assertCourierAction(array $order, string $decision): void {
    $delivery = (string)$order['delivery_status'];
    $payment = (string)$order['payment_status'];
    $method = (string)$order['payment_method'];
    if ($delivery === 'cancelled') {
        throw new RuntimeException('Pesanan dibatalkan tidak dapat diperbarui.');
    }
    if ($decision === 'cod_paid') {
        if ($method !== 'cod' || $payment !== 'cod_pending') {
            throw new RuntimeException('Hanya berlaku bagi COD yang benar-benar belum dibayar.');
        }
        return;
    }
    if ($delivery === 'delivered') throw new RuntimeException('Pesanan sudah selesai.');
    $next = ['pending'=>'processing', 'processing'=>'shipping', 'shipping'=>'delivered'];
    if (($next[$delivery] ?? null) !== $decision) {
        throw new RuntimeException('Urutan status pengiriman tidak valid.');
    }
    if (in_array($method, ['qris', 'midtrans'], true) && $payment !== 'paid') {
        throw new RuntimeException('Pembayaran online harus terverifikasi lunas sebelum diproses atau dikirim.');
    }
    if ($decision === 'delivered' && $payment !== 'paid') {
        throw new RuntimeException('Pesanan tidak bisa dinyatakan diterima sebelum pembayaran COD dikonfirmasi lunas.');
    }
}

function orderLines(int $id): array {
    return all('SELECT * FROM order_items WHERE order_id=?', [$id]);
}

function badge(string $status): string {
    $map = [
        'pending_qris' => 'Menunggu bukti QRIS',
        'waiting_verification' => 'Verifikasi QRIS',
        'pending_midtrans' => 'Menunggu pembayaran Midtrans',
        'failed_midtrans' => 'Pembayaran Midtrans gagal/kedaluwarsa',
        'refunded_midtrans' => 'Pembayaran Midtrans dikembalikan',
        'partial_refund_midtrans' => 'Pengembalian sebagian (cek admin)',
        'paid' => 'Lunas',
        'cod_pending' => 'COD belum dibayar',
        'processing' => 'Diproses',
        'shipping' => 'Sedang dikirim',
        'delivered' => 'Terkirim',
        'cancelled' => 'Dibatalkan'
    ];
    return $map[$status] ?? ucwords(str_replace('_', ' ', $status));
}

function init(): void {
    // Jalankan setiap DDL sendiri: PDO MySQL menonaktifkan multi-statements demi keamanan.
    $schema = <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    google_id VARCHAR(255) NULL UNIQUE,
    role VARCHAR(50) NOT NULL DEFAULT 'buyer',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    price INT NOT NULL,
    stock INT NOT NULL,
    discount INT NOT NULL DEFAULT 0,
    image VARCHAR(255) NOT NULL DEFAULT '',
    bestseller TINYINT(1) NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    customer_name VARCHAR(255) NOT NULL,
    phone VARCHAR(50) NOT NULL,
    address TEXT NOT NULL,
    district VARCHAR(100) NOT NULL,
    village VARCHAR(100) NOT NULL,
    latitude DECIMAL(10, 7) NULL,
    longitude DECIMAL(10, 7) NULL,
    note TEXT NOT NULL,
    payment_method VARCHAR(50) NOT NULL,
    payment_status VARCHAR(50) NOT NULL,
    midtrans_order_id VARCHAR(50) NULL UNIQUE,
    midtrans_snap_token VARCHAR(255) NULL,
    midtrans_status VARCHAR(50) NULL,
    midtrans_payment_type VARCHAR(50) NULL,
    midtrans_transaction_id VARCHAR(100) NULL,
    midtrans_updated_at DATETIME NULL,
    paid_at DATETIME NULL,
    delivery_status VARCHAR(50) NOT NULL DEFAULT 'pending',
    cod_paid_at DATETIME NULL,
    cod_paid_by INT NULL,
    proof_image VARCHAR(255) NULL,
    subtotal INT NOT NULL,
    discount_total INT NOT NULL,
    shipping_fee INT NOT NULL,
    total INT NOT NULL,
    preorder_date DATE NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    product_id INT NULL,
    name VARCHAR(255) NOT NULL,
    unit_price INT NOT NULL,
    discount_percent INT NOT NULL DEFAULT 0,
    qty INT NOT NULL,
    line_total INT NOT NULL,
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reviews (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    user_id INT NOT NULL,
    order_id INT NOT NULL,
    rating INT NOT NULL,
    comment TEXT NOT NULL,
    reply TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_review (order_id, product_id, user_id),
    CONSTRAINT fk_reviews_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_reviews_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    `key` VARCHAR(100) NOT NULL PRIMARY KEY,
    `value` TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cash_flows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type ENUM('income', 'expense') NOT NULL,
    date DATE NOT NULL,
    amount INT NOT NULL,
    category VARCHAR(100) NOT NULL,
    note TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;
    foreach (preg_split('/;\s*\n/', trim($schema)) as $statement) {
        if (trim($statement) !== '') db()->exec(trim($statement));
    }

    // Kolom tambahan untuk MySQL yang sudah memiliki tabel orders versi lama.
    $columns = all('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', ['orders']);
    $names = array_column($columns, 'COLUMN_NAME');
    if (!in_array('paid_at', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN paid_at DATETIME NULL');
    if (!in_array('cod_paid_at', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN cod_paid_at DATETIME NULL');
    if (!in_array('cod_paid_by', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN cod_paid_by INT NULL');
    // Migrasi tambahan yang aman: hanya menambah kolom, tanpa menghapus data lama.
    if (!in_array('midtrans_order_id', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_order_id VARCHAR(50) NULL UNIQUE');
    if (!in_array('midtrans_snap_token', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_snap_token VARCHAR(255) NULL');
    if (!in_array('midtrans_status', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_status VARCHAR(50) NULL');
    if (!in_array('midtrans_payment_type', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_payment_type VARCHAR(50) NULL');
    if (!in_array('midtrans_transaction_id', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_transaction_id VARCHAR(100) NULL');
    if (!in_array('midtrans_updated_at', $names, true)) db()->exec('ALTER TABLE orders ADD COLUMN midtrans_updated_at DATETIME NULL');

    // Data produk sebenarnya dipindahkan dari SQLite lewat migrate_sqlite_to_mysql.php,
    // atau ditambahkan admin. Jangan otomatis menciptakan harga dan stok fiktif.
    q('INSERT IGNORE INTO settings(`key`,`value`) VALUES (?,?)', ['qris_image', '']);
    q('INSERT IGNORE INTO settings(`key`,`value`) VALUES (?,?)', ['preorder_min_days', '1']);
    q('INSERT IGNORE INTO settings(`key`,`value`) VALUES (?,?)', ['offline_location_name', '']);
    q('INSERT IGNORE INTO settings(`key`,`value`) VALUES (?,?)', ['offline_location_address', '']);
    q('INSERT IGNORE INTO settings(`key`,`value`) VALUES (?,?)', ['offline_location_notes', '']);
}

function bestsellerProductIds(): array {
    $rows = all("
        SELECT oi.product_id, SUM(oi.qty) AS total_sold
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        WHERE o.payment_status = 'paid' AND o.delivery_status != 'cancelled'
        GROUP BY oi.product_id
        HAVING total_sold > 0
        ORDER BY total_sold DESC, oi.product_id ASC
        LIMIT 3
    ");
    return array_map('intval', array_column($rows, 'product_id'));
}

init();
