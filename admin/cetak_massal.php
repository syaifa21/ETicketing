<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header("Location: login.php");
    exit;
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$myJalurIds = $isAdminJalur ? getAdminJalurIds() : [];

// Filter
if ($isAdminJalur) {
    if (count($myJalurIds) === 1) {
        $filter_jalur = $myJalurIds[0];
    } else {
        $reqJalur = isset($_GET['jalur_id']) ? (int)$_GET['jalur_id'] : 0;
        $filter_jalur = ($reqJalur && in_array($reqJalur, $myJalurIds, true)) ? $reqJalur : '';
    }
} else {
    $filter_jalur = isset($_GET['jalur_id']) ? $_GET['jalur_id'] : '';
}
$start_date = isset($_GET['start_date']) ? $_GET['start_date'] : '';
$end_date = isset($_GET['end_date']) ? $_GET['end_date'] : '';
$filter_status = isset($_GET['status_kunjungan']) ? $_GET['status_kunjungan'] : '';
$kode = isset($_GET['kode']) ? $_GET['kode'] : '';

$whereClause = "WHERE b.status_pembayaran = 'Paid'"; // WAJIB PAID
$params = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_ids']) && is_array($_POST['booking_ids'])) {
    // Mode cetak terpilih
    $ids = array_map('intval', $_POST['booking_ids']);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $whereClause .= " AND b.id IN ($placeholders)";
    $params = $ids;
    if ($isAdminJalur) {
        if (!empty($myJalurIds)) {
            $inJalur = implode(',', array_fill(0, count($myJalurIds), '?'));
            $whereClause .= " AND b.jalur_id IN ($inJalur)";
            $params = array_merge($params, $myJalurIds);
        } else {
            $whereClause .= " AND 1=0";
        }
    }
} elseif (!empty($kode)) {
    // Mode cetak satuan via kode booking
    $whereClause .= " AND b.kode_booking = ?";
    $params[] = $kode;
    if ($isAdminJalur) {
        if (!empty($myJalurIds)) {
            $inJalur = implode(',', array_fill(0, count($myJalurIds), '?'));
            $whereClause .= " AND b.jalur_id IN ($inJalur)";
            $params = array_merge($params, $myJalurIds);
        } else {
            $whereClause .= " AND 1=0";
        }
    }
} else {
    // Mode cetak semua dari filter
    if (!empty($filter_jalur)) {
        $whereClause .= " AND b.jalur_id = ?";
        $params[] = $filter_jalur;
    } elseif ($isAdminJalur) {
        if (!empty($myJalurIds)) {
            $inJalur = implode(',', array_fill(0, count($myJalurIds), '?'));
            $whereClause .= " AND b.jalur_id IN ($inJalur)";
            $params = array_merge($params, $myJalurIds);
        } else {
            $whereClause .= " AND 1=0";
        }
    }
    if (!empty($start_date)) {
        $whereClause .= " AND b.tanggal_masuk >= ?";
        $params[] = $start_date;
    }
    if (!empty($end_date)) {
        $whereClause .= " AND b.tanggal_masuk <= ?";
        $params[] = $end_date;
    }
    if (!empty($filter_status)) {
        $whereClause .= " AND b.status_kunjungan = ?";
        $params[] = $filter_status;
    }
}

$stmt = $conn->prepare("
    SELECT b.*, j.nama_jalur 
    FROM bookings b
    JOIN jalur_wisata j ON b.jalur_id = j.id
    $whereClause
    ORDER BY b.created_at ASC
");
$stmt->execute($params);
$bookings = $stmt->fetchAll();

if (empty($bookings)) {
    echo "<h1>Tidak ada tiket berstatus Paid untuk kriteria ini.</h1>";
    exit;
}

// Ambil Pengaturan Tiket (Custom Ticket)
$stmtT = $conn->query("SELECT * FROM pengaturan_tiket LIMIT 1");
$setting = $stmtT ? $stmtT->fetch() : false;
if (!$setting) {
    $setting = [
        'judul_tiket' => 'E-Ticket Pendakian',
        'subjudul_tiket' => 'Taman Nasional Gunung Ciremai',
        'logo_url' => '',
        'posisi_logo' => 'kiri',
        'syarat_ketentuan' => "1. Bawa sampah Anda turun kembali.\n2. Wajib lapor di pos pendakian."
    ];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Cetak Massal Tiket</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #fff;
            color: #000;
        }
        .page-break {
            page-break-after: always;
        }
        .page-break:last-child {
            page-break-after: auto;
        }
        .ticket-box {
            width: 320px;
            min-width: 320px;
            font-family: 'Courier New', Courier, monospace;
            padding: 15px;
            border: 1px solid #ddd;
            margin: 0 auto;
        }
        @media print {
            .no-print { display: none !important; }
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
        }
    </style>
</head>
<body onload="window.print()">
    <div class="text-center no-print my-3">
        <button onclick="window.print()" class="btn btn-primary">Cetak Sekarang</button>
        <button onclick="window.close()" class="btn btn-secondary">Tutup</button>
    </div>

    <?php foreach($bookings as $idx => $b): 
        // Ambil list peserta
        $stmtP = $conn->prepare("SELECT * FROM peserta WHERE booking_id = ? ORDER BY is_ketua DESC, id ASC");
        $stmtP->execute([$b['id']]);
        $peserta = $stmtP->fetchAll();

        // Ambil addons
        $stmtAddons = $conn->prepare("SELECT * FROM booking_addons WHERE booking_id = ?");
        $stmtAddons->execute([$b['id']]);
        $addons = $stmtAddons->fetchAll();
    ?>
    <div class="page-break d-flex justify-content-center mb-5">
        <div class="ticket-box">
            <!-- Receipt Header -->
            <div class="text-center pb-2 border-bottom border-dark" style="border-bottom-style: dashed !important;">
                <?php if ($setting['logo_url'] && $setting['posisi_logo'] !== 'sembunyi'): ?>
                    <img src="../<?= htmlspecialchars($setting['logo_url']) ?>" alt="Logo" style="max-width: 60px; margin-bottom: 5px; filter: grayscale(100%);">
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
                <h6 class="text-center fw-bold mb-1"><?= htmlspecialchars($b['nama_jalur']) ?></h6>
                <p class="text-center mb-3" style="font-size: 0.85rem;">Tgl Naik: <?= date('d/m/Y', strtotime($b['tanggal_masuk'])) ?><br>
                    Tgl Turun: <?= date('d/m/Y', strtotime($b['tanggal_keluar'])) ?>
                </p>

                <div class="text-center mb-3">
                    <span style="font-size: 0.8rem;">KODE BOOKING</span>
                    <h4 class="fw-bold mb-0" style="letter-spacing: 1px;">
                        <?= htmlspecialchars($b['kode_booking']) ?>
                    </h4>
                </div>

                <div class="text-center mb-3">
                    <div id="qrcode_<?= $b['id'] ?>" class="d-inline-block p-1 bg-white" data-kode="<?= htmlspecialchars($b['kode_booking']) ?>"></div>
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
                        <span>Status:</span> <strong><?= $b['status_kunjungan'] ?></strong>
                    </div>
                </div>

                <strong class="d-block mb-2 text-center" style="font-size: 0.9rem;">DAFTAR ROMBONGAN</strong>
                <div class="mb-3" style="font-size: 0.85rem;">
                    <?php foreach ($peserta as $i => $p): ?>
                        <div class="mb-1">
                            <?= $i + 1 ?>. <strong><?= htmlspecialchars($p['nama_lengkap']) ?></strong>
                            <?php if ($p['is_ketua']) echo '[K]'; ?>
                            <br>
                            <span class="ms-3" style="font-size: 0.8rem;"><?= $p['jenis_identitas'] ?>: <?= htmlspecialchars($p['no_identitas']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="border-top border-dark pt-2 mb-3" style="border-top-style: dashed !important; font-size: 0.85rem;">
                    <strong class="d-block mb-2 text-center">RINCIAN BIAYA</strong>
                    <div class="d-flex justify-content-between mb-1">
                        <span>Tiket (x<?= count($peserta) ?>)</span>
                        <span>Rp <?= number_format($b['total_pembayaran'] - array_sum(array_column($addons, 'subtotal')), 0, ',', '.') ?></span>
                    </div>
                    <?php foreach ($addons as $ad): ?>
                        <div class="d-flex justify-content-between mb-1">
                            <span><?= htmlspecialchars($ad['nama_tiket']) ?> (x<?= $ad['qty'] ?>)</span>
                            <span>Rp <?= number_format($ad['subtotal'], 0, ',', '.') ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="border-top border-dark pt-2 pb-2 d-flex justify-content-between align-items-center" style="border-top-style: dashed !important;">
                    <strong style="font-size: 0.9rem;">TOTAL</strong>
                    <strong class="fs-5">Rp <?= number_format($b['total_pembayaran'], 0, ',', '.') ?></strong>
                </div>

                <?php if (!empty($setting['syarat_ketentuan'])): ?>
                    <div class="border-top border-dark pt-3 mt-2" style="border-top-style: dashed !important; font-size: 0.75rem;">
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
        </div>
    </div>
    <?php endforeach; ?>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Generate QR Code untuk semua tiket
            document.querySelectorAll('[id^="qrcode_"]').forEach(function(el) {
                var kode = el.getAttribute('data-kode');
                new QRCode(el, {
                    text: kode,
                    width: 150,
                    height: 150,
                    colorDark: "#000000",
                    colorLight: "#ffffff",
                    correctLevel: QRCode.CorrectLevel.H
                });
            });
        });
    </script>
</body>
</html>
