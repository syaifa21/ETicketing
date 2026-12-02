<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    header("Location: index.php");
    exit;
}

// Tambah Blacklist
if (isset($_POST['add_blacklist'])) {
    $nik = trim($_POST['nik']);
    $alasan = trim($_POST['alasan']);
    
    $stmt = $conn->prepare("INSERT INTO blacklist_nik (nik, alasan) VALUES (?, ?) ON DUPLICATE KEY UPDATE alasan = ?");
    if ($stmt->execute([$nik, $alasan, $alasan])) {
        $_SESSION['success'] = "NIK berhasil ditambahkan ke Blacklist!";
    } else {
        $_SESSION['error'] = "Gagal menambahkan NIK ke Blacklist.";
    }
    header("Location: blacklist.php");
    exit;
}

// Hapus Blacklist
if (isset($_POST['delete_blacklist'])) {
    $id = $_POST['id'];
    $stmt = $conn->prepare("DELETE FROM blacklist_nik WHERE id = ?");
    if ($stmt->execute([$id])) {
        $_SESSION['success'] = "NIK berhasil dihapus dari Blacklist!";
    } else {
        $_SESSION['error'] = "Gagal menghapus Blacklist.";
    }
    header("Location: blacklist.php");
    exit;
}

$blacklist = $conn->query("SELECT * FROM blacklist_nik ORDER BY created_at DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Kelola Blacklist KTP</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
</head>
<body class="bg-light">

<?php require_once 'navbar.php'; ?>

<div class="container-fluid px-4 mb-5">
    <?php if (isset($_SESSION['success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($_SESSION['success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($_SESSION['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="text-danger fw-bold mb-1"><i class="fas fa-ban me-2"></i>Kelola Blacklist KTP</h4>
            <p class="text-muted small mb-0">NIK yang ada di daftar ini akan otomatis ditolak oleh sistem saat mendaftar pendakian.</p>
        </div>
        <button class="btn btn-danger rounded-pill shadow-sm px-4" data-bs-toggle="modal" data-bs-target="#modalTambah">
            <i class="fas fa-plus"></i> Tambah Blacklist
        </button>
    </div>
    
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th class="ps-4">No</th>
                            <th>NIK (KTP)</th>
                            <th>Alasan Blacklist</th>
                            <th>Tanggal Diblokir</th>
                            <th class="pe-4 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($blacklist as $i => $b): ?>
                        <tr>
                            <td class="ps-4"><?= $i+1 ?></td>
                            <td class="fw-bold text-danger"><?= htmlspecialchars($b['nik']) ?></td>
                            <td><?= nl2br(htmlspecialchars($b['alasan'])) ?></td>
                            <td><?= date('d M Y H:i', strtotime($b['created_at'])) ?></td>
                            <td class="pe-4 text-center">
                                <form method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin memulihkan NIK ini dari blacklist?');">
                                    <input type="hidden" name="id" value="<?= $b['id'] ?>">
                                    <button type="submit" name="delete_blacklist" class="btn btn-sm btn-outline-success rounded-pill px-3">
                                        <i class="fas fa-undo"></i> Pulihkan
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        
                        <?php if(empty($blacklist)): ?>
                            <tr><td colspan="5" class="text-center py-4 text-muted">Belum ada NIK yang di-blacklist.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Tambah Blacklist -->
<div class="modal fade" id="modalTambah" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="fas fa-ban"></i> Tambah NIK ke Blacklist</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold">Nomor Induk Kependudukan (NIK)</label>
                    <input type="text" name="nik" class="form-control" required pattern="\d{16}" title="NIK harus berupa 16 digit angka" placeholder="Masukkan 16 digit NIK...">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Alasan Blacklist</label>
                    <textarea name="alasan" class="form-control" rows="3" required placeholder="Contoh: Meninggalkan sampah di pos 3, Melanggar aturan..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="add_blacklist" class="btn btn-danger rounded-pill px-4"><i class="fas fa-save"></i> Simpan Blacklist</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
