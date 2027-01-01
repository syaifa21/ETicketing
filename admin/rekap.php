<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'Super Admin' && $_SESSION['role'] !== 'Bendahara')) {
    $_SESSION['error'] = "Akses ditolak. Anda tidak berhak melihat rekap khusus ini.";
    header("Location: index.php");
    exit;
}

// Ambil daftar jalur untuk dropdown filter
$jalurOptions = $conn->query("SELECT id, nama_jalur FROM jalur_wisata ORDER BY nama_jalur ASC")->fetchAll();

// Filter per jalur, bulan/tahun, atau rentang tanggal naik (opsional) + urutan tanggal
$filter_jalur = isset($_GET['jalur_id']) ? $_GET['jalur_id'] : '';
$filter_bulan = isset($_GET['bulan']) ? $_GET['bulan'] : date('m');
$filter_tahun = isset($_GET['tahun']) ? $_GET['tahun'] : date('Y');
$isDate = function($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d); };
$filter_tgl_awal = (isset($_GET['tgl_awal']) && $isDate($_GET['tgl_awal'])) ? $_GET['tgl_awal'] : '';
$filter_tgl_akhir = (isset($_GET['tgl_akhir']) && $isDate($_GET['tgl_akhir'])) ? $_GET['tgl_akhir'] : '';
$urut = (isset($_GET['urut']) && $_GET['urut'] === 'desc') ? 'DESC' : 'ASC';
$useRange = ($filter_tgl_awal !== '' || $filter_tgl_akhir !== '');

if ($useRange) {
    $whereClause = "WHERE b.status_pembayaran = 'Paid'";
    $params = [];
    if ($filter_tgl_awal !== '') { $whereClause .= " AND b.tanggal_masuk >= ?"; $params[] = $filter_tgl_awal; }
    if ($filter_tgl_akhir !== '') { $whereClause .= " AND b.tanggal_masuk <= ?"; $params[] = $filter_tgl_akhir; }
    $labelPeriode = ($filter_tgl_awal ?: '...') . ' s/d ' . ($filter_tgl_akhir ?: '...');
    $filePeriode = ($filter_tgl_awal ?: 'awal') . '_sd_' . ($filter_tgl_akhir ?: 'akhir');
} else {
    $whereClause = "WHERE MONTH(b.tanggal_masuk) = ? AND YEAR(b.tanggal_masuk) = ? AND b.status_pembayaran = 'Paid'";
    $params = [$filter_bulan, $filter_tahun];
    $labelPeriode = $filter_bulan . '/' . $filter_tahun;
    $filePeriode = $filter_bulan . '_' . $filter_tahun;
}

if (!empty($filter_jalur)) {
    $whereClause .= " AND b.jalur_id = ?";
    $params[] = $filter_jalur;
}

// 1. Query Rekap Berdasarkan Tipe Hari (Weekday vs Weekend/Libur)
$sqlRekap = "
    SELECT 
        t.tipe_hari,
        COUNT(t.id) as total_booking,
        COALESCE(SUM(t.jml_peserta), 0) as total_pengunjung,
        COALESCE(SUM(t.total_pembayaran), 0) as total_pendapatan
    FROM (
        SELECT 
            b.id,
            b.total_pembayaran,
            (SELECT COUNT(*) FROM peserta p WHERE p.booking_id = b.id) as jml_peserta,
            CASE 
               WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) THEN 'Weekend/Libur'
               WHEN EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN 'Weekend/Libur'
               ELSE 'Weekday'
            END as tipe_hari
        FROM bookings b
        $whereClause
    ) t
    GROUP BY t.tipe_hari
";

$stmtRekap = $conn->prepare($sqlRekap);
$stmtRekap->execute($params);
$rekapData = $stmtRekap->fetchAll(PDO::FETCH_ASSOC);

// Ekstrak Data untuk Tampilan
$rekapArr = [
    'Weekday' => ['booking' => 0, 'pengunjung' => 0, 'pendapatan' => 0],
    'Weekend/Libur' => ['booking' => 0, 'pengunjung' => 0, 'pendapatan' => 0]
];

foreach($rekapData as $r) {
    $rekapArr[$r['tipe_hari']] = [
        'booking' => $r['total_booking'],
        'pengunjung' => $r['total_pengunjung'],
        'pendapatan' => $r['total_pendapatan']
    ];
}

$totalSemuaPengunjung = $rekapArr['Weekday']['pengunjung'] + $rekapArr['Weekend/Libur']['pengunjung'];
$totalSemuaPendapatan = $rekapArr['Weekday']['pendapatan'] + $rekapArr['Weekend/Libur']['pendapatan'];

// 2. Query Rekap Berdasarkan Jenis Tiket & Add-ons (lengkap dengan split Hari Kerja vs Hari Libur)
$sqlAddons = "
    SELECT 
        ba.nama_tiket,
        SUM(CASE WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) OR EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN 0 ELSE ba.qty END) as qty_weekday,
        SUM(CASE WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) OR EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN ba.qty ELSE 0 END) as qty_weekend,
        SUM(ba.qty) as total_qty,
        SUM(ba.subtotal) as total_pendapatan
    FROM booking_addons ba
    JOIN bookings b ON ba.booking_id = b.id
    $whereClause
    GROUP BY ba.nama_tiket
    ORDER BY total_pendapatan DESC
";
$stmtAddons = $conn->prepare($sqlAddons);
$stmtAddons->execute($params);
$rekapAddons = $stmtAddons->fetchAll(PDO::FETCH_ASSOC);

$totalAddonsPendapatan = array_sum(array_column($rekapAddons, 'total_pendapatan'));
$totalTiketUtama = $totalSemuaPendapatan - $totalAddonsPendapatan;

$rekapJenisTiket = [
    [
        'nama' => 'Tiket Masuk (WNI/WNA)',
        'qty_weekday' => (int)$rekapArr['Weekday']['pengunjung'],
        'qty_weekend' => (int)$rekapArr['Weekend/Libur']['pengunjung'],
        'qty' => (int)$totalSemuaPengunjung,
        'pendapatan' => $totalTiketUtama
    ]
];
foreach($rekapAddons as $ra) {
    $rekapJenisTiket[] = [
        'nama' => 'Add-on: ' . $ra['nama_tiket'],
        'qty_weekday' => (int)$ra['qty_weekday'],
        'qty_weekend' => (int)$ra['qty_weekend'],
        'qty' => (int)$ra['total_qty'],
        'pendapatan' => $ra['total_pendapatan']
    ];
}

// Ambil detail pemesanan untuk tabel rincian (urut tanggal naik sesuai pilihan)
$stmtDetail = $conn->prepare("
    SELECT 
        b.kode_booking, j.nama_jalur, b.tanggal_masuk, b.tanggal_keluar, b.total_pembayaran, b.id as booking_id,
        CASE 
           WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) THEN 'Weekend/Libur'
           WHEN EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN 'Weekend/Libur'
           ELSE 'Weekday'
        END as tipe_hari
    FROM bookings b
    JOIN jalur_wisata j ON b.jalur_id = j.id
    $whereClause
    ORDER BY b.tanggal_masuk $urut, b.id $urut
");
$stmtDetail->execute($params);
$details = $stmtDetail->fetchAll(PDO::FETCH_ASSOC);

// Lengkapi tiap baris rincian: ketua, anggota grup, jumlah peserta, rincian tiket tambahan per item
$stmtKetua = $conn->prepare("SELECT nama_lengkap FROM peserta WHERE booking_id = ? AND is_ketua = 1 LIMIT 1");
$stmtAnggota = $conn->prepare("SELECT CONCAT(nama_lengkap, ' (', no_identitas, ')') FROM peserta WHERE booking_id = ? AND is_ketua = 0 ORDER BY id ASC");
$stmtJml = $conn->prepare("SELECT COUNT(*) FROM peserta WHERE booking_id = ?");
$stmtAddonRow = $conn->prepare("SELECT nama_tiket, qty, subtotal FROM booking_addons WHERE booking_id = ?");
foreach ($details as &$dRow) {
    $stmtKetua->execute([$dRow['booking_id']]);
    $dRow['ketua'] = $stmtKetua->fetchColumn() ?: '-';
    $stmtKetua->closeCursor();

    $stmtAnggota->execute([$dRow['booking_id']]);
    $dRow['anggota_list'] = $stmtAnggota->fetchAll(PDO::FETCH_COLUMN);
    $stmtAnggota->closeCursor();

    $stmtJml->execute([$dRow['booking_id']]);
    $dRow['jml'] = (int)$stmtJml->fetchColumn();
    $stmtJml->closeCursor();

    $stmtAddonRow->execute([$dRow['booking_id']]);
    $addonRows = $stmtAddonRow->fetchAll(PDO::FETCH_ASSOC);
    $stmtAddonRow->closeCursor();

    $dRow['addon_list'] = [];
    $dRow['addon_map'] = [];
    $sumAddonRow = 0.0;
    foreach ($addonRows as $ar) {
        $dRow['addon_list'][] = $ar['nama_tiket'] . ' (x' . $ar['qty'] . ')';
        if (!isset($dRow['addon_map'][$ar['nama_tiket']])) {
            $dRow['addon_map'][$ar['nama_tiket']] = 0.0;
        }
        $dRow['addon_map'][$ar['nama_tiket']] += (float)$ar['subtotal'];
        $sumAddonRow += (float)$ar['subtotal'];
    }
    $dRow['tiket_masuk'] = (float)$dRow['total_pembayaran'] - $sumAddonRow;
}
unset($dRow);

// Laporan Harian: agregasi per Tgl Naik (lengkap dengan Tipe Hari: Hari Kerja vs Hari Libur)
$stmtHarian = $conn->prepare("
    SELECT t.tgl, t.tipe_hari, COUNT(t.id) AS total_booking,
           COALESCE(SUM(t.jml_peserta), 0) AS total_peserta,
           COALESCE(SUM(t.total_pembayaran), 0) AS total
    FROM (
        SELECT b.id, b.tanggal_masuk AS tgl, b.total_pembayaran,
               CASE 
                   WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) THEN 'Weekend/Libur'
                   WHEN EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN 'Weekend/Libur'
                   ELSE 'Weekday'
               END AS tipe_hari,
               (SELECT COUNT(*) FROM peserta p WHERE p.booking_id = b.id) AS jml_peserta
        FROM bookings b
        $whereClause
    ) t
    GROUP BY t.tgl, t.tipe_hari
    ORDER BY t.tgl $urut
");
$stmtHarian->execute($params);
$harian = $stmtHarian->fetchAll(PDO::FETCH_ASSOC);

$stmtHarianAddon = $conn->prepare("
    SELECT b.tanggal_masuk AS tgl, ba.nama_tiket, SUM(ba.subtotal) AS sub
    FROM booking_addons ba
    JOIN bookings b ON ba.booking_id = b.id
    $whereClause
    GROUP BY b.tanggal_masuk, ba.nama_tiket
");
$stmtHarianAddon->execute($params);
$harianAddon = [];
$kolomTiket = [];
foreach ($stmtHarianAddon->fetchAll(PDO::FETCH_ASSOC) as $ha) {
    $harianAddon[$ha['tgl']][$ha['nama_tiket']] = (float)$ha['sub'];
    $kolomTiket[$ha['nama_tiket']] = true;
}
$kolomTiket = array_keys($kolomTiket);
// PNBP (tiket utama) diurutkan paling depan
usort($kolomTiket, function($a, $b) {
    $pa = stripos($a, 'PNBP') !== false ? 0 : 1;
    $pb = stripos($b, 'PNBP') !== false ? 0 : 1;
    return $pa === $pb ? strcmp($a, $b) : $pa - $pb;
});
foreach ($harian as &$h) {
    $sumAddon = array_sum($harianAddon[$h['tgl']] ?? []);
    $h['tiket_masuk'] = (float)$h['total'] - $sumAddon;
}
unset($h);

// Export: CSV (rincian) atau Excel (laporan harian / rincian harian)
$exportMode = $_GET['export'] ?? '';
if ($exportMode === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Rekap_Kunjungan_' . $filePeriode . '.csv');
    
    $output = fopen('php://output', 'w');
    // Tambahkan BOM untuk UTF-8 di Excel
    fputs($output, $bom =(chr(0xEF) . chr(0xBB) . chr(0xBF)));
    $csvHeader = ['No', 'Kode Booking', 'Jalur', 'Ketua Rombongan', 'Anggota Grup / Rombongan', 'Tgl Naik', 'Tgl Turun', 'Tipe Hari', 'Jml Peserta', 'Tiket Masuk (Rp)'];
    foreach ($kolomTiket as $kt) {
        $csvHeader[] = $kt . ' (Rp)';
    }
    $csvHeader[] = 'Total Pendapatan (Rp)';
    fputcsv($output, $csvHeader);
    
    $no = 1;
    foreach ($details as $row) {
        $anggotaStr = empty($row['anggota_list']) ? '-' : implode("; ", $row['anggota_list']);
        $csvRow = [
            $no++, $row['kode_booking'], $row['nama_jalur'], $row['ketua'], $anggotaStr, $row['tanggal_masuk'], $row['tanggal_keluar'], $row['tipe_hari'], $row['jml'], (float)$row['tiket_masuk']
        ];
        foreach ($kolomTiket as $kt) {
            $csvRow[] = (float)($row['addon_map'][$kt] ?? 0);
        }
        $csvRow[] = (float)$row['total_pembayaran'];
        fputcsv($output, $csvRow);
    }
    fclose($output);
    exit;
}

if ($exportMode === 'excel_harian' || $exportMode === 'excel_rincian') {
    $isHarian = ($exportMode === 'excel_harian');
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . ($isHarian ? 'Laporan_Harian_' : 'Rincian_Laporan_Harian_') . $filePeriode . '.xls');
    echo "\xEF\xBB\xBF";
    $e = function($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="UTF-8"><style>';
    echo 'body { font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #1e293b; }';
    echo 'h3 { font-size: 13pt; color: #047857; margin-bottom: 10px; }';
    echo 'table { border-collapse: collapse; width: 100%; }';
    echo 'th { background-color: #047857; color: #ffffff; font-weight: bold; text-align: center; vertical-align: middle; border: 1px solid #065f46; padding: 8px 10px; white-space: nowrap; }';
    echo 'td { border: 1px solid #cbd5e1; padding: 6px 8px; vertical-align: top; }';
    echo '.text-center { text-align: center; } .text-right { text-align: right; } .text-str { mso-number-format: "\@"; } .text-currency { mso-number-format: "#,##0"; text-align: right; }';
    echo '.total-row td { background-color: #e2e8f0; font-weight: bold; border-top: 2px solid #0f172a; padding: 8px; }';
    echo '</style></head><body>';
    echo '<h3>' . ($isHarian ? 'LAPORAN HARIAN KUNJUNGAN TNGC' : 'RINCIAN LAPORAN HARIAN KUNJUNGAN TNGC') . ' &mdash; PERIODE ' . $e($labelPeriode) . '</h3>';
    echo '<table border="1">';
    if ($isHarian) {
        echo '<thead><tr><th>No</th><th>Tgl Naik</th><th>Tipe Hari</th><th>Jml Booking</th><th>Jml Peserta</th><th>Tiket Masuk (Rp)</th>';
        foreach ($kolomTiket as $kt) echo '<th>' . $e($kt) . ' (Rp)</th>';
        echo '<th>Total (Rp)</th></tr></thead><tbody>';
        $no = 1; $gB = 0; $gP = 0; $gTM = 0; $gT = 0; $gK = array_fill_keys($kolomTiket, 0);
        foreach ($harian as $h) {
            $lblTipeH = ($h['tipe_hari'] === 'Weekday') ? 'Hari Kerja' : 'Hari Libur';
            echo '<tr><td class="text-center">' . $no++ . '</td><td class="text-center">' . $e(date('d/m/Y', strtotime($h['tgl']))) . '</td><td class="text-center">' . $e($lblTipeH) . '</td><td class="text-center">' . (int)$h['total_booking'] . '</td><td class="text-center">' . (int)$h['total_peserta'] . '</td><td class="text-currency">' . (float)$h['tiket_masuk'] . '</td>';
            foreach ($kolomTiket as $kt) { $v = $harianAddon[$h['tgl']][$kt] ?? 0; $gK[$kt] += $v; echo '<td class="text-currency">' . $v . '</td>'; }
            echo '<td class="text-currency"><strong>' . (float)$h['total'] . '</strong></td></tr>';
            $gB += $h['total_booking']; $gP += $h['total_peserta']; $gTM += $h['tiket_masuk']; $gT += $h['total'];
        }
        echo '</tbody><tfoot><tr class="total-row"><td colspan="3" class="text-right">TOTAL KESELURUHAN (Hari Kerja: ' . (int)$rekapArr['Weekday']['pengunjung'] . ' Org | Hari Libur: ' . (int)$rekapArr['Weekend/Libur']['pengunjung'] . ' Org)</td><td class="text-center">' . $gB . '</td><td class="text-center">' . $gP . '</td><td class="text-currency">' . $gTM . '</td>';
        foreach ($kolomTiket as $kt) echo '<td class="text-currency">' . $gK[$kt] . '</td>';
        echo '<td class="text-currency">' . $gT . '</td></tr></tfoot>';
    } else {
        echo '<thead><tr><th>No</th><th>Tgl Naik</th><th>Tgl Turun</th><th>Kode Booking</th><th>Jalur Pendakian</th><th>Ketua Rombongan</th><th>Anggota Grup / Rombongan</th><th>Jml Peserta</th><th>Tipe Hari</th><th>Tiket Masuk (Rp)</th>';
        foreach ($kolomTiket as $kt) echo '<th>' . $e($kt) . ' (Rp)</th>';
        echo '<th>Total (Rp)</th></tr></thead><tbody>';
        $no = 1; $gP = 0; $gTM = 0.0; $gT = 0.0; $gK = array_fill_keys($kolomTiket, 0.0);
        foreach ($details as $row) {
            if (!empty($row['anggota_list'])) {
                $lines = [];
                foreach ($row['anggota_list'] as $idx => $ag) {
                    $lines[] = ($idx + 1) . '. ' . $e($ag);
                }
                $anggotaHtml = implode('<br style="mso-data-placement:same-cell;" />', $lines);
            } else {
                $anggotaHtml = '-';
            }
            $tmVal = (float)$row['tiket_masuk'];
            $gTM += $tmVal;
            echo '<tr><td class="text-center">' . $no++ . '</td><td class="text-center">' . $e(date('d/m/Y', strtotime($row['tanggal_masuk']))) . '</td><td class="text-center">' . $e(date('d/m/Y', strtotime($row['tanggal_keluar']))) . '</td><td class="text-center text-str"><strong>' . $e($row['kode_booking']) . '</strong></td><td>' . $e($row['nama_jalur']) . '</td><td><strong>' . $e($row['ketua']) . '</strong></td><td>' . $anggotaHtml . '</td><td class="text-center">' . (int)$row['jml'] . '</td><td class="text-center">' . $e($row['tipe_hari']) . '</td><td class="text-currency">' . $tmVal . '</td>';
            foreach ($kolomTiket as $kt) {
                $v = (float)($row['addon_map'][$kt] ?? 0);
                $gK[$kt] += $v;
                echo '<td class="text-currency">' . $v . '</td>';
            }
            echo '<td class="text-currency"><strong>' . (float)$row['total_pembayaran'] . '</strong></td></tr>';
            $gP += (int)$row['jml'];
            $gT += (float)$row['total_pembayaran'];
        }
        echo '</tbody><tfoot><tr class="total-row"><td colspan="7" class="text-right">TOTAL KESELURUHAN</td><td class="text-center">' . $gP . '</td><td></td><td class="text-currency">' . $gTM . '</td>';
        foreach ($kolomTiket as $kt) echo '<td class="text-currency">' . $gK[$kt] . '</td>';
        echo '<td class="text-currency">' . $gT . '</td></tr></tfoot>';
    }
    echo '</table></body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Rekap Kunjungan</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .stat-card { transition: transform 0.2s; border: none; border-radius: 15px; }
        .stat-card:hover { transform: translateY(-5px); }
        .icon-circle { height: 60px; width: 60px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 24px; }
    </style>
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container-fluid px-4 mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="mb-0 fw-bold text-primary"><i class="fas fa-chart-pie me-2"></i> Laporan Rekapitulasi</h3>
            <p class="text-muted small">Perbandingan kunjungan & pendapatan Weekday vs Weekend/Libur.</p>
        </div>
        
        <!-- Filter Form -->
        <form method="GET" class="d-flex flex-wrap align-items-end bg-white p-3 rounded shadow-sm border gap-2">
            <div>
                <label class="small fw-bold text-secondary mb-1">Filter Jalur:</label>
                <select name="jalur_id" class="form-select form-select-sm border-secondary" style="min-width: 180px;">
                    <option value="">Semua Jalur Wisata</option>
                    <?php foreach($jalurOptions as $opt): ?>
                        <option value="<?= $opt['id'] ?>" <?= ($filter_jalur == $opt['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['nama_jalur']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Bulan:</label>
                <select name="bulan" class="form-select form-select-sm border-secondary">
                    <?php 
                    $months = ['01'=>'Januari', '02'=>'Februari', '03'=>'Maret', '04'=>'April', '05'=>'Mei', '06'=>'Juni', '07'=>'Juli', '08'=>'Agustus', '09'=>'September', '10'=>'Oktober', '11'=>'November', '12'=>'Desember'];
                    foreach($months as $k => $v): ?>
                        <option value="<?= $k ?>" <?= ($filter_bulan == $k) ? 'selected' : '' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Tahun:</label>
                <input type="number" name="tahun" value="<?= htmlspecialchars($filter_tahun) ?>" class="form-control form-control-sm border-secondary" style="width: 80px;">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Tgl Naik (Dari):</label>
                <input type="date" name="tgl_awal" value="<?= htmlspecialchars($filter_tgl_awal) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Sampai:</label>
                <input type="date" name="tgl_akhir" value="<?= htmlspecialchars($filter_tgl_akhir) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Urutkan Tanggal:</label>
                <select name="urut" class="form-select form-select-sm border-secondary">
                    <option value="asc" <?= $urut === 'ASC' ? 'selected' : '' ?>>Terlama &rarr; Terbaru</option>
                    <option value="desc" <?= $urut === 'DESC' ? 'selected' : '' ?>>Terbaru &rarr; Terlama</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-sm btn-primary px-3"><i class="fas fa-filter"></i> Proses</button>
                <button type="submit" name="export" value="excel_harian" class="btn btn-sm btn-success px-3 ms-1"><i class="fas fa-file-excel"></i> Excel Laporan Harian</button>
                <button type="submit" name="export" value="excel_rincian" class="btn btn-sm btn-outline-success px-3 ms-1"><i class="fas fa-file-excel"></i> Excel Rincian</button>
                <button type="submit" name="export" value="csv" class="btn btn-sm btn-outline-secondary px-3 ms-1"><i class="fas fa-file-csv"></i> CSV</button>
            </div>
        </form>
        <?php if ($useRange): ?>
        <div class="w-100 small text-muted"><i class="fas fa-info-circle"></i> Filter rentang Tgl Naik aktif (<?= htmlspecialchars($labelPeriode) ?>); filter Bulan/Tahun diabaikan. Kosongkan tanggal untuk kembali ke Bulan/Tahun.</div>
        <?php endif; ?>
    </div>

    <!-- Statistik Total Keseluruhan -->
    <div class="row mb-4">
        <div class="col-md-6">
            <div class="card stat-card shadow-sm h-100 bg-gradient" style="background: linear-gradient(135deg, #4e73df 0%, #224abe 100%); color: white;">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <p class="text-uppercase small fw-bold mb-1 opacity-75">Total Pengunjung (<?= htmlspecialchars($labelPeriode) ?>)</p>
                            <h2 class="fw-bold mb-2"><?= number_format($totalSemuaPengunjung, 0, ',', '.') ?> <small class="fs-6 fw-normal">Orang</small></h2>
                            <div class="d-flex flex-wrap gap-2 small">
                                <span class="badge bg-white text-primary px-2 py-1"><i class="fas fa-briefcase me-1"></i>Hari Kerja: <strong><?= number_format($rekapArr['Weekday']['pengunjung'], 0, ',', '.') ?> Org</strong></span>
                                <span class="badge bg-warning text-dark px-2 py-1"><i class="fas fa-calendar-day me-1"></i>Hari Libur: <strong><?= number_format($rekapArr['Weekend/Libur']['pengunjung'], 0, ',', '.') ?> Org</strong></span>
                            </div>
                        </div>
                        <div class="icon-circle bg-white text-primary bg-opacity-25"><i class="fas fa-users text-white"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card stat-card shadow-sm h-100 bg-gradient" style="background: linear-gradient(135deg, #1cc88a 0%, #13855c 100%); color: white;">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <p class="text-uppercase small fw-bold mb-1 opacity-75">Total Pendapatan (Bulan Ini)</p>
                            <h2 class="fw-bold mb-0">Rp <?= number_format($totalSemuaPendapatan, 0, ',', '.') ?></h2>
                        </div>
                        <div class="icon-circle bg-white text-success bg-opacity-25"><i class="fas fa-wallet text-white"></i></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Breakdown Detail -->
        <div class="col-lg-7 mb-4">
            <div class="card shadow-sm border-0 rounded-4 h-100">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="m-0 fw-bold text-primary"><i class="fas fa-list-alt"></i> Rincian Tipe Hari</h6>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>Kategori Hari</th>
                                    <th class="text-center">Jml Transaksi</th>
                                    <th class="text-center">Total Pengunjung</th>
                                    <th class="text-end">Pendapatan Bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td class="fw-bold text-info"><i class="fas fa-sun me-1"></i> Hari Biasa (Weekday)</td>
                                    <td class="text-center"><?= $rekapArr['Weekday']['booking'] ?></td>
                                    <td class="text-center"><?= $rekapArr['Weekday']['pengunjung'] ?> Org</td>
                                    <td class="text-end fw-bold">Rp <?= number_format($rekapArr['Weekday']['pendapatan'], 0, ',', '.') ?></td>
                                </tr>
                                <tr>
                                    <td class="fw-bold text-danger"><i class="fas fa-calendar-star me-1"></i> Akhir Pekan / Libur</td>
                                    <td class="text-center"><?= $rekapArr['Weekend/Libur']['booking'] ?></td>
                                    <td class="text-center"><?= $rekapArr['Weekend/Libur']['pengunjung'] ?> Org</td>
                                    <td class="text-end fw-bold">Rp <?= number_format($rekapArr['Weekend/Libur']['pendapatan'], 0, ',', '.') ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="alert alert-secondary small mt-3 mb-0">
                        <i class="fas fa-info-circle"></i> Sistem secara cerdas menghitung <strong>Sabtu, Minggu</strong> dan <strong>Tanggal Merah</strong> (yang Anda atur di Kalender Libur) sebagai <em>Weekend/Libur</em>.
                    </div>
                </div>
            </div>
        </div>

        <!-- Chart -->
        <div class="col-lg-5 mb-4">
            <div class="card shadow-sm border-0 rounded-4 h-100">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="m-0 fw-bold text-primary"><i class="fas fa-chart-doughnut"></i> Grafik Pendapatan</h6>
                </div>
                <div class="card-body d-flex justify-content-center align-items-center">
                    <div style="width: 100%; max-width: 300px;">
                        <canvas id="rekapChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Breakdown Jenis Tiket -->
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow-sm border-0 rounded-4">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="m-0 fw-bold text-success"><i class="fas fa-ticket-alt"></i> Rincian Berdasarkan Jenis Tiket & Add-ons</h6>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle">
                                <thead class="table-light">
                                <tr>
                                    <th>Item Pembayaran</th>
                                    <th class="text-center">Orang / Qty Hari Kerja</th>
                                    <th class="text-center">Orang / Qty Hari Libur</th>
                                    <th class="text-center">Total Qty (Orang/Unit)</th>
                                    <th class="text-end">Total Pendapatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($rekapJenisTiket as $rt): ?>
                                <tr>
                                    <td class="fw-bold"><i class="fas fa-check-circle text-muted me-2"></i><?= htmlspecialchars($rt['nama']) ?></td>
                                    <td class="text-center">
                                        <span class="badge bg-info bg-opacity-10 text-primary border border-info px-2 py-1 fw-bold">
                                            <?= number_format($rt['qty_weekday'], 0, ',', '.') ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-danger bg-opacity-10 text-danger border border-danger px-2 py-1 fw-bold">
                                            <?= number_format($rt['qty_weekend'], 0, ',', '.') ?>
                                        </span>
                                    </td>
                                    <td class="text-center fw-bold"><?= number_format($rt['qty'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold text-success">Rp <?= number_format($rt['pendapatan'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if(empty($rekapJenisTiket)): ?>
                                <tr><td colspan="5" class="text-center text-muted">Belum ada data transaksi yang lunas pada periode ini.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Laporan Harian -->
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow-sm border-0 rounded-4">
                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                    <h6 class="m-0 fw-bold text-success"><i class="fas fa-calendar-day"></i> Laporan Harian (per Tgl Naik) &mdash; <?= htmlspecialchars($labelPeriode) ?></h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 400px;">
                        <table class="table table-hover table-striped mb-0 align-middle small">
                            <thead class="table-dark" style="position: sticky; top: 0; z-index: 1;">
                                <tr>
                                    <th class="ps-3">No</th>
                                    <th>Tgl Naik</th>
                                    <th class="text-center">Tipe Hari</th>
                                    <th class="text-center">Jml Booking</th>
                                    <th class="text-center">Jml Peserta</th>
                                    <th class="text-end">Tiket Masuk</th>
                                    <?php foreach($kolomTiket as $kt): ?>
                                        <th class="text-end"><?= htmlspecialchars($kt) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-end pe-3">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $nh = 1; foreach($harian as $h): ?>
                                <tr>
                                    <td class="ps-3"><?= $nh++ ?></td>
                                    <td class="fw-bold"><?= date('d M Y', strtotime($h['tgl'])) ?></td>
                                    <td class="text-center">
                                        <?php if($h['tipe_hari'] === 'Weekday'): ?>
                                            <span class="badge bg-info text-dark">Hari Kerja</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Hari Libur</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center"><?= (int)$h['total_booking'] ?></td>
                                    <td class="text-center"><?= (int)$h['total_peserta'] ?></td>
                                    <td class="text-end">Rp <?= number_format($h['tiket_masuk'], 0, ',', '.') ?></td>
                                    <?php foreach($kolomTiket as $kt): ?>
                                        <td class="text-end">Rp <?= number_format($harianAddon[$h['tgl']][$kt] ?? 0, 0, ',', '.') ?></td>
                                    <?php endforeach; ?>
                                    <td class="text-end pe-3 fw-bold">Rp <?= number_format($h['total'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if(empty($harian)): ?>
                                <tr><td colspan="<?= 7 + count($kolomTiket) ?>" class="text-center py-4 text-muted">Belum ada data transaksi yang lunas pada periode ini.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Rincian Laporan Harian -->
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow-sm border-0 rounded-4">
                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                    <h6 class="m-0 fw-bold text-primary"><i class="fas fa-table"></i> Rincian Laporan Harian &mdash; Diurutkan Tgl Naik <?= $urut === 'ASC' ? '(Terlama &rarr; Terbaru)' : '(Terbaru &rarr; Terlama)' ?></h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 400px;">
                        <table class="table table-hover table-striped mb-0 align-middle small">
                            <thead class="table-dark" style="position: sticky; top: 0; z-index: 1;">
                                <tr>
                                    <th class="ps-3">No</th>
                                    <th>Tgl Naik</th>
                                    <th>Tgl Turun</th>
                                    <th>Kode Booking</th>
                                    <th>Jalur</th>
                                    <th>Ketua</th>
                                    <th class="text-center">Jml</th>
                                    <th>Tipe Hari</th>
                                    <th class="text-end">Tiket Masuk</th>
                                    <?php foreach($kolomTiket as $kt): ?>
                                        <th class="text-end"><?= htmlspecialchars($kt) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-end pe-3">Total Pendapatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $n = 1; foreach($details as $d): ?>
                                <tr>
                                    <td class="ps-3"><?= $n++ ?></td>
                                    <td><?= date('d M Y', strtotime($d['tanggal_masuk'])) ?></td>
                                    <td><?= date('d M Y', strtotime($d['tanggal_keluar'])) ?></td>
                                    <td class="fw-bold text-primary"><?= htmlspecialchars($d['kode_booking']) ?></td>
                                    <td><?= htmlspecialchars($d['nama_jalur']) ?></td>
                                    <td><?= htmlspecialchars($d['ketua']) ?></td>
                                    <td class="text-center"><?= $d['jml'] ?></td>
                                    <td>
                                        <?php if($d['tipe_hari'] === 'Weekday'): ?>
                                            <span class="badge bg-info text-dark">Weekday</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Weekend/Libur</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">Rp <?= number_format($d['tiket_masuk'], 0, ',', '.') ?></td>
                                    <?php foreach($kolomTiket as $kt): ?>
                                        <td class="text-end">Rp <?= number_format($d['addon_map'][$kt] ?? 0, 0, ',', '.') ?></td>
                                    <?php endforeach; ?>
                                    <td class="text-end pe-3 fw-bold">Rp <?= number_format($d['total_pembayaran'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if(empty($details)): ?>
                                <tr><td colspan="<?= 10 + count($kolomTiket) ?>" class="text-center py-4 text-muted">Belum ada data transaksi yang lunas pada periode ini.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const ctx = document.getElementById('rekapChart').getContext('2d');
    const chart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: ['Weekday', 'Weekend/Libur'],
            datasets: [{
                data: [
                    <?= $rekapArr['Weekday']['pendapatan'] ?>, 
                    <?= $rekapArr['Weekend/Libur']['pendapatan'] ?>
                ],
                backgroundColor: ['#36b9cc', '#e74a3b'],
                hoverBackgroundColor: ['#2c9faf', '#be3827'],
                hoverBorderColor: "rgba(234, 236, 244, 1)",
            }],
        },
        options: {
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom' }
            }
        }
    });
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
