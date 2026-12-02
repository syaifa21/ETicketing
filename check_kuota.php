<?php
session_start();
require_once 'config.php';

header('Content-Type: application/json');

$jalur_id = isset($_GET['jalur_id']) ? filter_var($_GET['jalur_id'], FILTER_VALIDATE_INT) : null;
$tanggal_masuk = isset($_GET['tanggal_masuk']) && is_string($_GET['tanggal_masuk']) ? $_GET['tanggal_masuk'] : null;

$dMasuk = $tanggal_masuk ? DateTime::createFromFormat('Y-m-d', $tanggal_masuk) : false;
if (!$jalur_id || !$dMasuk || $dMasuk->format('Y-m-d') !== $tanggal_masuk) {
    echo json_encode(['status' => 'error', 'message' => 'Parameter tidak valid']);
    exit;
}

try {
    $stmtJalur = $conn->prepare("SELECT kuota_harian FROM jalur_wisata WHERE id = ?");
    $stmtJalur->execute([$jalur_id]);
    $jalur = $stmtJalur->fetch();

    if (!$jalur) {
        echo json_encode(['status' => 'error', 'message' => 'Jalur tidak ditemukan']);
        exit;
    }

    $stmtQuota = $conn->prepare("
        SELECT COALESCE(SUM(1), 0) as total_booked 
        FROM peserta p 
        JOIN bookings b ON p.booking_id = b.id 
        WHERE b.jalur_id = ? 
          AND b.tanggal_masuk = ? 
          AND b.status_pembayaran IN ('Pending', 'Paid', 'Approved', 'Selesai')
    ");
    $stmtQuota->execute([$jalur_id, $tanggal_masuk]);
    $booked = $stmtQuota->fetch();
    $total_booked = (int) $booked['total_booked'];

    $sisa_kuota = $jalur['kuota_harian'] - $total_booked;

    echo json_encode([
        'status' => 'success',
        'kuota_harian' => $jalur['kuota_harian'],
        'total_booked' => $total_booked,
        'sisa_kuota' => max(0, $sisa_kuota)
    ]);
} catch (Exception $e) {
    error_log("check_kuota error: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Terjadi kesalahan saat memeriksa kuota']);
}
