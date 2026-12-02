<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header('Location: login.php');
    exit;
}

// RBAC - Filter Jalur Otomatis untuk Pengelola (Admin Jalur)
$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$myJalurIds = $isAdminJalur ? getAdminJalurIds() : [];
$jalurOptions = $conn->query("SELECT id, nama_jalur FROM jalur_wisata ORDER BY nama_jalur ASC")->fetchAll();
if ($isAdminJalur) {
    $jalurOptions = array_values(array_filter($jalurOptions, fn($j) => in_array((int)$j['id'], $myJalurIds, true)));
}

if ($isAdminJalur) {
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
    // Super Admin & Bendahara bebas memfilter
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
        <?php if(!$isAdminJalur || count($myJalurIds) > 1): ?>
        <form method="GET" class="d-flex align-items-center bg-white p-2 rounded shadow-sm border">
            <label class="me-2 small fw-bold text-secondary"><i class="fas fa-filter"></i> Filter Jalur:</label>
            <select name="jalur_id" class="form-select form-select-sm border-0 bg-light me-2" style="width: 220px; font-weight: 500;" onchange="this.form.submit()">
                <option value=""><?= $isAdminJalur ? '-- Semua Jalur Anda --' : '-- Semua Jalur Wisata --' ?></option>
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
                            <div class="text-xs font-weight-bold text-uppercase mb-1 opacity-75">Total Pendapatan</div>
                            <div class="h4 mb-0 font-weight-bold">Rp <?= number_format($totalPendapatan, 0, ',', '.') ?></div>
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
