<?php
declare(strict_types=1);
/**
 * Integrasi Midtrans Snap SANDBOX untuk pesanan Tahu Kriuk.
 * File ini dimuat oleh index.php dan midtrans-notification.php setelah bootstrap.php.
 * Server Key hanya dipakai di server, tidak pernah dikirim ke browser.
 */

function midtransConfig(): array {
    $file = __DIR__ . '/midtrans-config.php';
    $local = is_file($file) ? require $file : [];
    if (!is_array($local)) $local = [];
    return [
        'server_key' => trim((string)(getenv('MIDTRANS_SERVER_KEY') ?: ($local['server_key'] ?? ''))),
        'client_key' => trim((string)(getenv('MIDTRANS_CLIENT_KEY') ?: ($local['client_key'] ?? ''))),
    ];
}

function midtransConfigured(): bool {
    $c = midtransConfig();
    return $c['server_key'] !== '' && $c['client_key'] !== ''
        && !str_contains($c['server_key'], 'GANTI_') && !str_contains($c['client_key'], 'GANTI_');
}

function midtransClientKey(): string {
    return midtransConfig()['client_key'];
}

function midtransRequireConfig(): array {
    if (!midtransConfigured()) {
        throw new RuntimeException('Midtrans Sandbox belum dikonfigurasi. Isi midtrans-config.php dengan Server Key dan Client Key Sandbox.');
    }
    return midtransConfig();
}

/** Panggilan REST API langsung (tanpa Composer), khusus ke host Sandbox tetap. */
function midtransRequest(string $method, string $url, ?array $data = null): array {
    $config = midtransRequireConfig();
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi cURL PHP belum aktif. Aktifkan extension=curl di php.ini XAMPP.');
    }
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('Gagal menyiapkan koneksi ke Midtrans.');
    $headers = [
        'Accept: application/json',
        'Authorization: Basic ' . base64_encode($config['server_key'] . ':'),
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $options[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        // Hindari mencetak Server Key atau payload sensitif dalam pesan.
        throw new RuntimeException('Koneksi HTTPS Midtrans gagal. Periksa internet, SSL certificate (cacert.pem), dan ekstensi cURL. ' . substr($error, 0, 160));
    }
    $json = json_decode($body, true);
    if ($http < 200 || $http >= 300 || !is_array($json)) {
        $statusMessage = is_array($json) ? (string)($json['error_messages'][0] ?? $json['status_message'] ?? '') : '';
        if ($http === 404 && $method === 'GET') {
            throw new RuntimeException('Status pembayaran belum tersedia di Midtrans. Selesaikan pilihan metode pembayaran di Snap terlebih dahulu.');
        }
        throw new RuntimeException('Midtrans Sandbox mengembalikan HTTP ' . $http . ($statusMessage !== '' ? ': ' . substr($statusMessage, 0, 180) : '. Periksa kunci Sandbox dan konfigurasi merchant.'));
    }
    return $json;
}

/** Status Midtrans -> status pembayaran internal. Tidak percaya callback browser. */
function midtransPaymentStatus(string $transactionStatus, string $fraudStatus = ''): ?string {
    if ($transactionStatus === 'settlement' || $transactionStatus === 'capture') {
        return in_array($fraudStatus, ['', 'accept'], true) ? 'paid' : 'pending_midtrans';
    }
    return match ($transactionStatus) {
        'pending', 'authorize' => 'pending_midtrans',
        'expire', 'cancel', 'deny', 'failure' => 'failed_midtrans',
        'refund', 'chargeback' => 'refunded_midtrans',
        'partial_refund', 'partial_chargeback' => 'partial_refund_midtrans',
        default => null,
    };
}

function midtransSignatureValid(array $body, string $serverKey): bool {
    foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $key) {
        if (!isset($body[$key]) || !is_string($body[$key])) return false;
    }
    $expected = hash('sha512', $body['order_id'] . $body['status_code'] . $body['gross_amount'] . $serverKey);
    return hash_equals($expected, $body['signature_key']);
}

/** Nominal persis: 10000.00 = 10000 rupiah, tanpa float rounding ambigu. */
function midtransAmountMatches(string $grossAmount, int $orderTotal): bool {
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $grossAmount)) return false;
    $parts = explode('.', $grossAmount);
    $cents = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '0', 2, '0');
    return $orderTotal >= 0 && $cents === $orderTotal * 100;
}

/** Simpan status dari sumber tepercaya: webhook signature valid atau API status terautentikasi. */
function midtransApplyPayment(array $result): string {
    $externalId = (string)($result['order_id'] ?? '');
    $incoming = (string)($result['transaction_status'] ?? '');
    $amount = (string)($result['gross_amount'] ?? '');
    $paymentStatus = midtransPaymentStatus($incoming, (string)($result['fraud_status'] ?? ''));
    if ($externalId === '' || $paymentStatus === null) {
        throw new InvalidArgumentException('Data atau status pembayaran Midtrans tidak dikenal.');
    }
    db()->beginTransaction();
    try {
        $order = one('SELECT * FROM orders WHERE midtrans_order_id=? FOR UPDATE', [$externalId]);
        if (!$order || $order['payment_method'] !== 'midtrans') {
            throw new InvalidArgumentException('Order ID tidak cocok dengan pesanan Midtrans.');
        }
        if (!midtransAmountMatches($amount, (int)$order['total'])) {
            throw new InvalidArgumentException('Nominal Midtrans tidak sama dengan total pesanan.');
        }
        $previous = (string)$order['payment_status'];
        // Webhook berulang/terlambat tidak boleh menurunkan status lunas atau refund.
        $isReversal = in_array($paymentStatus, ['refunded_midtrans', 'partial_refund_midtrans'], true);
        $alreadyReversed = in_array($previous, ['refunded_midtrans', 'partial_refund_midtrans'], true);
        $ignore = (($previous === 'paid' && !$isReversal && $paymentStatus !== 'paid')
            || ($alreadyReversed && !$isReversal));
        if (!$ignore) {
            q('UPDATE orders SET payment_status=?, paid_at=CASE WHEN ? = ? THEN COALESCE(paid_at, NOW()) ELSE paid_at END, midtrans_status=?, midtrans_payment_type=?, midtrans_transaction_id=?, midtrans_updated_at=NOW() WHERE id=?', [
                $paymentStatus, $paymentStatus, 'paid', $incoming,
                substr((string)($result['payment_type'] ?? ''), 0, 50) ?: null,
                substr((string)($result['transaction_id'] ?? ''), 0, 100) ?: null,
                $order['id']
            ]);
        }
        db()->commit();
        return $ignore ? $previous : $paymentStatus;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function midtransFetchStatus(string $externalId): array {
    if (!preg_match('/^[a-zA-Z0-9_.~\-]{1,50}$/D', $externalId)) {
        throw new RuntimeException('Order ID Midtrans tidak valid.');
    }
    return midtransRequest('GET', 'https://api.sandbox.midtrans.com/v2/' . rawurlencode($externalId) . '/status');
}

function midtransSyncOrder(int $orderId, int $userId): string {
    $order = one('SELECT * FROM orders WHERE id=? AND user_id=? AND payment_method=?', [$orderId, $userId, 'midtrans']);
    if (!$order) throw new RuntimeException('Pesanan Midtrans tidak ditemukan.');
    if (!$order['midtrans_order_id']) throw new RuntimeException('Pembayaran belum dimulai. Klik Bayar Sekarang.');
    return midtransApplyPayment(midtransFetchStatus((string)$order['midtrans_order_id']));
}

function midtransStartOrder(int $orderId, int $userId): string {
    midtransRequireConfig();
    db()->beginTransaction();
    try {
        $order = one('SELECT * FROM orders WHERE id=? AND user_id=? FOR UPDATE', [$orderId, $userId]);
        if (!$order || $order['payment_method'] !== 'midtrans') {
            throw new RuntimeException('Pesanan bukan pembayaran Midtrans Anda.');
        }
        if ($order['payment_status'] === 'paid' || in_array($order['payment_status'], ['refunded_midtrans', 'partial_refund_midtrans'], true)) {
            throw new RuntimeException('Pembayaran sudah selesai atau perlu penanganan admin.');
        }
        if ((int)$order['total'] < 1) throw new RuntimeException('Total pembayaran Midtrans harus lebih dari Rp 0.');
        if ($order['payment_status'] === 'failed_midtrans') {
            // Retry memakai order_id baru agar tidak ditolak sebagai duplikat.
            // Status gagal hanya ditetapkan oleh webhook terverifikasi / API GET.
            $newExternalId = 'TK-' . $orderId . '-' . bin2hex(random_bytes(5));
            q('UPDATE orders SET midtrans_order_id=?, midtrans_snap_token=NULL, midtrans_status=NULL, payment_status=? WHERE id=?', [
                $newExternalId, 'pending_midtrans', $orderId
            ]);
            $order['midtrans_order_id'] = $newExternalId;
            $order['midtrans_snap_token'] = null;
        } elseif (!$order['midtrans_order_id']) {
            $newExternalId = 'TK-' . $orderId . '-' . bin2hex(random_bytes(5));
            q('UPDATE orders SET midtrans_order_id=? WHERE id=?', [$newExternalId, $orderId]);
            $order['midtrans_order_id'] = $newExternalId;
        }
        if (!empty($order['midtrans_snap_token'])) {
            db()->commit();
            return (string)$order['midtrans_snap_token'];
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }

    $lines = orderLines($orderId);
    $items = [];
    $sum = 0;
    foreach ($lines as $line) {
        $price = discountPrice(['price' => $line['unit_price'], 'discount' => $line['discount_percent']]);
        $qty = (int)$line['qty'];
        if ($price === 0) continue; // produk gratis tidak menambah tagihan gateway
        $items[] = [
            'id' => 'P-' . ($line['product_id'] ?? $line['id']),
            'price' => $price,
            'quantity' => $qty,
            'name' => function_exists('mb_substr') ? mb_substr((string)$line['name'], 0, 50) : substr((string)$line['name'], 0, 50),
        ];
        $sum += $price * $qty;
    }
    if ((int)$order['shipping_fee'] > 0) {
        $items[] = ['id' => 'ONGKIR', 'price' => (int)$order['shipping_fee'], 'quantity' => 1, 'name' => 'Ongkos kirim'];
        $sum += (int)$order['shipping_fee'];
    }
    if (!$items || $sum !== (int)$order['total']) {
        throw new RuntimeException('Total rincian produk dan ongkir tidak cocok dengan pesanan.');
    }
    $buyer = one('SELECT email FROM users WHERE id=?', [$userId]);
    $payload = [
        'transaction_details' => ['order_id' => $order['midtrans_order_id'], 'gross_amount' => (int)$order['total']],
        'item_details' => $items,
        'customer_details' => [
            'first_name' => (string)$order['customer_name'],
            'email' => (string)($buyer['email'] ?? ''),
            'phone' => (string)$order['phone'],
        ],
    ];
    $result = midtransRequest('POST', 'https://app.sandbox.midtrans.com/snap/v1/transactions', $payload);
    $snapToken = (string)($result['token'] ?? '');
    if ($snapToken === '') throw new RuntimeException('Midtrans tidak mengembalikan Snap Token.');
    q('UPDATE orders SET midtrans_snap_token=?, midtrans_updated_at=NOW() WHERE id=? AND midtrans_order_id=? AND midtrans_snap_token IS NULL', [
        $snapToken, $orderId, $order['midtrans_order_id']
    ]);
    $saved = one('SELECT midtrans_snap_token FROM orders WHERE id=?', [$orderId]);
    return (string)($saved['midtrans_snap_token'] ?: $snapToken);
}
