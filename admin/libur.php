<?php
session_start();
require_once '../config.php';

// Cek hak akses
if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'Super Admin' && $_SESSION['role'] !== 'Bendahara')) {
    $_SESSION['error'] = "Akses ditolak. Anda tidak berhak mengelola kalender libur.";
    header("Location: index.php");
    exit;
}

// Auto Create Table jika belum ada
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS hari_libur (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tanggal DATE UNIQUE NOT NULL,
        keterangan VARCHAR(255),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
} catch (PDOException $e) {}

// Proses Tambah / Edit / Hapus
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_libur'])) {
        $stmt = $conn->prepare("INSERT INTO hari_libur (tanggal, keterangan) VALUES (?, ?)");
        try {
            $stmt->execute([$_POST['tanggal'], $_POST['keterangan']]);
            $_SESSION['success'] = "Tanggal merah berhasil ditambahkan!";
        } catch (PDOException $e) {
            $_SESSION['error'] = "Gagal. Tanggal tersebut mungkin sudah terdaftar.";
        }
        header("Location: libur.php");
        exit;
    }
    
    if (isset($_POST['delete_libur'])) {
        $stmt = $conn->prepare("DELETE FROM hari_libur WHERE id = ?");
        $stmt->execute([$_POST['id']]);
        $_SESSION['success'] = "Tanggal merah berhasil dihapus!";
        header("Location: libur.php");
        exit;
    }
}

// Ambil data libur
$liburList = $conn->query("SELECT * FROM hari_libur ORDER BY tanggal DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Kalender Hari Libur</title>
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
            <h4 class="text-danger fw-bold"><i class="fas fa-calendar-times"></i> Kelola Tanggal Merah</h4>
            <p class="text-muted small mb-0">Tentukan hari libur nasional di luar hari Sabtu & Minggu untuk kebutuhan laporan pengunjung (Weekend/Libur).</p>
        </div>
        <button class="btn btn-danger rounded-pill shadow-sm px-4" data-bs-toggle="modal" data-bs-target="#modalTambah">
            <i class="fas fa-plus"></i> Tambah Libur
        </button>
    </div>
    
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th class="ps-3">No</th>
                            <th>Tanggal Libur</th>
                            <th>Keterangan / Nama Hari Libur</th>
                            <th class="pe-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($liburList as $i => $l): ?>
                        <tr>
                            <td class="ps-3"><?= $i+1 ?></td>
                            <td class="fw-bold text-danger"><?= date('d F Y', strtotime($l['tanggal'])) ?></td>
                            <td><?= htmlspecialchars($l['keterangan']) ?></td>
                            <td class="pe-3 text-center">
                                <form method="POST" class="d-inline" onsubmit="return confirm('Hapus tanggal libur ini?');">
                                    <input type="hidden" name="id" value="<?= $l['id'] ?>">
                                    <button type="submit" name="delete_libur" class="btn btn-sm btn-outline-danger rounded-pill px-3">
                                        <i class="fas fa-trash"></i> Hapus
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($liburList)): ?>
                            <tr><td colspan="4" class="text-center py-4 text-muted">Belum ada data hari libur tambahan.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Tambah -->
<div class="modal fade" id="modalTambah" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="fas fa-calendar-plus"></i> Tambah Tanggal Merah</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Tanggal</label>
                    <input type="date" name="tanggal" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Keterangan / Nama Event</label>
                    <input type="text" name="keterangan" class="form-control" placeholder="Contoh: Tahun Baru, Idul Fitri..." required>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="add_libur" class="btn btn-danger rounded-pill px-4">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
