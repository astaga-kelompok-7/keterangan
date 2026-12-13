<?php
declare(strict_types=1);
// Endpoint publik untuk HTTP Notification Midtrans Sandbox. Tidak memakai CSRF sesi.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/midtrans.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['message' => 'Method not allowed']);
    exit;
}
try {
    $config = midtransRequireConfig();
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || strlen($raw) > 65536) throw new InvalidArgumentException('Payload terlalu besar.');
    $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !midtransSignatureValid($payload, $config['server_key'])) {
        http_response_code(403);
        echo json_encode(['message' => 'Invalid signature']);
        exit;
    }
    $status = midtransApplyPayment($payload);
    echo json_encode(['message' => 'ok', 'payment_status' => $status]);
} catch (InvalidArgumentException | JsonException $e) {
    http_response_code(400);
    echo json_encode(['message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Midtrans notification error: ' . $e->getMessage());
    http_response_code(503); // supaya Midtrans bisa mencoba mengirim ulang
    echo json_encode(['message' => 'Gagal memproses notifikasi']);
}
