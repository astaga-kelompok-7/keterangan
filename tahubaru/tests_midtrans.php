<?php
declare(strict_types=1);
// Tes offline; tidak memerlukan Server Key nyata maupun akses MySQL.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$src = file_get_contents(__DIR__ . '/bootstrap.php');
$cut = strrpos($src, "\ninit();");
if ($cut === false) exit("Struktur bootstrap berubah.\n");
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', substr($src, 0, $cut)));
require_once __DIR__ . '/midtrans.php';
$key = 'SB-Mid-server-TEST-ONLY';
$body = ['order_id' => 'TK-2-abcd', 'status_code' => '200', 'gross_amount' => '25000.00', 'transaction_status' => 'settlement'];
$body['signature_key'] = hash('sha512', $body['order_id'] . $body['status_code'] . $body['gross_amount'] . $key);
$tests = [
    ['Signature SHA512 sah', midtransSignatureValid($body, $key)],
    ['Signature tidak sah: Server Key berbeda', !midtransSignatureValid($body, 'KUNCI_SALAH')],
    ['Signature tidak sah: nominal diubah', !midtransSignatureValid(array_merge($body, ['gross_amount'=>'100.00']), $key)],
    ['Signature tidak sah: order ID diubah', !midtransSignatureValid(array_merge($body, ['order_id'=>'TK-3']), $key)],
    ['Tidak ada signature ditolak', !midtransSignatureValid(['order_id'=>'x'], $key)],
    ['Nominal benar', midtransAmountMatches('25000.00', 25000)],
    ['Nominal berbeda ditolak', !midtransAmountMatches('25001.00', 25000)],
    ['Nominal pecahan rupiah ditolak', !midtransAmountMatches('25000.01', 25000)],
    ['Nominal tidak numerik ditolak', !midtransAmountMatches('25000foo', 25000)],
    ['Snap pending', midtransPaymentStatus('pending') === 'pending_midtrans'],
    ['VA settlement = paid', midtransPaymentStatus('settlement') === 'paid'],
    ['Card capture accept = paid', midtransPaymentStatus('capture', 'accept') === 'paid'],
    ['Card capture challenge tidak otomatis paid', midtransPaymentStatus('capture', 'challenge') === 'pending_midtrans'],
    ['Payment expire = failed', midtransPaymentStatus('expire') === 'failed_midtrans'],
    ['Payment deny = failed', midtransPaymentStatus('deny') === 'failed_midtrans'],
    ['Refund tidak dihitung paid', midtransPaymentStatus('refund') === 'refunded_midtrans'],
    ['Partial refund perlu ditinjau', midtransPaymentStatus('partial_refund') === 'partial_refund_midtrans'],
    ['Status tidak diketahui ditolak', midtransPaymentStatus('wat') === null],
    ['Kurir Midtrans pending diblokir', (function () {
        try { assertCourierAction(['payment_method'=>'midtrans', 'payment_status'=>'pending_midtrans', 'delivery_status'=>'pending'], 'processing'); }
        catch (RuntimeException $e) { return true; }
        return false;
    })()],
    ['Kurir Midtrans paid diizinkan proses', (function () {
        assertCourierAction(['payment_method'=>'midtrans', 'payment_status'=>'paid', 'delivery_status'=>'pending'], 'processing');
        return true;
    })()],
    ['Kurir Midtrans refund diblokir', (function () {
        try { assertCourierAction(['payment_method'=>'midtrans', 'payment_status'=>'refunded_midtrans', 'delivery_status'=>'pending'], 'processing'); }
        catch (RuntimeException $e) { return true; }
        return false;
    })()],
];
$failed = 0;
foreach ($tests as [$name, $ok]) {
    echo ($ok ? '[OK] ' : '[GAGAL] ') . $name . "\n";
    if (!$ok) $failed++;
}
echo count($tests) - $failed . '/' . count($tests) . " pengujian Midtrans berhasil.\n";
exit($failed ? 1 : 0);
