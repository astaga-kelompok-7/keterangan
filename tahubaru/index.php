<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/midtrans.php';

function renderOrders(array $orders, bool $admin = false): void {
?>
<div class="table-scroll">
    <table>
        <thead>
            <tr>
                <th>Pesanan</th>
                <th>Pelanggan & Kontak</th>
                <th>PO</th>
                <th>Total Tagihan</th>
                <th>Status Bayar</th>
                <th>Status Kirim</th>
                <th>Bukti / Aksi</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($orders as $o): ?>
                <tr>
                    <td>
                        <b>#TK-<?=str_pad((string)$o['id'], 5, '0', STR_PAD_LEFT)?></b>
                        <small><?=e($o['created_at'])?></small>
                    </td>
                    <td>
                        <b><?=e($o['customer_name'])?></b>
                        <small><?=e($o['district'])?>, <?=e($o['village'])?></small>
                        <small><?=e($o['phone'])?></small>
                    </td>
                    <td><?=e($o['preorder_date'])?></td>
                    <td><b><?=money($o['total'])?></b></td>
                    <td>
                        <span class="status-chip"><?=e(badge($o['payment_status']))?></span>
                        <small><?=e(strtoupper($o['payment_method']))?></small>
                    </td>
                    <td><span class="status-chip blue"><?=e(badge($o['delivery_status']))?></span></td>
                    <td>
                        <?php if ($o['proof_image']): ?>
                            <a href="<?=e($o['proof_image'])?>" target="_blank" style="display:block;margin-bottom:6px">Lihat Bukti QRIS ↗</a>
                        <?php endif; ?>
                        <?php if ($o['payment_status'] === 'waiting_verification'): ?>
                            <form method="post" class="table-actions">
                                <?=token()?>
                                <input type="hidden" name="action" value="admin_verify">
                                <input type="hidden" name="id" value="<?=$o['id']?>">
                                <button name="decision" value="approve">✓ Terima</button>
                                <button name="decision" value="reject" data-confirm="Tolak bukti pembayaran QRIS ini?">✕ Tolak</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$orders): ?>
        <p class="muted" style="padding:15px">Tidak ada pesanan yang sesuai.</p>
    <?php endif; ?>
</div>
<?php
}

$page = (string)($_GET['page'] ?? 'home');
$isMidtransAjax = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['midtrans_start', 'midtrans_refresh'], true);
$me = user();
if (!empty($_SESSION['cart'])) cart(); // indikator jumlah tidak melebihi stok/varian aktif

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        postOnly();
        $action = (string)($_POST['action'] ?? '');

        if ($isMidtransAjax) {
            // Semua operasi AJAX harus milik pembeli yang login dan lolos CSRF.
            $buyer = user();
            if (!$buyer || $buyer['role'] !== 'buyer') throw new RuntimeException('Silakan login sebagai pembeli.');
            $orderId = (int)($_POST['order_id'] ?? 0);
            if ($orderId < 1) throw new RuntimeException('Nomor pesanan tidak valid.');
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            if ($action === 'midtrans_start') {
                $snapToken = midtransStartOrder($orderId, (int)$buyer['id']);
                echo json_encode(['ok' => true, 'token' => $snapToken], JSON_THROW_ON_ERROR);
            } else {
                $state = midtransSyncOrder($orderId, (int)$buyer['id']);
                echo json_encode(['ok' => true, 'payment_status' => $state], JSON_THROW_ON_ERROR);
            }
            exit;
        }

        if ($action === 'register') {
            $name = trim((string)($_POST['name'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $pass = (string)($_POST['password'] ?? '');
            if ((function_exists('mb_strlen') ? mb_strlen($name) : strlen($name)) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) {
                throw new RuntimeException('Nama minimal 2 karakter, email valid, password minimal 8 karakter.');
            }
            if (one('SELECT id FROM users WHERE email=?', [$email])) {
                throw new RuntimeException('Email sudah terdaftar, silakan gunakan email lain atau masuk.');
            }
            q('INSERT INTO users(name,email,password_hash,role) VALUES (?,?,?,?)', [$name, $email, password_hash($pass, PASSWORD_DEFAULT), 'buyer']);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)db()->lastInsertId();
            flash('Akun berhasil dibuat.');
            go();
        }

        if ($action === 'login') {
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $u = one('SELECT * FROM users WHERE email=?', [$email]);
            if (!$u || !$u['password_hash'] || !password_verify((string)($_POST['password'] ?? ''), $u['password_hash'])) {
                throw new RuntimeException('Email atau password salah.');
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            go($u['role'] === 'admin' ? 'admin' : ($u['role'] === 'courier' ? 'courier' : 'home'));
        }

        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            flash('Berhasil keluar.');
            go();
        }

        if ($action === 'cart_add') {
            $p = one('SELECT * FROM products WHERE id=? AND active=1', [(int)($_POST['product_id'] ?? 0)]);
            if (!$p) throw new RuntimeException('Produk tidak ditemukan atau sedang tidak aktif.');
            if ($p['stock'] < 1) throw new RuntimeException('Maaf, stok produk sedang habis.');
            $qty = max(1, min(99, (int)($_POST['qty'] ?? 1)));
            $curr = (int)($_SESSION['cart'][$p['id']] ?? 0);
            $new = min((int)$p['stock'], $curr + $qty);
            $_SESSION['cart'][$p['id']] = $new;
            flash($new === $curr ? 'Jumlah sudah mencapai batas stok tersedia.' : 'Produk ' . $p['name'] . ' ditambahkan ke keranjang.', $new === $curr ? 'err' : 'ok');
            go('cart');
        }

        if ($action === 'cart_update') {
            $id = (int)($_POST['product_id'] ?? 0);
            $qty = (int)($_POST['qty'] ?? 0);
            $p = one('SELECT stock FROM products WHERE id=? AND active=1', [$id]);
            if (!$p || $qty <= 0 || (int)$p['stock'] <= 0) {
                unset($_SESSION['cart'][$id]);
                flash('Produk dihapus dari keranjang karena jumlah atau stok tidak tersedia.');
            } else {
                $actualQty = min((int)$p['stock'], $qty);
                $_SESSION['cart'][$id] = $actualQty;
                flash($actualQty < $qty ? 'Jumlah dibatasi sesuai stok terbaru.' : 'Jumlah keranjang diperbarui.');
            }
            go('cart');
        }

        if ($action === 'cart_step') {
            $id = (int)($_POST['product_id'] ?? 0);
            $step = (int)($_POST['step'] ?? 0);
            $p = one('SELECT name, stock FROM products WHERE id=? AND active=1', [$id]);
            if (!$p || (int)$p['stock'] <= 0) {
                unset($_SESSION['cart'][$id]);
                flash('Stok produk sudah tidak tersedia.', 'err');
                go('cart');
            }
            if (!in_array($step, [-1, 1], true)) throw new RuntimeException('Perubahan jumlah tidak valid.');
            if ($p) {
                $curr = (int)($_SESSION['cart'][$id] ?? 0);
                $new = $curr + $step;
                if ($new <= 0) {
                    unset($_SESSION['cart'][$id]);
                    flash('Produk ' . e($p['name']) . ' dihapus dari keranjang.');
                } else {
                    if ($new > (int)$p['stock']) {
                        $_SESSION['cart'][$id] = (int)$p['stock'];
                        flash('Jumlah disesuaikan dengan sisa stok (' . $p['stock'] . ').', 'err');
                    } else {
                        $_SESSION['cart'][$id] = $new;
                    }
                }
            }
            go('cart');
        }

        if ($action === 'cart_remove') {
            $id = (int)($_POST['product_id'] ?? 0);
            unset($_SESSION['cart'][$id]);
            flash('Produk dihapus dari keranjang.');
            go('cart');
        }

        if ($action === 'checkout') {
            $u = requireLogin('buyer');
            $rows = cart();
            if (!$rows) throw new RuntimeException('Keranjang masih kosong.');

            $district = trim((string)($_POST['district'] ?? ''));
            $village = trim((string)($_POST['village'] ?? ''));
            $address = trim((string)($_POST['address'] ?? ''));
            $phone = trim((string)($_POST['phone'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $method = (string)($_POST['method'] ?? '');
            $date = (string)($_POST['preorder_date'] ?? '');
            $lat = trim((string)($_POST['lat'] ?? ''));
            $lng = trim((string)($_POST['lng'] ?? ''));

            if (!in_array($district, DISTRICTS, true) || strlen($address) < 10 || strlen($village) < 2 || strlen($name) < 2 || !preg_match('/^[0-9+()\-\s]{9,18}$/', $phone) || !in_array($method, ['cod', 'qris', 'midtrans'], true)) {
                throw new RuntimeException('Lengkapi nama penerima, nomor telepon, alamat, kecamatan, dan desa yang valid di Kabupaten Bangkalan.');
            }

            $minDate = preorderMinDate();
            $maxDate = preorderMaxDate();
            $minDays = preorderMinDays();
            if (!validDate($date) || $date < $minDate || $date > $maxDate) {
                throw new RuntimeException("Tanggal pre-order minimal H-{$minDays} (paling cepat {$minDate}) dan maksimal 30 hari ke depan ({$maxDate}).");
            }

            if (($lat === '') !== ($lng === '')) {
                throw new RuntimeException('Titik peta tidak lengkap. Silakan pilih ulang pin lokasi.');
            }
            if ($lat !== '' && (!is_numeric($lat) || !is_numeric($lng) || (float)$lat < -7.5 || (float)$lat > -6.4 || (float)$lng < 112.3 || (float)$lng > 113.3)) {
                throw new RuntimeException('Koordinat berada di luar rentang peta Kabupaten Bangkalan. Mohon periksa kembali titiknya.');
            }

            [$gross, $disc, $net] = cartTotals($rows);
            $ship = shipping($district, $village);
            $proof = null;
            if ($method === 'midtrans' && !midtransConfigured()) {
                throw new RuntimeException('Midtrans Sandbox belum dikonfigurasi oleh pengelola toko.');
            }
            if ($method === 'midtrans' && $net + $ship < 1) {
                throw new RuntimeException('Total pembayaran online harus lebih dari Rp 0.');
            }
            if ($method === 'qris') {
                if (!setting('qris_image')) throw new RuntimeException('QRIS belum disiapkan admin. Silakan pilih COD untuk sementara.');
                $proof = saveUpload('proof');
            }

            db()->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $s = q('UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ? AND active = 1', [$r['qty'], $r['id'], $r['qty']]);
                    if ($s->rowCount() !== 1) {
                        throw new RuntimeException('Stok varian ' . $r['name'] . ' tidak mencukupi, silakan periksa keranjang.');
                    }
                }
                $status = $method === 'cod' ? 'cod_pending' : ($method === 'midtrans' ? 'pending_midtrans' : ($proof ? 'waiting_verification' : 'pending_qris'));
                q('INSERT INTO orders(user_id, customer_name, phone, address, district, village, latitude, longitude, note, payment_method, payment_status, proof_image, subtotal, discount_total, shipping_fee, total, preorder_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                    $u['id'], $name, $phone, $address, $district, $village,
                    $lat !== '' ? (float)$lat : null,
                    $lng !== '' ? (float)$lng : null,
                    trim((string)($_POST['note'] ?? '')),
                    $method, $status, $proof, $gross, $disc, $ship, $net + $ship, $date
                ]);
                $oid = (int)db()->lastInsertId();

                foreach ($rows as $r) {
                    q('INSERT INTO order_items(order_id, product_id, name, unit_price, discount_percent, qty, line_total) VALUES (?,?,?,?,?,?,?)', [
                        $oid, $r['id'], $r['name'], $r['price'], $r['discount'], $r['qty'], discountPrice($r) * $r['qty']
                    ]);
                }
                db()->commit();
            } catch (Throwable $ex) {
                db()->rollBack();
                throw $ex;
            }

            unset($_SESSION['cart']);
            flash($method === 'midtrans' ? 'Pesanan dibuat. Silakan klik Bayar Sekarang melalui Midtrans Sandbox; pembayaran belum dinyatakan lunas.' : 'Pre-order berhasil dibuat! Pesanan Anda sedang diproses.');
            go('order', ['id' => $oid]);
        }

        if ($action === 'upload_proof') {
            $u = requireLogin('buyer');
            $id = (int)($_POST['order_id'] ?? 0);
            $o = one('SELECT * FROM orders WHERE id=? AND user_id=?', [$id, $u['id']]);
            if (!$o || $o['payment_method'] !== 'qris' || !in_array($o['payment_status'], ['pending_qris', 'waiting_verification'], true)) {
                throw new RuntimeException('Pesanan ini tidak dapat menerima bukti transfer QRIS.');
            }
            $img = saveUpload('proof', true);
            q('UPDATE orders SET proof_image=?, payment_status=? WHERE id=?', [$img, 'waiting_verification', $id]);
            flash('Bukti pembayaran berhasil diunggah untuk verifikasi admin.');
            go('order', ['id' => $id]);
        }

        if ($action === 'review') {
            $u = requireLogin('buyer');
            $oid = (int)($_POST['order_id'] ?? 0);
            $pid = (int)($_POST['product_id'] ?? 0);
            $o = one('SELECT * FROM orders WHERE id=? AND user_id=? AND delivery_status=?', [$oid, $u['id'], 'delivered']);
            if (!$o || !one('SELECT id FROM order_items WHERE order_id=? AND product_id=?', [$oid, $pid])) {
                throw new RuntimeException('Ulasan hanya dapat diberikan untuk produk yang pesanan telah terkirim.');
            }
            $comment = trim((string)($_POST['comment'] ?? ''));
            $rating = (int)($_POST['rating'] ?? 0);
            if (strlen($comment) < 5 || strlen($comment) > 1000 || $rating < 1 || $rating > 5) {
                throw new RuntimeException('Ulasan minimal 5 karakter dan rating bernilai 1–5 bintang.');
            }
            q('INSERT INTO reviews(product_id, user_id, order_id, rating, comment) VALUES (?,?,?,?,?)', [$pid, $u['id'], $oid, $rating, $comment]);
            flash('Terima kasih atas ulasan dan penilaian Anda!');
            go('order', ['id' => $oid]);
        }

        if (str_starts_with($action, 'admin_')) {
            requireLogin('admin');

            if ($action === 'admin_product') {
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $description = trim((string)($_POST['description'] ?? ''));
                $price = (int)($_POST['price'] ?? 0);
                $stock = (int)($_POST['stock'] ?? 0);
                $discount = (int)($_POST['discount'] ?? 0);
                $active = isset($_POST['active']) ? 1 : 0;

                if (strlen($name) < 2 || strlen($description) < 5 || !filter_var((string)($_POST['price'] ?? ''), FILTER_VALIDATE_INT) || $price <= 0 || $price > 2147483647 || $stock < 0 || $discount < 0 || $discount > 100) {
                    throw new RuntimeException('Periksa data produk: nama min 2 huruf, harga harus positif, stok tidak negatif, diskon 0–100%.');
                }
                $pic = saveUpload('image');
                if ($id) {
                    $old = one('SELECT * FROM products WHERE id=?', [$id]);
                    if (!$old) throw new RuntimeException('Produk tidak ditemukan.');
                    q('UPDATE products SET name=?,description=?,price=?,stock=?,discount=?,active=?,image=? WHERE id=?', [
                        $name, $description, $price, $stock, $discount, $active, $pic ?? $old['image'], $id
                    ]);
                } else {
                    q('INSERT INTO products(name,description,price,stock,discount,active,image) VALUES (?,?,?,?,?,?,?)', [
                        $name, $description, $price, $stock, $discount, $active, $pic ?? '🍟'
                    ]);
                }
                flash('Data produk berhasil disimpan.');
                go('admin', ['tab' => 'products']);
            }

            if ($action === 'admin_verify') {
                $id = (int)($_POST['id'] ?? 0);
                $choice = (string)($_POST['decision'] ?? '');
                $o = one('SELECT * FROM orders WHERE id=?', [$id]);
                if (!$o || $o['payment_method'] !== 'qris' || $o['payment_status'] !== 'waiting_verification') {
                    throw new RuntimeException('Status pesanan tidak sesuai untuk verifikasi QRIS.');
                }
                if ($choice === 'approve') {
                    $update = q('UPDATE orders SET payment_status=?, paid_at=NOW() WHERE id=? AND payment_status=?', ['paid', $id, 'waiting_verification']);
                } elseif ($choice === 'reject') {
                    $update = q('UPDATE orders SET payment_status=?, proof_image=NULL WHERE id=? AND payment_status=?', ['pending_qris', $id, 'waiting_verification']);
                } else {
                    throw new RuntimeException('Keputusan tidak valid.');
                }
                if ($update->rowCount() !== 1) throw new RuntimeException('Status QRIS sudah berubah; muat ulang daftar pesanan.');
                flash('Status pembayaran QRIS diperbarui.');
                go('admin', ['tab' => 'orders']);
            }

            if ($action === 'admin_review') {
                $id = (int)($_POST['id'] ?? 0);
                if (($_POST['decision'] ?? '') === 'delete') {
                    q('DELETE FROM reviews WHERE id=?', [$id]);
                    flash('Testimoni berhasil dihapus.');
                } else {
                    q('UPDATE reviews SET reply=? WHERE id=?', [trim((string)($_POST['reply'] ?? '')), $id]);
                    flash('Balasan testimoni disimpan.');
                }
                go('admin', ['tab' => 'reviews']);
            }

            if ($action === 'admin_qris') {
                $p = saveUpload('qris', true);
                setSetting('qris_image', $p);
                flash('Gambar QRIS resmi toko berhasil diperbarui.');
                go('admin', ['tab' => 'settings']);
            }

            if ($action === 'admin_settings') {
                $minDays = max(0, min(30, (int)($_POST['preorder_min_days'] ?? 1)));
                setSetting('preorder_min_days', (string)$minDays);

                $locName = trim((string)($_POST['offline_location_name'] ?? ''));
                $locAddr = trim((string)($_POST['offline_location_address'] ?? ''));
                $locNotes = trim((string)($_POST['offline_location_notes'] ?? ''));

                setSetting('offline_location_name', $locName);
                setSetting('offline_location_address', $locAddr);
                setSetting('offline_location_notes', $locNotes);

                flash('Pengaturan sistem (preorder & lokasi offline) berhasil disimpan.');
                go('admin', ['tab' => 'settings']);
            }

            if ($action === 'admin_cashflow_add') {
                $type = (string)($_POST['type'] ?? '');
                $date = (string)($_POST['date'] ?? date('Y-m-d'));
                $amount = (int)($_POST['amount'] ?? 0);
                $category = trim((string)($_POST['category'] ?? ''));
                $note = trim((string)($_POST['note'] ?? ''));

                if (!in_array($type, ['income', 'expense'], true) || $amount <= 0 || !validDate($date) || strlen($category) < 2) {
                    throw new RuntimeException('Periksa isian transaksi: tipe, tanggal, kategori, dan nominal wajib valid.');
                }
                q('INSERT INTO cash_flows(type, date, amount, category, note) VALUES (?,?,?,?,?)', [$type, $date, $amount, $category, $note]);
                flash('Catatan keuangan harian berhasil ditambahkan.');
                go('admin', ['tab' => 'finance']);
            }

            if ($action === 'admin_cashflow_edit') {
                $id = (int)($_POST['id'] ?? 0);
                $type = (string)($_POST['type'] ?? '');
                $date = (string)($_POST['date'] ?? date('Y-m-d'));
                $amount = (int)($_POST['amount'] ?? 0);
                $category = trim((string)($_POST['category'] ?? ''));
                $note = trim((string)($_POST['note'] ?? ''));

                if ($id <= 0 || !in_array($type, ['income', 'expense'], true) || $amount <= 0 || !validDate($date) || strlen($category) < 2) {
                    throw new RuntimeException('Periksa isian edit: data transaksi tidak valid.');
                }
                q('UPDATE cash_flows SET type=?, date=?, amount=?, category=?, note=? WHERE id=?', [$type, $date, $amount, $category, $note, $id]);
                flash('Catatan keuangan berhasil diperbarui.');
                go('admin', ['tab' => 'finance']);
            }

            if ($action === 'admin_cashflow_delete') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0) {
                    q('DELETE FROM cash_flows WHERE id=?', [$id]);
                    flash('Catatan transaksi keuangan berhasil dihapus.');
                }
                go('admin', ['tab' => 'finance']);
            }
        }

        if ($action === 'courier_status') {
            $u = requireLogin('courier');
            $id = (int)($_POST['id'] ?? 0);
            $choice = (string)($_POST['decision'] ?? '');
            if ($id < 1) throw new RuntimeException('Nomor pesanan tidak valid.');

            // Kunci baris selama validasi dan update: tidak boleh ada bypass COD akibat request bersamaan.
            db()->beginTransaction();
            try {
                $o = one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]);
                if (!$o) throw new RuntimeException('Pesanan tidak ditemukan.');
                assertCourierAction($o, $choice);
                if ($choice === 'cod_paid') {
                    if ($o['payment_method'] !== 'cod' || $o['payment_status'] !== 'cod_pending') {
                        throw new RuntimeException('Hanya pesanan COD belum lunas yang dapat dikonfirmasi.');
                    }
                    q('UPDATE orders SET payment_status=?, paid_at=NOW(), cod_paid_at=NOW(), cod_paid_by=? WHERE id=? AND payment_status=?',
                        ['paid', $u['id'], $id, 'cod_pending']);
                } elseif (in_array($choice, ['processing', 'shipping', 'delivered'], true)) {
                    q('UPDATE orders SET delivery_status=? WHERE id=? AND delivery_status=?', [$choice, $id, $o['delivery_status']]);
                } else {
                    throw new RuntimeException('Tindakan tidak valid.');
                }
                db()->commit();
            } catch (Throwable $ex) {
                if (db()->inTransaction()) db()->rollBack();
                throw $ex;
            }
            flash($choice === 'cod_paid' ? 'Pembayaran COD telah dikonfirmasi: status Lunas.' : 'Status pengiriman diperbarui.');
            go('courier');
        }

        throw new RuntimeException('Aksi tidak dikenal.');
    }
} catch (Throwable $ex) {
    if ($isMidtransAjax) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'message' => $ex->getMessage()]);
        exit;
    }
    flash($ex->getMessage(), 'err');
    $back = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $host = parse_url($back, PHP_URL_HOST);
    if (!$back || $host !== ($_SERVER['HTTP_HOST'] ?? '') && $host !== explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]) {
        $back = url('home');
    }
    header('Location: ' . $back);
    exit;
}

if ($page === 'logout') {
    $_SESSION = [];
    go();
}

if ($page === 'export') {
    requireLogin('admin');
    $from = (string)($_GET['from'] ?? date('Y-m-01'));
    $to = (string)($_GET['to'] ?? date('Y-m-d'));
    if (!validDate($from) || !validDate($to)) {
        exit('Rentang tanggal tidak valid.');
    }

    $where = ['DATE(o.created_at) >= ?', 'DATE(o.created_at) <= ?'];
    $params = [$from, $to];

    if (!empty($_GET['payment_status']) && $_GET['payment_status'] !== 'all') {
        $where[] = 'o.payment_status = ?';
        $params[] = (string)$_GET['payment_status'];
    }
    if (!empty($_GET['delivery_status']) && $_GET['delivery_status'] !== 'all') {
        $where[] = 'o.delivery_status = ?';
        $params[] = (string)$_GET['delivery_status'];
    }
    if (!empty($_GET['product_id']) && (int)$_GET['product_id'] > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.product_id = ?)';
        $params[] = (int)$_GET['product_id'];
    }

    $sql = 'SELECT DISTINCT o.*, u.email FROM orders o JOIN users u ON u.id = o.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY o.created_at DESC';
    $rows = all($sql, $params);

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="rekapan_tahu_kriuk_' . date('Ymd') . '.xls"');
    echo "\xEF\xBB\xBF";
    echo '<html><head><meta charset="UTF-8"></head><body><table border="1"><tr>';
    foreach (['Nomor', 'Tanggal', 'Pembeli', 'Email', 'Telepon', 'Wilayah', 'Alamat', 'PO', 'Produk', 'Subtotal', 'Diskon', 'Ongkir', 'Total', 'Metode', 'Pembayaran', 'Pengiriman'] as $h) {
        echo '<th>' . e($h) . '</th>';
    }
    echo '</tr>';
    foreach ($rows as $r) {
        $products = implode('; ', array_map(fn($i) => $i['name'] . ' x' . $i['qty'], orderLines((int)$r['id'])));
        $cells = [
            $r['id'], $r['created_at'], $r['customer_name'], $r['email'], $r['phone'],
            $r['district'] . ' / ' . $r['village'], $r['address'], $r['preorder_date'],
            $products, $r['subtotal'], $r['discount_total'], $r['shipping_fee'], $r['total'],
            strtoupper($r['payment_method']), $r['payment_status'], $r['delivery_status']
        ];
        echo '<tr>';
        foreach ($cells as $c) {
            echo '<td style="mso-number-format:\'\\@\'">' . e($c) . '</td>';
        }
        echo '</tr>';
    }
    echo '</table></body></html>';
    exit;
}

if ($page === 'google_start' || $page === 'google_callback') {
    go('login');
}

function headHtml(string $title, string $page, ?array $me): void {
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#0C313A">
    <title><?=e($title)?> · Tahu Kriuk</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="announcement">✨ Freshly made, extra crispy — pre-order favoritmu hari ini! <span>📍 Khusus Kabupaten Bangkalan · Gratis Ongkir Telang</span></div>
<header class="topbar">
    <a href="<?=url()?>" class="brand">
        <span class="brandmark">✦</span>
        <span>tahu<span class="brandaccent">kriuk.</span><small>CRISPY BITES, HAPPY TIMES</small></span>
    </a>
    <nav class="nav">
        <a href="<?=url()?>#menu">Menu</a>
        <a href="<?=url()?>#offline">Outlet Offline</a>
        <a href="<?=url()?>#why">Cara Pre-order</a>
        <a href="<?=url()?>#reviews">Testimoni</a>
    </nav>
    <div class="header-actions">
        <a href="<?=url('cart')?>" class="cart-link" title="Keranjang Belanja">
            🛒 <span><?=array_sum($_SESSION['cart'] ?? [])?></span>
        </a>
        <?php if ($me): ?>
            <div class="account-menu">
                <span>Hai, <?=e(explode(' ', $me['name'])[0])?> 👋</span>
                <div class="account-dropdown">
                    <a href="<?=url($me['role'] === 'admin' ? 'admin' : ($me['role'] === 'courier' ? 'courier' : 'orders'))?>"><?= $me['role'] === 'buyer' ? 'Pesanan Saya' : 'Dashboard'?></a>
                    <form method="post"><?=token()?><input type="hidden" name="action" value="logout"><button>Keluar</button></form>
                </div>
            </div>
        <?php else: ?>
            <a class="btn btn-dark btn-small" href="<?=url('login')?>">Masuk <span>↗</span></a>
        <?php endif; ?>
    </div>
</header>
<?php
$f = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
if ($f):
?>
    <div class="toast <?=e($f['type'])?>"><?=e($f['msg'])?></div>
<?php endif; ?>
<main>
<?php
}

function footHtml(): void {
?>
</main>
<footer class="footer">
    <div>
        <a href="<?=url()?>" class="footer-logo">✦ tahu<span>kriuk.</span></a>
        <p>Camilan tahu crispy renyah di luar, lembut di dalam.<br>Dibuat fresh setiap hari khusus untuk warga Bangkalan.</p>
    </div>
    <div>
        <strong>Jelajahi</strong>
        <a href="<?=url()?>#menu">Semua Varian Rasa</a>
        <a href="<?=url()?>#offline">Lokasi Outlet Offline</a>
        <a href="<?=url()?>#why">Ketentuan Pre-order</a>
        <a href="<?=url()?>#reviews">Cerita Pelanggan</a>
    </div>
    <div>
        <strong>Area Layanan & Ongkir</strong>
        <p>Wilayah: Kabupaten Bangkalan, Madura, Jawa Timur</p>
        <p><b>Gratis Ongkir:</b> Khusus Desa Telang, Kecamatan Kamal</p>
        <p>Wilayah Bangkalan lainnya: Rp 8.000</p>
    </div>
    <div class="footer-bottom">© <?=date('Y')?> Tahu Kriuk · Crispy bites, happy times. Seluruh hak cipta dilindungi.</div>
</footer>
<dialog id="tk-confirm-dialog" class="tk-confirm-dialog" aria-labelledby="tk-confirm-title" aria-describedby="tk-confirm-message">
    <h3 id="tk-confirm-title">Konfirmasi Tahu Kriuk</h3>
    <p id="tk-confirm-message"></p>
    <div class="tk-confirm-actions">
        <button type="button" class="btn btn-outline btn-small" id="tk-confirm-cancel">Batal</button>
        <button type="button" class="btn btn-coral btn-small" id="tk-confirm-yes">Ya, lanjutkan</button>
    </div>
</dialog>
<script src="assets/app.js"></script>
</body>
</html>
<?php
}

headHtml(ucwords(str_replace('_', ' ', $page)), $page, $me);

if ($page === 'home') {
    $bestsellerIds = bestsellerProductIds();
    $products = all('SELECT * FROM products WHERE active=1 ORDER BY id ASC');
    usort($products, function($a, $b) use ($bestsellerIds) {
        $aBest = in_array((int)$a['id'], $bestsellerIds, true);
        $bBest = in_array((int)$b['id'], $bestsellerIds, true);
        if ($aBest === $bBest) return (int)$a['id'] <=> (int)$b['id'];
        return $bBest <=> $aBest;
    });
    $reviews = all('SELECT r.*, u.name, p.name product FROM reviews r JOIN users u ON u.id=r.user_id JOIN products p ON p.id=r.product_id ORDER BY r.created_at DESC LIMIT 6');
    $offlineName = setting('offline_location_name');
    $offlineAddr = setting('offline_location_address');
    $offlineNotes = setting('offline_location_notes');
    $minDays = preorderMinDays();
?>
<section class="hero">
    <div class="hero-copy">
        <span class="eyebrow"><span class="sparkle">✳</span> THE CRISPY SIDE OF LIFE</span>
        <h1>Bikin hari<br>makin <em>kriuk!</em></h1>
        <p>Di luar renyah gurih, di dalam lembut hangat. Temukan tahu crispy aneka rasa favoritmu, dibuat fresh langsung dari wajan!</p>
        <div class="hero-actions">
            <a href="#menu" class="btn btn-coral">Pesan Sekarang <span>↗</span></a>
            <span class="hero-note">✦ Dibuat fresh saat PO<br>✦ Minimal H-<?=$minDays?> pemesanan</span>
        </div>
        <div class="hero-stats">
            <div><strong><?=count($products)?></strong><small>Varian rasa</small></div>
            <div><strong>100%</strong><small>Freshly made</small></div>
            <div><strong>Gratis</strong><small>Ongkir Telang</small></div>
        </div>
    </div>
    <div class="hero-visual">
        <div class="orbit orbit-one"></div>
        <div class="orbit orbit-two"></div>
        <div class="hero-blob"></div>
        <div class="hero-bowl">
            <span class="bite b1">🟨</span><span class="bite b2">🟧</span>
            <span class="bite b3">🟨</span><span class="bite b4">🟧</span>
            <span class="bite b5">🟨</span><span class="bite b6">🟧</span>
            <span class="bowl">🥣</span>
        </div>
        <span class="float-badge badge-a">🔥 <?=count($products)?> RASA SERU!</span>
        <span class="float-badge badge-b">💛 Renyahnya Nagih!</span>
        <span class="star s1">✳</span><span class="star s2">✦</span><span class="star s3">✧</span>
    </div>
</section>

<div class="ticker">
    <div>✦ EXTRA CRISPY <span>✳</span> MADE WITH LOVE <span>✳</span> <?=count($products)?> FUN FLAVORS <span>✳</span> FRESH PRE-ORDER <span>✳</span> GRATIS ONGKIR TELANG <span>✳</span> EXTRA CRISPY ✦</div>
</div>

<section class="section" id="menu">
    <div class="section-heading">
        <div>
            <span class="eyebrow teal">OUR SIGNATURE FLAVORS</span>
            <h2>Cari rasa <em>favoritmu.</em></h2>
            <p>Dari rasa gurih original hingga aneka bumbu tabur melimpah. Semuanya dijamin renyah!</p>
        </div>
        <span class="pill"><?=count($products)?> varian rasa, endless happiness ✳</span>
    </div>
    <div class="product-grid">
        <?php foreach ($products as $i => $p): ?>
        <article class="product-card">
            <div class="product-art art-<?=($i % 4) + 1?>">
                <?php if (!empty($p['image']) && preg_match('/\.(?:jpg|jpeg|png|webp|svg)$/i', (string)$p['image'])): ?>
                    <img src="<?=e($p['image'])?>" alt="<?=e($p['name'])?>" loading="lazy">
                <?php else: ?>
                    <div class="art-circle">
                        <span class="food-emoji">🍟</span>
                        <span class="flavor-emoji"><?=e($p['image'])?></span>
                    </div>
                <?php endif; ?>
                <?php if (in_array((int)$p['id'], $bestsellerIds, true)): ?>
                    <span class="product-tag">★ BEST SELLER</span>
                <?php endif; ?>
            </div>
            <div class="product-info">
                <div class="product-name">
                    <h3>Tahu <?=e($p['name'])?></h3>
                    <?php if ($p['discount'] > 0): ?>
                        <span class="discount-tag">-<?=$p['discount']?>%</span>
                    <?php endif; ?>
                </div>
                <p><?=e($p['description'])?></p>
                <div class="product-bottom">
                    <div>
                        <b><?=money(discountPrice($p))?></b>
                        <?php if ($p['discount'] > 0): ?>
                            <del><?=money($p['price'])?></del>
                        <?php endif; ?>
                    </div>
                    <form method="post">
                        <?=token()?>
                        <input type="hidden" name="action" value="cart_add">
                        <input type="hidden" name="product_id" value="<?=$p['id']?>">
                        <button class="add-btn" title="Tambah ke keranjang" <?=$p['stock'] < 1 ? 'disabled' : ''?>><?=$p['stock'] < 1 ? 'Habis' : '+'?></button>
                    </form>
                </div>
                <small class="stock">Sisa stok PO: <?=$p['stock']?> porsi</small>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
</section>

<section class="section offline-section" id="offline">
    <div class="section-heading">
        <div>
            <span class="eyebrow teal">LOKASI & OUTLET OFFLINE</span>
            <h2>Kunjungi outlet <em>offline kami.</em></h2>
            <p>Ingin beli langsung di tempat? Silakan kunjungi stand / outlet penjualan offline kami berikut ini.</p>
        </div>
    </div>
    <div class="offline-box">
        <?php if (!empty($offlineName) || !empty($offlineAddr)): ?>
            <div class="offline-content">
                <div class="offline-badge">📍 OUTLET RESMI</div>
                <h3><?=e($offlineName ?: 'Outlet Tahu Kriuk')?></h3>
                <p class="offline-address"><strong>Alamat:</strong> <?=e($offlineAddr)?></p>
                <?php if (!empty($offlineNotes)): ?>
                    <p class="offline-notes"><strong>Petunjuk & Jam Buka:</strong> <?=e($offlineNotes)?></p>
                <?php endif; ?>
                <div class="offline-cta">
                    <a href="https://www.google.com/maps/search/?api=1&query=<?=urlencode(($offlineName ? $offlineName . ', ' : '') . $offlineAddr)?>" target="_blank" rel="noopener" class="btn btn-outline btn-small">
                        🗺 Buka di Google Maps ↗
                    </a>
                </div>
            </div>
        <?php else: ?>
            <div class="offline-empty">
                <div class="offline-badge">📍 INFORMASI OUTLET</div>
                <h3>Outlet Penjualan Offline</h3>
                <p>Informasi alamat dan petunjuk lokasi outlet offline saat ini sedang diperbarui oleh pengelola. Untuk pemesanan, silakan gunakan fitur pre-order online pada website ini atau hubungi admin.</p>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="feature-band" id="why">
    <div class="feature-title">
        <span class="eyebrow">KETENTUAN & CARA PRE-ORDER</span>
        <h2>Alur praktis.<br><em>Maksimal kriuknya.</em></h2>
    </div>
    <div class="feature-row">
        <div>
            <span>01</span>
            <b>Pilih Varian Rasa</b>
            <p>Tentukan varian tahu favoritmu dan masukkan jumlah porsi ke keranjang belanja.</p>
        </div>
        <div>
            <span>02</span>
            <b>Tentukan Jadwal & Alamat</b>
            <p>Pemesanan minimal H-<?=$minDays?> sebelum tanggal pengiriman. Pilih lokasi di Bangkalan (Gratis ongkir Desa Telang!).</p>
        </div>
        <div>
            <span>03</span>
            <b>Siap Dinikmati!</b>
            <p>Pilih bayar di tempat (COD) atau transfer QRIS. Kurir akan mengantarkan pesanan fresh ke tanganmu.</p>
        </div>
    </div>
</section>

<section class="section reviews-section" id="reviews">
    <div class="section-heading">
        <div>
            <span class="eyebrow teal">THE CRUNCH CLUB</span>
            <h2>Kata pelanggan <em>kami.</em></h2>
        </div>
    </div>
    <div class="review-grid">
        <?php if (!$reviews): ?>
            <div class="review-card">
                <div class="stars">★★★★★</div>
                <p>Jadilah yang pertama berbagi cerita kriukmu! Ulasan dapat diberikan setelah pesanan diterima.</p>
                <b>— Tahu Kriuk</b>
            </div>
        <?php else: foreach ($reviews as $r): ?>
            <div class="review-card">
                <div class="stars"><?=str_repeat('★', (int)$r['rating'])?></div>
                <p>“<?=e($r['comment'])?>”</p>
                <b><?=e($r['name'])?> · Tahu <?=e($r['product'])?></b>
                <?php if ($r['reply']): ?>
                    <div class="reply">↳ Admin: <?=e($r['reply'])?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; endif; ?>
    </div>
</section>
<?php
} elseif ($page === 'login' || $page === 'register') {
    if ($me) go();
?>
<section class="auth-wrap">
    <div class="auth-aside">
        <span>✳ CRUNCH MORE, WORRY LESS</span>
        <h2>Welcome to<br>the <em>crunch club!</em></h2>
        <div class="auth-art">🍟</div>
        <p>Enak, gurih, kriuk, dan bikin ketagihan setiap hari.</p>
    </div>
    <div class="auth-card">
        <span class="eyebrow teal">HELLO, FOOD LOVER!</span>
        <h2><?=$page === 'register' ? 'Buat akun baru' : 'Senang ketemu lagi!'?></h2>
        <p><?=$page === 'register' ? 'Daftar untuk mulai pre-order tahu crispy favoritmu.' : 'Masuk untuk lanjut pesan tahu kriuk favoritmu.'?></p>
        <form method="post" class="form-stack">
            <?=token()?>
            <input type="hidden" name="action" value="<?=$page === 'register' ? 'register' : 'login'?>">
            <?php if ($page === 'register'): ?>
                <label>Nama / Username
                    <input name="name" autocomplete="name" required minlength="2" placeholder="Nama lengkap atau panggilan">
                </label>
            <?php endif; ?>
            <label>Email
                <input type="email" name="email" autocomplete="email" required placeholder="nama@email.com">
            </label>
            <label>Password
                <input type="password" name="password" minlength="8" autocomplete="<?=$page === 'register' ? 'new-password' : 'current-password'?>" required placeholder="Minimal 8 karakter">
            </label>
            <button class="btn btn-dark full"><?=$page === 'register' ? 'Daftar Sekarang' : 'Masuk ke Akun'?> ↗</button>
        </form>
        <p class="auth-switch">
            <?=$page === 'register' ? 'Sudah punya akun?' : 'Belum punya akun?'?>
            <a href="<?=url($page === 'register' ? 'login' : 'register')?>"><?=$page === 'register' ? 'Masuk' : 'Daftar gratis'?></a>
        </p>
        <small class="muted">Akun admin dan kurir masuk menggunakan kredensial yang didaftarkan.</small>
    </div>
</section>
<?php
} elseif ($page === 'cart') {
    $rows = cart();
    [$gross, $disc, $net] = cartTotals($rows);
?>
<section class="inner-page">
    <span class="eyebrow teal">YOUR CRUNCHY PICKS</span>
    <h1>Keranjang <em>kriukmu.</em></h1>
    <?php if (!$rows): ?>
        <div class="empty">
            <div>🛒</div>
            <h2>Keranjang belanja masih kosong</h2>
            <p>Yuk pilih varian rasa tahu crispy favoritmu dulu!</p>
            <a href="<?=url()?>#menu" class="btn btn-coral">Lihat Menu Rasa ↗</a>
        </div>
    <?php else: ?>
        <div class="cart-layout">
            <div class="cart-items">
                <?php foreach ($rows as $p): ?>
                    <div class="cart-item">
                        <div class="cart-icon">
                            <?=(!empty($p['image']) && preg_match('/\.(?:jpg|jpeg|png|webp|svg)$/i', (string)$p['image'])) ? '<img src="' . e($p['image']) . '" alt="' . e($p['name']) . '">' : '🍟'?>
                        </div>
                        <div class="cart-item-main">
                            <h3>Tahu <?=e($p['name'])?></h3>
                            <p><?=e($p['description'])?></p>
                            <div class="cart-pricing">
                                <strong><?=money(discountPrice($p))?></strong>
                                <?php if ($p['discount'] > 0): ?>
                                    <del class="muted"><?=money($p['price'])?></del>
                                    <span class="discount-tag">-<?=$p['discount']?>%</span>
                                <?php endif; ?>
                                <small class="stock-info">Tersedia: <?=$p['stock']?> porsi</small>
                            </div>
                        </div>
                        <div class="cart-controls">
                            <div class="qty-stepper">
                                <form method="post" style="display:inline"><?=token()?><input type="hidden" name="action" value="cart_step"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="step" value="-1"><button class="btn-step" type="submit" title="Kurangi 1">−</button></form>
                                <form method="post" style="display:inline" class="qty-direct-form"><?=token()?><input type="hidden" name="action" value="cart_update"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="number" name="qty" min="1" max="<?=$p['stock']?>" value="<?=$p['qty']?>" class="qty-input" onchange="this.form.submit()"></form>
                                <form method="post" style="display:inline"><?=token()?><input type="hidden" name="action" value="cart_step"><input type="hidden" name="product_id" value="<?=$p['id']?>"><input type="hidden" name="step" value="1"><button class="btn-step" type="submit" title="Tambah 1" <?=$p['qty'] >= $p['stock'] ? 'disabled' : ''?>>+</button></form>
                            </div>
                            <div class="item-subtotal">Subtotal: <b><?=money(discountPrice($p) * $p['qty'])?></b></div>
                            <form method="post" class="cart-remove-form"><?=token()?><input type="hidden" name="action" value="cart_remove"><input type="hidden" name="product_id" value="<?=$p['id']?>"><button type="submit" class="btn-remove" data-confirm="Hapus produk ini dari keranjang?">🗑 Hapus</button></form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <aside class="summary-card">
                <h3>Ringkasan Pesanan</h3>
                <div><span>Subtotal kotor</span><b><?=money($gross)?></b></div>
                <div><span>Potongan diskon</span><b class="text-coral">-<?=money($disc)?></b></div>
                <hr>
                <div class="big-total"><span>Total produk</span><b><?=money($net)?></b></div>
                <div class="shipping-notice-box">
                    <small>🚚 <strong>Gratis Ongkir</strong> khusus area Desa Telang, Kec. Kamal.</small>
                    <small class="muted">Kecamatan lain di Kab. Bangkalan dikenakan ongkir Rp 8.000 saat checkout.</small>
                </div>
                <a href="<?=url('checkout')?>" class="btn btn-coral full">Lanjut ke Checkout ↗</a>
            </aside>
        </div>
    <?php endif; ?>
</section>
<?php
} elseif ($page === 'checkout') {
    $u = requireLogin('buyer');
    $rows = cart();
    if (!$rows) go('cart');
    [$gross, $disc, $net] = cartTotals($rows);
    $minDays = preorderMinDays();
    $minDate = preorderMinDate();
    $maxDate = preorderMaxDate();
?>
<section class="inner-page">
    <span class="eyebrow teal">ALMOST THERE!</span>
    <h1>Checkout <em>pesanan.</em></h1>
    <form method="post" enctype="multipart/form-data" class="checkout-layout" id="checkout-form">
        <?=token()?>
        <input type="hidden" name="action" value="checkout">
        <div class="checkout-content">
            <div class="panel">
                <h3>📍 Alamat Pengiriman</h3>
                <p class="muted">Khusus melayani area Kabupaten Bangkalan. Gunakan pencarian alamat, tombol GPS, atau klik pada peta untuk meletakkan pin lokasi yang presisi.</p>
                <div class="form-grid">
                    <label>Nama penerima
                        <input name="name" value="<?=e($u['name'])?>" required placeholder="Nama penerima pesanan">
                    </label>
                    <label>Nomor WhatsApp / telepon
                        <input name="phone" required placeholder="08xxxxxxxxxx">
                    </label>
                    <label class="wide">Cari lokasi di peta Bangkalan
                        <div class="map-search">
                            <input id="map-search" placeholder="Contoh: Desa Telang, Kamal / SMAN 1 Kamal" type="text">
                            <button type="button" id="map-search-btn">Cari</button>
                            <button type="button" id="map-gps-btn" title="Gunakan lokasi GPS saya saat ini" style="background:var(--teal)">📍 Lokasi Saya</button>
                        </div>
                    </label>
                </div>
                <div id="checkout-map"></div>
                <div id="map-result" class="map-note">📌 Klik atau geser pin pada peta untuk menentukan koordinat pengiriman yang akurat.</div>
                <input type="hidden" name="lat" id="latitude">
                <input type="hidden" name="lng" id="longitude">
                <div class="form-grid">
                    <label>Kecamatan
                        <select name="district" id="district" required>
                            <option value="">Pilih kecamatan di Bangkalan</option>
                            <?php foreach (DISTRICTS as $d): ?>
                                <option value="<?=e($d)?>"><?=e($d)?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Desa / Kelurahan
                        <input name="village" id="village" required placeholder="Contoh: Telang">
                    </label>
                    <label class="wide">Alamat Lengkap & Patokan
                        <textarea name="address" id="address" required rows="3" placeholder="Jalan, gang, nomor rumah/kos, RT/RW, dan patokan"></textarea>
                    </label>
                </div>
                <div class="shipping-hint" id="shipping-hint">
                    🚚 <strong>Ketentuan Ongkir:</strong> Gratis ongkir khusus <strong>Desa Telang, Kecamatan Kamal</strong>. Wilayah lain di Kab. Bangkalan Rp 8.000.
                </div>
            </div>

            <div class="panel">
                <h3>📦 Jadwal Pre-order</h3>
                <p class="muted">Aturan toko: Minimal waktu pemesanan adalah <strong>H-<?=$minDays?></strong> (paling cepat untuk tanggal <strong><?=date('d M Y', strtotime($minDate))?></strong>) dan maksimal 30 hari ke depan.</p>
                <label>Pilih tanggal pengiriman / pengambilan
                    <input type="date" name="preorder_date" min="<?=$minDate?>" max="<?=$maxDate?>" value="<?=$minDate?>" required>
                </label>
                <label>Catatan Tambahan (opsional)
                    <textarea name="note" rows="2" placeholder="Contoh: jangan terlalu pedas, titip di pos satpam, dll."></textarea>
                </label>
            </div>

            <div class="panel">
                <h3>💳 Metode Pembayaran</h3>
                <label class="method">
                    <input type="radio" name="method" value="cod" checked>
                    <span>
                        <b>Bayar di Tempat (COD)</b>
                        <small>Pembayaran tunai diserahkan langsung ke kurir saat tahu kriuk diterima.</small>
                    </span>
                </label>
                <label class="method">
                    <input type="radio" name="method" value="qris">
                    <span>
                        <b>Transfer QRIS Resmi</b>
                        <small>Pindai kode QRIS merchant toko dan unggah bukti transfer.</small>
                    </span>
                </label>
                <label class="method">
                    <input type="radio" name="method" value="midtrans" <?=midtransConfigured() ? '' : 'disabled'?> >
                    <span>
                        <b>Bayar Online – Midtrans Sandbox</b>
                        <small>Simulasi pembayaran via Snap (QRIS/VA/e-wallet yang tersedia di akun Sandbox). Status diverifikasi otomatis, tanpa unggah bukti.</small>
                        <?php if (!midtransConfigured()): ?><small>Belum aktif: pengelola perlu mengisi konfigurasi Midtrans Sandbox.</small><?php endif; ?>
                    </span>
                </label>
                <div class="qris-extra" id="qris-extra" hidden>
                    <?php $qr = setting('qris_image'); if ($qr): ?>
                        <img class="qr-image" src="<?=e($qr)?>" alt="QRIS resmi toko">
                    <?php else: ?>
                        <p class="alert">QRIS toko sedang dipersiapkan oleh admin. Silakan pilih opsi COD untuk saat ini.</p>
                    <?php endif; ?>
                    <label>Unggah bukti transfer QRIS (bisa menyusul di halaman pesanan)
                        <input type="file" name="proof" accept="image/jpeg,image/png,image/webp">
                    </label>
                </div>
            </div>
        </div>

        <aside class="summary-card checkout-summary">
            <h3>Pesananmu ✳</h3>
            <?php foreach ($rows as $r): ?>
                <div class="mini-product">
                    <span>Tahu <?=e($r['name'])?> × <?=$r['qty']?></span>
                    <b><?=money(discountPrice($r) * $r['qty'])?></b>
                </div>
            <?php endforeach; ?>
            <hr>
            <div><span>Subtotal produk</span><b><?=money($gross)?></b></div>
            <div><span>Potongan diskon</span><b class="text-coral">-<?=money($disc)?></b></div>
            <div><span>Ongkos kirim</span><b id="ship-display">Rp 8.000</b></div>
            <hr>
            <div class="big-total"><span>Total tagihan</span><b id="total-display"><?=money($net + 8000)?></b></div>
            <button class="btn btn-coral full">Konfirmasi & Buat Pre-order ↗</button>
            <small class="muted">Dengan memesan, Anda menyetujui jadwal pre-order dan total yang tercantum.</small>
        </aside>
    </form>
</section>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>window.CHECKOUT_DATA = { net: <?=$net?> };</script>
<?php
} elseif ($page === 'orders') {
    $u = requireLogin('buyer');
    $orders = all('SELECT * FROM orders WHERE user_id=? ORDER BY id DESC', [$u['id']]);
?>
<section class="inner-page">
    <span class="eyebrow teal">MY ORDERS</span>
    <h1>Pesanan <em>saya.</em></h1>
    <?php if (!$orders): ?>
        <div class="empty">
            <h2>Belum ada riwayat pesanan</h2>
            <p>Yuk mulai pre-order tahu crispy favoritmu!</p>
            <a class="btn btn-coral" href="<?=url()?>#menu">Mulai Belanja ↗</a>
        </div>
    <?php else: ?>
        <div class="order-list">
            <?php foreach ($orders as $o): ?>
                <a class="order-card" href="<?=url('order', ['id' => $o['id']])?>">
                    <div>
                        <b>#TK-<?=str_pad((string)$o['id'], 5, '0', STR_PAD_LEFT)?></b>
                        <p><?=e($o['created_at'])?> · Jadwal PO: <strong><?=e($o['preorder_date'])?></strong></p>
                    </div>
                    <div>
                        <span class="status-chip"><?=e(badge($o['payment_status']))?></span>
                        <span class="status-chip blue"><?=e(badge($o['delivery_status']))?></span>
                    </div>
                    <strong><?=money($o['total'])?> ↗</strong>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php
} elseif ($page === 'order') {
    $u = requireLogin('buyer');
    $o = one('SELECT * FROM orders WHERE id=? AND user_id=?', [(int)($_GET['id'] ?? 0), $u['id']]);
    if (!$o) {
        echo '<div class="inner-page"><h1>Pesanan tidak ditemukan</h1><a href="' . url('orders') . '">← Kembali ke daftar pesanan</a></div>';
    } else {
        $lines = orderLines((int)$o['id']);
?>
<section class="inner-page">
    <a href="<?=url('orders')?>" class="back-link">← Semua pesanan</a>
    <h1>Pesanan <em>#TK-<?=str_pad((string)$o['id'], 5, '0', STR_PAD_LEFT)?></em></h1>
    <div class="detail-layout">
        <div>
            <div class="panel">
                <h3>Status Pesanan</h3>
                <p>
                    <span class="status-chip"><?=e(badge($o['payment_status']))?></span>
                    <span class="status-chip blue"><?=e(badge($o['delivery_status']))?></span>
                </p>
                <p>Dijadwalkan untuk pengiriman/pengambilan: <strong><?=e($o['preorder_date'])?></strong></p>
                <?php if ($o['note']): ?>
                    <p class="muted">Catatan: “<?=e($o['note'])?>”</p>
                <?php endif; ?>
            </div>
            <div class="panel">
                <h3>Detail Produk Dipesan</h3>
                <?php foreach ($lines as $l): ?>
                    <div class="mini-product">
                        <span>Tahu <?=e($l['name'])?> × <?=$l['qty']?>
                            <?php if ($l['discount_percent'] > 0): ?>
                                <small class="text-coral">(diskon <?=$l['discount_percent']?>%)</small>
                            <?php endif; ?>
                        </span>
                        <b><?=money($l['line_total'])?></b>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="panel">
                <h3>Alamat & Titik Pengiriman</h3>
                <p><b><?=e($o['customer_name'])?></b> · <?=e($o['phone'])?></p>
                <p><?=e($o['address'])?>, <?=e($o['village'])?>, <?=e($o['district'])?>, Kabupaten Bangkalan</p>
                <?php if ($o['latitude'] !== null && $o['longitude'] !== null): ?>
                    <a target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat=<?=e($o['latitude'])?>&mlon=<?=e($o['longitude'])?>#map=16/<?=e($o['latitude'])?>/<?=e($o['longitude'])?>" class="btn btn-outline btn-small">
                        📍 Buka Titik Peta (Lat: <?=e($o['latitude'])?>, Lng: <?=e($o['longitude'])?>) ↗
                    </a>
                <?php endif; ?>
            </div>
            <?php if ($o['delivery_status'] === 'delivered'): ?>
                <div class="panel">
                    <h3>Bagikan Testimoni Anda</h3>
                    <?php foreach ($lines as $l): ?>
                        <?php if (!one('SELECT id FROM reviews WHERE order_id=? AND product_id=?', [$o['id'], $l['product_id']])): ?>
                            <form method="post" class="form-stack review-form">
                                <?=token()?>
                                <input type="hidden" name="action" value="review">
                                <input type="hidden" name="order_id" value="<?=$o['id']?>">
                                <input type="hidden" name="product_id" value="<?=$l['product_id']?>">
                                <b>Ulasan untuk: Tahu <?=e($l['name'])?></b>
                                <label>Rating Bintang
                                    <select name="rating">
                                        <option value="5">★★★★★ (5 - Sangat Enak!)</option>
                                        <option value="4">★★★★ (4 - Enak)</option>
                                        <option value="3">★★★ (3 - Cukup)</option>
                                        <option value="2">★★ (2 - Kurang)</option>
                                        <option value="1">★ (1 - Tidak Suka)</option>
                                    </select>
                                </label>
                                <label>Komentar Ulasan
                                    <textarea name="comment" required minlength="5" maxlength="1000" placeholder="Ceritakan rasa kriuknya..."></textarea>
                                </label>
                                <button class="btn btn-dark">Kirim Testimoni</button>
                            </form>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <aside class="summary-card">
            <h3>Rincian Pembayaran</h3>
            <div><span>Subtotal produk</span><b><?=money($o['subtotal'])?></b></div>
            <div><span>Potongan diskon</span><b class="text-coral">-<?=money($o['discount_total'])?></b></div>
            <div><span>Ongkos kirim</span><b><?=money($o['shipping_fee'])?></b></div>
            <hr>
            <div class="big-total"><span>Total tagihan</span><b><?=money($o['total'])?></b></div>
            <p>Metode Pembayaran: <strong><?=strtoupper($o['payment_method'])?></strong></p>
            <?php if ($o['payment_method'] === 'midtrans'): ?>
                <div id="midtrans-payment" data-order-id="<?=(int)$o['id']?>" data-csrf="<?=e(csrf())?>">
                    <p class="muted">Pembayaran online melalui <strong>Midtrans Sandbox</strong> hanya untuk simulasi. Status lunas mengikuti notifikasi atau hasil pengecekan server, bukan tampilan popup.</p>
                    <?php if ($o['midtrans_order_id']): ?>
                        <p><small>Referensi Midtrans: <strong><?=e($o['midtrans_order_id'])?></strong></small></p>
                        <?php if ($o['midtrans_status']): ?><p><small>Status gateway: <?=e($o['midtrans_status'])?></small></p><?php endif; ?>
                    <?php endif; ?>
                    <?php if (in_array($o['payment_status'], ['pending_midtrans', 'failed_midtrans'], true)): ?>
                        <button type="button" class="btn btn-coral full" id="midtrans-pay-button" <?=midtransConfigured() ? '' : 'disabled'?>>Bayar Sekarang via Midtrans ↗</button>
                        <?php if ($o['midtrans_order_id']): ?>
                            <button type="button" class="btn btn-outline full" id="midtrans-check-button" style="margin-top:8px">Periksa Status Pembayaran</button>
                        <?php endif; ?>
                    <?php elseif ($o['payment_status'] === 'paid'): ?>
                        <p class="muted">✓ Pembayaran telah terverifikasi lunas oleh Midtrans.</p>
                    <?php else: ?>
                        <p class="muted">Status ini memerlukan pengecekan oleh pengelola toko.</p>
                    <?php endif; ?>
                    <p id="midtrans-message" class="muted" role="status" aria-live="polite"></p>
                </div>
                <?php if (midtransConfigured()): ?>
                    <script src="https://app.sandbox.midtrans.com/snap/snap.js" data-client-key="<?=e(midtransClientKey())?>"></script>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($o['payment_method'] === 'qris' && $o['payment_status'] !== 'paid'): ?>
                <?php $qr = setting('qris_image'); if ($qr): ?>
                    <img src="<?=e($qr)?>" class="qr-image" alt="QRIS toko">
                <?php endif; ?>
                <form method="post" enctype="multipart/form-data" class="form-stack">
                    <?=token()?>
                    <input type="hidden" name="action" value="upload_proof">
                    <input type="hidden" name="order_id" value="<?=$o['id']?>">
                    <label>Unggah / Ganti Bukti Transfer QRIS
                        <input type="file" accept="image/png,image/jpeg,image/webp" name="proof" required>
                    </label>
                    <button class="btn btn-coral">Kirim Bukti Pembayaran ↗</button>
                </form>
                <?php if ($o['proof_image']): ?>
                    <a href="<?=e($o['proof_image'])?>" target="_blank" class="muted" style="display:block;margin-top:10px">🔍 Lihat bukti yang telah diunggah</a>
                <?php endif; ?>
            <?php endif; ?>
        </aside>
    </div>
</section>
<?php
    }
} elseif ($page === 'admin') {
    $u = requireLogin('admin');
    $tab = (string)($_GET['tab'] ?? 'overview');
    $allOrders = all('SELECT o.*, u.email FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.id DESC');
    $paidOrdersSum = (int)one("SELECT COALESCE(SUM(total),0) n FROM orders WHERE payment_status='paid'")['n'];
    $pendingQrisCount = (int)one("SELECT COUNT(*) n FROM orders WHERE payment_status='waiting_verification'")['n'];
    $historicalCodPending = (int)one("SELECT COUNT(*) n FROM orders WHERE delivery_status='delivered' AND payment_method='cod' AND payment_status='cod_pending'")['n'];
    $allProducts = all('SELECT * FROM products ORDER BY id ASC');

    // Keuangan & Indikator Laba
    $manualIncome = (int)one("SELECT COALESCE(SUM(amount),0) n FROM cash_flows WHERE type='income'")['n'];
    $totalExpense = (int)one("SELECT COALESCE(SUM(amount),0) n FROM cash_flows WHERE type='expense'")['n'];
    $totalIncome = $paidOrdersSum + $manualIncome;
    $estimatedProfit = $totalIncome - $totalExpense;
?>
<section class="dashboard-page">
    <div class="dashboard-head">
        <div>
            <span class="eyebrow teal">MANAGEMENT STUDIO</span>
            <h1>Admin <em>Dashboard.</em></h1>
            <p>Pantau penjualan, kelola keuangan & stok produk, atur pre-order, dan layani pelanggan.</p>
        </div>
        <span class="role-label">🔐 ADMIN TOKO</span>
    </div>

    <div class="dash-tabs">
        <?php foreach ([
            'overview' => 'Ringkasan & Laba',
            'orders' => 'Pesanan & QRIS',
            'finance' => 'Pencatatan Keuangan',
            'products' => 'Master Produk',
            'reviews' => 'Testimoni',
            'settings' => 'Pengaturan Toko'
        ] as $k => $v): ?>
            <a class="<?=$tab === $k ? 'active' : ''?>" href="<?=url('admin', ['tab' => $k])?>"><?=e($v)?></a>
        <?php endforeach; ?>
    </div>

    <?php if ($tab === 'overview'): ?>
        <?php if ($historicalCodPending > 0): ?>
            <p class="alert">⚠ Ada <?=$historicalCodPending?> pesanan lama berstatus terkirim tetapi COD belum dikonfirmasi lunas. Data asli dipertahankan (tidak otomatis dianggap dibayar). Kurir dapat merekonsiliasi hanya setelah uang benar-benar diterima.</p>
        <?php endif; ?>
        <div class="stats-grid">
            <div class="stat">
                <span>Total Pemasukan (Omzet + Manual)</span>
                <strong><?=money($totalIncome)?></strong>
                <small>Pesanan Lunas: <?=money($paidOrdersSum)?> · Manual: <?=money($manualIncome)?></small>
            </div>
            <div class="stat">
                <span>Total Pengeluaran / Modal</span>
                <strong style="color:#b04a2b"><?=money($totalExpense)?></strong>
                <small>Dicatat di menu Keuangan</small>
            </div>
            <div class="stat" style="background:<?=$estimatedProfit >= 0 ? '#e8f6f3' : '#fdeeee'?>">
                <span>Estimasi Keuntungan</span>
                <strong style="color:<?=$estimatedProfit >= 0 ? 'var(--teal)' : '#b04a2b'?>"><?=money($estimatedProfit)?></strong>
                <small>Pemasukan – Pengeluaran</small>
            </div>
            <div class="stat">
                <span>Menunggu Verifikasi QRIS</span>
                <strong style="color:#c26a2e"><?=$pendingQrisCount?></strong>
                <small>Perlu tindakan admin</small>
            </div>
        </div>

        <div class="panel profit-info-panel">
            <h3>📊 Indikator Keuntungan & Transparansi Keuangan</h3>
            <div class="profit-calculation-box">
                <p><strong>Rumus & Rincian Perhitungan Keuntungan:</strong></p>
                <ul>
                    <li><strong>Total Pemasukan (<?=money($totalIncome)?>)</strong> = Omzet pesanan berstatus lunas (<?=money($paidOrdersSum)?>) + Pemasukan manual lainnya (<?=money($manualIncome)?>).</li>
                    <li><strong>Total Pengeluaran / Modal (<?=money($totalExpense)?>)</strong> = Seluruh catatan modal operasional, bahan baku, kemasan, dan pengeluaran harian yang diinput admin.</li>
                    <li><strong>Estimasi Keuntungan Bersih = <?=money($estimatedProfit)?></strong> (Total Pemasukan dikurangi Total Pengeluaran).</li>
                </ul>
                <div class="profit-disclaimer alert">
                    ℹ <strong>Keterangan Data Modal:</strong> Harga jual produk tidak dianggap sebagai modal. Karena Harga Pokok Produksi (HPP/modal per satuan porsi) belum diatur secara spesifik pada masing-masing produk, sistem menghitung keuntungan riil berdasarkan perbandingan total pemasukan dan total pengeluaran operasional/modal harian yang dicatat. Pastikan Anda rutin mencatat seluruh pembelanjaan modal pada tab <strong>Pencatatan Keuangan</strong> untuk mendapatkan laporan laba yang akurat.
                </div>
            </div>
        </div>

        <div class="panel">
            <div class="panel-title">
                <h3>Pesanan Terbaru</h3>
                <a href="<?=url('admin', ['tab' => 'orders'])?>" class="btn btn-outline btn-small">Lihat Semua Pesanan & Filter ↗</a>
            </div>
            <?php renderOrders(array_slice($allOrders, 0, 8), true); ?>
        </div>

    <?php elseif ($tab === 'orders'): ?>
        <?php
        // Filter orders
        $fPay = (string)($_GET['payment_status'] ?? 'all');
        $fDel = (string)($_GET['delivery_status'] ?? 'all');
        $fProd = (int)($_GET['product_id'] ?? 0);
        $fFrom = (string)($_GET['from'] ?? '');
        $fTo = (string)($_GET['to'] ?? '');

        $w = [];
        $p = [];
        if ($fPay !== '' && $fPay !== 'all') {
            $w[] = 'o.payment_status = ?';
            $p[] = $fPay;
        }
        if ($fDel !== '' && $fDel !== 'all') {
            $w[] = 'o.delivery_status = ?';
            $p[] = $fDel;
        }
        if ($fProd > 0) {
            $w[] = 'EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id AND oi.product_id = ?)';
            $p[] = $fProd;
        }
        if ($fFrom !== '' && validDate($fFrom)) {
            $w[] = 'DATE(o.created_at) >= ?';
            $p[] = $fFrom;
        }
        if ($fTo !== '' && validDate($fTo)) {
            $w[] = 'DATE(o.created_at) <= ?';
            $p[] = $fTo;
        }

        $orderSql = 'SELECT DISTINCT o.*, u.email FROM orders o JOIN users u ON u.id = o.user_id';
        if ($w) $orderSql .= ' WHERE ' . implode(' AND ', $w);
        $orderSql .= ' ORDER BY o.id DESC';
        $filteredOrders = all($orderSql, $p);
        ?>
        <div class="panel">
            <div class="panel-title">
                <h3>Semua Pesanan & Filter</h3>
                <a class="btn btn-dark btn-small" href="<?=url('export', array_filter(['from' => $fFrom ?: date('Y-m-01'), 'to' => $fTo ?: date('Y-m-d'), 'payment_status' => $fPay !== 'all' ? $fPay : null, 'delivery_status' => $fDel !== 'all' ? $fDel : null, 'product_id' => $fProd ?: null]))?>">
                    ⬇ Unduh Rekap Excel (.xls)
                </a>
            </div>

            <form class="filters" method="get">
                <input type="hidden" name="page" value="admin">
                <input type="hidden" name="tab" value="orders">
                <label>Status Pembayaran
                    <select name="payment_status">
                        <option value="all">Semua Status</option>
                        <option value="waiting_verification" <?=$fPay === 'waiting_verification' ? 'selected' : ''?>>Verifikasi QRIS</option>
                        <option value="pending_qris" <?=$fPay === 'pending_qris' ? 'selected' : ''?>>Menunggu Bukti QRIS</option>
                        <option value="pending_midtrans" <?=$fPay === 'pending_midtrans' ? 'selected' : ''?>>Menunggu Midtrans</option>
                        <option value="failed_midtrans" <?=$fPay === 'failed_midtrans' ? 'selected' : ''?>>Midtrans Gagal/Kedaluwarsa</option>
                        <option value="refunded_midtrans" <?=$fPay === 'refunded_midtrans' ? 'selected' : ''?>>Midtrans Dikembalikan</option>
                        <option value="partial_refund_midtrans" <?=$fPay === 'partial_refund_midtrans' ? 'selected' : ''?>>Midtrans Refund Sebagian</option>
                        <option value="paid" <?=$fPay === 'paid' ? 'selected' : ''?>>Dibayar (Lunas)</option>
                        <option value="cod_pending" <?=$fPay === 'cod_pending' ? 'selected' : ''?>>COD Belum Dibayar</option>
                    </select>
                </label>
                <label>Status Pengiriman
                    <select name="delivery_status">
                        <option value="all">Semua Pengiriman</option>
                        <option value="pending" <?=$fDel === 'pending' ? 'selected' : ''?>>Pending</option>
                        <option value="processing" <?=$fDel === 'processing' ? 'selected' : ''?>>Diproses</option>
                        <option value="shipping" <?=$fDel === 'shipping' ? 'selected' : ''?>>Sedang Dikirim</option>
                        <option value="delivered" <?=$fDel === 'delivered' ? 'selected' : ''?>>Terkirim</option>
                        <option value="cancelled" <?=$fDel === 'cancelled' ? 'selected' : ''?>>Dibatalkan</option>
                    </select>
                </label>
                <label>Varian Produk
                    <select name="product_id">
                        <option value="0">Semua Varian</option>
                        <?php foreach ($allProducts as $pr): ?>
                            <option value="<?=$pr['id']?>" <?=$fProd === (int)$pr['id'] ? 'selected' : ''?>>Tahu <?=e($pr['name'])?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Dari Tanggal
                    <input type="date" name="from" value="<?=e($fFrom)?>">
                </label>
                <label>Sampai Tanggal
                    <input type="date" name="to" value="<?=e($fTo)?>">
                </label>
                <button type="submit" class="btn btn-coral">Terapkan Filter</button>
                <a href="<?=url('admin', ['tab' => 'orders'])?>" class="btn btn-outline">Reset</a>
            </form>

            <p class="muted">Ditemukan <strong><?=count($filteredOrders)?></strong> pesanan sesuai kriteria filter.</p>
            <?php renderOrders($filteredOrders, true); ?>
        </div>

    <?php elseif ($tab === 'finance'): ?>
        <?php
        $dateFrom = (string)($_GET['date_from'] ?? date('Y-m-01'));
        $dateTo = (string)($_GET['date_to'] ?? date('Y-m-d'));
        if (!validDate($dateFrom)) $dateFrom = date('Y-m-01');
        if (!validDate($dateTo)) $dateTo = date('Y-m-d');

        $finTransactions = all('SELECT * FROM cash_flows WHERE date >= ? AND date <= ? ORDER BY date DESC, id DESC', [$dateFrom, $dateTo]);
        $periodIncome = (int)one("SELECT COALESCE(SUM(amount), 0) n FROM cash_flows WHERE type='income' AND date >= ? AND date <= ?", [$dateFrom, $dateTo])['n'];
        $periodExpense = (int)one("SELECT COALESCE(SUM(amount), 0) n FROM cash_flows WHERE type='expense' AND date >= ? AND date <= ?", [$dateFrom, $dateTo])['n'];
        $periodSales = (int)one("SELECT COALESCE(SUM(total),0) n FROM orders WHERE payment_status='paid' AND DATE(COALESCE(paid_at,created_at)) BETWEEN ? AND ?", [$dateFrom,$dateTo])['n'];
        $periodProfit = $periodSales + $periodIncome - $periodExpense;
        $salesByDay = all("SELECT DATE(COALESCE(paid_at,created_at)) day, SUM(total) amount FROM orders WHERE payment_status='paid' AND DATE(COALESCE(paid_at,created_at)) BETWEEN ? AND ? GROUP BY DATE(COALESCE(paid_at,created_at))",[$dateFrom,$dateTo]);
        $cashByDay = all("SELECT date day, SUM(CASE WHEN type='income' THEN amount ELSE 0 END) income, SUM(CASE WHEN type='expense' THEN amount ELSE 0 END) expense FROM cash_flows WHERE date BETWEEN ? AND ? GROUP BY date", [$dateFrom,$dateTo]);
        $dailyReport = [];
        foreach ($salesByDay as $dayRow) {
            $day = $dayRow['day'];
            $dailyReport[$day] = ['sales' => (int)$dayRow['amount'], 'income' => 0, 'expense' => 0];
        }
        foreach ($cashByDay as $dayRow) {
            $day = $dayRow['day'];
            $dailyReport[$day] ??= ['sales' => 0, 'income' => 0, 'expense' => 0];
            $dailyReport[$day]['income'] = (int)$dayRow['income'];
            $dailyReport[$day]['expense'] = (int)$dayRow['expense'];
        }
        krsort($dailyReport);
        ?>
        <div class="stats-grid">
            <div class="stat">
                <span>Pemasukan Manual (Periode)</span>
                <strong style="color:var(--teal)"><?=money($periodIncome)?></strong>
                <small><?=e($dateFrom)?> s/d <?=e($dateTo)?></small>
            </div>
            <div class="stat">
                <span>Pengeluaran / Modal (Periode)</span>
                <strong style="color:#b04a2b"><?=money($periodExpense)?></strong>
                <small><?=e($dateFrom)?> s/d <?=e($dateTo)?></small>
            </div>
            <div class="stat">
                <span>Omzet Pesanan Lunas (Periode)</span>
                <strong><?=money($periodSales)?></strong>
                <small>Tanggal pembayaran; untuk data lama tanpa tanggal bayar, digunakan tanggal order.</small>
            </div>
            <div class="stat">
                <span>Estimasi Laba Periode</span>
                <strong><?=money($periodProfit)?></strong>
                <small>Omzet lunas + pemasukan manual − pengeluaran/modal</small>
            </div>
        </div>

        <div class="panel">
            <h3>Ringkasan Pemasukan & Pengeluaran Harian</h3>
            <p class="muted">Estimasi laba = penjualan yang telah lunas + pemasukan manual tambahan − seluruh pengeluaran/modal tercatat. Pemasukan manual bukan pengulangan omzet penjualan. Data lama tanpa waktu pembayaran dikelompokkan menggunakan tanggal pemesanan.</p>
            <div class="table-scroll"><table>
                <thead><tr><th>Tanggal</th><th>Penjualan Lunas</th><th>Pemasukan Manual</th><th>Pengeluaran / Modal</th><th>Estimasi Laba</th></tr></thead>
                <tbody>
                <?php foreach ($dailyReport as $day => $d): ?>
                    <?php $dailyProfit = $d['sales'] + $d['income'] - $d['expense']; ?>
                    <tr>
                        <td><?=e($day)?></td>
                        <td><?=money($d['sales'])?></td>
                        <td><?=money($d['income'])?></td>
                        <td><?=money($d['expense'])?></td>
                        <td><b style="color:<?=$dailyProfit >= 0 ? 'var(--teal)' : '#b04a2b'?>"><?=money($dailyProfit)?></b></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$dailyReport): ?><p class="muted" style="padding:12px">Belum ada pemasukan atau pengeluaran pada periode ini.</p><?php endif; ?>
            </div>
        </div>
        <div class="admin-two-col">
            <div class="panel">
                <h3 id="finance-form-title">Catat Transaksi Harian</h3>
                <form method="post" class="form-stack" id="finance-form">
                    <?=token()?>
                    <input type="hidden" name="action" id="fin-action" value="admin_cashflow_add">
                    <input type="hidden" name="id" id="fin-id" value="">
                    
                    <label>Jenis Transaksi
                        <select name="type" id="fin-type" required>
                            <option value="expense">Pengeluaran / Modal Operasional</option>
                            <option value="income">Pemasukan Manual Tambahan</option>
                        </select>
                    </label>
                    <div class="form-grid">
                        <label>Tanggal
                            <input type="date" name="date" id="fin-date" value="<?=date('Y-m-d')?>" required>
                        </label>
                        <label>Nominal (Rp)
                            <input type="number" min="1" step="1" name="amount" id="fin-amount" required placeholder="Nominal pemasukan/pengeluaran yang sebenarnya">
                        </label>
                    </div>
                    <label>Kategori
                        <input list="category-suggestions" name="category" id="fin-category" required placeholder="Contoh: Pembelian Bahan Baku Tahu, Minyak Goreng, Bumbu, dll.">
                        <datalist id="category-suggestions">
                            <option value="Bahan Baku Tahu">
                            <option value="Minyak Goreng & Gas">
                            <option value="Bumbu & Perasa">
                            <option value="Kemasan / Box / Plastik">
                            <option value="Transportasi & Ongkos">
                            <option value="Peralatan Dapur">
                            <option value="Modal Awal">
                            <option value="Pemasukan Lainnya">
                        </datalist>
                    </label>
                    <label>Keterangan / Catatan
                        <textarea name="note" id="fin-note" rows="2" placeholder="Catatan opsional mengenai pembelian/pemasukan ini"></textarea>
                    </label>
                    <button class="btn btn-coral" id="fin-submit">Simpan Transaksi ↗</button>
                    <button type="button" class="btn btn-outline" id="fin-reset" style="display:none">Batal Edit</button>
                </form>
            </div>

            <div class="panel">
                <div class="panel-title">
                    <h3>Riwayat Transaksi Keuangan</h3>
                </div>
                <form class="filters" method="get">
                    <input type="hidden" name="page" value="admin">
                    <input type="hidden" name="tab" value="finance">
                    <label>Dari Tanggal
                        <input type="date" name="date_from" value="<?=e($dateFrom)?>">
                    </label>
                    <label>Sampai Tanggal
                        <input type="date" name="date_to" value="<?=e($dateTo)?>">
                    </label>
                    <button type="submit" class="btn btn-dark btn-small">Tampilkan Periode</button>
                </form>

                <div class="table-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>Jenis</th>
                                <th>Kategori & Keterangan</th>
                                <th>Nominal</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($finTransactions as $cf): ?>
                                <tr>
                                    <td><?=e($cf['date'])?></td>
                                    <td>
                                        <span class="status-chip <?=$cf['type'] === 'income' ? 'blue' : ''?>" style="background:<?=$cf['type'] === 'income' ? '#e2f4f1' : '#ffe8e2'?>;color:<?=$cf['type'] === 'income' ? '#0d767d' : '#b04a2b'?>">
                                            <?=$cf['type'] === 'income' ? 'Pemasukan' : 'Pengeluaran/Modal'?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?=e($cf['category'])?></strong>
                                        <?php if ($cf['note']): ?>
                                            <small><?=e($cf['note'])?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><b><?=money($cf['amount'])?></b></td>
                                    <td>
                                        <div class="table-actions">
                                            <button type="button" class="btn-edit-cf" data-json="<?=e(json_encode($cf, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG))?>">Edit</button>
                                            <form method="post" style="display:inline" data-confirm-form="Hapus catatan transaksi ini?">
                                                <?=token()?>
                                                <input type="hidden" name="action" value="admin_cashflow_delete">
                                                <input type="hidden" name="id" value="<?=$cf['id']?>">
                                                <button style="background:#ffe8e2;color:#b04a2b">Hapus</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (!$finTransactions): ?>
                        <p class="muted" style="padding:15px">Belum ada transaksi yang dicatat untuk periode ini.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'products'): ?>
        <div class="admin-two-col">
            <div class="panel">
                <h3>Tambah / Edit Varian Produk</h3>
                <form method="post" enctype="multipart/form-data" class="form-stack" id="product-form">
                    <?=token()?>
                    <input type="hidden" name="action" value="admin_product">
                    <input type="hidden" name="id" id="edit-id" value="">
                    <label>Nama Varian Rasa
                        <input name="name" id="edit-name" required placeholder="Contoh: Keju, Balado, dll.">
                    </label>
                    <label>Deskripsi
                        <textarea name="description" id="edit-description" required placeholder="Deskripsi rasa tahu crispy"></textarea>
                    </label>
                    <div class="form-grid">
                        <label>Harga Normal (Rp)
                            <input type="number" min="1" step="1" name="price" id="edit-price" required>
                        </label>
                        <label>Stok Pre-order (porsi)
                            <input type="number" min="0" name="stock" id="edit-stock" required>
                        </label>
                        <label>Diskon (%)
                            <input type="number" min="0" max="100" name="discount" id="edit-discount" value="0" required>
                        </label>
                        <label>Foto Produk (opsional)
                            <input type="file" name="image" accept="image/jpeg,image/png,image/webp">
                        </label>
                    </div>
                    <label class="check-line">
                        <input type="checkbox" name="active" id="edit-active" checked> Tampilkan di Menu (Aktif)
                    </label>
                    <button class="btn btn-coral">Simpan Produk ↗</button>
                    <button type="reset" class="btn btn-outline" id="product-reset">Bersihkan Form</button>
                </form>
            </div>

            <div class="panel">
                <h3>Daftar Varian Produk</h3>
                <?php foreach ($allProducts as $p): ?>
                    <div class="manage-product">
                        <div>
                            <b>Tahu <?=e($p['name'])?></b>
                            <p>
                                Normal: <?=money($p['price'])?>
                                <?php if ($p['discount'] > 0): ?>
                                    · Net: <b><?=money(discountPrice($p))?></b> (Diskon <?=$p['discount']?>%)
                                <?php endif; ?>
                                · Stok: <?=$p['stock']?>
                                · <?=$p['active'] ? '<span class="status-chip blue">Aktif</span>' : '<span class="status-chip">Nonaktif</span>'?>
                                <?php if (in_array((int)$p['id'], bestsellerProductIds(), true)): ?>· <span class="status-chip">★ Best Seller (Otomatis)</span><?php endif; ?>
                            </p>
                        </div>
                        <button class="btn btn-outline btn-small edit-product" type="button" data-product="<?=e(json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG))?>">Edit</button>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

    <?php elseif ($tab === 'reviews'): ?>
        <div class="panel">
            <h3>Kelola Testimoni & Balasan</h3>
            <?php
            $reviews = all('SELECT r.*, u.name, p.name product FROM reviews r JOIN users u ON u.id=r.user_id JOIN products p ON p.id=r.product_id ORDER BY r.id DESC');
            if (!$reviews) echo '<p>Belum ada testimoni dari pembeli.</p>';
            foreach ($reviews as $r):
            ?>
                <div class="manage-review">
                    <b><?=e($r['name'])?> · Tahu <?=e($r['product'])?> · <?=str_repeat('★', (int)$r['rating'])?></b>
                    <p>“<?=e($r['comment'])?>”</p>
                    <form method="post" class="reply-form">
                        <?=token()?>
                        <input type="hidden" name="action" value="admin_review">
                        <input type="hidden" name="id" value="<?=$r['id']?>">
                        <input name="reply" value="<?=e($r['reply'] ?? '')?>" placeholder="Tulis balasan admin...">
                        <button class="btn btn-dark btn-small" name="decision" value="reply">Balas</button>
                        <button class="btn btn-outline btn-small" name="decision" value="delete" data-confirm="Hapus testimoni ini?">Hapus</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>

    <?php elseif ($tab === 'settings'): ?>
        <div class="admin-two-col">
            <div class="panel">
                <h3>⚙ Aturan Pre-order & Lokasi Offline</h3>
                <form method="post" class="form-stack">
                    <?=token()?>
                    <input type="hidden" name="action" value="admin_settings">
                    
                    <label>Minimal Waktu Pemesanan Pre-order (H-berapa hari)
                        <input type="number" min="0" max="30" name="preorder_min_days" value="<?=preorderMinDays()?>" required>
                        <small class="muted">Contoh: Isi <code>1</code> untuk minimal H-1 (paling cepat besok). Isi <code>0</code> jika bisa hari yang sama. Isi <code>2</code> untuk H-2.</small>
                    </label>

                    <hr style="margin:20px 0;border:0;border-top:1px solid var(--line)">
                    <h4>📍 Lokasi Penjualan Offline</h4>
                    <p class="muted">Informasi ini akan ditampilkan pada beranda website untuk memudahkan pelanggan yang ingin membeli secara offline langsung di tempat.</p>

                    <label>Nama Stand / Outlet Offline
                        <input type="text" name="offline_location_name" value="<?=e(setting('offline_location_name'))?>" placeholder="Contoh: Outlet Tahu Kriuk Kampus UTM">
                    </label>

                    <label>Alamat Lengkap Outlet
                        <textarea name="offline_location_address" rows="3" placeholder="Masukkan alamat outlet yang sebenarnya"><?=e(setting('offline_location_address'))?></textarea>
                    </label>

                    <label>Petunjuk Lokasi & Jam Operasional
                        <textarea name="offline_location_notes" rows="2" placeholder="Contoh: Buka setiap hari pukul 10.00 - 21.00 WIB. Lokasi di seberang gerbang utama kampus."><?=e(setting('offline_location_notes'))?></textarea>
                    </label>

                    <button class="btn btn-coral" style="margin-top:15px">Simpan Pengaturan Toko ↗</button>
                </form>
            </div>

            <div class="panel">
                <h3>QRIS Resmi Merchant Toko</h3>
                <p class="muted">Unggah gambar QRIS merchant resmi dari penyedia pembayaran (QRIS statis). Gambar ini akan otomatis muncul pada saat pembeli memilih metode pembayaran QRIS di checkout.</p>
                <?php if (setting('qris_image')): ?>
                    <img class="qr-image" src="<?=e(setting('qris_image'))?>" alt="QRIS terpasang">
                <?php else: ?>
                    <p class="alert">Belum ada gambar QRIS yang diunggah.</p>
                <?php endif; ?>
                <form method="post" enctype="multipart/form-data" class="form-stack">
                    <?=token()?>
                    <input type="hidden" name="action" value="admin_qris">
                    <label>Ganti / Unggah Gambar QRIS (JPG/PNG/WEBP, maks 3MB)
                        <input type="file" name="qris" accept="image/png,image/jpeg,image/webp" required>
                    </label>
                    <button class="btn btn-coral">Unggah QRIS ↗</button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php
} elseif ($page === 'courier') {
    $u = requireLogin('courier');
    $orders = all("SELECT * FROM orders WHERE delivery_status NOT IN ('delivered','cancelled') OR (delivery_status='delivered' AND payment_method='cod' AND payment_status='cod_pending') ORDER BY preorder_date ASC, id DESC");
?>
<section class="dashboard-page">
    <div class="dashboard-head">
        <div>
            <span class="eyebrow teal">DELIVERY CENTRAL</span>
            <h1>Panel <em>kurir.</em></h1>
            <p>Perbarui status pengiriman dan catat konfirmasi uang pembayaran COD yang telah diterima.</p>
        </div>
        <span class="role-label">🛵 KURIR TOKO</span>
    </div>
    <div class="courier-grid">
        <?php foreach ($orders as $o): ?>
            <article class="panel courier-card">
                <div class="panel-title">
                    <h3>#TK-<?=str_pad((string)$o['id'], 5, '0', STR_PAD_LEFT)?></h3>
                    <span class="status-chip blue"><?=e(badge($o['delivery_status']))?></span>
                </div>
                <p><b><?=e($o['customer_name'])?></b> · <a href="tel:<?=e($o['phone'])?>"><?=e($o['phone'])?></a></p>
                <p>📍 <?=e($o['address'])?>, <?=e($o['village'])?>, <?=e($o['district'])?></p>
                <?php if ($o['latitude'] !== null && $o['longitude'] !== null): ?>
                    <a href="https://www.google.com/maps/dir/?api=1&destination=<?=e($o['latitude'])?>,<?=e($o['longitude'])?>" target="_blank" rel="noopener">🗺 Buka Navigasi Google Maps ↗</a>
                <?php endif; ?>
                <div class="courier-meta">
                    <span>Jadwal PO: <strong><?=e($o['preorder_date'])?></strong></span>
                    <b><?=money($o['total'])?></b>
                </div>
                <p>Metode: <strong><?=strtoupper($o['payment_method'])?></strong> — <span class="status-chip"><?=e(badge($o['payment_status']))?></span></p>
                <div class="courier-buttons">
                    <?php if ($o['payment_method'] === 'cod' && $o['payment_status'] === 'cod_pending'): ?>
                        <form method="post">
                            <?=token()?>
                            <input type="hidden" name="action" value="courier_status">
                            <input type="hidden" name="id" value="<?=$o['id']?>">
                            <button class="btn btn-coral btn-small" name="decision" value="cod_paid" data-confirm="Konfirmasi uang tunai COD sebesar <?=e(money($o['total']))?> sudah diterima?">✓ COD Sudah Dibayar</button>
                        </form>
                    <?php endif; ?>
                    <?php
                    $next = ['pending' => 'processing', 'processing' => 'shipping', 'shipping' => 'delivered'][$o['delivery_status']] ?? null;
                    $canProgress = $next && ($o['payment_status'] === 'paid' || ($o['payment_method'] === 'cod' && $next !== 'delivered'));
                    if ($canProgress):
                    ?>
                        <form method="post">
                            <?=token()?>
                            <input type="hidden" name="action" value="courier_status">
                            <input type="hidden" name="id" value="<?=$o['id']?>">
                            <button class="btn btn-dark btn-small" name="decision" value="<?=$next?>">
                                <?=e(['processing' => 'Mulai Proses Goreng', 'shipping' => 'Mulai Pengiriman', 'delivered' => 'Pesanan Sudah Diterima'][$next])?> ↗
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($o['payment_method'] === 'cod' && $o['payment_status'] !== 'paid' && $o['delivery_status'] === 'shipping'): ?>
                        <button type="button" class="btn btn-outline btn-small" disabled title="Kurir harus mengonfirmasi pembayaran COD terlebih dahulu">Pesanan Sudah Diterima (menunggu COD)</button>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if (!$orders): ?>
        <div class="empty">
            <h2>Tidak ada pengiriman aktif saat ini 🎉</h2>
            <p>Semua pesanan telah berhasil diantar atau belum ada pesanan baru.</p>
        </div>
    <?php endif; ?>
</section>
<?php
} else {
    http_response_code(404);
    echo '<div class="inner-page"><h1>Halaman tidak ditemukan</h1><a href="' . url() . '">Kembali ke beranda</a></div>';
}
footHtml();