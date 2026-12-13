<?php
declare(strict_types=1);
// Pengujian logika tanpa mengakses database produksi.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// Cegah pemanggilan bootstrap/init saat menguji fungsi murni yang ada pada bootstrap.
$src = file_get_contents(__DIR__ . '/bootstrap.php');
$marker = "\ninit();";
$cut = strrpos($src, $marker);
if ($cut === false) exit("Struktur bootstrap tidak dikenali.\n");
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', substr($src, 0, $cut)));
// Jalankan fungsi renderOrders dari source asli untuk menguji kedua tab admin.
$indexSrc = file_get_contents(__DIR__ . '/index.php');
$renderStart = strpos($indexSrc, 'function renderOrders(');
$renderEnd = strpos($indexSrc, "\n" . '$page = (string)', $renderStart);
if ($renderStart === false || $renderEnd === false) exit("Fungsi renderOrders tidak ditemukan.\n");
eval(substr($indexSrc, $renderStart, $renderEnd - $renderStart));
$demoOrder = [
    'id'=>1, 'created_at'=>'2026-11-21 12:00:00', 'customer_name'=>'Contoh Uji',
    'district'=>'Kamal', 'village'=>'Telang', 'phone'=>'081234567890',
    'preorder_date'=>'2026-12-04','total'=>5000,'payment_status'=>'waiting_verification',
    'delivery_status'=>'pending','payment_method'=>'qris','proof_image'=>'uploads/contoh.png'
];
ob_start(); renderOrders([$demoOrder], true); $orderHtml = ob_get_clean();
ob_start(); renderOrders([], true); $emptyHtml = ob_get_clean();

$tests = [
    ['renderOrders: tabel admin & verifikasi QRIS', str_contains($orderHtml, 'Contoh Uji') && str_contains($orderHtml, 'admin_verify')],
    ['renderOrders: status kosong aman', str_contains($emptyHtml, 'Tidak ada pesanan')],
    ['Gratis: Telang/Kamal', isFreeShipping('Kamal', 'Telang') && shipping('Kamal', 'Telang') === 0],
    ['Gratis: Desa Telang/Kamal', shipping('Kamal', 'Desa Telang') === 0],
    ['Tidak gratis: daerah lain', shipping('Bangkalan', 'Telang') === 8000],
    ['Tidak gratis: Telang Barat', shipping('Kamal', 'Telang Barat') === 8000],
    ['Diskon 10%', discountPrice(['price'=>15000,'discount'=>10]) === 13500],
    ['Diskon 15%', discountPrice(['price'=>14000,'discount'=>15]) === 11900],
    ['Diskon dibatasi 0-100%', discountPrice(['price'=>10000,'discount'=>105]) === 0],
    ['Total produk/diskon', cartTotals([['price'=>15000,'discount'=>10,'qty'=>2]]) === [30000,3000,27000]],
    ['Tanggal valid', validDate('2026-12-04')],
    ['Tanggal kalender tidak valid', !validDate('2026-02-30')],
    ['Kurir COD: proses sebelum lunas boleh', (function(){
        assertCourierAction(['payment_method'=>'cod','payment_status'=>'cod_pending','delivery_status'=>'pending'],'processing'); return true;
    })()],
    ['Kurir COD: tidak bisa diterima sebelum lunas', (function(){
        try { assertCourierAction(['payment_method'=>'cod','payment_status'=>'cod_pending','delivery_status'=>'shipping'],'delivered'); }
        catch (RuntimeException $e) { return true; } return false;
    })()],
    ['Kurir COD: bisa diterima setelah lunas', (function(){
        assertCourierAction(['payment_method'=>'cod','payment_status'=>'paid','delivery_status'=>'shipping'],'delivered'); return true;
    })()],
    ['Kurir QRIS: harus diverifikasi sebelum diproses', (function(){
        try { assertCourierAction(['payment_method'=>'qris','payment_status'=>'waiting_verification','delivery_status'=>'pending'],'processing'); }
        catch (RuntimeException $e) { return true; } return false;
    })()],
    ['Kurir: tidak boleh lompat status', (function(){
        try { assertCourierAction(['payment_method'=>'cod','payment_status'=>'paid','delivery_status'=>'pending'],'delivered'); }
        catch (RuntimeException $e) { return true; } return false;
    })()],
    ['COD historis terkirim belum lunas bisa direkonsiliasi', (function(){
        assertCourierAction(['payment_method'=>'cod','payment_status'=>'cod_pending','delivery_status'=>'delivered'],'cod_paid'); return true;
    })()],
    ['Pesanan dibatalkan tidak bisa diubah', (function(){
        try { assertCourierAction(['payment_method'=>'cod','payment_status'=>'cod_pending','delivery_status'=>'cancelled'],'cod_paid'); }
        catch (RuntimeException $e) { return true; } return false;
    })()],
];
$fails = 0;
foreach ($tests as [$name, $ok]) { echo ($ok ? '[OK] ' : '[GAGAL] ') . $name . "\n"; if (!$ok) $fails++; }
echo count($tests)-$fails . '/' . count($tests) . " pengujian berhasil.\n";
exit($fails ? 1 : 0);
