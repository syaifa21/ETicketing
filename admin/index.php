<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header('Location: login.php');
    exit;
}

// RBAC - Filter Jalur Otomatis untuk Pengelola (Admin Jalur & Admin Medis bila di-assign jalur)
$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$isAdminMedis = ($_SESSION['role'] === 'Admin Medis');
$myJalurIds = ($isAdminJalur || $isAdminMedis) ? getAdminJalurIds() : [];
$isScopedJalur = $isAdminJalur || ($isAdminMedis && !empty($myJalurIds));
$jalurOptions = $conn->query("SELECT id, nama_jalur FROM jalur_wisata ORDER BY nama_jalur ASC")->fetchAll();
if ($isScopedJalur) {
    $jalurOptions = array_values(array_filter($jalurOptions, fn($j) => in_array((int)$j['id'], $myJalurIds, true)));
}

if ($isScopedJalur) {
    if (count($myJalurIds) === 1) {
        $filter_jalur = $myJalurIds[0];
        $activeJalurIds = $myJalurIds;
    } else {
        $reqJalur = isset($_GET['jalur_id']) ? (int)$_GET['jalur_id'] : 0;
        if ($reqJalur && in_array($reqJalur, $myJalurIds, true)) {
            $filter_jalur = $reqJalur;
            $activeJalurIds = [$reqJalur];
        } else {
            $filter_jalur = '';
            $activeJalurIds = $myJalurIds;
        }
    }
} else {
    // Super Admin, Bendahara, dan Admin Medis (akses semua jalur) bebas memfilter
    $filter_jalur = isset($_GET['jalur_id']) && $_GET['jalur_id'] !== '' ? (int)$_GET['jalur_id'] : '';
    $activeJalurIds = $filter_jalur ? [$filter_jalur] : [];
}

$whereClause = "";
$whereClauseWhere = "";
$params = [];

if (!empty($activeJalurIds)) {
    $inPlaceholders = implode(',', array_fill(0, count($activeJalurIds), '?'));
    $whereClause = "AND jalur_id IN ($inPlaceholders)";
    $whereClauseWhere = "WHERE jalur_id IN ($inPlaceholders)";
    $params = $activeJalurIds;
} elseif ($isAdminJalur) {
    $whereClause = "AND 1=0";
    $whereClauseWhere = "WHERE 1=0";
}

// Ambil Statistik
if (!empty($whereClauseWhere)) {
    $stmt1 = $conn->prepare("SELECT COUNT(*) FROM bookings $whereClauseWhere");
    $stmt1->execute($params);
    $totalBookings = $stmt1->fetchColumn();

    $stmt2 = $conn->prepare("SELECT SUM(total_pembayaran) FROM bookings WHERE status_pembayaran = 'Paid' $whereClause");
    $stmt2->execute($params);
    $totalPendapatan = $stmt2->fetchColumn() ?: 0;

    $stmt3 = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE status_pembayaran = 'Pending' AND bukti_bayar IS NOT NULL $whereClause");
    $stmt3->execute($params);
    $pendingApprovals = $stmt3->fetchColumn();

    $stmt4 = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Booking' $whereClause");
    $stmt4->execute($params);
    $countBelumCheckin = $stmt4->fetchColumn();

    $stmt5 = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Di Gunung' $whereClause");
    $stmt5->execute($params);
    $countSedangMendaki = $stmt5->fetchColumn();

    $stmt6 = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Selesai' $whereClause");
    $stmt6->execute($params);
    $countSelesai = $stmt6->fetchColumn();
} else {
    $totalBookings = $conn->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
    $totalPendapatan = $conn->query("SELECT SUM(total_pembayaran) FROM bookings WHERE status_pembayaran = 'Paid'")->fetchColumn() ?: 0;
    $pendingApprovals = $conn->query("SELECT COUNT(*) FROM bookings WHERE status_pembayaran = 'Pending' AND bukti_bayar IS NOT NULL")->fetchColumn();
    $countBelumCheckin = $conn->query("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Booking'")->fetchColumn();
    $countSedangMendaki = $conn->query("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Di Gunung'")->fetchColumn();
    $countSelesai = $conn->query("SELECT COUNT(*) FROM bookings WHERE status_kunjungan = 'Selesai'")->fetchColumn();
}

$jalurAktif = $conn->query("SELECT COUNT(*) FROM jalur_wisata WHERE status = 1")->fetchColumn();

// --- STATISTIK SETORAN SPLIT (PBPJWA -> ADMIN JALUR, CEK KESEHATAN -> DOKTER) ---
$whereClauseB = "";
if (!empty($activeJalurIds)) {
    $inB = implode(',', array_fill(0, count($activeJalurIds), '?'));
    $whereClauseB = "AND b.jalur_id IN ($inB)";
} elseif ($isAdminJalur) {
    $whereClauseB = "AND 1=0";
}

// Ambil rincian seluruh add-on beserta status setor PBPJWA (sudah_setor) & Dokter (sudah_setor_dokter)
$sqlSetorAddon = "
    SELECT
        ba.nama_tiket,
        COALESCE(SUM(ba.qty), 0) AS total_qty,
        COALESCE(SUM(ba.subtotal), 0) AS total_all,
        COALESCE(SUM(CASE WHEN b.sudah_setor = 1 THEN ba.subtotal ELSE 0 END), 0) AS setor_pbpjwa,
        COALESCE(SUM(CASE WHEN b.sudah_setor = 0 OR b.sudah_setor IS NULL THEN ba.subtotal ELSE 0 END), 0) AS belum_pbpjwa,
        COALESCE(SUM(CASE WHEN b.sudah_setor_dokter = 1 THEN ba.subtotal ELSE 0 END), 0) AS setor_dokter,
        COALESCE(SUM(CASE WHEN b.sudah_setor_dokter = 0 OR b.sudah_setor_dokter IS NULL THEN ba.subtotal ELSE 0 END), 0) AS belum_dokter
    FROM booking_addons ba
    JOIN bookings b ON ba.booking_id = b.id
    WHERE b.status_pembayaran = 'Paid' $whereClauseB
    GROUP BY ba.nama_tiket
";
$stmtSetorAddon = $conn->prepare($sqlSetorAddon);
$stmtSetorAddon->execute($params);
$addonSetorRows = $stmtSetorAddon->fetchAll(PDO::FETCH_ASSOC);

usort($addonSetorRows, function($a, $b) {
    $rank = function($s) {
        if (stripos($s, 'PNBP') !== false) return 0;
        if (stripos($s, 'PBPJWA') !== false) return 1;
        if (stripos($s, 'Kesehatan') !== false || stripos($s, 'Dokter') !== false) return 2;
        if (stripos($s, 'Asuransi') !== false) return 3;
        return 4;
    };
    $ra = $rank($a['nama_tiket']);
    $rb = $rank($b['nama_tiket']);
    return $ra === $rb ? strcasecmp($a['nama_tiket'], $b['nama_tiket']) : $ra - $rb;
});

// Akumulasi PBPJWA (untuk Admin Jalur) & Cek Kesehatan (untuk Dokter)
$pbpjwaTotal = 0.0;
$pbpjwaSetor = 0.0;
$pbpjwaBelum = 0.0;
$dokterTotal = 0.0;
$dokterSetor = 0.0;
$dokterBelum = 0.0;
$sumAddonAll = 0.0;

foreach ($addonSetorRows as $ar) {
    $cat = getItemSetorCategory($ar['nama_tiket']);
    $sumAddonAll += (float)$ar['total_all'];
    if ($cat === 'pbpjwa') {
        $pbpjwaTotal += (float)$ar['total_all'];
        $pbpjwaSetor += (float)$ar['setor_pbpjwa'];
        $pbpjwaBelum += (float)$ar['belum_pbpjwa'];
    } elseif ($cat === 'dokter') {
        $dokterTotal += (float)$ar['total_all'];
        $dokterSetor += (float)$ar['setor_dokter'];
        $dokterBelum += (float)$ar['belum_dokter'];
    }
}

// Jumlah transaksi & tanggal setor terakhir khusus booking yang memiliki PBPJWA
$sqlCountPbpjwa = "
    SELECT
        COUNT(DISTINCT CASE WHEN b.sudah_setor = 1 THEN b.id END) AS cnt_setor,
        COUNT(DISTINCT CASE WHEN b.sudah_setor = 0 OR b.sudah_setor IS NULL THEN b.id END) AS cnt_belum,
        MAX(CASE WHEN b.sudah_setor = 1 THEN b.tanggal_setor ELSE NULL END) AS last_setor
    FROM bookings b
    JOIN booking_addons ba ON ba.booking_id = b.id
    WHERE b.status_pembayaran = 'Paid'
      AND LOWER(ba.nama_tiket) LIKE '%pbpjwa%'
      $whereClauseB
";
$stmtCountPbpjwa = $conn->prepare($sqlCountPbpjwa);
$stmtCountPbpjwa->execute($params);
$pbpjwaMeta = $stmtCountPbpjwa->fetch(PDO::FETCH_ASSOC) ?: [];
$countPbpjwaSetor = (int)($pbpjwaMeta['cnt_setor'] ?? 0);
$countPbpjwaBelum = (int)($pbpjwaMeta['cnt_belum'] ?? 0);
$lastSetorPbpjwa = $pbpjwaMeta['last_setor'] ?? null;

// Jumlah transaksi & tanggal setor terakhir khusus booking yang memiliki Cek Kesehatan (Dokter)
$sqlCountDokter = "
    SELECT
        COUNT(DISTINCT CASE WHEN b.sudah_setor_dokter = 1 THEN b.id END) AS cnt_setor,
        COUNT(DISTINCT CASE WHEN b.sudah_setor_dokter = 0 OR b.sudah_setor_dokter IS NULL THEN b.id END) AS cnt_belum,
        MAX(CASE WHEN b.sudah_setor_dokter = 1 THEN b.tanggal_setor_dokter ELSE NULL END) AS last_setor
    FROM bookings b
    JOIN booking_addons ba ON ba.booking_id = b.id
    WHERE b.status_pembayaran = 'Paid'
      AND (LOWER(ba.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba.nama_tiket) LIKE '%dokter%' OR LOWER(ba.nama_tiket) LIKE '%medis%' OR LOWER(ba.nama_tiket) LIKE '%sehat%')
      $whereClauseB
";
$stmtCountDokter = $conn->prepare($sqlCountDokter);
$stmtCountDokter->execute($params);
$dokterMeta = $stmtCountDokter->fetch(PDO::FETCH_ASSOC) ?: [];
$countDokterSetor = (int)($dokterMeta['cnt_setor'] ?? 0);
$countDokterBelum = (int)($dokterMeta['cnt_belum'] ?? 0);
$lastSetorDokter = $dokterMeta['last_setor'] ?? null;

// Tabel rincian split untuk Super Admin & Bendahara
$dashboardSplitRows = [
    [
        'nama' => 'Tiket Masuk (WNI/WNA)',
        'kategori' => 'lainnya',
        'tujuan' => 'Kas / BTNGC',
        'total_all' => (float)$totalPendapatan - $sumAddonAll,
        'total_setor' => null,
        'total_belum' => null,
    ]
];
foreach ($addonSetorRows as $ar) {
    $cat = getItemSetorCategory($ar['nama_tiket']);
    $tujuan = 'Kas / Lainnya';
    $tSetor = null;
    $tBelum = null;
    if ($cat === 'pbpjwa') {
        $tujuan = 'Setor ke Admin Jalur';
        $tSetor = (float)$ar['setor_pbpjwa'];
        $tBelum = (float)$ar['belum_pbpjwa'];
    } elseif ($cat === 'dokter') {
        $tujuan = 'Setor ke Dokter';
        $tSetor = (float)$ar['setor_dokter'];
        $tBelum = (float)$ar['belum_dokter'];
    } elseif (stripos($ar['nama_tiket'], 'PNBP') !== false) {
        $tujuan = 'Kas Negara (PNBP)';
    } elseif (stripos($ar['nama_tiket'], 'Asuransi') !== false) {
        $tujuan = 'Pihak Asuransi';
    }
    $dashboardSplitRows[] = [
        'nama' => $ar['nama_tiket'],
        'kategori' => $cat,
        'tujuan' => $tujuan,
        'total_all' => (float)$ar['total_all'],
        'total_setor' => $tSetor,
        'total_belum' => $tBelum,
    ];
}
// --------------------------------------------------------------------

// --- RINGKASAN PER JALUR (JUMLAH PENDAKI & JUMLAH UANG, SEMUA JALUR TERLIHAT SEKALIGUS) ---
$perJalurScopeWhere = "";
$perJalurParams = [];
if ($isScopedJalur) {
    if (!empty($myJalurIds)) {
        $inPj = implode(',', array_fill(0, count($myJalurIds), '?'));
        $perJalurScopeWhere = "WHERE j.id IN ($inPj)";
        $perJalurParams = $myJalurIds;
    } else {
        $perJalurScopeWhere = "WHERE 1=0";
    }
}

if ($isAdminJalur) {
    $uAggSubquery = "
        SELECT b.jalur_id, COALESCE(SUM(ba.subtotal), 0) AS total_uang
        FROM bookings b
        JOIN booking_addons ba ON ba.booking_id = b.id
        WHERE b.status_pembayaran = 'Paid'
          AND LOWER(ba.nama_tiket) LIKE '%pbpjwa%'
        GROUP BY b.jalur_id
    ";
    $labelUangPerJalur = 'Dana PBPJWA';
} elseif ($isAdminMedis) {
    $uAggSubquery = "
        SELECT b.jalur_id, COALESCE(SUM(ba.subtotal), 0) AS total_uang
        FROM bookings b
        JOIN booking_addons ba ON ba.booking_id = b.id
        WHERE b.status_pembayaran = 'Paid'
          AND (LOWER(ba.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba.nama_tiket) LIKE '%dokter%' OR LOWER(ba.nama_tiket) LIKE '%medis%' OR LOWER(ba.nama_tiket) LIKE '%sehat%')
        GROUP BY b.jalur_id
    ";
    $labelUangPerJalur = 'Dana Kesehatan';
} else {
    $uAggSubquery = "
        SELECT b.jalur_id, COALESCE(SUM(b.total_pembayaran), 0) AS total_uang
        FROM bookings b
        WHERE b.status_pembayaran = 'Paid'
        GROUP BY b.jalur_id
    ";
    $labelUangPerJalur = 'Jumlah Uang';
}

$sqlPerJalur = "
    SELECT j.id, j.nama_jalur, j.status,
           COALESCE(p_agg.total_pendaki, 0) AS total_pendaki,
           COALESCE(u_agg.total_uang, 0) AS total_uang
    FROM jalur_wisata j
    LEFT JOIN (
        SELECT b.jalur_id, COUNT(p.id) AS total_pendaki
        FROM bookings b
        JOIN peserta p ON p.booking_id = b.id
        WHERE b.status_pembayaran = 'Paid'
        GROUP BY b.jalur_id
    ) p_agg ON p_agg.jalur_id = j.id
    LEFT JOIN (
        $uAggSubquery
    ) u_agg ON u_agg.jalur_id = j.id
    $perJalurScopeWhere
    ORDER BY j.nama_jalur ASC
";
$stmtPerJalur = $conn->prepare($sqlPerJalur);
$stmtPerJalur->execute($perJalurParams);
$ringkasanPerJalur = $stmtPerJalur->fetchAll(PDO::FETCH_ASSOC);
$stmtPerJalur->closeCursor();
// -----------------------------------------------------------------------------------------

// --- DATA UNTUK GRAFIK CHART.JS (PENGUNJUNG BULANAN TAHUN INI) ---
$currentYear = date('Y');
$chartDataQuery = "SELECT MONTH(tanggal_masuk) as bulan, SUM(1) as total 
                   FROM bookings 
                   WHERE status_pembayaran = 'Paid' AND YEAR(tanggal_masuk) = ? 
                   $whereClause 
                   GROUP BY MONTH(tanggal_masuk)";
$stmtChart = $conn->prepare($chartDataQuery);

$chartParams = array_merge([$currentYear], $params);
$stmtChart->execute($chartParams);
$chartResults = $stmtChart->fetchAll();

$monthlyData = array_fill(1, 12, 0); // Default 0 for 12 months
foreach ($chartResults as $row) {
    $monthlyData[(int)$row['bulan']] = (int)$row['total'];
}
$monthlyDataJson = json_encode(array_values($monthlyData));
// -----------------------------------------------------------------
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container-fluid px-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="mb-0 fw-bold text-success"><i class="fas fa-chart-pie me-2"></i> Dashboard Overview</h3>
        <!-- Filter Form -->
        <?php if(!$isScopedJalur || count($myJalurIds) > 1): ?>
        <form method="GET" class="d-flex align-items-center bg-white p-2 rounded shadow-sm border">
            <label class="me-2 small fw-bold text-secondary"><i class="fas fa-filter"></i> Filter Jalur:</label>
            <select name="jalur_id" class="form-select form-select-sm border-0 bg-light me-2" style="width: 220px; font-weight: 500;" onchange="this.form.submit()">
                <option value=""><?= $isScopedJalur ? '-- Semua Jalur Anda --' : '-- Semua Jalur Wisata --' ?></option>
                <?php foreach($jalurOptions as $opt): ?>
                    <option value="<?= $opt['id'] ?>" <?= ($filter_jalur == $opt['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($opt['nama_jalur']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php else: ?>
            <div class="bg-white p-2 px-4 rounded shadow-sm border text-success fw-bold">
                <i class="fas fa-map-marker-alt"></i> Jalur Anda: 
                <?= htmlspecialchars($jalurOptions[0]['nama_jalur'] ?? 'Tidak Diketahui') ?>
            </div>
        <?php endif; ?>
    </div>
    
    <div class="row">
        <!-- Card 1 -->
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Total Pendaftaran</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $totalBookings ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-clipboard-list fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 100px; opacity: 0.1; z-index: 0;"><i class="fas fa-clipboard-list"></i></div>
            </div>
        </div>
        
        <!-- Card 2 -->
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 overflow-hidden" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75"><?= $isAdminJalur ? 'Total Dana PBPJWA' : ($isAdminMedis ? 'Total Dana Pemeriksaan Kesehatan' : 'Total Pendapatan') ?></div>
                            <div class="h4 mb-0 font-weight-bold">Rp <?= number_format($isAdminJalur ? $pbpjwaTotal : ($isAdminMedis ? $dokterTotal : $totalPendapatan), 0, ',', '.') ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-wallet fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 100px; opacity: 0.1; z-index: 0;"><i class="fas fa-wallet"></i></div>
            </div>
        </div>
        
        <!-- Card 3 -->
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Menunggu Validasi</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $pendingApprovals ?></div>
                            <?php if($pendingApprovals > 0): ?>
                                <a href="bookings.php" class="small text-white mt-1 d-block stretched-link opacity-75 text-decoration-none">Lihat Detail <i class="fas fa-arrow-right"></i></a>
                            <?php endif; ?>
                        </div>
                        <div class="col-auto"><i class="fas fa-hourglass-half fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 100px; opacity: 0.1; z-index: 0;"><i class="fas fa-hourglass-half"></i></div>
            </div>
        </div>

        <!-- Card 4 -->
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #06b6d4 0%, #0891b2 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Jalur Aktif</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $jalurAktif ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-mountain fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 100px; opacity: 0.1; z-index: 0;"><i class="fas fa-mountain"></i></div>
            </div>
        </div>
    </div>

    <?php if (count($ringkasanPerJalur) > 1): ?>
    <!-- Ringkasan Per Jalur (Semua Jalur Terlihat Sekaligus: Pendaki & Uang) -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 mt-1 gap-2">
        <h5 class="mb-0 fw-bold text-secondary">
            <i class="fas fa-route text-success me-2"></i> Ringkasan Per Jalur (Pendaki &amp; <?= htmlspecialchars($labelUangPerJalur) ?>)
        </h5>
        <?php if (!empty($filter_jalur)): ?>
            <a href="index.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                <i class="fas fa-undo me-1"></i> Tampilkan Semua Jalur
            </a>
        <?php endif; ?>
    </div>
    <div class="row g-3 mb-4">
        <?php foreach ($ringkasanPerJalur as $rpj):
            $isActiveCard = (!empty($filter_jalur) && (int)$filter_jalur === (int)$rpj['id']);
            $targetHref = $isActiveCard ? 'index.php' : ('index.php?jalur_id=' . (int)$rpj['id']);
        ?>
        <div class="col-xl-3 col-lg-4 col-md-6">
            <a href="<?= $targetHref ?>" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100 bg-white <?= $isActiveCard ? 'border border-2 border-success' : '' ?>" style="border-top: 4px solid <?= $isActiveCard ? '#059669' : '#10b981' ?> !important; transition: transform 0.15s;">
                    <div class="card-body py-3 px-3">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <div class="fw-bold text-dark small lh-sm pe-2">
                                <i class="fas fa-map-marker-alt text-success me-1"></i><?= htmlspecialchars($rpj['nama_jalur']) ?>
                            </div>
                            <?php if ($isActiveCard): ?>
                                <span class="badge bg-success" style="font-size: 0.65rem;">Aktif</span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex justify-content-between align-items-center border-top pt-2 mt-1">
                            <div>
                                <div class="text-muted" style="font-size: 0.72rem;">Pendaki</div>
                                <div class="fw-bold text-primary fs-6">
                                    <i class="fas fa-users me-1"></i><?= number_format((int)$rpj['total_pendaki'], 0, ',', '.') ?> <small class="fw-normal text-muted">Org</small>
                                </div>
                            </div>
                            <div class="text-end">
                                <div class="text-muted" style="font-size: 0.72rem;"><?= htmlspecialchars($labelUangPerJalur) ?></div>
                                <div class="fw-bold text-success fs-6">
                                    Rp <?= number_format((float)$rpj['total_uang'], 0, ',', '.') ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($isAdminJalur): ?>
    <!-- Khusus Admin Jalur: Hanya Data Setoran PBPJWA dari Bendahara -->
    <h4 class="mb-3 fw-bold text-secondary mt-2">
        <i class="fas fa-hand-holding-usd text-success me-2"></i> Status Setoran Dana PBPJWA dari Bendahara
    </h4>
    <div class="row">
        <div class="col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #059669 0%, #047857 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">PBPJWA Sudah Disetor Bendahara</div>
                            <div class="h3 mb-1 font-weight-bold">Rp <?= number_format($pbpjwaSetor, 0, ',', '.') ?></div>
                            <div class="small opacity-75">
                                <i class="fas fa-check-circle me-1"></i> <?= number_format($countPbpjwaSetor, 0, ',', '.') ?> Transaksi
                                <?php if (!empty($lastSetorPbpjwa)): ?>
                                    &bull; Terakhir setor: <?= date('d M Y H:i', strtotime($lastSetorPbpjwa)) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-auto"><i class="fas fa-check-double fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 110px; opacity: 0.08; z-index: 0;"><i class="fas fa-hand-holding-usd"></i></div>
            </div>
        </div>

        <div class="col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #ea580c 0%, #c2410c 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">PBPJWA Belum Disetor Bendahara</div>
                            <div class="h3 mb-1 font-weight-bold">Rp <?= number_format($pbpjwaBelum, 0, ',', '.') ?></div>
                            <div class="small opacity-75">
                                <i class="fas fa-clock me-1"></i> <?= number_format($countPbpjwaBelum, 0, ',', '.') ?> Transaksi menunggu transfer dari Bendahara
                            </div>
                        </div>
                        <div class="col-auto"><i class="fas fa-hourglass-end fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 110px; opacity: 0.08; z-index: 0;"><i class="fas fa-clock"></i></div>
            </div>
        </div>
    </div>
    <?php elseif ($isAdminMedis): ?>
    <!-- Khusus Admin Medis: Hanya Data Setoran Pemeriksaan Kesehatan dari Bendahara -->
    <h4 class="mb-3 fw-bold text-secondary mt-2">
        <i class="fas fa-user-md text-primary me-2"></i> Status Setoran Dana Pemeriksaan Kesehatan dari Bendahara
    </h4>
    <div class="row">
        <div class="col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Kesehatan Sudah Disetor Bendahara</div>
                            <div class="h3 mb-1 font-weight-bold">Rp <?= number_format($dokterSetor, 0, ',', '.') ?></div>
                            <div class="small opacity-75">
                                <i class="fas fa-check-circle me-1"></i> <?= number_format($countDokterSetor, 0, ',', '.') ?> Transaksi
                                <?php if (!empty($lastSetorDokter)): ?>
                                    &bull; Terakhir setor: <?= date('d M Y H:i', strtotime($lastSetorDokter)) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-auto"><i class="fas fa-stethoscope fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 110px; opacity: 0.08; z-index: 0;"><i class="fas fa-user-md"></i></div>
            </div>
        </div>

        <div class="col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #d97706 0%, #b45309 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Kesehatan Belum Disetor Bendahara</div>
                            <div class="h3 mb-1 font-weight-bold">Rp <?= number_format($dokterBelum, 0, ',', '.') ?></div>
                            <div class="small opacity-75">
                                <i class="fas fa-clock me-1"></i> <?= number_format($countDokterBelum, 0, ',', '.') ?> Transaksi menunggu transfer dari Bendahara
                            </div>
                        </div>
                        <div class="col-auto"><i class="fas fa-hourglass-end fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 110px; opacity: 0.08; z-index: 0;"><i class="fas fa-clock"></i></div>
            </div>
        </div>
    </div>
    <?php else: ?>
    <!-- Super Admin & Bendahara: Status Setoran PBPJWA (ke Jalur) & Cek Kesehatan (ke Dokter) -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 mt-2 gap-2">
        <h4 class="mb-0 fw-bold text-secondary">
            <i class="fas fa-hand-holding-usd text-success me-2"></i> Status Setoran Bendahara (PBPJWA &amp; Dokter)
        </h4>
        <div class="d-flex gap-2">
            <a href="bookings.php?open_setor=pbpjwa<?= !empty($filter_jalur) ? '&jalur_id=' . urlencode($filter_jalur) : '' ?>" class="btn btn-sm btn-success fw-bold px-3 rounded-pill shadow-sm">
                <i class="fas fa-route me-1"></i> Setor PBPJWA Per Jalur
            </a>
            <a href="bookings.php?open_setor=dokter<?= !empty($filter_jalur) ? '&jalur_id=' . urlencode($filter_jalur) : '' ?>" class="btn btn-sm btn-info text-white fw-bold px-3 rounded-pill shadow-sm">
                <i class="fas fa-user-md me-1"></i> Setor Dokter Per Jalur
            </a>
        </div>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 h-100 py-2 text-white overflow-hidden" style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                <div class="card-body">
                    <div class="small fw-bold text-uppercase opacity-75 mb-1">PBPJWA Sudah Setor (Jalur)</div>
                    <div class="h4 fw-bold mb-1">Rp <?= number_format($pbpjwaSetor, 0, ',', '.') ?></div>
                    <div class="small opacity-75"><i class="fas fa-check-circle me-1"></i> <?= $countPbpjwaSetor ?> Transaksi</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 h-100 py-2 text-white overflow-hidden" style="background: linear-gradient(135deg, #ea580c 0%, #c2410c 100%);">
                <div class="card-body">
                    <div class="small fw-bold text-uppercase opacity-75 mb-1">PBPJWA Belum Setor (Jalur)</div>
                    <div class="h4 fw-bold mb-1">Rp <?= number_format($pbpjwaBelum, 0, ',', '.') ?></div>
                    <div class="small opacity-75"><i class="fas fa-clock me-1"></i> <?= $countPbpjwaBelum ?> Transaksi</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 h-100 py-2 text-white overflow-hidden" style="background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);">
                <div class="card-body">
                    <div class="small fw-bold text-uppercase opacity-75 mb-1">Kesehatan Sudah Setor (Dokter)</div>
                    <div class="h4 fw-bold mb-1">Rp <?= number_format($dokterSetor, 0, ',', '.') ?></div>
                    <div class="small opacity-75"><i class="fas fa-user-md me-1"></i> <?= $countDokterSetor ?> Transaksi</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 h-100 py-2 text-white overflow-hidden" style="background: linear-gradient(135deg, #d97706 0%, #b45309 100%);">
                <div class="card-body">
                    <div class="small fw-bold text-uppercase opacity-75 mb-1">Kesehatan Belum Setor (Dokter)</div>
                    <div class="h4 fw-bold mb-1">Rp <?= number_format($dokterBelum, 0, ',', '.') ?></div>
                    <div class="small opacity-75"><i class="fas fa-stethoscope me-1"></i> <?= $countDokterBelum ?> Transaksi</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Rincian Split Uang Masuk per Item (Khusus Super Admin & Bendahara) -->
    <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-header bg-white border-bottom py-2 px-3 d-flex justify-content-between align-items-center">
            <span class="fw-bold text-dark small">
                <i class="fas fa-sitemap text-success me-1"></i> Rincian Split Uang Masuk per Item (Paid)
            </span>
            <button class="btn btn-sm btn-link text-decoration-none p-0 small fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#collapseDashSetor" aria-expanded="true">
                <i class="fas fa-chevron-down"></i> Sembunyikan / Tampilkan
            </button>
        </div>
        <div class="collapse show" id="collapseDashSetor">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Item / Pos Pembayaran</th>
                                <th style="width: 190px;">Tujuan Split</th>
                                <th class="text-end" style="width: 170px;">Total Lunas (Rp)</th>
                                <th class="text-end text-success" style="width: 170px;">Sudah Disetor (Rp)</th>
                                <th class="text-end text-danger pe-3" style="width: 170px;">Belum Disetor (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dashboardSplitRows as $sr): ?>
                                <?php if ($sr['nama'] !== 'Tiket Masuk (WNI/WNA)' && $sr['total_all'] <= 0) continue; ?>
                                <tr>
                                    <td class="ps-3 fw-bold text-dark"><?= htmlspecialchars($sr['nama']) ?></td>
                                    <td>
                                        <?php if ($sr['kategori'] === 'pbpjwa'): ?>
                                            <span class="badge bg-success bg-opacity-10 text-success border border-success"><?= htmlspecialchars($sr['tujuan']) ?></span>
                                        <?php elseif ($sr['kategori'] === 'dokter'): ?>
                                            <span class="badge bg-info bg-opacity-10 text-primary border border-info"><?= htmlspecialchars($sr['tujuan']) ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border"><?= htmlspecialchars($sr['tujuan']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end fw-bold">Rp <?= number_format($sr['total_all'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold text-success"><?= $sr['total_setor'] !== null ? 'Rp ' . number_format($sr['total_setor'], 0, ',', '.') : '<span class="text-muted fw-normal">-</span>' ?></td>
                                    <td class="text-end fw-bold text-danger pe-3"><?= $sr['total_belum'] !== null ? 'Rp ' . number_format($sr['total_belum'], 0, ',', '.') : '<span class="text-muted fw-normal">-</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td class="ps-3" colspan="2">TOTAL KESELURUHAN (PAID)</td>
                                <td class="text-end text-primary">Rp <?= number_format($totalPendapatan, 0, ',', '.') ?></td>
                                <td class="text-end text-success">Rp <?= number_format($pbpjwaSetor + $dokterSetor, 0, ',', '.') ?></td>
                                <td class="text-end text-danger pe-3">Rp <?= number_format($pbpjwaBelum + $dokterBelum, 0, ',', '.') ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tambahan Monitoring Kunjungan -->
    <h4 class="mb-3 fw-bold text-secondary mt-4"><i class="fas fa-users-cog me-2"></i> Monitoring Kunjungan Hari Ini</h4>
    <div class="row">
        <div class="col-xl-4 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #64748b 0%, #475569 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Belum Check-In</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $countBelumCheckin ?> <small class="fs-6 opacity-75">Rombongan</small></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-clock fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 120px; opacity: 0.05; z-index: 0;"><i class="fas fa-clock"></i></div>
            </div>
        </div>
        <div class="col-xl-4 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #8b5cf6 0%, #6d28d9 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Di Gunung</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $countSedangMendaki ?> <small class="fs-6 opacity-75">Rombongan</small></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-hiking fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 120px; opacity: 0.05; z-index: 0;"><i class="fas fa-hiking"></i></div>
            </div>
        </div>
        <div class="col-xl-4 col-md-6 mb-4">
            <div class="card border-0 h-100 py-3 text-white overflow-hidden" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); position: relative;">
                <div class="card-body position-relative z-1">
                    <div class="row no-gutters align-items-center">
                        <div class="col mr-2">
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Selesai (Turun)</div>
                            <div class="h3 mb-0 font-weight-bold"><?= $countSelesai ?> <small class="fs-6 opacity-75">Rombongan</small></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-check-double fa-3x opacity-25"></i></div>
                    </div>
                </div>
                <div style="position: absolute; right: -20px; bottom: -20px; font-size: 120px; opacity: 0.05; z-index: 0;"><i class="fas fa-check-double"></i></div>
            </div>
        </div>
    </div>

    <!-- Grafik Statistik -->
    <h4 class="mb-3 fw-bold text-secondary mt-4"><i class="fas fa-chart-bar me-2"></i> Grafik Pengunjung (Tahun <?= $currentYear ?>)</h4>
    <div class="card border-0 shadow-sm rounded-4 mb-5">
        <div class="card-body">
            <canvas id="visitorChart" height="100"></canvas>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    var ctx = document.getElementById('visitorChart').getContext('2d');
    var chartData = <?= $monthlyDataJson ?>;
    
    var gradient = ctx.createLinearGradient(0, 0, 0, 400);
    gradient.addColorStop(0, 'rgba(16, 185, 129, 0.5)'); // var(--primary)
    gradient.addColorStop(1, 'rgba(16, 185, 129, 0.0)');
    
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agt', 'Sep', 'Okt', 'Nov', 'Des'],
            datasets: [{
                label: 'Jumlah Pengunjung (Rombongan)',
                data: chartData,
                backgroundColor: gradient,
                borderColor: '#10b981',
                borderWidth: 3,
                pointBackgroundColor: '#fff',
                pointBorderColor: '#10b981',
                pointBorderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
                fill: true,
                tension: 0.4
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: {
                    position: 'top',
                },
                tooltip: {
                    mode: 'index',
                    intersect: false,
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        stepSize: 1
                    }
                }
            }
        }
    });
});
</script>
</body>
</html>
