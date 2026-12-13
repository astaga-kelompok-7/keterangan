<?php
declare(strict_types=1);
// Pemindahan sekali jalan dari database SQLite asli ke MySQL; tidak membuat/mengubah data bisnis.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Migrasi hanya boleh dijalankan melalui terminal.');
}
require_once __DIR__ . '/bootstrap.php';

$source = __DIR__ . '/storage/tahu_kriuk.sqlite';
if (!is_file($source)) {
    fwrite(STDERR, "Database sumber SQLite tidak ditemukan: $source\n");
    exit(1);
}
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "Aktifkan pdo_sqlite untuk mengimpor file SQLite lama. Aplikasi tetap memakai pdo_mysql.\n");
    exit(1);
}

try {
    $sqlite = new PDO('sqlite:' . $source, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $mysql = db();
    $tables = ['users', 'products', 'orders', 'order_items', 'reviews', 'cash_flows'];
    $existingSqlite = array_column($sqlite->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(), 'name');
    $present = array_values(array_intersect($tables, $existingSqlite));
    if (!in_array('users', $present, true) || !in_array('products', $present, true)) {
        throw new RuntimeException('SQLite sumber tidak memiliki tabel users/products yang diperlukan.');
    }

    // Jalankan hanya jika MySQL belum berisi data bisnis, agar akun, harga, dan pesanan tidak tertimpa.
    $already = one('SELECT `value` FROM settings WHERE `key`=?', ['sqlite_import_completed_v1']);
    if ($already) {
        echo "Migrasi sebelumnya sudah tercatat. Tidak ada data yang diubah.\n";
        exit(0);
    }
    foreach ($tables as $table) {
        $n = (int)$mysql->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        if ($n !== 0) {
            throw new RuntimeException("Tabel MySQL `$table` sudah berisi $n baris. Migrasi dihentikan untuk melindungi data; lakukan backup dan rekonsiliasi manual.");
        }
    }

    $counts = [];
    $mysql->beginTransaction();
    try {
        foreach ($tables as $table) {
            if (!in_array($table, $present, true)) {
                $counts[$table] = 0;
                continue;
            }
            // Ambil kolom asli SQLite yang juga dikenal oleh target MySQL.
            $sourceColumns = array_column($sqlite->query("PRAGMA table_info(\"$table\")")->fetchAll(), 'name');
            $targetColumns = array_column(all(
                'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION',
                [$table]
            ), 'COLUMN_NAME');
            $cols = array_values(array_intersect($sourceColumns, $targetColumns));
            if (!$cols) throw new RuntimeException("Tabel `$table` tidak memiliki kolom yang cocok.");
            $columnNames = implode(',', array_map(fn($v) => '`' . $v . '`', $cols));
            $params = implode(',', array_fill(0, count($cols), '?'));
            $stmt = $mysql->prepare("INSERT INTO `$table` ($columnNames) VALUES ($params)");
            $read = $sqlite->query("SELECT * FROM \"$table\" ORDER BY id ASC");
            $counts[$table] = 0;
            while ($row = $read->fetch()) {
                $stmt->execute(array_map(fn($v) => $row[$v], $cols));
                $counts[$table]++;
            }
            $actualSource = (int)$sqlite->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn();
            if ($counts[$table] !== $actualSource) throw new RuntimeException("Jumlah baris `$table` tidak cocok.");
        }

        if (in_array('settings', $existingSqlite, true)) {
            $records = $sqlite->query('SELECT `key`, `value` FROM settings')->fetchAll();
            $stmt = $mysql->prepare('INSERT INTO settings(`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
            foreach ($records as $record) {
                $stmt->execute([$record['key'], $record['value']]);
            }
            $counts['settings'] = count($records);
        }
        q('INSERT INTO settings(`key`,`value`) VALUES (?,?)', ['sqlite_import_completed_v1', date('c')]);
        foreach ($tables as $table) {
            $target = (int)$mysql->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
            if ($target !== $counts[$table]) throw new RuntimeException("Verifikasi jumlah MySQL `$table` gagal.");
        }
        $mysql->commit();
    } catch (Throwable $err) {
        if ($mysql->inTransaction()) $mysql->rollBack();
        throw $err;
    }

    echo "Migrasi SQLite → MySQL berhasil. Jumlah record tersalin:\n";
    foreach ($counts as $table => $n) echo "  - $table: $n\n";
    echo "Semua ID dan data asli dipertahankan. File SQLite lama TIDAK dihapus.\n";
} catch (Throwable $err) {
    fwrite(STDERR, "Migrasi gagal: " . $err->getMessage() . "\n");
    exit(1);
}
