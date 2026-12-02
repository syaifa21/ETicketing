<?php
session_start();
require_once 'config.php';

$kode_booking = $_GET['kode'] ?? '';
$booking = null;
$peserta = [];

if ($kode_booking) {
    // Cari data booking
    $stmt = $conn->prepare("
        SELECT b.*, j.nama_jalur 
        FROM bookings b 
        JOIN jalur_wisata j ON b.jalur_id = j.id 
        WHERE b.kode_booking = ?
    ");
    $stmt->execute([$kode_booking]);
    $booking = $stmt->fetch();

    if ($booking) {
        // Ambil list peserta
        $stmtP = $conn->prepare("SELECT * FROM peserta WHERE booking_id = ? ORDER BY is_ketua DESC, id ASC");
        $stmtP->execute([$booking['id']]);
        $peserta = $stmtP->fetchAll();

        // Ambil tiket tambahan / add-ons
        $stmtAddons = $conn->prepare("SELECT * FROM booking_addons WHERE booking_id = ?");
        $stmtAddons->execute([$booking['id']]);
        $addons = $stmtAddons->fetchAll();
    }
}

// Ambil Pengaturan Tiket (Custom Ticket)
$stmtT = $conn->query("SELECT * FROM pengaturan_tiket LIMIT 1");
$setting = $stmtT ? $stmtT->fetch() : false;

if (!$setting) {
    // Default fallback
    $setting = [
        'judul_tiket' => 'E-Ticket Pendakian',
        'subjudul_tiket' => 'Taman Nasional Gunung Ciremai',
        'logo_url' => '',
        'posisi_logo' => 'kiri',
        'syarat_ketentuan' => "1. Bawa sampah Anda turun kembali.\n2. Wajib lapor di pos pendakian.\n3. Jaga kelestarian alam.",
        'no_wa_admin' => '6285136472921'
    ];
}

$no_wa_admin = formatWaNumber($setting['no_wa_admin'] ?? '6285136472921');
$wa_confirm_url = '';
if ($booking) {
    $ketuaNama = $peserta[0]['nama_lengkap'] ?? '-';
    $jmlPeserta = count($peserta);
    $pesanWa = "Halo Admin E-Ticketing TNGC,\n"
        . "Saya ingin melakukan konfirmasi pembayaran tiket pendakian:\n\n"
        . "*Kode Booking:* " . $booking['kode_booking'] . "\n"
        . "*Jalur Pendakian:* " . $booking['nama_jalur'] . "\n"
        . "*Ketua Rombongan:* " . $ketuaNama . "\n"
        . "*Jumlah Peserta:* " . $jmlPeserta . " Orang\n"
        . "*Tanggal Naik:* " . date('d/m/Y', strtotime($booking['tanggal_masuk'])) . "\n"
        . "*Tanggal Turun:* " . date('d/m/Y', strtotime($booking['tanggal_keluar'])) . "\n"
        . "*Total Tagihan:* Rp " . number_format($booking['total_pembayaran'], 0, ',', '.') . "\n\n"
        . "Bukti pembayaran sudah saya unggah di website. Mohon bantuannya untuk diverifikasi. Terima kasih.";
    $wa_confirm_url = "https://wa.me/" . $no_wa_admin . "?text=" . rawurlencode($pesanWa);
}
$auto_open_wa = false;
if (!empty($_SESSION['open_wa_confirm'])) {
    $auto_open_wa = true;
    unset($_SESSION['open_wa_confirm']);
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cek Status Tiket & Pembayaran - TNGC</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_root) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">
    <style>
        :root {
            --primary: #10b981;
            --primary-dark: #047857;
            --bg-color: #f8fafc;
            --text-dark: #0f172a;
            --text-muted: #64748b;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Outfit', sans-serif;
            color: var(--text-dark);
        }

        .navbar-custom {
            background: rgba(15, 23, 42, 0.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            padding: 1rem 0;
        }

        .navbar-brand {
            font-weight: 700;
            color: white !important;
            transition: all 0.3s ease;
        }

        .navbar-brand:hover {
            color: var(--primary) !important;
        }

        .ticket-box {
            background: white;
            border-radius: 15px;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.05);
        }

        .ticket-header {
            background: var(--primary);
            color: white;
            padding: 25px;
        }

        .ticket-header h2 {
            font-weight: 700;
            letter-spacing: 1px;
        }

        .ticket-body {
            padding: 30px;
        }

        .qr-code {
            width: 150px;
            height: 150px;
        }

        .custom-ticket-header {
            display: flex;
            align-items: center;
        }

        .custom-ticket-header.pos-kiri {
            flex-direction: row;
            text-align: left;
        }

        .custom-ticket-header.pos-tengah {
            flex-direction: column;
            text-align: center;
            justify-content: center;
        }

        .custom-ticket-header.pos-kanan {
            flex-direction: row-reverse;
            text-align: right;
        }

        .ticket-logo {
            max-width: 80px;
            max-height: 80px;
            object-fit: contain;
        }

        .pos-kiri .ticket-logo {
            margin-right: 15px;
        }

        .pos-kanan .ticket-logo {
            margin-left: 15px;
        }

        .pos-tengah .ticket-logo {
            margin-bottom: 10px;
        }

        /* Cegah tabel terpotong saat PDF & Paksa ukuran fix */
        #ticket-container {
            background: white;
            min-width: 750px;
            /* Ukuran fix E-Ticket */
            margin: 0 auto;
        }

        /* Wrapper agar bisa di-scroll di HP */
        .ticket-wrapper {
            overflow-x: auto;
            padding-bottom: 20px;
        }

        .table-responsive {
            overflow: visible !important;
        }

        .avoid-break {
            page-break-inside: avoid;
        }

        .btn-success {
            background-color: var(--primary);
            border-color: var(--primary);
        }

        .btn-success:hover {
            background-color: var(--primary-dark);
            border-color: var(--primary-dark);
        }

        .text-success {
            color: var(--primary) !important;
        }

        .bg-success {
            background-color: var(--primary) !important;
        }

        @media print {
            body {
                background-color: #fff !important;
            }

            .no-print {
                display: none !important;
            }

            #ticket-container {
                min-width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
            }

            .ticket-box {
                box-shadow: none !important;
                border: 1px solid #ddd !important;
                break-inside: avoid;
            }

            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .table-responsive {
                overflow: visible !important;
                display: block !important;
            }

            .table {
                width: 100% !important;
                border-collapse: collapse !important;
            }

            .ticket-header {
                background-color: var(--primary) !important;
                color: white !important;
            }

            .ticket-header h2,
            .ticket-header p {
                color: white !important;
            }

            /* Paksa layout grid agar tidak turun (stack) */
            .col-sm-8 {
                flex: 0 0 66.666667% !important;
                max-width: 66.666667% !important;
            }

            .col-sm-4 {
                flex: 0 0 33.333333% !important;
                max-width: 33.333333% !important;
            }

            .col-6 {
                flex: 0 0 50% !important;
                max-width: 50% !important;
            }

            .row {
                display: flex !important;
                flex-wrap: wrap !important;
            }
        }
    </style>
</head>

<body>

    <!-- Navbar (No Print) -->
    <nav class="navbar navbar-dark navbar-custom mb-5 no-print sticky-top shadow-sm">
        <div class="container">
            <a class="navbar-brand" href="index.php"><i class="fas fa-arrow-left me-2"></i> Kembali ke Beranda</a>
        </div>
    </nav>

    <div class="container mb-5">
        <!-- Success Alert from Session -->
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm text-center mb-4 no-print" role="alert"
                style="background-color: #d1fae5; border-color: #34d399; color: #065f46;">
                <strong><i class="fas fa-check-circle fa-lg me-2"></i>Berhasil!</strong>
                <?= htmlspecialchars($_SESSION['success']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>

        <div class="row justify-content-center">
            <div class="col-md-8">

                <div class="card border-0 shadow-sm mb-4 no-print" style="border-radius: 15px;">
                    <div class="card-body p-4 text-center">
                        <h3 class="mb-3 fw-bold" style="color: var(--text-dark);"><i
                                class="fas fa-search text-success"></i> Cek Status Booking</h3>
                        <form method="GET" action="status.php" class="d-flex mx-auto" style="max-width: 500px;">
                            <input type="text" name="kode" class="form-control form-control-lg me-2"
                                placeholder="Masukkan Kode (Contoh: TNGC-...)"
                                value="<?= htmlspecialchars($kode_booking) ?>" required style="border-radius: 10px;">
                            <button type="submit" class="btn btn-success btn-lg"
                                style="border-radius: 10px;">Cari</button>
                        </form>
                    </div>
                </div>

                <?php if ($kode_booking && !$booking): ?>
                    <div class="alert alert-danger text-center no-print">
                        <i class="fas fa-exclamation-triangle"></i> Kode Booking
                        <strong><?= htmlspecialchars($kode_booking) ?></strong> tidak ditemukan.
                    </div>
                <?php endif; ?>

                <?php if ($booking): ?>
                    <?php if ($booking['status_pembayaran'] === 'Pending'): ?>
                        <?php if (empty($booking['bukti_bayar'])): ?>
                            <div class="card border-0 shadow-sm mb-4 no-print" style="border-radius: 15px;">
                                <div class="card-body p-4">
                                    <?php if (!empty($booking['alasan_penolakan'])): ?>
                                        <div class="alert alert-danger text-center p-3 mb-4 rounded-3 border-danger shadow-sm">
                                            <i class="fas fa-exclamation-circle fa-2x mb-2 text-danger"></i>
                                            <h5 class="fw-bold text-danger">Bukti Pembayaran Ditolak</h5>
                                            <p class="mb-0">Alasan:
                                                <strong><?= htmlspecialchars($booking['alasan_penolakan']) ?></strong>
                                            </p>
                                            <small>Silakan unggah ulang bukti pembayaran yang valid sebelum batas waktu habis (1 jam
                                                setelah ditolak).</small>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center mb-4">
                                            <i class="fas fa-lock fa-3x mb-3 text-success"></i>
                                            <h4>Kuota Berhasil Diamankan!</h4>
                                            <?php if (!empty($booking['expired_at'])): ?>
                                                <p>Batas waktu unggah bukti pembayaran Anda telah diperpanjang hingga <strong class="text-danger"><?= date('d M Y H:i', strtotime($booking['expired_at'])) ?> WIB</strong>.</p>
                                            <?php else: ?>
                                                <p>Selesaikan pembayaran dalam waktu maksimal 1 Jam agar kuota tidak hangus.</p>
                                            <?php endif; ?>
                                            <hr>
                                            <p class="mb-0">Total Tagihan Anda: <strong class="fs-4 text-success">Rp
                                                    <?= number_format($booking['total_pembayaran'], 0, ',', '.') ?></strong></p>
                                        </div>
                                    <?php endif; ?>
                                    <div class="row justify-content-center">
                                        <div class="col-md-10">
                                            <div class="p-3 border rounded text-center mb-4" style="background-color: #f8f9fa;">
                                                <h6 class="fw-bold text-secondary mb-2"><i class="fas fa-university"></i> Transfer
                                                    ke Bank BSI</h6>
                                                <h4 class="text-dark fw-bold mb-0" style="letter-spacing: 2px;">7771471239</h4>
                                                <p class="small text-muted mb-0">a.n. <strong>RPL147 PS UTK DFTR PENDAKIAN</strong>
                                                </p>
                                            </div>
                                            <form action="upload_bukti.php" method="POST" enctype="multipart/form-data">
                                                <input type="hidden" name="kode_booking"
                                                    value="<?= htmlspecialchars($booking['kode_booking']) ?>">
                                                <div class="mb-3">
                                                    <label class="form-label fw-bold text-primary"><i class="fas fa-upload"></i>
                                                        Upload Bukti Transfer</label>
                                                    <input type="file" name="bukti_bayar"
                                                        class="form-control form-control-lg border-primary"
                                                        accept=".jpg,.jpeg,.png,.pdf" required>
                                                    <small class="text-muted d-block mt-2">Pastikan nominal transfer sesuai. Format:
                                                        JPG, PNG, atau PDF (Maks. 2MB).</small>
                                                </div>
                                                <button type="submit" class="btn btn-primary btn-lg w-100 fw-bold shadow-sm"
                                                    style="border-radius: 10px;">
                                                    <i class="fas fa-paper-plane"></i> Kirim Bukti Pembayaran
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-warning text-center p-4 shadow-sm no-print">
                                <i class="fas fa-clock fa-3x mb-3 text-warning"></i>
                                <h4>Menunggu Validasi Admin</h4>
                                <p>Terima kasih! Bukti pembayaran Anda sedang dalam pengecekan (Maks. 1x24 jam).</p>
                                <hr>
                                <p class="mb-2">Total Tagihan Anda: <strong class="fs-4">Rp
                                        <?= number_format($booking['total_pembayaran'], 0, ',', '.') ?></strong></p>
                                <?php if ($wa_confirm_url): ?>
                                    <div class="mt-3">
                                        <p class="small text-dark mb-2">Silakan klik tombol di bawah ini untuk mengirim konfirmasi bukti
                                            bayar ke WhatsApp Admin:</p>
                                        <a href="<?= htmlspecialchars($wa_confirm_url) ?>" target="_blank" id="btnWaConfirm"
                                            class="btn btn-success btn-lg fw-bold rounded-pill px-4 shadow-sm">
                                            <i class="fab fa-whatsapp fa-lg me-2"></i> Konfirmasi via WhatsApp Admin
                                        </a>
                                    </div>
                                    <?php if ($auto_open_wa): ?>
                                        <script>
                                            document.addEventListener("DOMContentLoaded", function () {
                                                var waUrl = <?= json_encode($wa_confirm_url) ?>;
                                                var win = window.open(waUrl, '_blank');
                                                if (!win || win.closed || typeof win.closed === 'undefined') {
                                                    window.location.href = waUrl;
                                                }
                                            });
                                        </script>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php elseif ($booking['status_pembayaran'] === 'Paid'): ?>
                        <!-- Layout E-Ticket Asli (Bisa Di-Print) -->
                        <div class="ticket-wrapper d-flex justify-content-center">
                            <div id="ticket-container" class="pb-3"
                                style="width: 320px; min-width: 320px; font-family: 'Courier New', Courier, monospace; color: #000; background: #fff; padding: 15px; border: 1px solid #ddd; box-shadow: 0 5px 15px rgba(0,0,0,0.1);">

                                <!-- Receipt Header -->
                                <div class="text-center pb-2 border-bottom border-dark"
                                    style="border-bottom-style: dashed !important;">
                                    <?php if ($setting['logo_url'] && $setting['posisi_logo'] !== 'sembunyi'): ?>
                                        <img src="<?= htmlspecialchars($setting['logo_url']) ?>" alt="Logo"
                                            style="max-width: 60px; margin-bottom: 5px; filter: grayscale(100%);">
                                    <?php endif; ?>
                                    <h5 class="fw-bold mb-0 text-uppercase" style="font-size: 1.1rem;">
                                        <?= htmlspecialchars($setting['judul_tiket']) ?>
                                    </h5>
                                    <p class="mb-0" style="font-size: 0.8rem;">
                                        <?= htmlspecialchars($setting['subjudul_tiket']) ?>
                                    </p>
                                </div>

                                <!-- Receipt Body -->
                                <div class="pt-3 pb-3">
                                    <h6 class="text-center fw-bold mb-1"><?= htmlspecialchars($booking['nama_jalur']) ?></h6>
                                    <p class="text-center mb-3" style="font-size: 0.85rem;">Tgl Naik:
                                        <?= date('d/m/Y', strtotime($booking['tanggal_masuk'])) ?><br>
                                        Tgl Turun: <?= date('d/m/Y', strtotime($booking['tanggal_keluar'])) ?>
                                    </p>

                                    <div class="text-center mb-3">
                                        <span style="font-size: 0.8rem;">KODE BOOKING</span>
                                        <h4 class="fw-bold mb-0" style="letter-spacing: 1px;">
                                            <?= htmlspecialchars($booking['kode_booking']) ?>
                                        </h4>
                                    </div>

                                    <div class="text-center mb-3">
                                        <div id="qrcode" class="d-inline-block p-1 bg-white"></div>
                                    </div>

                                    <div class="border-top border-bottom border-dark py-2 mb-3"
                                        style="border-style: dashed !important; border-left: none; border-right: none; font-size: 0.85rem;">
                                        <div class="d-flex justify-content-between mb-1">
                                            <span>Ketua:</span>
                                            <strong><?= htmlspecialchars($peserta[0]['nama_lengkap'] ?? '-') ?></strong>
                                        </div>
                                        <div class="d-flex justify-content-between mb-1">
                                            <span>Peserta:</span> <strong><?= count($peserta) ?> Orang</strong>
                                        </div>
                                        <div class="d-flex justify-content-between">
                                            <span>Status:</span> <strong><?= $booking['status_kunjungan'] ?></strong>
                                        </div>
                                    </div>

                                    <strong class="d-block mb-2 text-center" style="font-size: 0.9rem;">DAFTAR
                                        ROMBONGAN</strong>
                                    <div class="mb-3" style="font-size: 0.85rem;">
                                        <?php foreach ($peserta as $i => $p): ?>
                                            <?php
                                            $rawId = trim((string)$p['no_identitas']);
                                            $idLen = strlen($rawId);
                                            if ($idLen <= 4) {
                                                $maskedId = str_repeat('*', $idLen);
                                            } elseif ($idLen <= 8) {
                                                $maskedId = substr($rawId, 0, 2) . str_repeat('*', $idLen - 4) . substr($rawId, -2);
                                            } else {
                                                $maskedId = substr($rawId, 0, 4) . str_repeat('*', $idLen - 8) . substr($rawId, -4);
                                            }
                                            ?>
                                            <div class="mb-1">
                                                <?= $i + 1 ?>. <strong><?= htmlspecialchars($p['nama_lengkap']) ?></strong>
                                                <?php if ($p['is_ketua'])
                                                    echo '[K]'; ?>
                                                <br>
                                                <span class="ms-3" style="font-size: 0.8rem;"><?= htmlspecialchars($p['jenis_identitas']) ?>:
                                                    <?= htmlspecialchars($maskedId) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <div class="border-top border-dark pt-2 mb-3"
                                        style="border-top-style: dashed !important; font-size: 0.85rem;">
                                        <strong class="d-block mb-2 text-center">RINCIAN BIAYA</strong>
                                        <div class="d-flex justify-content-between mb-1">
                                            <span>Tiket (x<?= count($peserta) ?>)</span>
                                            <span>Rp
                                                <?= number_format($booking['total_pembayaran'] - array_sum(array_column($addons, 'subtotal')), 0, ',', '.') ?></span>
                                        </div>
                                        <?php foreach ($addons as $ad): ?>
                                            <div class="d-flex justify-content-between mb-1">
                                                <span><?= htmlspecialchars($ad['nama_tiket']) ?> (x<?= $ad['qty'] ?>)</span>
                                                <span>Rp <?= number_format($ad['subtotal'], 0, ',', '.') ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <div class="border-top border-dark pt-2 pb-2 d-flex justify-content-between align-items-center"
                                        style="border-top-style: dashed !important;">
                                        <strong style="font-size: 0.9rem;">TOTAL</strong>
                                        <strong class="fs-5">Rp
                                            <?= number_format($booking['total_pembayaran'], 0, ',', '.') ?></strong>
                                    </div>

                                    <?php if (!empty($setting['syarat_ketentuan'])): ?>
                                        <div class="border-top border-dark pt-3 mt-2"
                                            style="border-top-style: dashed !important; font-size: 0.75rem;">
                                            <div class="text-center fw-bold mb-1">SYARAT & KETENTUAN</div>
                                            <div style="white-space: pre-wrap; text-align: justify;">
                                                <?= htmlspecialchars($setting['syarat_ketentuan']) ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <div class="text-center mt-4" style="font-size: 0.75rem;">
                                        *** SIMPAN RESI INI SEBAGAI BUKTI ***<br>
                                        Terima kasih atas kunjungannya.
                                    </div>
                                </div>
                            </div> <!-- End of ticket-container -->
                        </div> <!-- End of ticket-wrapper -->

                        <div class="text-center no-print mb-5">
                            <button onclick="window.print()" class="btn btn-outline-dark btn-lg rounded-pill px-4">
                                <i class="fas fa-print"></i> Cetak E-Ticket
                            </button>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-danger text-center p-4 shadow-sm no-print mb-5">
                            <i class="fas fa-times-circle fa-3x mb-3"></i>
                            <h4>Booking Kadaluarsa / Ditolak</h4>
                            <p>Batas waktu pembayaran telah habis atau ditolak admin. Silakan melakukan pendaftaran ulang.</p>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Generate QR Code Lokal
            <?php if ($booking): ?>
                var qrCodeData = "<?= htmlspecialchars($booking['kode_booking']) ?>";
                new QRCode(document.getElementById("qrcode"), {
                    text: qrCodeData,
                    width: 150,
                    height: 150,
                    colorDark: "#000000",
                    colorLight: "#ffffff",
                    correctLevel: QRCode.CorrectLevel.H
                });
            <?php endif; ?>
        });

    </script>
</body>

</html>