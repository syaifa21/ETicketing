<?php
session_start();
require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die("Akses tidak diizinkan.");
}

$kode_booking = trim($_POST['kode_booking'] ?? '');
if (empty($kode_booking)) {
    $_SESSION['error'] = 'Kode booking tidak valid.';
    header('Location: index.php');
    exit;
}

$redirect_url = "status.php?kode=" . urlencode($kode_booking);

// Cari booking terkait
$stmt = $conn->prepare("SELECT * FROM bookings WHERE kode_booking = ? AND status_pembayaran = 'Pending'");
$stmt->execute([$kode_booking]);
$booking = $stmt->fetch();

if (!$booking) {
    $_SESSION['error'] = 'Booking tidak ditemukan atau sudah diproses.';
    header("Location: $redirect_url");
    exit;
}

if (!empty($booking['bukti_bayar'])) {
    $_SESSION['error'] = 'Bukti pembayaran sudah diunggah sebelumnya.';
    header("Location: $redirect_url");
    exit;
}

// Proses Upload
$uploads_bukti_dir = 'uploads/bukti_bayar/';

if (!isset($_FILES['bukti_bayar']) || $_FILES['bukti_bayar']['error'] !== UPLOAD_ERR_OK) {
    $_SESSION['error'] = 'Bukti pembayaran wajib diupload!';
    header("Location: $redirect_url");
    exit;
}

// Validasi Ukuran File (Maksimal 2MB)
$max_size = 2 * 1024 * 1024;
if ($_FILES['bukti_bayar']['size'] > $max_size) {
    $_SESSION['error'] = "Ukuran file bukti pembayaran maksimal 2MB.";
    header("Location: $redirect_url");
    exit;
}

$bb_tmp = $_FILES['bukti_bayar']['tmp_name'];
$bb_ext = strtolower(pathinfo($_FILES['bukti_bayar']['name'], PATHINFO_EXTENSION));
$bb_allowed = ['jpg', 'jpeg', 'png', 'pdf'];

// Validasi Ekstensi
if (!in_array($bb_ext, $bb_allowed)) {
    $_SESSION['error'] = "Format bukti pembayaran tidak valid. Gunakan format JPG, PNG, atau PDF.";
    header("Location: $redirect_url");
    exit;
}

// Validasi MIME Type secara Strict (Mencegah Shell/Malware)
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime_type = finfo_file($finfo, $bb_tmp);
finfo_close($finfo);

$allowed_mimes = ['image/jpeg', 'image/png', 'application/pdf'];
if (!in_array($mime_type, $allowed_mimes)) {
    $_SESSION['error'] = "File terdeteksi berbahaya atau isi format tidak sesuai standar.";
    header("Location: $redirect_url");
    exit;
}

if (!file_exists($uploads_bukti_dir)) {
    mkdir($uploads_bukti_dir, 0755, true);
}

$bb_filename = uniqid('bukti_', true) . '_' . time() . '.' . $bb_ext;
$bb_destination = $uploads_bukti_dir . $bb_filename;

if (move_uploaded_file($bb_tmp, $bb_destination)) {
    // Update database (simpan bukti bayar sekaligus catat tanggal bayar)
    $stmtUpdate = $conn->prepare("UPDATE bookings SET bukti_bayar = ?, tanggal_bayar = NOW(), alasan_penolakan = NULL WHERE id = ?");
    if ($stmtUpdate->execute([$bb_destination, $booking['id']])) {
        $_SESSION['success'] = "Bukti pembayaran berhasil diunggah! Silakan kirim pesan konfirmasi WhatsApp ke Admin.";
        $_SESSION['open_wa_confirm'] = true;

        // Jika integrasi Fonnte aktif, kirim juga notifikasi otomatis ke WA Admin
        try {
            $stmtSet = $conn->query("SELECT no_wa_admin FROM pengaturan_tiket LIMIT 1");
            $noWaAdmin = formatWaNumber($stmtSet ? $stmtSet->fetchColumn() : '6285136472921');
            $stmtInfo = $conn->prepare("
                SELECT j.nama_jalur,
                       (SELECT nama_lengkap FROM peserta WHERE booking_id = b.id AND is_ketua = 1 LIMIT 1) as nama_ketua,
                       (SELECT COUNT(*) FROM peserta WHERE booking_id = b.id) as jml_peserta
                FROM bookings b
                LEFT JOIN jalur_wisata j ON b.jalur_id = j.id
                WHERE b.id = ?
            ");
            $stmtInfo->execute([$booking['id']]);
            $info = $stmtInfo->fetch();
            $pesanNotif = "Halo Admin TNGC,\nAda unggahan bukti pembayaran baru:\n\n"
                . "*Kode Booking:* " . $booking['kode_booking'] . "\n"
                . "*Jalur:* " . ($info['nama_jalur'] ?? '-') . "\n"
                . "*Ketua Rombongan:* " . ($info['nama_ketua'] ?? '-') . "\n"
                . "*Jumlah Peserta:* " . ($info['jml_peserta'] ?? 0) . " Orang\n"
                . "*Tanggal Naik:* " . date('d/m/Y', strtotime($booking['tanggal_masuk'])) . "\n"
                . "*Total Tagihan:* Rp " . number_format($booking['total_pembayaran'], 0, ',', '.') . "\n\n"
                . "Mohon segera divalidasi di panel Admin.";
            kirimWA($noWaAdmin, $pesanNotif);
        } catch (Exception $e) {}
    } else {
        $_SESSION['error'] = "Terjadi kesalahan saat menyimpan ke database.";
    }
} else {
    $_SESSION['error'] = "Gagal mengupload bukti pembayaran.";
}

header("Location: $redirect_url");
exit;
