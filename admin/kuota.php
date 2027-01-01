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

// Validasi input tanggal (default hari ini)
$filter_date = date('Y-m-d');
if (isset($_GET['date']) && is_string($_GET['date'])) {
    $dObj = DateTime::createFromFormat('Y-m-d', $_GET['date']);
    if ($dObj && $dObj->format('Y-m-d') === $_GET['date']) {
        $filter_date = $_GET['date'];
    }
}

$range_days = isset($_GET['days']) ? (int)$_GET['days'] : 14;
if (!in_array($range_days, [7, 14, 30], true)) {
    $range_days = 14;
}

// Ambil daftar jalur sesuai hak akses
if ($isScopedJalur) {
    if (!empty($myJalurIds)) {
        $inJ = implode(',', array_fill(0, count($myJalurIds), '?'));
        $stmtJalur = $conn->prepare("SELECT id, nama_jalur, kuota_harian, status FROM jalur_wisata WHERE id IN ($inJ) ORDER BY nama_jalur ASC");
        $stmtJalur->execute($myJalurIds);
        $jalurList = $stmtJalur->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $jalurList = [];
    }
} else {
    $jalurList = $conn->query("SELECT id, nama_jalur, kuota_harian, status FROM jalur_wisata ORDER BY status DESC, nama_jalur ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Hitung rentang tanggal untuk matriks kalender (mulai dari $filter_date selama $range_days hari)
$end_date = date('Y-m-d', strtotime($filter_date . ' +' . ($range_days - 1) . ' days'));

// Ambil daftar hari libur nasional di rentang tersebut
$stmtLibur = $conn->prepare("SELECT tanggal, keterangan FROM hari_libur WHERE tanggal >= ? AND tanggal <= ?");
$stmtLibur->execute([$filter_date, $end_date]);
$liburMap = [];
foreach ($stmtLibur->fetchAll(PDO::FETCH_ASSOC) as $lb) {
    $liburMap[$lb['tanggal']] = $lb['keterangan'];
}

// Ambil pemakaian kuota (Paid & Pending) secara batch dalam 1 query
$usageMap = []; // $usageMap[jalur_id][tanggal] = ['paid' => x, 'pending' => y, 'total' => z]
if (!empty($jalurList)) {
    $jalurIds = array_map(fn($j) => (int)$j['id'], $jalurList);
    $inIds = implode(',', array_fill(0, count($jalurIds), '?'));
    $sqlUsage = "
        SELECT 
            b.jalur_id,
            b.tanggal_masuk,
            SUM(CASE WHEN b.status_pembayaran IN ('Paid', 'Approved', 'Selesai') THEN 1 ELSE 0 END) AS paid_count,
            SUM(CASE WHEN b.status_pembayaran = 'Pending' THEN 1 ELSE 0 END) AS pending_count,
            COUNT(p.id) AS total_count
        FROM peserta p
        JOIN bookings b ON p.booking_id = b.id
        WHERE b.jalur_id IN ($inIds)
          AND b.tanggal_masuk >= ?
          AND b.tanggal_masuk <= ?
          AND b.status_pembayaran IN ('Pending', 'Paid', 'Approved', 'Selesai')
        GROUP BY b.jalur_id, b.tanggal_masuk
    ";
    $stmtUsage = $conn->prepare($sqlUsage);
    $stmtUsage->execute(array_merge($jalurIds, [$filter_date, $end_date]));
    foreach ($stmtUsage->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $jid = (int)$u['jalur_id'];
        $tgl = $u['tanggal_masuk'];
        $usageMap[$jid][$tgl] = [
            'paid' => (int)$u['paid_count'],
            'pending' => (int)$u['pending_count'],
            'total' => (int)$u['total_count'],
        ];
    }
}

// Hitung ringkasan keseluruhan untuk tanggal yang dipilih
$totalKapasitasHariIni = 0;
$totalPaidHariIni = 0;
$totalPendingHariIni = 0;
$totalTerisiHariIni = 0;
foreach ($jalurList as $j) {
    if (!$j['status']) continue;
    $jid = (int)$j['id'];
    $u = $usageMap[$jid][$filter_date] ?? ['paid' => 0, 'pending' => 0, 'total' => 0];
    $totalKapasitasHariIni += (int)$j['kuota_harian'];
    $totalPaidHariIni += $u['paid'];
    $totalPendingHariIni += $u['pending'];
    $totalTerisiHariIni += $u['total'];
}
$totalSisaHariIni = max(0, $totalKapasitasHariIni - $totalTerisiHariIni);

// Buat daftar tanggal untuk tabel matriks
$dateList = [];
$cur = new DateTime($filter_date);
for ($d = 0; $d < $range_days; $d++) {
    $dateList[] = $cur->format('Y-m-d');
    $cur->modify('+1 day');
}

$namaHari = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

// Helper warna status kuota: Kosong (Biru), Ada (Hijau), Hampir Penuh (Kuning/Oranye), Penuh (Merah), Tutup (Abu)
function getQuotaStatusInfo($isBuka, $terisi, $kapasitas) {
    $sisa = max(0, $kapasitas - $terisi);
    $persen = $kapasitas > 0 ? min(100, round(($terisi / $kapasitas) * 100)) : 0;

    if (!$isBuka) {
        return [
            'key' => 'tutup',
            'label' => 'Tutup',
            'badge_cls' => 'bg-secondary text-white',
            'bar_cls' => 'bg-secondary',
            'card_border' => '#64748b',
            'cell_style' => 'background-color: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1;',
            'sisa' => $sisa,
            'persen' => $persen
        ];
    }
    if ($sisa <= 0) {
        return [
            'key' => 'penuh',
            'label' => 'Penuh',
            'badge_cls' => 'bg-danger text-white',
            'bar_cls' => 'bg-danger',
            'card_border' => '#dc2626',
            'cell_style' => 'background-color: #fee2e2; color: #b91c1c; border: 1px solid #f87171;',
            'sisa' => $sisa,
            'persen' => $persen
        ];
    }
    if ($terisi <= 0) {
        return [
            'key' => 'kosong',
            'label' => 'Kosong',
            'badge_cls' => 'bg-info text-dark',
            'bar_cls' => 'bg-info',
            'card_border' => '#0ea5e9',
            'cell_style' => 'background-color: #e0f2fe; color: #0369a1; border: 1px solid #7dd3fc;',
            'sisa' => $sisa,
            'persen' => $persen
        ];
    }
    if ($persen >= 75 || $sisa <= 10) {
        return [
            'key' => 'hampir_penuh',
            'label' => 'Hampir Penuh',
            'badge_cls' => 'bg-warning text-dark',
            'bar_cls' => 'bg-warning',
            'card_border' => '#f59e0b',
            'cell_style' => 'background-color: #fef3c7; color: #b45309; border: 1px solid #fbbf24;',
            'sisa' => $sisa,
            'persen' => $persen
        ];
    }
    return [
        'key' => 'ada',
        'label' => 'Ada',
        'badge_cls' => 'bg-success text-white',
        'bar_cls' => 'bg-success',
        'card_border' => '#10b981',
        'cell_style' => 'background-color: #dcfce7; color: #15803d; border: 1px solid #4ade80;',
        'sisa' => $sisa,
        'persen' => $persen
    ];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Pantau Sisa Kuota</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <style>
        .quota-card {
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .quota-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(0, 0, 0, 0.08) !important;
        }
        .cell-link {
            display: block;
            text-decoration: none;
            color: inherit;
            padding: 4px 6px;
            border-radius: 8px;
            transition: opacity 0.2s;
        }
        .cell-link:hover {
            opacity: 0.85;
        }
    </style>
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container-fluid px-4 mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-3">
        <div>
            <h4 class="text-success fw-bold mb-1"><i class="fas fa-calendar-check me-1"></i> Pantau Sisa Kuota Pendakian</h4>
            <p class="text-muted small mb-0">Pantau ketersediaan kuota harian per jalur (rincian Paid, Pending, dan Sisa Kuota).</p>
        </div>

        <!-- Filter Tanggal -->
        <form method="GET" class="d-flex flex-wrap align-items-end bg-white border p-3 rounded shadow-sm gap-2">
            <div>
                <label class="small fw-bold text-secondary mb-1">Pilih Tanggal:</label>
                <input type="date" name="date" value="<?= htmlspecialchars($filter_date) ?>" class="form-control form-control-sm border-success">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Rentang Kalender:</label>
                <select name="days" class="form-select form-select-sm border-secondary">
                    <option value="7" <?= $range_days === 7 ? 'selected' : '' ?>>7 Hari ke Depan</option>
                    <option value="14" <?= $range_days === 14 ? 'selected' : '' ?>>14 Hari ke Depan</option>
                    <option value="30" <?= $range_days === 30 ? 'selected' : '' ?>>30 Hari ke Depan</option>
                </select>
            </div>
            <div class="d-flex flex-wrap gap-1">
                <button type="submit" class="btn btn-sm btn-success px-3"><i class="fas fa-search"></i> Tampilkan</button>
                <a href="kuota.php?date=<?= date('Y-m-d') ?>&days=<?= $range_days ?>" class="btn btn-sm btn-outline-secondary">Hari Ini</a>
                <a href="kuota.php?date=<?= date('Y-m-d', strtotime('+1 day')) ?>&days=<?= $range_days ?>" class="btn btn-sm btn-outline-secondary">Besok</a>
                <a href="kuota.php?date=<?= date('Y-m-d', strtotime('+2 days')) ?>&days=<?= $range_days ?>" class="btn btn-sm btn-outline-primary">H+2</a>
            </div>
        </form>
    </div>

    <!-- Ringkasan Keseluruhan Tanggal Terpilih -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm bg-white h-100">
                <div class="card-body py-3 px-3">
                    <small class="text-muted fw-bold d-block">Total Kapasitas (Jalur Buka)</small>
                    <h4 class="fw-bold text-dark mb-0 mt-1"><?= number_format($totalKapasitasHariIni, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Org</small></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm bg-white h-100">
                <div class="card-body py-3 px-3">
                    <small class="text-muted fw-bold d-block">Terisi Lunas (Paid)</small>
                    <h4 class="fw-bold text-primary mb-0 mt-1"><?= number_format($totalPaidHariIni, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Org</small></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm bg-white h-100">
                <div class="card-body py-3 px-3">
                    <small class="text-muted fw-bold d-block">Menunggu Bayar (Pending)</small>
                    <h4 class="fw-bold text-warning mb-0 mt-1"><?= number_format($totalPendingHariIni, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Org</small></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm bg-white h-100">
                <div class="card-body py-3 px-3">
                    <small class="text-muted fw-bold d-block">Total Sisa Kuota (<?= date('d M Y', strtotime($filter_date)) ?>)</small>
                    <h4 class="fw-bold text-success mb-0 mt-1"><?= number_format($totalSisaHariIni, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Org</small></h4>
                </div>
            </div>
        </div>
    </div>

    <!-- Kartu Detail Kuota per Jalur untuk Tanggal Terpilih -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
        <h6 class="fw-bold text-dark mb-0">
            <i class="fas fa-map-signs text-success me-1"></i>
            Sisa Kuota Tanggal <?= date('d M Y', strtotime($filter_date)) ?>
            <?php
            $dowSel = (int)date('w', strtotime($filter_date));
            if (isset($liburMap[$filter_date])) {
                echo ' <span class="badge bg-danger ms-1">Libur: ' . htmlspecialchars($liburMap[$filter_date]) . '</span>';
            } elseif ($dowSel === 0 || $dowSel === 6) {
                echo ' <span class="badge bg-danger ms-1">Weekend</span>';
            } else {
                echo ' <span class="badge bg-secondary ms-1">Weekday</span>';
            }
            ?>
        </h6>
        <div class="small d-flex flex-wrap gap-2">
            <span class="badge rounded-pill px-2 py-1" style="background:#e0f2fe;color:#0369a1;border:1px solid #7dd3fc;">Kosong (0 Terisi)</span>
            <span class="badge rounded-pill px-2 py-1" style="background:#dcfce7;color:#15803d;border:1px solid #4ade80;">Ada (&lt;75% Terisi)</span>
            <span class="badge rounded-pill px-2 py-1" style="background:#fef3c7;color:#b45309;border:1px solid #fbbf24;">Hampir Penuh (&ge;75% / Sisa &le;10)</span>
            <span class="badge rounded-pill px-2 py-1" style="background:#fee2e2;color:#b91c1c;border:1px solid #f87171;">Penuh (Sisa 0)</span>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <?php foreach ($jalurList as $j):
            $jid = (int)$j['id'];
            $kapasitas = (int)$j['kuota_harian'];
            $u = $usageMap[$jid][$filter_date] ?? ['paid' => 0, 'pending' => 0, 'total' => 0];
            $st = getQuotaStatusInfo((bool)$j['status'], $u['total'], $kapasitas);
            $sisa = $st['sisa'];
            $persen = $st['persen'];
            $statusBadgeText = ($st['key'] === 'tutup' || $st['key'] === 'penuh')
                ? $st['label']
                : ($st['label'] . ' • Sisa ' . $sisa);
        ?>
        <div class="col-md-6 col-xl-4">
            <div class="card quota-card border-0 shadow-sm h-100 <?= !$j['status'] ? 'opacity-75' : '' ?>" style="border-top: 4px solid <?= $st['card_border'] ?> !important;">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <h6 class="fw-bold text-dark mb-0"><?= htmlspecialchars($j['nama_jalur']) ?></h6>
                            <small class="<?= $j['status'] ? 'text-success' : 'text-danger' ?> fw-bold">
                                <i class="fas fa-circle me-1" style="font-size: 0.55rem;"></i><?= $j['status'] ? 'Jalur Buka' : 'Jalur Tutup' ?>
                            </small>
                        </div>
                        <span class="badge <?= $st['badge_cls'] ?> rounded-pill px-3 py-2"><?= htmlspecialchars($statusBadgeText) ?></span>
                    </div>

                    <div class="row text-center bg-light rounded py-2 mx-0 mb-2 small">
                        <div class="col-4 border-end">
                            <span class="text-muted d-block" style="font-size: 0.72rem;">Kapasitas</span>
                            <strong class="text-dark"><?= $kapasitas ?></strong>
                        </div>
                        <div class="col-4 border-end">
                            <span class="text-muted d-block" style="font-size: 0.72rem;">Paid</span>
                            <strong class="text-primary"><?= $u['paid'] ?></strong>
                        </div>
                        <div class="col-4">
                            <span class="text-muted d-block" style="font-size: 0.72rem;">Pending</span>
                            <strong class="text-warning"><?= $u['pending'] ?></strong>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between small text-muted mb-1">
                        <span>Terisi: <strong class="text-dark"><?= $u['total'] ?> / <?= $kapasitas ?></strong></span>
                        <span><?= $persen ?>%</span>
                    </div>
                    <div class="progress mb-3" style="height: 8px;">
                        <div class="progress-bar <?= $st['bar_cls'] ?>" role="progressbar" style="width: <?= $persen ?>%;"></div>
                    </div>

                    <div class="d-flex justify-content-end">
                        <a href="bookings.php?jalur_id=<?= $jid ?>&start_date=<?= urlencode($filter_date) ?>&end_date=<?= urlencode($filter_date) ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                            <i class="fas fa-users me-1"></i> Lihat Pendaftar
                        </a>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($jalurList)): ?>
            <div class="col-12">
                <div class="alert alert-secondary text-center">Belum ada jalur pendakian yang tersedia untuk akun Anda.</div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Matriks Kalender Kuota ke Depan -->
    <?php if (!empty($jalurList)): ?>
    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-header bg-white border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="m-0 fw-bold text-primary">
                <i class="fas fa-table me-1"></i> Jadwal Sisa Kuota <?= $range_days ?> Hari (<?= date('d M Y', strtotime($filter_date)) ?> &ndash; <?= date('d M Y', strtotime($end_date)) ?>)
            </h6>
            <div class="small d-flex flex-wrap gap-2">
                <span class="badge px-2 py-1" style="background:#e0f2fe;color:#0369a1;border:1px solid #7dd3fc;">Kosong</span>
                <span class="badge px-2 py-1" style="background:#dcfce7;color:#15803d;border:1px solid #4ade80;">Ada</span>
                <span class="badge px-2 py-1" style="background:#fef3c7;color:#b45309;border:1px solid #fbbf24;">Hampir Penuh</span>
                <span class="badge px-2 py-1" style="background:#fee2e2;color:#b91c1c;border:1px solid #f87171;">Penuh</span>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle text-center mb-0 small">
                    <thead class="table-dark">
                        <tr>
                            <th class="text-start ps-3" style="min-width: 170px;">Tanggal</th>
                            <?php foreach ($jalurList as $j): ?>
                                <th style="min-width: 145px;">
                                    <?= htmlspecialchars($j['nama_jalur']) ?>
                                    <?php if (!$j['status']): ?>
                                        <br><span class="badge bg-danger" style="font-size: 0.65rem;">Tutup</span>
                                    <?php else: ?>
                                        <br><span class="fw-normal opacity-75" style="font-size: 0.7rem;">Maks: <?= (int)$j['kuota_harian'] ?> Org</span>
                                    <?php endif; ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dateList as $tgl):
                            $dow = (int)date('w', strtotime($tgl));
                            $isWeekend = ($dow === 0 || $dow === 6);
                            $isLibur = isset($liburMap[$tgl]);
                        ?>
                        <tr class="<?= ($isWeekend || $isLibur) ? 'table-light' : '' ?>">
                            <td class="text-start ps-3">
                                <strong class="<?= ($isWeekend || $isLibur) ? 'text-danger' : 'text-dark' ?>">
                                    <?= $namaHari[$dow] ?>, <?= date('d M Y', strtotime($tgl)) ?>
                                </strong>
                                <?php if ($isLibur): ?>
                                    <br><span class="badge bg-danger" style="font-size: 0.65rem;"><?= htmlspecialchars($liburMap[$tgl]) ?></span>
                                <?php elseif ($isWeekend): ?>
                                    <br><span class="badge bg-danger bg-opacity-75" style="font-size: 0.65rem;">Weekend</span>
                                <?php endif; ?>
                            </td>
                            <?php foreach ($jalurList as $j):
                                $jid = (int)$j['id'];
                                $kap = (int)$j['kuota_harian'];
                                $u = $usageMap[$jid][$tgl] ?? ['paid' => 0, 'pending' => 0, 'total' => 0];
                                $st = getQuotaStatusInfo((bool)$j['status'], $u['total'], $kap);
                            ?>
                            <td class="p-1">
                                <a href="bookings.php?jalur_id=<?= $jid ?>&start_date=<?= urlencode($tgl) ?>&end_date=<?= urlencode($tgl) ?>" class="cell-link" style="<?= $st['cell_style'] ?>" title="<?= htmlspecialchars($st['label']) ?> - Klik untuk melihat daftar pendaftar">
                                    <div class="fw-bold"><?= htmlspecialchars($st['label']) ?> (Sisa: <?= $st['sisa'] ?>)</div>
                                    <div style="font-size: 0.72rem; opacity: 0.85;">
                                        Paid: <?= $u['paid'] ?> | Pend: <?= $u['pending'] ?>
                                    </div>
                                </a>
                            </td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
