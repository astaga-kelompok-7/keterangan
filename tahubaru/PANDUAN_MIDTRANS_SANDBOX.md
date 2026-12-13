# Tahu Kriuk – Integrasi Midtrans Snap Sandbox

Integrasi ini **hanya untuk SANDBOX (pembayaran percobaan, bukan uang sungguhan)**. Source asli, menu, role, tampilan, COD, dan QRIS manual tetap tersedia. Tidak perlu Composer/SDK baru karena akses Snap REST API memakai ekstensi cURL PHP.

## 1. Menyiapkan aplikasi pada XAMPP Windows

1. **Backup** folder `C:\xampp\htdocs\tahubaru` dan database MySQL yang sekarang sebelum menyalin perbaikan. Jangan menimpa `db-config.php` yang sudah kamu sesuaikan tanpa memeriksa isinya.
2. Salin isi folder `tahubaru` hasil perbaikan ke `C:\xampp\htdocs\tahubaru`. File lama yang tidak terkait Midtrans dibiarkan.
3. Jalankan **Apache** dan **MySQL** di XAMPP. Pastikan `db-config.php` merujuk ke database MySQL lama yang benar.
4. Buka `C:\xampp\php\php.ini`; aktifkan ekstensi berikut bila belum aktif, dengan menghilangkan tanda `;` di depannya: `extension=curl`, `extension=pdo_mysql`, `extension=openssl` (jika tersedia sebagai ekstensi terpisah).
5. Restart Apache. Di PowerShell, cek dengan:

   ```powershell
   & "C:\xampp\php\php.exe" -m | Select-String "curl|pdo_mysql|openssl"
   ```

6. Buka `http://localhost/tahubaru/` pada browser. `bootstrap.php` otomatis **menambah enam kolom Midtrans** pada tabel `orders` jika belum ada. Data pesanan lama tidak dihapus. Kolom: `midtrans_order_id`, `midtrans_snap_token`, `midtrans_status`, `midtrans_payment_type`, `midtrans_transaction_id`, `midtrans_updated_at`.

## 2. Menghubungkan akun Midtrans Sandbox

1. Daftar/masuk ke Midtrans Merchant Dashboard di https://dashboard.midtrans.com/ dan aktifkan tampilan **Sandbox**, **bukan Production**.
2. Pada **Settings → Access Keys**, salin **Sandbox Server Key** dan **Sandbox Client Key**.
3. Pada folder `C:\xampp\htdocs\tahubaru`, **duplikat** file `midtrans-config.example.php` menjadi `midtrans-config.php` (jangan mengubah nama file contoh).
4. Edit `midtrans-config.php`:

   ```php
   <?php
   return [
       'server_key' => 'SB-Mid-server-KEY_DARI_DASHBOARD_SANDBOX',
       'client_key' => 'SB-Mid-client-KEY_DARI_DASHBOARD_SANDBOX',
   ];
   ```

5. Simpan, kemudian muat ulang checkout. Opsi **Bayar Online – Midtrans Sandbox** sekarang dapat dipilih. **Jangan kirim Server Key, isi file konfigurasi, atau screenshot yang berisi kunci rahasia kepada orang lain.** File ini sudah masuk `.gitignore` dan diblokir dari HTTP oleh `.htaccess` dan `router.php`.

Alternatif jika deployment tidak memakai file konfigurasi: set variabel lingkungan `MIDTRANS_SERVER_KEY` dan `MIDTRANS_CLIENT_KEY` pada server PHP.

## 3. Mencoba simulasi pembayaran

1. Daftar/masuk sebagai **pembeli**, tambahkan produk ke keranjang.
2. Buka **Checkout**, isi penerima, alamat, tanggal preorder, pilih **Bayar Online – Midtrans Sandbox**, lalu klik **Konfirmasi & Buat Pre-order**.
3. Di halaman **Pesanan Saya → Detail Pesanan**, klik **Bayar Sekarang via Midtrans**. Snap akan muncul.
4. Pilih QRIS, VA, atau metode lain **yang disediakan akun Sandbox kamu**, lalu ikuti petunjuk simulasi pada Midtrans. Tidak semua metode harus tersedia untuk setiap merchant Sandbox. Ikuti panduan simulasi resmi: https://docs.midtrans.com/docs/testing-payment-on-sandbox . **Jangan membayar transaksi Sandbox dengan uang nyata, aplikasi bank sungguhan, atau QRIS sungguhan.**
5. Setelah selesai, kembali ke halaman detail dan klik **Periksa Status Pembayaran** jika status belum berubah. Tombol ini **memanggil Midtrans GET Status dari server**; tidak menerima klaim pembayaran dari JavaScript.
6. Untuk hasil `settlement` atau `capture` dengan fraud status aman, status internal menjadi **Lunas**, admin dapat melihat order pada pesanan & rekap, dan kurir dapat memproses order.
7. Untuk `pending`, status tetap menunggu; `expire`, `deny`, atau `cancel` ditandai gagal. Klik tombol bayar lagi untuk membuat percobaan baru pada pesanan gagal.

## 4. Webhook (notifikasi otomatis) – membutuhkan HTTPS publik

Midtrans **tidak dapat mengakses `localhost` secara langsung**. Untuk notifikasi otomatis dari Midtrans ke XAMPP lokal:

1. Jalankan Apache XAMPP pada port 80.
2. Buat tunnel HTTPS sementara, contohnya `ngrok http 80` di terminal ngrok. Dapatkan domain publik HTTPS yang diberikan ngrok.
3. Di Midtrans Merchant Dashboard **Sandbox → Settings → Configuration**, isi **Payment Notification URL** dengan alamat:

   `https://DOMAIN-PUBLIK-NGROK/tahubaru/midtrans-notification.php`

4. Simpan. Biarkan Apache dan tunnel ngrok berjalan sepanjang pengujian. URL berubah jika tunnel sementara berubah; perbarui lagi di dashboard. Bila dijalankan dengan PHP built-in server (`php -S localhost:8000 router.php`), jalankan `ngrok http 8000` dan gunakan URL `https://DOMAIN-PUBLIK-NGROK/midtrans-notification.php`.
5. Lakukan pembayaran Sandbox. Midtrans akan mengirim JSON ke endpoint webhook, dan program **memverifikasi signature SHA512**, kecocokan order ID, serta nominal pembayaran sebelum mengubah status. Webhook tidak memerlukan login/CSRF karena signature berfungsi sebagai autentikasi.
6. Status `paid` tidak diturunkan oleh webhook `pending` yang tiba terlambat; notifikasi `refund` ditandai terpisah untuk peninjauan admin.

Jika belum memakai tunnel, transaksi Sandbox masih dapat dicoba dan status diperbarui menggunakan **Periksa Status Pembayaran**. Pembaruan otomatis saat pelanggan tidak membuka halaman hanya berlaku bila webhook HTTPS publik dapat diakses.

## 5. Menjalankan tes kode (opsional)

```powershell
cd C:\xampp\htdocs\tahubaru
& "C:\xampp\php\php.exe" tests.php
& "C:\xampp\php\php.exe" tests_midtrans.php
```

Untuk mengetes API Midtrans sungguhan diperlukan **kunci Sandbox milikmu**, koneksi Internet, PHP cURL, MySQL yang aktif, dan jika ingin pengujian webhook end-to-end harus tersedia URL HTTPS publik. Tes offline tidak melakukan panggilan ke Midtrans.

## File yang diubah

- `bootstrap.php`: tambahan kolom dan label pembayaran, serta validasi kurir untuk Midtrans.
- `index.php`: pilihan bayar Midtrans, aksi backend CSRF, rincian pesanan dan tombol Snap, opsi filter status admin.
- `assets/app.js`: panggil Snap dan sinkronkan status via server.
- `.htaccess`, `router.php`, `.gitignore`: keamanan akses file konfigurasi dan izin webhook.

## File baru

- `midtrans.php`: koneksi Snap REST API, cek status, validasi nominal, dan signature.
- `midtrans-notification.php`: penerima webhook Midtrans Sandbox.
- `midtrans-config.example.php`: template pengaturan kunci.
- `tests_midtrans.php`: pengujian unit offline.
- `PANDUAN_MIDTRANS_SANDBOX.md`: panduan ini.

**Catatan:** kode sengaja tidak beralih ke production. Jangan mengganti URL `app.sandbox.midtrans.com` atau `api.sandbox.midtrans.com` dengan domain production sebelum melakukan audit keamanan dan mengurus aktivasi merchant yang benar.
