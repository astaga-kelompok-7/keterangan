<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Hanya terminal.'); }
try {
    require_once __DIR__ . '/bootstrap.php';
    echo "=== PEMERIKSAAN MYSQL TAHU KRIUK ===\n";
    echo "Database: " . db()->query('SELECT DATABASE()')->fetchColumn() . "\n";
    echo "Versi MySQL/MariaDB: " . db()->query('SELECT VERSION()')->fetchColumn() . "\n";
    foreach (['users','products','orders','order_items','reviews','settings','cash_flows'] as $table) {
        echo str_pad($table, 14) . ': ' . (int)db()->query("SELECT COUNT(*) FROM `$table`")->fetchColumn() . " baris\n";
    }
    $schema = all('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', ['orders']);
    $names = array_column($schema, 'COLUMN_NAME');
    foreach (['paid_at', 'cod_paid_at', 'cod_paid_by'] as $col) {
        if (!in_array($col, $names, true)) throw new RuntimeException("Kolom orders.$col belum ada.");
    }
    $badProducts = (int)one('SELECT COUNT(*) n FROM products WHERE price < 0 OR stock < 0 OR discount < 0 OR discount > 100')['n'];
    if ($badProducts > 0) throw new RuntimeException("Ada $badProducts produk dengan angka harga/stok/diskon tidak valid.");
    $badTotals = (int)one('SELECT COUNT(*) n FROM orders WHERE total != subtotal - discount_total + shipping_fee')['n'];
    if ($badTotals > 0) throw new RuntimeException("Ada $badTotals order dengan total berbeda dari subtotal - diskon + ongkir.");
    $badItems = (int)one('SELECT COUNT(*) n FROM order_items WHERE line_total != ROUND(unit_price * (100-discount_percent)/100) * qty')['n'];
    if ($badItems > 0) throw new RuntimeException("Ada $badItems rincian order dengan hitungan diskon berbeda.");
    echo "Perhitungan harga, diskon, stok, dan jumlah order: OK.\n";
    $migrated = one('SELECT `value` FROM settings WHERE `key`=?', ['sqlite_import_completed_v1']);
    echo $migrated ? "Penanda migrasi SQLite: ADA\n" : "Penanda migrasi SQLite: BELUM ADA (wajar jika database sebelumnya sudah MySQL)\n";
    $legacy = (int)one("SELECT COUNT(*) n FROM orders WHERE payment_method='cod' AND payment_status='cod_pending' AND delivery_status='delivered'")['n'];
    if ($legacy) echo "PERLU REKONSILIASI: $legacy pesanan lama sudah terkirim tapi COD belum dikonfirmasi lunas. Tidak diubah otomatis.\n";
    echo "Pemeriksaan koneksi dan struktur MySQL: LULUS.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "GAGAL: " . $e->getMessage() . "\n");
    exit(1);
}
