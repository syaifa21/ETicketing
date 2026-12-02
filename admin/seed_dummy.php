<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    header("Location: index.php");
    exit;
}

$message = '';
$error = '';

$namaDepan = ['Andi', 'Budi', 'Citra', 'Dedi', 'Eka', 'Fajar', 'Gilang', 'Hendra', 'Indra', 'Joko', 'Kartika', 'Lukman', 'Maya', 'Nanda', 'Oki', 'Putra', 'Putri', 'Rizky', 'Siti', 'Taufik', 'Umar', 'Vina', 'Wahyu', 'Yudi', 'Zaki', 'Aditya', 'Bagus', 'Dimas', 'Farhan', 'Galih', 'Hafiz', 'Irfan', 'Kurnia', 'Lutfi', 'Mulia', 'Naufal', 'Pratama', 'Rahmat', 'Satria', 'Tegar'];
$namaBelakang = ['Pratama', 'Saputra', 'Wijaya', 'Hidayat', 'Nugraha', 'Santoso', 'Setiawan', 'Permana', 'Kusuma', 'Ramadhan', 'Firmansyah', 'Maulana', 'Hakim', 'Gunawan', 'Wibowo', 'Lesmana', 'purnama', 'Suryadi', 'Hardiansyah', 'Budiman'];
$kotaList = ['Kuningan', 'Cirebon', 'Majalengka', 'Indramayu', 'Bandung', 'Jakarta Selatan', 'Bekasi', 'Depok', 'Bogor', 'Tangerang', 'Semarang', 'Surabaya', 'Yogyakarta', 'Tasikmalaya', 'Sumedang', 'Subang', 'Karawang', 'Purwakarta', 'Garut', 'Ciamis'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['generate_dummy'])) {
        try {
            // Pastikan kolom no_whatsapp ada di tabel peserta
            try {
                $conn->exec("ALTER TABLE peserta ADD COLUMN no_whatsapp VARCHAR(20) DEFAULT NULL AFTER is_ketua");
            } catch (PDOException $e) {}

            $jalurList = $conn->query("SELECT * FROM jalur_wisata WHERE status = 1")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($jalurList)) {
                $jalurList = $conn->query("SELECT * FROM jalur_wisata")->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($jalurList)) {
                throw new Exception("Belum ada data Jalur Wisata di database. Silakan buat minimal 1 jalur terlebih dahulu.");
            }

            $liburList = $conn->query("SELECT tanggal FROM hari_libur")->fetchAll(PDO::FETCH_COLUMN);

            $conn->beginTransaction();

            $stmtBooking = $conn->prepare("
                INSERT INTO bookings (kode_booking, jalur_id, tanggal_masuk, tanggal_keluar, total_pembayaran, status_pembayaran, status_kunjungan, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmtPeserta = $conn->prepare("
                INSERT INTO peserta (booking_id, jenis_identitas, no_identitas, nama_lengkap, tanggal_lahir, jenis_kelamin, alamat_asal, kewarganegaraan, is_ketua, no_whatsapp)
                VALUES (?, 'KTP', ?, ?, ?, ?, ?, 'WNI', ?, ?)
            ");

            $stmtAddon = $conn->prepare("
                INSERT INTO booking_addons (booking_id, nama_tiket, harga_satuan, qty, subtotal)
                VALUES (?, ?, ?, ?, ?)
            ");

            $stmtTiketCustom = $conn->prepare("SELECT * FROM tiket_custom WHERE jalur_id = ?");

            $jumlahDibuat = 0;

            for ($i = 1; $i <= 50; $i++) {
                $jalur = $jalurList[array_rand($jalurList)];
                $jalurId = $jalur['id'];

                // Sebar tanggal naik di bulan ini (-20 hari s/d +15 hari dari hari ini)
                $offsetDays = rand(-20, 15);
                $durasiHari = rand(1, 2); // 2D1N atau 3D2N
                $tglMasuk = date('Y-m-d', strtotime("$offsetDays days"));
                $tglKeluar = date('Y-m-d', strtotime(($offsetDays + $durasiHari) . " days"));
                $createdAt = date('Y-m-d H:i:s', strtotime(($offsetDays - 3) . " days " . rand(8, 20) . ":" . rand(10, 59) . ":00"));

                // Distribusi status pembayaran (mayoritas Paid agar tampil di Rekap & Export)
                if ($i <= 40) {
                    $statusBayar = 'Paid';
                    if ($offsetDays < -2) {
                        $statusKunjungan = 'Selesai';
                    } elseif ($offsetDays <= 0) {
                        $statusKunjungan = 'Di Gunung';
                    } else {
                        $statusKunjungan = 'Booking';
                    }
                } elseif ($i <= 45) {
                    $statusBayar = 'Pending';
                    $statusKunjungan = 'Booking';
                    $createdAt = date('Y-m-d H:i:s'); // Baru dibuat agar tidak langsung auto-expired
                } else {
                    $statusBayar = 'Expired';
                    $statusKunjungan = 'Booking';
                }

                $kodeBooking = 'TNGC-DMY' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . strtoupper( substr(bin2hex(random_bytes(2)), 0, 3) );
                $jmlAnggotaRombongan = rand(max(4, (int)($jalur['min_pengunjung'] ?? 4)), 7);

                // Hitung hari weekday vs weekend
                $start = new DateTime($tglMasuk);
                $end = new DateTime($tglKeluar);
                $weekdayCount = 0;
                $weekendCount = 0;
                $cur = clone $start;
                while ($cur <= $end) {
                    $dStr = $cur->format('Y-m-d');
                    $dow = (int)$cur->format('w');
                    if ($dow === 0 || $dow === 6 || in_array($dStr, $liburList)) {
                        $weekendCount++;
                    } else {
                        $weekdayCount++;
                    }
                    $cur->modify('+1 day');
                }

                $hargaWniWeekday = (float)($jalur['harga_wni'] ?? 0);
                $hargaWniWeekend = (float)($jalur['harga_wni_weekend'] > 0 ? $jalur['harga_wni_weekend'] : $hargaWniWeekday);
                $totalPembayaran = $jmlAnggotaRombongan * (($hargaWniWeekday * $weekdayCount) + ($hargaWniWeekend * $weekendCount));

                // Insert booking dulu
                $stmtBooking->execute([
                    $kodeBooking,
                    $jalurId,
                    $tglMasuk,
                    $tglKeluar,
                    $totalPembayaran,
                    $statusBayar,
                    $statusKunjungan,
                    $createdAt
                ]);
                $bookingId = $conn->lastInsertId();

                // Insert peserta (1 Ketua + Anggota grup)
                for ($p = 0; $p < $jmlAnggotaRombongan; $p++) {
                    $isKetua = ($p === 0) ? 1 : 0;
                    $nama = $namaDepan[array_rand($namaDepan)] . ' ' . ucfirst($namaBelakang[array_rand($namaBelakang)]);
                    $nik = '3208' . str_pad((string)rand(10, 99), 2, '0', STR_PAD_LEFT) . str_pad((string)rand(100000, 999999), 6, '0', STR_PAD_LEFT) . str_pad((string)($i * 10 + $p), 4, '0', STR_PAD_LEFT);
                    $tglLahir = rand(1988, 2005) . '-' . str_pad((string)rand(1, 12), 2, '0', STR_PAD_LEFT) . '-' . str_pad((string)rand(1, 28), 2, '0', STR_PAD_LEFT);
                    $jk = (rand(0, 1) === 1) ? 'L' : 'P';
                    $kota = $kotaList[array_rand($kotaList)];
                    $noWa = $isKetua ? ('0812' . rand(10000000, 99999999)) : null;

                    $stmtPeserta->execute([
                        $bookingId,
                        $nik,
                        $nama,
                        $tglLahir,
                        $jk,
                        $kota,
                        $isKetua,
                        $noWa
                    ]);
                }

                // Insert Add-ons sesuai tiket_custom jalur terkait
                $stmtTiketCustom->execute([$jalurId]);
                $customTickets = $stmtTiketCustom->fetchAll(PDO::FETCH_ASSOC);
                $stmtTiketCustom->closeCursor();

                $isWeekendMasuk = in_array((int)date('w', strtotime($tglMasuk)), [0, 6]) || in_array($tglMasuk, $liburList);
                foreach ($customTickets as $ct) {
                    if ($ct['is_wajib'] || rand(0, 1) === 1) {
                        $qty = ($ct['tipe_satuan'] === 'Per Orang') ? $jmlAnggotaRombongan : rand(1, 2);
                        $hargaSatuan = $isWeekendMasuk
                            ? ((float)$ct['harga_weekend'] > 0 ? (float)$ct['harga_weekend'] : (float)$ct['harga_weekday'])
                            : (float)$ct['harga_weekday'];
                        $sub = $qty * $hargaSatuan;
                        if ($sub > 0) {
                            $stmtAddon->execute([$bookingId, $ct['nama_tiket'], $hargaSatuan, $qty, $sub]);
                            $totalPembayaran += $sub;
                        }
                    }
                }

                // Update total pembayaran akhir setelah add-ons
                $conn->prepare("UPDATE bookings SET total_pembayaran = ? WHERE id = ?")->execute([$totalPembayaran, $bookingId]);
                $jumlahDibuat++;
            }

            $conn->commit();
            $message = "Berhasil membuat $jumlahDibuat data dummy booking beserta ketua & anggota grup!";
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $error = "Gagal membuat data dummy: " . $e->getMessage();
        }
    } elseif (isset($_POST['delete_dummy'])) {
        try {
            $conn->beginTransaction();
            $stmtIds = $conn->query("SELECT id FROM bookings WHERE kode_booking LIKE 'TNGC-DMY%'");
            $dummyIds = $stmtIds->fetchAll(PDO::FETCH_COLUMN);
            $count = count($dummyIds);
            if ($count > 0) {
                $in = implode(',', array_map('intval', $dummyIds));
                $conn->exec("DELETE FROM peserta WHERE booking_id IN ($in)");
                $conn->exec("DELETE FROM booking_addons WHERE booking_id IN ($in)");
                $conn->exec("DELETE FROM bookings WHERE id IN ($in)");
            }
            $conn->commit();
            $message = "Berhasil menghapus $count data dummy booking (TNGC-DMY*).";
        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $error = "Gagal menghapus data dummy: " . $e->getMessage();
        }
    }
}

$totalDummy = (int)$conn->query("SELECT COUNT(*) FROM bookings WHERE kode_booking LIKE 'TNGC-DMY%'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Generator Data Dummy - Admin TNGC</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
</head>
<body class="bg-light">
<?php require_once 'navbar.php'; ?>

<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-4 p-md-5 text-center">
                    <div class="mb-3 text-success">
                        <i class="fas fa-database fa-3x"></i>
                    </div>
                    <h4 class="fw-bold mb-2">Generator 50 Data Dummy Booking</h4>
                    <p class="text-muted mb-4">
                        Fitur ini akan membuat <strong>50 data booking otomatis</strong> lengkap dengan Ketua Rombongan, 4–7 Anggota Grup (beserta NIK &amp; No. WA), dan Tiket Tambahan (Add-ons) yang tersebar pada Weekday &amp; Weekend.
                    </p>

                    <?php if ($message): ?>
                        <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
                    <?php endif; ?>
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
                    <?php endif; ?>

                    <div class="p-3 bg-light rounded-3 border mb-4">
                        <span class="text-secondary small">Jumlah Data Dummy Saat Ini (<code>TNGC-DMY*</code>):</span>
                        <h5 class="fw-bold text-dark mb-0 mt-1"><?= $totalDummy ?> Booking</h5>
                    </div>

                    <div class="d-flex flex-wrap justify-content-center gap-3">
                        <form method="POST">
                            <button type="submit" name="generate_dummy" class="btn btn-success px-4 py-2 fw-bold rounded-pill">
                                <i class="fas fa-plus-circle me-1"></i> Buat 50 Data Dummy
                            </button>
                        </form>
                        <?php if ($totalDummy > 0): ?>
                        <form method="POST" onsubmit="return confirm('Hapus seluruh data dummy (TNGC-DMY*)? Data asli tidak akan terhapus.');">
                            <button type="submit" name="delete_dummy" class="btn btn-outline-danger px-4 py-2 fw-bold rounded-pill">
                                <i class="fas fa-trash-alt me-1"></i> Hapus Semua Data Dummy
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>

                    <hr class="my-4">
                    <div class="d-flex justify-content-center gap-3 small">
                        <a href="bookings.php" class="text-decoration-none"><i class="fas fa-list me-1"></i> Lihat Data Pendaftaran</a>
                        <span>&bull;</span>
                        <a href="rekap.php" class="text-decoration-none"><i class="fas fa-chart-pie me-1"></i> Lihat Rekap &amp; Export</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

