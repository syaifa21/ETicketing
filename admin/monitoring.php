<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header("Location: login.php");
    exit;
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$isAdminMedis = ($_SESSION['role'] === 'Admin Medis');
$myJalurIds = ($isAdminJalur || $isAdminMedis) ? getAdminJalurIds() : [];
$isScopedJalur = $isAdminJalur || ($isAdminMedis && !empty($myJalurIds));

// Ambil daftar jalur untuk filter
$jalurOptions = $conn->query("SELECT id, nama_jalur FROM jalur_wisata ORDER BY nama_jalur ASC")->fetchAll();
if ($isScopedJalur) {
    $jalurOptions = array_values(array_filter($jalurOptions, fn($j) => in_array((int)$j['id'], $myJalurIds, true)));
}

// Filter
if ($isScopedJalur) {
    if (count($myJalurIds) === 1) {
        $filter_jalur = $myJalurIds[0];
    } else {
        $reqJalur = isset($_GET['jalur_id']) ? (int)$_GET['jalur_id'] : 0;
        $filter_jalur = ($reqJalur && in_array($reqJalur, $myJalurIds, true)) ? $reqJalur : '';
    }
} else {
    $filter_jalur = isset($_GET['jalur_id']) ? $_GET['jalur_id'] : '';
}
$start_date = isset($_GET['start_date']) ? $_GET['start_date'] : date('Y-m-01');
$end_date = isset($_GET['end_date']) ? $_GET['end_date'] : date('Y-m-t');

$whereClause = "WHERE b.status_pembayaran = 'Paid' AND b.tanggal_masuk >= ? AND b.tanggal_masuk <= ?";
$params = [$start_date, $end_date];

if (!empty($filter_jalur)) {
    $whereClause .= " AND b.jalur_id = ?";
    $params[] = $filter_jalur;
} elseif ($isScopedJalur) {
    if (!empty($myJalurIds)) {
        $inJalur = implode(',', array_fill(0, count($myJalurIds), '?'));
        $whereClause .= " AND b.jalur_id IN ($inJalur)";
        $params = array_merge($params, $myJalurIds);
    } else {
        $whereClause .= " AND 1=0";
    }
}

// Query pengelompokan berdasarkan Tanggal Masuk dan Jalur Wisata
$query = "
    SELECT 
        b.tanggal_masuk,
        j.id as jalur_id,
        j.nama_jalur,
        COUNT(b.id) as total_rombongan,
        SUM(CASE WHEN b.status_kunjungan = 'Booking' THEN 1 ELSE 0 END) as belum_checkin,
        SUM(CASE WHEN b.status_kunjungan = 'Di Gunung' THEN 1 ELSE 0 END) as sedang_mendaki,
        SUM(CASE WHEN b.status_kunjungan = 'Selesai' THEN 1 ELSE 0 END) as selesai,
        SUM((SELECT COUNT(*) FROM peserta WHERE booking_id = b.id)) as total_orang
    FROM bookings b
    JOIN jalur_wisata j ON b.jalur_id = j.id
    $whereClause
    GROUP BY b.tanggal_masuk, j.id, j.nama_jalur
    ORDER BY b.tanggal_masuk DESC, j.nama_jalur ASC
";

$stmt = $conn->prepare($query);
$stmt->execute($params);
$monitoringData = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Monitoring Kunjungan Rinci</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container-fluid px-4 mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-3">
        <div>
            <h4 class="text-primary fw-bold mb-1"><i class="fas fa-chart-line"></i> Monitoring Rinci</h4>
            <p class="text-muted small mb-0">Laporan operasional gerbang pendakian per hari dan per jalur.</p>
        </div>
        
        <!-- Filter Form -->
        <form method="GET" class="d-flex flex-wrap align-items-end bg-white border p-3 rounded shadow-sm gap-2">
            <?php if(!$isScopedJalur || count($myJalurIds) > 1): ?>
            <div>
                <label class="small fw-bold text-secondary mb-1">Filter Jalur:</label>
                <select name="jalur_id" class="form-select form-select-sm border-secondary" style="min-width: 180px;">
                    <option value=""><?= $isScopedJalur ? 'Semua Jalur Anda' : 'Semua Jalur Wisata' ?></option>
                    <?php foreach($jalurOptions as $opt): ?>
                        <option value="<?= $opt['id'] ?>" <?= ($filter_jalur == $opt['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['nama_jalur']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label class="small fw-bold text-secondary mb-1">Mulai Tanggal:</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Sampai Tanggal:</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary px-3"><i class="fas fa-search"></i> Terapkan Filter</button>
                <button type="button" class="btn btn-sm btn-success px-3" onclick="window.print()"><i class="fas fa-print"></i> Cetak</button>
            </div>
        </form>
    </div>
    
    <div class="card shadow-sm border-0 rounded-4 mt-3">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle text-center mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th rowspan="2" class="align-middle">Tanggal</th>
                            <th rowspan="2" class="align-middle text-start">Jalur Wisata</th>
                            <th colspan="2" class="bg-primary border-light">Total Target</th>
                            <th colspan="3" class="bg-secondary border-light">Status Kedatangan (Rombongan)</th>
                            <th rowspan="2" class="align-middle bg-dark border-light no-print">Aksi</th>
                        </tr>
                        <tr>
                            <th class="bg-primary border-light">Rombongan</th>
                            <th class="bg-primary border-light">Orang</th>
                            <th class="bg-secondary border-light text-warning">Belum Check-In <i class="fas fa-clock"></i></th>
                            <th class="bg-secondary border-light text-info">Di Gunung <i class="fas fa-hiking"></i></th>
                            <th class="bg-secondary border-light text-success">Selesai <i class="fas fa-check"></i></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $total_rombongan = 0;
                        $total_orang = 0;
                        $tot_belum = 0;
                        $tot_gunung = 0;
                        $tot_selesai = 0;
                        
                        foreach($monitoringData as $idx => $row): 
                            $total_rombongan += $row['total_rombongan'];
                            $total_orang += $row['total_orang'];
                            $tot_belum += $row['belum_checkin'];
                            $tot_gunung += $row['sedang_mendaki'];
                            $tot_selesai += $row['selesai'];

                            // Ambil detail tim
                            $stmtTim = $conn->prepare("
                                SELECT b.kode_booking, b.status_kunjungan, 
                                       (SELECT nama_lengkap FROM peserta WHERE booking_id = b.id ORDER BY is_ketua DESC LIMIT 1) as nama_ketua,
                                       (SELECT COUNT(*) FROM peserta WHERE booking_id = b.id) as jml_peserta
                                FROM bookings b 
                                WHERE b.tanggal_masuk = ? AND b.jalur_id = ? AND b.status_pembayaran = 'Paid'
                            ");
                            $stmtTim->execute([$row['tanggal_masuk'], $row['jalur_id']]);
                            $timList = $stmtTim->fetchAll();
                        ?>
                        <tr>
                            <td class="fw-bold"><?= date('d M Y', strtotime($row['tanggal_masuk'])) ?></td>
                            <td class="text-start fw-bold text-success"><?= htmlspecialchars($row['nama_jalur']) ?></td>
                            <td><span class="badge bg-primary fs-6"><?= $row['total_rombongan'] ?></span></td>
                            <td><strong><?= $row['total_orang'] ?></strong> org</td>
                            
                            <td class="<?= $row['belum_checkin'] > 0 ? 'table-warning fw-bold text-dark' : 'text-muted' ?>">
                                <?= $row['belum_checkin'] ?>
                            </td>
                            
                            <td class="<?= $row['sedang_mendaki'] > 0 ? 'table-info fw-bold text-dark' : 'text-muted' ?>">
                                <?= $row['sedang_mendaki'] ?>
                            </td>
                            
                            <td class="<?= $row['selesai'] > 0 ? 'table-success fw-bold text-dark' : 'text-muted' ?>">
                                <?= $row['selesai'] ?>
                            </td>
                            
                            <td class="no-print">
                                <button class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold" data-bs-toggle="modal" data-bs-target="#modalTim<?= $idx ?>">
                                    <i class="fas fa-search"></i> Lihat Tim
                                </button>
                            </td>
                        </tr>

                        </tr>
                        <?php endforeach; ?>
                        
                        <?php if(empty($monitoringData)): ?>
                            <tr><td colspan="7" class="py-5 text-muted fst-italic">Tidak ada data kunjungan pada rentang tanggal tersebut.</td></tr>
                        <?php else: ?>
                            <tr class="table-dark fw-bold fs-5">
                                <td colspan="2" class="text-end pe-4">GRAND TOTAL</td>
                                <td><?= $total_rombongan ?></td>
                                <td><?= $total_orang ?> org</td>
                                <td class="text-warning"><?= $tot_belum ?></td>
                                <td class="text-info"><?= $tot_gunung ?></td>
                                <td class="text-success"><?= $tot_selesai ?></td>
                                <td class="no-print"></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modals Detail Tim (Dirender di luar tabel agar HTML valid) -->
<?php 
foreach($monitoringData as $idx => $row): 
    $stmtTim = $conn->prepare("
        SELECT b.kode_booking, b.status_kunjungan, 
               (SELECT nama_lengkap FROM peserta WHERE booking_id = b.id ORDER BY is_ketua DESC LIMIT 1) as nama_ketua,
               (SELECT COUNT(*) FROM peserta WHERE booking_id = b.id) as jml_peserta
        FROM bookings b 
        WHERE b.tanggal_masuk = ? AND b.jalur_id = ? AND b.status_pembayaran = 'Paid'
    ");
    $stmtTim->execute([$row['tanggal_masuk'], $row['jalur_id']]);
    $timList = $stmtTim->fetchAll();
?>
<div class="modal fade text-start no-print" id="modalTim<?= $idx ?>" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="fas fa-users"></i> Daftar Tim - <?= htmlspecialchars($row['nama_jalur']) ?> (<?= date('d M Y', strtotime($row['tanggal_masuk'])) ?>)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Kode Booking</th>
                                <th>Ketua Tim</th>
                                <th>Jumlah Peserta</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($timList as $t): ?>
                            <tr>
                                <td class="ps-3 fw-bold text-primary"><?= htmlspecialchars($t['kode_booking']) ?></td>
                                <td><?= htmlspecialchars($t['nama_ketua']) ?></td>
                                <td><?= $t['jml_peserta'] ?> Orang</td>
                                <td>
                                    <?php if($t['status_kunjungan'] === 'Booking'): ?>
                                        <span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> Belum Check-In</span>
                                    <?php elseif($t['status_kunjungan'] === 'Di Gunung'): ?>
                                        <span class="badge bg-info"><i class="fas fa-hiking"></i> Di Gunung</span>
                                    <?php else: ?>
                                        <span class="badge bg-success"><i class="fas fa-check-double"></i> Selesai</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if(empty($timList)): ?>
                                <tr><td colspan="4" class="text-center py-3 text-muted">Tidak ada tim.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<style>
    @media print {
        body { background: white !important; }
        .navbar, form, .btn { display: none !important; }
        .card { box-shadow: none !important; border: none !important; }
        .table { border: 1px solid #000 !important; }
        .table th, .table td { border: 1px solid #000 !important; }
    }
</style>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
