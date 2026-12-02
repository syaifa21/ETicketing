<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    $_SESSION['error'] = "Akses ditolak. Hanya Super Admin yang berhak mengelola tiket tambahan.";
    header("Location: index.php");
    exit;
}

$jalur_id = $_GET['jalur_id'] ?? null;
if (!$jalur_id) {
    header("Location: jalur.php");
    exit;
}

// Ambil info jalur
$stmtJalur = $conn->prepare("SELECT nama_jalur FROM jalur_wisata WHERE id = ?");
$stmtJalur->execute([$jalur_id]);
$jalurInfo = $stmtJalur->fetch();
if (!$jalurInfo) {
    header("Location: jalur.php");
    exit;
}

// Proses CRUD
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_tiket'])) {
        $isUtama = !empty($_POST['is_utama']) ? 1 : 0;
        $isWajib = $isUtama ? 1 : (int)$_POST['is_wajib'];
        $stmt = $conn->prepare("INSERT INTO tiket_custom (jalur_id, nama_tiket, harga_weekday, harga_weekend, tipe_satuan, is_wajib, is_utama) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $jalur_id, $_POST['nama_tiket'], $_POST['harga_weekday'], $_POST['harga_weekend'], $_POST['tipe_satuan'], $isWajib, $isUtama
        ]);
        $_SESSION['success'] = "Tiket tambahan berhasil ditambahkan!";
        header("Location: tiket.php?jalur_id=" . $jalur_id);
        exit;
    }
    
    if (isset($_POST['edit_tiket'])) {
        $isUtama = !empty($_POST['is_utama']) ? 1 : 0;
        $isWajib = $isUtama ? 1 : (int)$_POST['is_wajib'];
        $stmt = $conn->prepare("UPDATE tiket_custom SET nama_tiket=?, harga_weekday=?, harga_weekend=?, tipe_satuan=?, is_wajib=?, is_utama=? WHERE id=?");
        $stmt->execute([
            $_POST['nama_tiket'], $_POST['harga_weekday'], $_POST['harga_weekend'], $_POST['tipe_satuan'], $isWajib, $isUtama, $_POST['id']
        ]);
        $_SESSION['success'] = "Data tiket berhasil diperbarui!";
        header("Location: tiket.php?jalur_id=" . $jalur_id);
        exit;
    }

    if (isset($_POST['delete_tiket'])) {
        try {
            $stmt = $conn->prepare("DELETE FROM tiket_custom WHERE id = ?");
            $stmt->execute([$_POST['id']]);
            $_SESSION['success'] = "Tiket berhasil dihapus!";
        } catch (PDOException $e) {
            $_SESSION['error'] = "Gagal menghapus tiket karena masih terkait dengan data pendaftaran.";
        }
        header("Location: tiket.php?jalur_id=" . $jalur_id);
        exit;
    }
}

$tiketList = $conn->prepare("SELECT * FROM tiket_custom WHERE jalur_id = ? ORDER BY is_utama DESC, created_at DESC");
$tiketList->execute([$jalur_id]);
$tiketList = $tiketList->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Kelola Tiket & Layanan Tambahan</title>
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
            document.addEventListener('DOMContentLoaded', function() {
                Swal.fire('Berhasil!', '<?= addslashes($_SESSION['success']) ?>', 'success');
            });
        </script>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                Swal.fire('Error!', '<?= addslashes($_SESSION['error']) ?>', 'error');
            });
        </script>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-tags text-primary"></i> Layanan & Tiket Custom</h4>
            <p class="text-muted mb-0">Kelola opsi tiket tambahan untuk jalur: <strong class="text-success"><?= htmlspecialchars($jalurInfo['nama_jalur']) ?></strong></p>
        </div>
        <div class="d-flex gap-2">
            <a href="jalur.php" class="btn btn-outline-secondary rounded-pill px-4"><i class="fas fa-arrow-left"></i> Kembali</a>
            <button class="btn btn-primary rounded-pill shadow-sm px-4" data-bs-toggle="modal" data-bs-target="#modalTambah">
                <i class="fas fa-plus"></i> Tambah Tiket
            </button>
        </div>
    </div>
    
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th class="ps-3">No</th>
                            <th>Nama Tiket / Layanan</th>
                            <th>Tipe Perhitungan</th>
                            <th>Sifat Wajib?</th>
                            <th>Harga (Weekday)</th>
                            <th>Harga (Weekend/Libur)</th>
                            <th class="pe-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($tiketList as $i => $t): ?>
                        <tr>
                            <td class="ps-3"><?= $i+1 ?></td>
                            <td class="fw-bold text-primary"><?= htmlspecialchars($t['nama_tiket']) ?> <?php if(!empty($t['is_utama'])): ?><span class="badge bg-success">Tiket Utama</span><?php endif; ?></td>
                            <td>
                                <?php if($t['tipe_satuan'] === 'Per Orang'): ?>
                                    <span class="badge bg-info text-dark"><i class="fas fa-user"></i> Per Orang</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary"><i class="fas fa-box"></i> Satuan / Kendaraan</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if($t['is_wajib']): ?>
                                    <span class="badge bg-danger">Wajib Beli</span>
                                <?php else: ?>
                                    <span class="badge bg-light text-dark border">Opsional</span>
                                <?php endif; ?>
                            </td>
                            <td>Rp <?= number_format($t['harga_weekday'],0,',','.') ?></td>
                            <td class="text-danger">Rp <?= number_format($t['harga_weekend'],0,',','.') ?></td>
                            <td class="pe-3 text-center">
                                <button class="btn btn-sm btn-outline-warning text-dark rounded-pill px-3 mb-1" data-bs-toggle="modal" data-bs-target="#modalEdit<?= $t['id'] ?>">
                                    <i class="fas fa-edit"></i> Edit
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Hapus tiket ini secara permanen?');">
                                    <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                    <button type="submit" name="delete_tiket" class="btn btn-sm btn-outline-danger rounded-pill px-3 mb-1">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        
                        <?php if(empty($tiketList)): ?>
                            <tr><td colspan="7" class="text-center py-4 text-muted">Belum ada tiket utama/tambahan untuk jalur ini. Harga yang berlaku hanya Tiket Masuk.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php foreach($tiketList as $t): ?>
<!-- Modal Edit -->
<div class="modal fade" id="modalEdit<?= $t['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-warning">
                <h5 class="modal-title text-dark"><i class="fas fa-edit"></i> Edit Tiket</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" value="<?= $t['id'] ?>">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Nama Tiket/Layanan (mis. Parkir Mobil)</label>
                    <input type="text" name="nama_tiket" class="form-control" value="<?= htmlspecialchars($t['nama_tiket']) ?>" required>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label small fw-bold">Harga Weekday (Biasa)</label>
                        <input type="number" name="harga_weekday" class="form-control" value="<?= $t['harga_weekday'] ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label small fw-bold text-danger">Harga Weekend/Libur</label>
                        <input type="number" name="harga_weekend" class="form-control border-danger" value="<?= $t['harga_weekend'] ?>" required>
                    </div>
                </div>
                <div class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label small fw-bold">Tipe Perhitungan</label>
                        <select name="tipe_satuan" class="form-select">
                            <option value="Per Orang" <?= $t['tipe_satuan'] === 'Per Orang' ? 'selected' : '' ?>>Otomatis Per Orang (Semua)</option>
                            <option value="Satuan" <?= $t['tipe_satuan'] === 'Satuan' ? 'selected' : '' ?>>Input Satuan / Jumlah / Kendaraan</option>
                        </select>
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label small fw-bold text-danger">Apakah Wajib?</label>
                        <select name="is_wajib" class="form-select">
                            <option value="0" <?= !$t['is_wajib'] ? 'selected' : '' ?>>Opsional (Pilihan)</option>
                            <option value="1" <?= $t['is_wajib'] ? 'selected' : '' ?>>Wajib (Force Checked)</option>
                        </select>
                    </div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_utama" value="1" id="utama<?= $t['id'] ?>" <?= !empty($t['is_utama']) ? 'checked' : '' ?>>
                    <label class="form-check-label small fw-bold text-success" for="utama<?= $t['id'] ?>">Jadikan Tiket Utama (mis. PNBP Hiking) &mdash; otomatis wajib & tampil paling atas</label>
                </div>
                <div class="alert alert-info small py-2"><i class="fas fa-info-circle"></i> Jika <strong>Wajib</strong>, maka tiket ini akan otomatis dihitung dan tidak bisa dibatalkan oleh pembeli.</div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="edit_tiket" class="btn btn-primary rounded-pill">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>
<?php endforeach; ?>

<!-- Modal Tambah -->
<div class="modal fade" id="modalTambah" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-plus-circle"></i> Tambah Tiket Custom</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Nama Tiket/Layanan (mis. Parkir Motor / Pendakian)</label>
                    <input type="text" name="nama_tiket" class="form-control" required>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label small fw-bold">Harga Weekday (Biasa)</label>
                        <input type="number" name="harga_weekday" class="form-control" value="0" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label small fw-bold text-danger">Harga Weekend/Libur</label>
                        <input type="number" name="harga_weekend" class="form-control border-danger" value="0" required>
                    </div>
                </div>
                <div class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label small fw-bold">Tipe Perhitungan</label>
                        <select name="tipe_satuan" class="form-select">
                            <option value="Per Orang">Otomatis Per Orang (Semua)</option>
                            <option value="Satuan">Input Satuan / Jumlah / Kendaraan</option>
                        </select>
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label small fw-bold text-danger">Apakah Wajib?</label>
                        <select name="is_wajib" class="form-select">
                            <option value="0">Opsional (Pilihan)</option>
                            <option value="1">Wajib (Force Checked)</option>
                        </select>
                    </div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_utama" value="1" id="utamaBaru">
                    <label class="form-check-label small fw-bold text-success" for="utamaBaru">Jadikan Tiket Utama (mis. PNBP Hiking) &mdash; otomatis wajib & tampil paling atas</label>
                </div>
                <div class="alert alert-info small py-2"><i class="fas fa-info-circle"></i> Jika <strong>Wajib</strong>, maka tiket ini akan otomatis dihitung dan tidak bisa dibatalkan oleh pembeli.</div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="add_tiket" class="btn btn-primary rounded-pill">Tambah Tiket</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
