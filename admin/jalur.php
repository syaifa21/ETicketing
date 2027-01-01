<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    $_SESSION['error'] = "Akses ditolak. Hanya Super Admin yang berhak mengelola jalur.";
    header("Location: index.php");
    exit;
}

// Auto Migration untuk kolom harga weekend dan min_hari
try {
    $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN harga_wni_weekend DECIMAL(10, 2) DEFAULT 0 AFTER harga_wni");
} catch (PDOException $e) {
}
try {
    $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN harga_wna_weekend DECIMAL(10, 2) DEFAULT 0 AFTER harga_wna");
} catch (PDOException $e) {
}
try {
    $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN durasi_hari INT NOT NULL DEFAULT 2 AFTER min_pengunjung");
} catch (PDOException $e) {
}
try {
    $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN min_hari_booking INT NOT NULL DEFAULT 1 AFTER durasi_hari");
} catch (PDOException $e) {
}

// Proses Tambah / Edit Jalur
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_jalur'])) {
        $durasi_hari = max(1, (int)($_POST['durasi_hari'] ?? 2));
        $min_hari_booking = max(0, (int)($_POST['min_hari_booking'] ?? 1));
        $stmt = $conn->prepare("INSERT INTO jalur_wisata (nama_jalur, kuota_harian, min_pengunjung, durasi_hari, min_hari_booking, status, harga_wni, harga_wni_weekend, harga_wna, harga_wna_weekend) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $_POST['nama_jalur'],
            $_POST['kuota_harian'],
            $_POST['min_pengunjung'],
            $durasi_hari,
            $min_hari_booking,
            $_POST['status'],
            $_POST['harga_wni'],
            $_POST['harga_wni_weekend'],
            $_POST['harga_wna'],
            $_POST['harga_wna_weekend']
        ]);
        $_SESSION['success'] = "Jalur wisata berhasil ditambahkan!";
        header("Location: jalur.php");
        exit;
    }

    if (isset($_POST['edit_jalur'])) {
        $durasi_hari = max(1, (int)($_POST['durasi_hari'] ?? 2));
        $min_hari_booking = max(0, (int)($_POST['min_hari_booking'] ?? 1));
        $stmt = $conn->prepare("UPDATE jalur_wisata SET nama_jalur=?, kuota_harian=?, min_pengunjung=?, durasi_hari=?, min_hari_booking=?, status=?, harga_wni=?, harga_wni_weekend=?, harga_wna=?, harga_wna_weekend=? WHERE id=?");
        $stmt->execute([
            $_POST['nama_jalur'],
            $_POST['kuota_harian'],
            $_POST['min_pengunjung'],
            $durasi_hari,
            $min_hari_booking,
            $_POST['status'],
            $_POST['harga_wni'],
            $_POST['harga_wni_weekend'],
            $_POST['harga_wna'],
            $_POST['harga_wna_weekend'],
            $_POST['id']
        ]);
        $_SESSION['success'] = "Data jalur berhasil diperbarui!";
        header("Location: jalur.php");
        exit;
    }

    if (isset($_POST['delete_jalur'])) {
        if (!isset($_POST['password']) || $_POST['password'] !== 'btngc2026') {
            $_SESSION['error'] = "Gagal menghapus jalur. Password salah atau tidak dimasukkan.";
            header("Location: jalur.php");
            exit;
        }

        try {
            $jalur_id = $_POST['id'];

            $conn->beginTransaction();

            // Ambil semua ID booking yang terkait untuk menghapus tabel relasinya (peserta, addons)
            $stmtB = $conn->prepare("SELECT id FROM bookings WHERE jalur_id = ?");
            $stmtB->execute([$jalur_id]);
            $bookingIds = $stmtB->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($bookingIds)) {
                $inQuery = implode(',', array_fill(0, count($bookingIds), '?'));

                $stmtDelPeserta = $conn->prepare("DELETE FROM peserta WHERE booking_id IN ($inQuery)");
                $stmtDelPeserta->execute($bookingIds);

                $stmtDelAddons = $conn->prepare("DELETE FROM booking_addons WHERE booking_id IN ($inQuery)");
                $stmtDelAddons->execute($bookingIds);
            }

            // Hapus bookings dan relasi lainnya
            $stmtDelBookings = $conn->prepare("DELETE FROM bookings WHERE jalur_id = ?");
            $stmtDelBookings->execute([$jalur_id]);

            $stmtDelTiket = $conn->prepare("DELETE FROM tiket_custom WHERE jalur_id = ?");
            $stmtDelTiket->execute([$jalur_id]);

            // Terakhir hapus jalur
            $stmtDelJalur = $conn->prepare("DELETE FROM jalur_wisata WHERE id = ?");
            $stmtDelJalur->execute([$jalur_id]);

            $conn->commit();
            $_SESSION['success'] = "Jalur wisata beserta seluruh riwayat pemesanan yang terkait berhasil dihapus secara paksa!";
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $_SESSION['error'] = "Gagal menghapus jalur: " . $e->getMessage();
        }
        header("Location: jalur.php");
        exit;
    }

    if (isset($_POST['delete_selected_active'])) {
        if (!empty($_POST['booking_ids']) && is_array($_POST['booking_ids'])) {
            $ids = $_POST['booking_ids'];
            $inQuery = implode(',', array_fill(0, count($ids), '?'));
            
            $conn->beginTransaction();
            try {
                $stmtDelPeserta = $conn->prepare("DELETE FROM peserta WHERE booking_id IN ($inQuery)");
                $stmtDelPeserta->execute($ids);

                $stmtDelAddons = $conn->prepare("DELETE FROM booking_addons WHERE booking_id IN ($inQuery)");
                $stmtDelAddons->execute($ids);

                $stmtDelBookings = $conn->prepare("DELETE FROM bookings WHERE id IN ($inQuery)");
                $stmtDelBookings->execute($ids);
                
                $conn->commit();
                $_SESSION['success'] = count($ids) . " data pendakian aktif berhasil dihapus.";
            } catch (PDOException $e) {
                $conn->rollBack();
                $_SESSION['error'] = "Gagal menghapus data: " . $e->getMessage();
            }
        } else {
            $_SESSION['error'] = "Tidak ada data yang dipilih untuk dihapus.";
        }
        header("Location: jalur.php");
        exit;
    }
}

$jalurList = $conn->query("SELECT * FROM jalur_wisata ORDER BY created_at DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Kelola Jalur Pendakian</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>

<body class="bg-light">

    <?php require_once 'navbar.php'; ?>

    <div class="container-fluid px-4 mb-5">
        <?php if (isset($_SESSION['success'])): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    Swal.fire('Berhasil!', '<?= addslashes($_SESSION['success']) ?>', 'success');
                });
            </script>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    Swal.fire('Error!', '<?= addslashes($_SESSION['error']) ?>', 'error');
                });
            </script>
            <?php unset($_SESSION['error']); ?>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center mb-4">
            <h4><i class="fas fa-mountain text-success"></i> Kelola Jalur Pendakian</h4>
            <button class="btn btn-success rounded-pill shadow-sm px-4" data-bs-toggle="modal"
                data-bs-target="#modalTambah">
                <i class="fas fa-plus"></i> Tambah Jalur
            </button>
        </div>

        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th class="ps-3">No</th>
                                <th>Nama Jalur</th>
                                <th>Kuota / Hari</th>
                                <th>Min. Pengunjung</th>
                                <th>Durasi Booking</th>
                                <th>Batas Booking</th>
                                <th>Tiket Masuk WNI</th>
                                <th>Tiket Masuk WNA</th>
                                <th>Status</th>
                                <th class="pe-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($jalurList as $i => $j): 
                                $stmtCheck = $conn->prepare("SELECT id, kode_booking, tanggal_masuk, status_pembayaran FROM bookings WHERE jalur_id = ? AND tanggal_masuk >= CURDATE() AND status_pembayaran != 'Expired'");
                                $stmtCheck->execute([$j['id']]);
                                $activeB = $stmtCheck->fetchAll();
                            ?>
                                <tr>
                                    <td class="ps-3"><?= $i + 1 ?></td>
                                    <td class="fw-bold text-success"><?= htmlspecialchars($j['nama_jalur']) ?></td>
                                    <td><?= $j['kuota_harian'] ?> Org</td>
                                    <td><span class="badge bg-secondary"><?= $j['min_pengunjung'] ?? 4 ?> Org</span></td>
                                    <td><span class="badge bg-info text-dark"><i class="fas fa-lock me-1"></i><?= max(1, (int)($j['durasi_hari'] ?? 2)) ?> Hari</span></td>
                                    <td>
                                        <?php $minHariJalur = max(0, (int)($j['min_hari_booking'] ?? 1)); ?>
                                        <?php if ($minHariJalur === 0): ?>
                                            <span class="badge bg-success"><i class="fas fa-calendar-check me-1"></i>H-0 (Hari H)</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark"><i class="fas fa-calendar-minus me-1"></i>Maks. H-<?= $minHariJalur ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>Rp <?= number_format($j['harga_wni'], 0, ',', '.') ?></td>
                                    <td>Rp <?= number_format($j['harga_wna'], 0, ',', '.') ?></td>
                                    <td>
                                        <?php if ($j['status']): ?>
                                            <span class="badge bg-success rounded-pill px-3">Buka</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger rounded-pill px-3">Tutup</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pe-3 text-center">
                                        <a href="tiket.php?jalur_id=<?= $j['id'] ?>"
                                            class="btn btn-sm btn-outline-info text-dark rounded-pill px-3 mb-1">
                                            <i class="fas fa-tags"></i> Add-ons
                                        </a>
                                        <button class="btn btn-sm btn-outline-warning text-dark rounded-pill px-3 mb-1"
                                            data-bs-toggle="modal" data-bs-target="#modalEdit<?= $j['id'] ?>">
                                            <i class="fas fa-edit"></i> Edit
                                        </button>
                                        <?php if(count($activeB) > 0): ?>
                                            <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3 mb-1"
                                                data-bs-toggle="modal" data-bs-target="#modalHapusAktif<?= $j['id'] ?>">
                                                <i class="fas fa-trash"></i> Hapus
                                            </button>
                                        <?php else: ?>
                                            <form id="formDelete<?= $j['id'] ?>" method="POST" class="d-inline">
                                                <input type="hidden" name="id" value="<?= $j['id'] ?>">
                                                <input type="hidden" name="password" id="passDelete<?= $j['id'] ?>" value="">
                                                <button type="button" onclick="confirmDelete(<?= $j['id'] ?>)"
                                                    class="btn btn-sm btn-outline-danger rounded-pill px-3 mb-1">
                                                    <i class="fas fa-trash"></i> Hapus
                                                </button>
                                                <button type="submit" name="delete_jalur" id="btnSubmitDelete<?= $j['id'] ?>"
                                                    class="d-none"></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (empty($jalurList)): ?>
                                <tr>
                                    <td colspan="10" class="text-center py-4 text-muted">Belum ada jalur pendakian.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Semua Modal Ditempatkan Di Luar Table untuk Mencegah Bug Bootstrap -->
    <?php foreach ($jalurList as $j): ?>
        <!-- Modal Edit -->
        <div class="modal fade" id="modalEdit<?= $j['id'] ?>" tabindex="-1">
            <div class="modal-dialog">
                <form method="POST" class="modal-content border-0 shadow">
                    <div class="modal-header bg-warning">
                        <h5 class="modal-title text-dark"><i class="fas fa-edit"></i> Edit Jalur</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id" value="<?= $j['id'] ?>">
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Nama Jalur</label>
                            <input type="text" name="nama_jalur" class="form-control"
                                value="<?= htmlspecialchars($j['nama_jalur']) ?>" required>
                        </div>
                        <div class="row">
                            <div class="col-6 mb-3">
                                <label class="form-label small fw-bold">Kuota Harian Maks</label>
                                <input type="number" name="kuota_harian" class="form-control"
                                    value="<?= $j['kuota_harian'] ?>" required>
                            </div>
                            <div class="col-6 mb-3">
                                <label class="form-label small fw-bold text-primary">Minimal Rombongan</label>
                                <input type="number" name="min_pengunjung" min="1" class="form-control border-primary"
                                    value="<?= $j['min_pengunjung'] ?? 4 ?>" required>
                            </div>
                            <div class="col-6 mb-3">
                                <label class="form-label small fw-bold text-success">Durasi (Hari)</label>
                                <input type="number" name="durasi_hari" min="1" class="form-control border-success"
                                    value="<?= max(1, (int)($j['durasi_hari'] ?? 2)) ?>" required>
                            </div>
                            <div class="col-6 mb-3">
                                <label class="form-label small fw-bold text-warning-emphasis">Batas Booking (H-)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-warning-subtle fw-bold">H-</span>
                                    <input type="number" name="min_hari_booking" min="0" max="90" class="form-control border-warning"
                                        value="<?= max(0, (int)($j['min_hari_booking'] ?? 1)) ?>" required>
                                </div>
                                <small class="text-muted" style="font-size: 0.72rem;">Isi 1 = H-1, 2 = H-2, 0 = bisa Hari H.</small>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold">Tiket Masuk WNI (Weekday)</label>
                                <input type="number" name="harga_wni" class="form-control" value="<?= $j['harga_wni'] ?>"
                                    required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold text-danger">Tiket Masuk WNI (Weekend)</label>
                                <input type="number" name="harga_wni_weekend" class="form-control border-danger"
                                    value="<?= $j['harga_wni_weekend'] ?>" required>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold">Tiket Masuk WNA (Weekday)</label>
                                <input type="number" name="harga_wna" class="form-control" value="<?= $j['harga_wna'] ?>"
                                    required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold text-danger">Tiket Masuk WNA (Weekend)</label>
                                <input type="number" name="harga_wna_weekend" class="form-control border-danger"
                                    value="<?= $j['harga_wna_weekend'] ?>" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Status Buka/Tutup</label>
                            <select name="status" class="form-select">
                                <option value="1" <?= $j['status'] ? 'selected' : '' ?>>Buka (Aktif)</option>
                                <option value="0" <?= !$j['status'] ? 'selected' : '' ?>>Tutup (Non-aktif)</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" name="edit_jalur" class="btn btn-primary rounded-pill">Simpan
                            Perubahan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Hapus Aktif -->
        <?php 
        $stmtCheck = $conn->prepare("SELECT id, kode_booking, tanggal_masuk, status_pembayaran FROM bookings WHERE jalur_id = ? AND tanggal_masuk >= CURDATE() AND status_pembayaran != 'Expired'");
        $stmtCheck->execute([$j['id']]);
        $activeBModal = $stmtCheck->fetchAll();
        if(count($activeBModal) > 0): 
        ?>
        <div class="modal fade" id="modalHapusAktif<?= $j['id'] ?>" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <form method="POST" class="modal-content border-0 shadow">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title"><i class="fas fa-exclamation-triangle"></i> Terdapat Pendakian Aktif</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-danger fw-bold">Jalur ini belum bisa dihapus karena masih ada <?= count($activeBModal) ?> jadwal pendakian aktif (belum lewat). Silakan centang dan hapus pesanan di bawah ini terlebih dahulu:</p>
                        <div class="table-responsive">
                            <table class="table table-bordered table-striped">
                                <thead>
                                    <tr>
                                        <th style="width: 40px;"><input type="checkbox" class="form-check-input checkAllAktif" data-target=".check-aktif-<?= $j['id'] ?>"></th>
                                        <th>Kode Booking</th>
                                        <th>Tanggal Naik</th>
                                        <th>Status Pembayaran</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($activeBModal as $ab): ?>
                                    <tr>
                                        <td><input type="checkbox" name="booking_ids[]" value="<?= $ab['id'] ?>" class="form-check-input check-aktif-<?= $j['id'] ?>"></td>
                                        <td><?= htmlspecialchars($ab['kode_booking']) ?></td>
                                        <td><?= date('d M Y', strtotime($ab['tanggal_masuk'])) ?></td>
                                        <td>
                                            <?php if($ab['status_pembayaran'] === 'Paid'): ?>
                                                <span class="badge bg-success">Paid</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark">Pending</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" name="delete_selected_active" class="btn btn-danger rounded-pill"><i class="fas fa-trash"></i> Hapus Terpilih</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <!-- Modal Tambah -->
    <div class="modal fade" id="modalTambah" tabindex="-1">
        <div class="modal-dialog">
            <form method="POST" class="modal-content border-0 shadow">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="fas fa-plus-circle"></i> Tambah Jalur Pendakian</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Nama Jalur</label>
                        <input type="text" name="nama_jalur" class="form-control" required>
                    </div>
                    <div class="row">
                        <div class="col-6 mb-3">
                            <label class="form-label small fw-bold">Kuota Harian Maksimal</label>
                            <input type="number" name="kuota_harian" class="form-control" required>
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label small fw-bold text-primary">Syarat Minimal Pendaftar</label>
                            <input type="number" name="min_pengunjung" min="1" class="form-control border-primary" value="4"
                                required>
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label small fw-bold text-success">Durasi (Hari)</label>
                            <input type="number" name="durasi_hari" min="1" class="form-control border-success" value="2" required>
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label small fw-bold text-warning-emphasis">Batas Booking (H-)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-warning-subtle fw-bold">H-</span>
                                <input type="number" name="min_hari_booking" min="0" max="90" class="form-control border-warning" value="1" required>
                            </div>
                            <small class="text-muted" style="font-size: 0.72rem;">Isi 1 = H-1, 2 = H-2, 0 = bisa Hari H.</small>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Tiket Masuk WNI (Weekday)</label>
                            <input type="number" name="harga_wni" class="form-control" value="0" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold text-danger">Tiket Masuk WNI (Weekend)</label>
                            <input type="number" name="harga_wni_weekend" class="form-control border-danger" value="0"
                                required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Tiket Masuk WNA (Weekday)</label>
                            <input type="number" name="harga_wna" class="form-control" value="0" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold text-danger">Tiket Masuk WNA (Weekend)</label>
                            <input type="number" name="harga_wna_weekend" class="form-control border-danger" value="0"
                                required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Status Awal</label>
                        <select name="status" class="form-select">
                            <option value="1">Buka (Langsung Aktif)</option>
                            <option value="0">Tutup (Draft)</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="add_jalur" class="btn btn-success rounded-pill">Tambah Jalur</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function confirmDelete(id) {
            Swal.fire({
                title: 'Konfirmasi Hapus',
                text: 'Masukkan password untuk menghapus jalur ini:',
                input: 'password',
                inputAttributes: {
                    autocapitalize: 'off',
                    autocorrect: 'off'
                },
                showCancelButton: true,
                confirmButtonText: '<i class="fas fa-trash"></i> Hapus',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#dc3545',
                cancelButtonColor: '#6c757d',
                preConfirm: (password) => {
                    if (!password) {
                        Swal.showValidationMessage('Password tidak boleh kosong!');
                    }
                    return password;
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById('passDelete' + id).value = result.value;
                    document.getElementById('btnSubmitDelete' + id).click();
                }
            });
        }

        document.querySelectorAll('.checkAllAktif').forEach(function(checkAll) {
            checkAll.addEventListener('change', function() {
                var targetClass = this.getAttribute('data-target');
                document.querySelectorAll(targetClass).forEach(function(cb) {
                    cb.checked = checkAll.checked;
                });
            });
        });
    </script>
</body>

</html>