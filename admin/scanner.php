<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header("Location: login.php");
    exit;
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$myJalurIds = $isAdminJalur ? getAdminJalurIds() : [];

$kode_booking = $_GET['kode'] ?? '';
$booking = null;
$error = '';
$success = '';

// Proses Check-in / Check-out
$today = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action_kode = trim($_POST['kode'] ?? '');
    $new_status = $_POST['new_status'] ?? '';
    $allowed_statuses = ['Booking', 'Di Gunung', 'Selesai', 'Batal'];

    if (!in_array($new_status, $allowed_statuses, true)) {
        $error = "Status kunjungan tidak valid!";
    } else {
        $stmtCheck = $conn->prepare("SELECT id, jalur_id, tanggal_masuk, tanggal_keluar, status_pembayaran, status_kunjungan FROM bookings WHERE kode_booking = ?");
        $stmtCheck->execute([$action_kode]);
        $targetBooking = $stmtCheck->fetch();

        if (!$targetBooking) {
            $error = "Kode booking tidak ditemukan!";
        } elseif ($isAdminJalur && !in_array((int)$targetBooking['jalur_id'], $myJalurIds, true)) {
            $error = "Akses ditolak. Anda hanya dapat memproses tiket untuk jalur Anda sendiri.";
        } elseif ($targetBooking['status_pembayaran'] !== 'Paid') {
            $error = "Tiket belum lunas (Paid) sehingga status kunjungan tidak dapat diubah.";
        } elseif ($new_status === 'Di Gunung' && $targetBooking['tanggal_masuk'] !== $today) {
            $tglNaikFmt = date('d M Y', strtotime($targetBooking['tanggal_masuk']));
            $hariIniFmt = date('d M Y', strtotime($today));
            if ($today < $targetBooking['tanggal_masuk']) {
                $error = "Tidak dapat Check-in! Jadwal naik tiket ini adalah tanggal $tglNaikFmt (Hari ini: $hariIniFmt).";
            } else {
                $error = "Tidak dapat Check-in! Jadwal naik tiket ini ($tglNaikFmt) sudah terlewat.";
            }
        } elseif ($new_status === 'Selesai' && $targetBooking['status_kunjungan'] !== 'Di Gunung') {
            $error = "Tidak dapat Check-out! Pendaki belum melakukan Check-in (status saat ini: " . $targetBooking['status_kunjungan'] . ").";
        } else {
            $stmt = $conn->prepare("UPDATE bookings SET status_kunjungan = ? WHERE id = ?");
            $stmt->execute([$new_status, $targetBooking['id']]);
            $success = "Status kunjungan berhasil diupdate menjadi: $new_status";
        }
    }
    $kode_booking = $action_kode; // Load kembali datanya
}

if ($kode_booking) {
    $stmt = $conn->prepare("SELECT b.*, j.nama_jalur FROM bookings b JOIN jalur_wisata j ON b.jalur_id = j.id WHERE b.kode_booking = ?");
    $stmt->execute([$kode_booking]);
    $booking = $stmt->fetch();
    
    if (!$booking) {
        $error = "Kode booking tidak ditemukan!";
    } else {
        if ($isAdminJalur && !in_array((int)$booking['jalur_id'], $myJalurIds, true)) {
            $error = "Akses ditolak. Tiket ini untuk jalur " . $booking['nama_jalur'] . ". Anda hanya dapat memproses tiket untuk jalur Anda sendiri.";
            $booking = null;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Scanner Tiket</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container mb-5">
    <div class="row justify-content-center">
        <div class="col-md-8 text-center">
            <h2 class="fw-bold text-success mb-3"><i class="fas fa-qrcode"></i> Scanner Gerbang Masuk</h2>
            <p class="text-muted mb-4">Gunakan alat Scanner Barcode/QR, atau ketik manual kode booking lalu tekan Enter.</p>
            
            <?php if($success): ?>
                <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        Swal.fire({
                            icon: 'success',
                            title: 'Terkonfirmasi!',
                            text: '<?= addslashes($success) ?>',
                            showConfirmButton: false,
                            timer: 2500
                        });
                    });
                </script>
            <?php endif; ?>
            <?php if($error): ?>
                <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        Swal.fire({
                            icon: 'error',
                            title: 'Peringatan',
                            text: '<?= addslashes($error) ?>',
                            confirmButtonColor: '#d33'
                        });
                    });
                </script>
            <?php endif; ?>

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body p-4 p-md-5">
                    <!-- HTML5 QR Code Reader Container -->
                    <div id="qr-reader" class="mx-auto mb-4" style="max-width: 500px;"></div>
                    
                    <form method="GET" action="scanner.php" id="scannerForm">
                        <label class="form-label text-muted small fw-bold">Atau Ketik Kode Manual:</label>
                        <input type="text" name="kode" id="kodeInput" class="form-control form-control-lg text-center border-success bg-light text-primary" style="font-size: 28px; font-weight: bold; letter-spacing: 2px;" placeholder="TNGC-..." value="<?= htmlspecialchars($kode_booking) ?>" autofocus required>
                        <button type="submit" class="btn btn-success btn-lg mt-3 w-100">Cek Kode</button>
                    </form>
                </div>
            </div>

            <?php if($booking): ?>
                <div class="card border-0 shadow text-start">
                    <div class="card-header <?= $booking['status_pembayaran'] === 'Paid' ? 'bg-success' : 'bg-danger' ?> text-white fw-bold">
                        <i class="fas fa-ticket-alt"></i> Detail Tiket
                    </div>
                    <div class="card-body">
                        <div class="row mb-3">
                            <div class="col-6">
                                <small class="text-muted">Kode Booking</small><br>
                                <strong class="fs-5 text-primary"><?= htmlspecialchars($booking['kode_booking']) ?></strong>
                            </div>
                            <div class="col-6 text-end">
                                <small class="text-muted">Status Pembayaran</small><br>
                                <?php if($booking['status_pembayaran'] === 'Paid'): ?>
                                    <span class="badge bg-success fs-6"><i class="fas fa-check"></i> Lunas</span>
                                <?php else: ?>
                                    <span class="badge bg-danger fs-6"><i class="fas fa-times"></i> Belum Lunas</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <hr>
                        <div class="row mb-3">
                            <div class="col-4">
                                <small class="text-muted">Jalur Pendakian</small><br>
                                <strong><?= htmlspecialchars($booking['nama_jalur']) ?></strong>
                            </div>
                            <div class="col-4 text-center">
                                <small class="text-muted">Tgl Naik (Check-in)</small><br>
                                <strong><?= date('d M Y', strtotime($booking['tanggal_masuk'])) ?></strong>
                                <?php if ($booking['tanggal_masuk'] === $today): ?>
                                    <br><span class="badge bg-success mt-1"><i class="fas fa-calendar-check"></i> Sesuai Hari Ini</span>
                                <?php elseif ($today < $booking['tanggal_masuk']): ?>
                                    <br><span class="badge bg-warning text-dark mt-1"><i class="fas fa-clock"></i> Belum Jadwalnya</span>
                                <?php else: ?>
                                    <br><span class="badge bg-danger mt-1"><i class="fas fa-calendar-times"></i> Sudah Lewat</span>
                                <?php endif; ?>
                            </div>
                            <div class="col-4 text-end">
                                <small class="text-muted">Tgl Turun (Check-out)</small><br>
                                <strong><?= date('d M Y', strtotime($booking['tanggal_keluar'])) ?></strong>
                            </div>
                        </div>
                        <div class="row mb-4">
                            <div class="col-12 text-center p-3 bg-light rounded border">
                                <small class="text-muted d-block mb-1">Status Kunjungan Saat Ini</small>
                                <strong class="fs-4 text-dark"><?= htmlspecialchars($booking['status_kunjungan']) ?></strong>
                            </div>
                        </div>

                        <?php if($booking['status_pembayaran'] === 'Paid'): ?>
                            <?php
                            $canCheckIn = ($booking['tanggal_masuk'] === $today && $booking['status_kunjungan'] === 'Booking');
                            $canCheckOut = ($booking['status_kunjungan'] === 'Di Gunung');
                            ?>
                            <?php if ($booking['status_kunjungan'] === 'Booking' && $booking['tanggal_masuk'] !== $today): ?>
                                <div class="alert alert-warning text-center mb-3">
                                    <i class="fas fa-exclamation-triangle me-1"></i>
                                    <strong>Check-in dikunci:</strong> Tiket ini dijadwalkan naik pada tanggal <strong><?= date('d M Y', strtotime($booking['tanggal_masuk'])) ?></strong> (Hari ini: <strong><?= date('d M Y', strtotime($today)) ?></strong>).
                                </div>
                            <?php endif; ?>
                            <form method="POST" action="scanner.php" class="d-flex gap-2 mt-3">
                                <input type="hidden" name="kode" value="<?= htmlspecialchars($booking['kode_booking']) ?>">
                                
                                <button type="submit" name="new_status" value="Di Gunung" class="btn btn-primary flex-fill fw-bold py-3" <?= !$canCheckIn ? 'disabled' : '' ?>>
                                    <i class="fas fa-sign-in-alt"></i> CHECK-IN
                                </button>
                                
                                <button type="submit" name="new_status" value="Selesai" class="btn btn-warning flex-fill fw-bold py-3 text-dark" <?= !$canCheckOut ? 'disabled' : '' ?>>
                                    <i class="fas fa-sign-out-alt"></i> CHECK-OUT
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="alert alert-danger text-center"><i class="fas fa-ban"></i> Tiket ini belum dilunasi. Tidak bisa Check-in!</div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const input = document.getElementById('kodeInput');
        const form = document.getElementById('scannerForm');
        
        // Setup HTML5 QR Code Scanner
        function onScanSuccess(decodedText, decodedResult) {
            // Hentikan scan sepenuhnya (kamera mati) seperti perilaku keyboard scanner
            html5QrcodeScanner.clear().then(_ => {
                // Masukkan hasil ke input text
                input.value = decodedText;
                
                // Submit form otomatis
                form.submit();
            }).catch(error => {
                // Fallback jika gagal clear
                input.value = decodedText;
                form.submit();
            });
        }

        function onScanFailure(error) {
            // handle scan failure, usually better to ignore and keep scanning.
        }

        let html5QrcodeScanner = new Html5QrcodeScanner(
            "qr-reader",
            { fps: 10, qrbox: {width: 250, height: 250} },
            /* verbose= */ false);
        html5QrcodeScanner.render(onScanSuccess, onScanFailure);

        // Pertahankan fokus di input teks untuk physical scanner
        // Kecuali user sedang klik elemen di dalam qr-reader (seperti tombol Request Camera Permission)
        document.body.addEventListener('click', function(e) {
            if(!e.target.closest('#qr-reader') && e.target.tagName !== 'BUTTON' && e.target.tagName !== 'A' && e.target.tagName !== 'INPUT') {
                input.focus();
            }
        });
    });
</script>
</body>
</html>
