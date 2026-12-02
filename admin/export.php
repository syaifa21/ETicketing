<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    die("Akses ditolak.");
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$canValidate = ($_SESSION['role'] === 'Super Admin' || $_SESSION['role'] === 'Bendahara');
$myJalurIds = $isAdminJalur ? getAdminJalurIds() : [];

// Ambil filter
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
$isValidDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$start_date = (isset($_GET['start_date']) && $isValidDate($_GET['start_date'])) ? $_GET['start_date'] : '';
$end_date = (isset($_GET['end_date']) && $isValidDate($_GET['end_date'])) ? $_GET['end_date'] : '';
$pay_start_date = ($canValidate && isset($_GET['pay_start_date']) && $isValidDate($_GET['pay_start_date'])) ? $_GET['pay_start_date'] : '';
$pay_end_date = ($canValidate && isset($_GET['pay_end_date']) && $isValidDate($_GET['pay_end_date'])) ? $_GET['pay_end_date'] : '';
$filter_status = isset($_GET['status_kunjungan']) ? $_GET['status_kunjungan'] : '';
$filter_bayar = isset($_GET['status_pembayaran']) ? $_GET['status_pembayaran'] : '';
$filter_setor = ($canValidate && isset($_GET['status_setor']) && in_array($_GET['status_setor'], ['0', '1'], true)) ? $_GET['status_setor'] : '';
$search_kode = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';

$whereClause = "WHERE 1=1";
$params = [];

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
if (!empty($pay_start_date)) {
    $whereClause .= " AND DATE(b.tanggal_bayar) >= ?";
    $params[] = $pay_start_date;
}
if (!empty($pay_end_date)) {
    $whereClause .= " AND DATE(b.tanggal_bayar) <= ?";
    $params[] = $pay_end_date;
}
if (!empty($filter_status)) {
    $whereClause .= " AND b.status_kunjungan = ?";
    $params[] = $filter_status;
}
if (!empty($filter_bayar)) {
    $whereClause .= " AND b.status_pembayaran = ?";
    $params[] = $filter_bayar;
}
if ($filter_setor !== '') {
    $whereClause .= " AND b.status_pembayaran = 'Paid' AND b.sudah_setor = ?";
    $params[] = (int)$filter_setor;
}
if ($search_kode !== '') {
    $like = '%' . $search_kode . '%';
    $whereClause .= " AND (b.kode_booking LIKE ? OR EXISTS (SELECT 1 FROM peserta p_cari WHERE p_cari.booking_id = b.id AND (p_cari.nama_lengkap LIKE ? OR p_cari.no_identitas LIKE ?)))";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

// Ambil data bookings beserta data ketua
$orderBy = (!empty($pay_start_date) || !empty($pay_end_date))
    ? "ORDER BY b.tanggal_bayar DESC, b.id DESC"
    : "ORDER BY b.tanggal_masuk DESC, b.id DESC";

$stmt = $conn->prepare("
    SELECT b.id, b.kode_booking, b.created_at, j.nama_jalur, b.tanggal_masuk, b.tanggal_keluar, 
           b.total_pembayaran, b.status_pembayaran, b.tanggal_bayar, b.sudah_setor, b.tanggal_setor, b.status_kunjungan,
           (SELECT COUNT(*) FROM peserta WHERE booking_id = b.id) as jumlah_peserta,
           (SELECT nama_lengkap FROM peserta WHERE booking_id = b.id AND is_ketua = 1 LIMIT 1) as nama_ketua,
           (SELECT no_identitas FROM peserta WHERE booking_id = b.id AND is_ketua = 1 LIMIT 1) as nik_ketua,
           (SELECT no_whatsapp FROM peserta WHERE booking_id = b.id AND is_ketua = 1 LIMIT 1) as wa_ketua,
           CASE 
               WHEN DAYOFWEEK(b.tanggal_masuk) IN (1, 7) THEN 'Weekend'
               WHEN EXISTS(SELECT 1 FROM hari_libur hl WHERE hl.tanggal = b.tanggal_masuk) THEN 'Hari Libur Nasional'
               ELSE 'Weekday'
           END as tipe_hari
    FROM bookings b
    LEFT JOIN jalur_wisata j ON b.jalur_id = j.id
    $whereClause
    $orderBy
");
$stmt->execute($params);
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmtAnggota = $conn->prepare("
    SELECT nama_lengkap, no_identitas, kewarganegaraan 
    FROM peserta 
    WHERE booking_id = ? AND is_ketua = 0 
    ORDER BY id ASC
");

// Batch ambil rincian add-ons per booking untuk kolom split per item
$bookingAddonsMap = [];
$kolomAddons = [];
if (!empty($data)) {
    $allIds = array_map(fn($r) => (int)$r['id'], $data);
    $inAllIds = implode(',', array_fill(0, count($allIds), '?'));
    $stmtBatchAddons = $conn->prepare("SELECT booking_id, nama_tiket, qty, subtotal FROM booking_addons WHERE booking_id IN ($inAllIds) ORDER BY id ASC");
    $stmtBatchAddons->execute($allIds);
    foreach ($stmtBatchAddons->fetchAll(PDO::FETCH_ASSOC) as $ba) {
        $bid = (int)$ba['booking_id'];
        $nama = $ba['nama_tiket'];
        if (!isset($bookingAddonsMap[$bid][$nama])) {
            $bookingAddonsMap[$bid][$nama] = ['qty' => 0, 'subtotal' => 0.0];
        }
        $bookingAddonsMap[$bid][$nama]['qty'] += (int)$ba['qty'];
        $bookingAddonsMap[$bid][$nama]['subtotal'] += (float)$ba['subtotal'];
        $kolomAddons[$nama] = true;
    }
}
$kolomAddons = array_keys($kolomAddons);
usort($kolomAddons, function($a, $b) {
    $rank = function($s) {
        if (stripos($s, 'PNBP') !== false) return 0;
        if (stripos($s, 'Asuransi') !== false) return 1;
        return 2;
    };
    $ra = $rank($a);
    $rb = $rank($b);
    return $ra === $rb ? strcasecmp($a, $b) : $ra - $rb;
});

// Siapkan akumulasi ringkasan split per item (khusus status Paid)
$splitSummary = [
    '__tiket_masuk__' => ['label' => 'Tiket Masuk (WNI/WNA)', 'qty' => 0, 'total' => 0.0, 'sudah_setor' => 0.0, 'belum_setor' => 0.0]
];
foreach ($kolomAddons as $ka) {
    $splitSummary[$ka] = ['label' => $ka, 'qty' => 0, 'total' => 0.0, 'sudah_setor' => 0.0, 'belum_setor' => 0.0];
}

// Nama jalur untuk judul laporan
$namaJalurFilter = 'Semua Jalur Pendakian';
if (!empty($filter_jalur)) {
    $stmtNamaJalur = $conn->prepare("SELECT nama_jalur FROM jalur_wisata WHERE id = ?");
    $stmtNamaJalur->execute([$filter_jalur]);
    $namaJalurFilter = $stmtNamaJalur->fetchColumn() ?: 'Semua Jalur Pendakian';
} elseif ($isAdminJalur && !empty($myJalurIds)) {
    $inJ = implode(',', array_fill(0, count($myJalurIds), '?'));
    $stmtNamaJalur = $conn->prepare("SELECT nama_jalur FROM jalur_wisata WHERE id IN ($inJ)");
    $stmtNamaJalur->execute($myJalurIds);
    $names = $stmtNamaJalur->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($names)) {
        $namaJalurFilter = implode(' & ', $names);
    }
}

$periodeLabel = 'Semua Tanggal';
if (!empty($start_date) || !empty($end_date)) {
    $periodeLabel = ($start_date ? date('d/m/Y', strtotime($start_date)) : 'Awal') . ' s/d ' . ($end_date ? date('d/m/Y', strtotime($end_date)) : 'Akhir');
}
$periodeBayarLabel = 'Semua Tanggal';
if (!empty($pay_start_date) || !empty($pay_end_date)) {
    $periodeBayarLabel = ($pay_start_date ? date('d/m/Y', strtotime($pay_start_date)) : 'Awal') . ' s/d ' . ($pay_end_date ? date('d/m/Y', strtotime($pay_end_date)) : 'Akhir');
}
$setorFilterLabel = 'Semua';
if ($filter_setor === '1') $setorFilterLabel = 'Sudah Setor';
elseif ($filter_setor === '0') $setorFilterLabel = 'Belum Setor';

$e = function($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

// Header HTTP untuk mendownload sebagai Tabel Excel (.xls) yang rapi
header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename=Data_Pembayaran_TNGC_' . date('Ymd_His') . '.xls');
echo "\xEF\xBB\xBF";
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
<head>
    <meta charset="UTF-8">
    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10pt;
            color: #1e293b;
        }
        .report-title {
            font-size: 14pt;
            font-weight: bold;
            color: #047857;
            margin-bottom: 4px;
        }
        .report-meta {
            font-size: 9.5pt;
            color: #475569;
            margin-bottom: 12px;
        }
        table.data-table {
            border-collapse: collapse;
            width: 100%;
        }
        table.data-table th {
            background-color: #047857;
            color: #ffffff;
            font-weight: bold;
            text-align: center;
            vertical-align: middle;
            border: 1px solid #065f46;
            padding: 8px 10px;
            white-space: nowrap;
        }
        table.data-table td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            vertical-align: top;
        }
        .row-even td {
            background-color: #f8fafc;
        }
        .row-odd td {
            background-color: #ffffff;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-str { mso-number-format: "\@"; }
        .text-currency { mso-number-format: "#,##0"; text-align: right; font-weight: bold; }
        .badge-paid { color: #047857; font-weight: bold; }
        .badge-pending { color: #b45309; font-weight: bold; }
        .badge-expired { color: #dc2626; font-weight: bold; }
        .total-row td {
            background-color: #e2e8f0;
            font-weight: bold;
            border-top: 2px solid #0f172a;
            padding: 8px;
        }
    </style>
</head>
<body>
    <div class="report-title">LAPORAN DATA PENDAFTARAN &amp; PEMBAYARAN TIKET PENDAKIAN TNGC</div>
    <div class="report-meta">
        <strong>Jalur:</strong> <?= $e($namaJalurFilter) ?> &nbsp;|&nbsp;
        <strong>Periode Naik:</strong> <?= $e($periodeLabel) ?> &nbsp;|&nbsp;
        <?php if ($canValidate): ?>
        <strong>Periode Bayar:</strong> <?= $e($periodeBayarLabel) ?> &nbsp;|&nbsp;
        <strong>Status Setor:</strong> <?= $e($setorFilterLabel) ?> &nbsp;|&nbsp;
        <?php endif; ?>
        <strong>Status Bayar:</strong> <?= $e($filter_bayar ?: 'Semua Status') ?> &nbsp;|&nbsp;
        <strong>Dicetak:</strong> <?= date('d/m/Y H:i') ?>
    </div>

    <table class="data-table" border="1">
        <thead>
            <tr>
                <th>No</th>
                <th>Tgl Daftar</th>
                <th>Kode Booking</th>
                <th>Jalur Pendakian</th>
                <th>Tgl Naik</th>
                <th>Tgl Turun</th>
                <th>Tipe Hari</th>
                <th>Ketua Rombongan</th>
                <th>NIK Ketua</th>
                <th>No. WA Ketua</th>
                <th>Anggota Grup / Rombongan</th>
                <th>Jml Peserta</th>
                <th>Status Kunjungan</th>
                <th>Status Bayar</th>
                <th>Tgl Bayar</th>
                <th>Status Setor</th>
                <th>Tiket Masuk (Rp)</th>
                <?php foreach ($kolomAddons as $ka): ?>
                    <th><?= $e($ka) ?> (Rp)</th>
                <?php endforeach; ?>
                <th>Total Tagihan (Rp)</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $no = 1;
            $grandTotalPeserta = 0;
            $grandTotalTiketMasuk = 0.0;
            $grandTotalAddons = array_fill_keys($kolomAddons, 0.0);
            $grandTotalTagihan = 0.0;
            $totalCols = 18 + count($kolomAddons);

            if (empty($data)):
            ?>
                <tr>
                    <td colspan="<?= $totalCols ?>" class="text-center">Tidak ada data pendaftaran untuk filter yang dipilih.</td>
                </tr>
            <?php
            else:
                foreach ($data as $idx => $row):
                    $rowClass = ($idx % 2 === 0) ? 'row-odd' : 'row-even';
                    $bid = (int)$row['id'];

                    // Ambil daftar anggota grup
                    $stmtAnggota->execute([$bid]);
                    $anggotaRows = $stmtAnggota->fetchAll(PDO::FETCH_ASSOC);
                    $stmtAnggota->closeCursor();

                    if (!empty($anggotaRows)) {
                        $lines = [];
                        foreach ($anggotaRows as $i => $ag) {
                            $lines[] = ($i + 1) . '. ' . $e($ag['nama_lengkap']) . ' (' . $e($ag['no_identitas']) . ')';
                        }
                        // mso-data-placement:same-cell menjaga baris baru tetap di dalam 1 sel Excel
                        $anggotaHtml = implode('<br style="mso-data-placement:same-cell;" />', $lines);
                    } else {
                        $anggotaHtml = '-';
                    }

                    // Hitung rincian per item (Tiket Masuk & masing-masing Add-on)
                    $rowAddons = $bookingAddonsMap[$bid] ?? [];
                    $sumAddonsRow = 0.0;
                    foreach ($rowAddons as $adInfo) {
                        $sumAddonsRow += (float)$adInfo['subtotal'];
                    }
                    $totalBayar = (float)$row['total_pembayaran'];
                    $tiketMasukRow = $totalBayar - $sumAddonsRow;

                    $statusBayar = $row['status_pembayaran'];
                    $statusClass = 'badge-pending';
                    if ($statusBayar === 'Paid') $statusClass = 'badge-paid';
                    elseif ($statusBayar === 'Expired') $statusClass = 'badge-expired';

                    $tglBayarStr = !empty($row['tanggal_bayar']) ? date('d/m/Y H:i', strtotime($row['tanggal_bayar'])) : '-';
                    $isSetor = !empty($row['sudah_setor']);
                    if ($statusBayar === 'Paid') {
                        $statusSetorStr = $isSetor
                            ? 'Sudah Setor' . (!empty($row['tanggal_setor']) ? ' (' . date('d/m/Y', strtotime($row['tanggal_setor'])) . ')' : '')
                            : 'Belum Setor';
                        $setorClass = $isSetor ? 'badge-paid' : 'badge-pending';
                    } else {
                        $statusSetorStr = '-';
                        $setorClass = '';
                    }

                    $jmlPeserta = (int)$row['jumlah_peserta'];
                    $grandTotalPeserta += $jmlPeserta;
                    $grandTotalTiketMasuk += $tiketMasukRow;
                    $grandTotalTagihan += $totalBayar;

                    // Akumulasi tabel Ringkasan Split (khusus transaksi Paid)
                    if ($statusBayar === 'Paid') {
                        $splitSummary['__tiket_masuk__']['qty'] += $jmlPeserta;
                        $splitSummary['__tiket_masuk__']['total'] += $tiketMasukRow;
                        if ($isSetor) $splitSummary['__tiket_masuk__']['sudah_setor'] += $tiketMasukRow;
                        else $splitSummary['__tiket_masuk__']['belum_setor'] += $tiketMasukRow;

                        foreach ($rowAddons as $adNama => $adInfo) {
                            $sub = (float)$adInfo['subtotal'];
                            $splitSummary[$adNama]['qty'] += (int)$adInfo['qty'];
                            $splitSummary[$adNama]['total'] += $sub;
                            if ($isSetor) $splitSummary[$adNama]['sudah_setor'] += $sub;
                            else $splitSummary[$adNama]['belum_setor'] += $sub;
                        }
                    }
            ?>
                <tr class="<?= $rowClass ?>">
                    <td class="text-center"><?= $no++ ?></td>
                    <td class="text-center"><?= !empty($row['created_at']) ? date('d/m/Y H:i', strtotime($row['created_at'])) : '-' ?></td>
                    <td class="text-center text-str"><strong><?= $e($row['kode_booking']) ?></strong></td>
                    <td><?= $e($row['nama_jalur']) ?></td>
                    <td class="text-center"><?= !empty($row['tanggal_masuk']) ? date('d/m/Y', strtotime($row['tanggal_masuk'])) : '-' ?></td>
                    <td class="text-center"><?= !empty($row['tanggal_keluar']) ? date('d/m/Y', strtotime($row['tanggal_keluar'])) : '-' ?></td>
                    <td class="text-center"><?= $e($row['tipe_hari']) ?></td>
                    <td><strong><?= $e($row['nama_ketua'] ?? '-') ?></strong></td>
                    <td class="text-center text-str"><?= $e($row['nik_ketua'] ?? '-') ?></td>
                    <td class="text-center text-str"><?= $e($row['wa_ketua'] ?? '-') ?></td>
                    <td><?= $anggotaHtml ?></td>
                    <td class="text-center"><?= $jmlPeserta ?></td>
                    <td class="text-center"><?= $e($row['status_kunjungan'] ?? 'Booking') ?></td>
                    <td class="text-center <?= $statusClass ?>"><?= $e($statusBayar) ?></td>
                    <td class="text-center"><?= $e($tglBayarStr) ?></td>
                    <td class="text-center <?= $setorClass ?>"><?= $e($statusSetorStr) ?></td>
                    <td class="text-currency"><?= $tiketMasukRow ?></td>
                    <?php foreach ($kolomAddons as $ka):
                        $valAddon = isset($rowAddons[$ka]) ? (float)$rowAddons[$ka]['subtotal'] : 0.0;
                        $grandTotalAddons[$ka] += $valAddon;
                    ?>
                        <td class="text-currency"><?= $valAddon ?></td>
                    <?php endforeach; ?>
                    <td class="text-currency"><?= $totalBayar ?></td>
                </tr>
            <?php
                endforeach;
            endif;
            ?>
        </tbody>
        <?php if (!empty($data)): ?>
        <tfoot>
            <tr class="total-row">
                <td colspan="11" class="text-right">TOTAL KESELURUHAN</td>
                <td class="text-center"><?= $grandTotalPeserta ?></td>
                <td colspan="4"></td>
                <td class="text-currency"><?= $grandTotalTiketMasuk ?></td>
                <?php foreach ($kolomAddons as $ka): ?>
                    <td class="text-currency"><?= $grandTotalAddons[$ka] ?></td>
                <?php endforeach; ?>
                <td class="text-currency"><?= $grandTotalTagihan ?></td>
            </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <?php if ($canValidate && !empty($data)): ?>
    <br>
    <div class="report-title" style="font-size: 12pt; margin-top: 12px;">RINGKASAN SPLIT UANG MASUK PER ITEM (STATUS PAID)</div>
    <table class="data-table" border="1" style="width: auto; min-width: 650px;">
        <thead>
            <tr>
                <th>No</th>
                <th>Item Pembayaran / Pos Split</th>
                <th>Total Qty</th>
                <th>Total Lunas (Rp)</th>
                <th>Sudah Setor (Rp)</th>
                <th>Belum Setor (Rp)</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $noSplit = 1;
            $sumSplitLunas = 0.0;
            $sumSplitSetor = 0.0;
            $sumSplitBelum = 0.0;
            foreach ($splitSummary as $sKey => $sVal):
                if ($sKey !== '__tiket_masuk__' && $sVal['total'] <= 0) continue;
                $sumSplitLunas += $sVal['total'];
                $sumSplitSetor += $sVal['sudah_setor'];
                $sumSplitBelum += $sVal['belum_setor'];
            ?>
                <tr class="<?= ($noSplit % 2 === 1) ? 'row-odd' : 'row-even' ?>">
                    <td class="text-center"><?= $noSplit++ ?></td>
                    <td><strong><?= $e($sVal['label']) ?></strong></td>
                    <td class="text-center"><?= (int)$sVal['qty'] ?></td>
                    <td class="text-currency"><?= $sVal['total'] ?></td>
                    <td class="text-currency badge-paid"><?= $sVal['sudah_setor'] ?></td>
                    <td class="text-currency badge-pending"><?= $sVal['belum_setor'] ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class="total-row">
                <td colspan="3" class="text-right">TOTAL SPLIT UANG MASUK (PAID)</td>
                <td class="text-currency"><?= $sumSplitLunas ?></td>
                <td class="text-currency badge-paid"><?= $sumSplitSetor ?></td>
                <td class="text-currency badge-pending"><?= $sumSplitBelum ?></td>
            </tr>
        </tfoot>
    </table>
    <?php endif; ?>
</body>
</html>
<?php exit; ?>
