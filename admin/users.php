<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    $_SESSION['error'] = "Akses ditolak. Hanya Super Admin yang berhak mengelola akun.";
    header("Location: index.php");
    exit;
}

// Proses Tambah / Edit / Hapus Akun
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_user'])) {
        $jalur_id = empty($_POST['jalur_id']) ? null : (int)$_POST['jalur_id'];
        $jalur_id_2 = empty($_POST['jalur_id_2']) ? null : (int)$_POST['jalur_id_2'];
        if ($jalur_id_2 === $jalur_id) {
            $jalur_id_2 = null;
        }
        $hashed = password_hash($_POST['password'], PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("INSERT INTO users (name, email, password, role_id, jalur_id, jalur_id_2) VALUES (?, ?, ?, ?, ?, ?)");
        try {
            $stmt->execute([$_POST['name'], $_POST['email'], $hashed, $_POST['role_id'], $jalur_id, $jalur_id_2]);
            $_SESSION['success'] = "Akun berhasil dibuat!";
        } catch (PDOException $e) {
            $_SESSION['error'] = "Gagal membuat akun. Email mungkin sudah terdaftar.";
        }
        header("Location: users.php");
        exit;
    }

    if (isset($_POST['edit_user'])) {
        $jalur_id = empty($_POST['jalur_id']) ? null : (int)$_POST['jalur_id'];
        $jalur_id_2 = empty($_POST['jalur_id_2']) ? null : (int)$_POST['jalur_id_2'];
        if ($jalur_id_2 === $jalur_id) {
            $jalur_id_2 = null;
        }
        $id = $_POST['id'];
        
        if (!empty($_POST['password'])) {
            $hashed = password_hash($_POST['password'], PASSWORD_DEFAULT);
            $stmt = $conn->prepare("UPDATE users SET name=?, email=?, password=?, role_id=?, jalur_id=?, jalur_id_2=? WHERE id=?");
            try {
                $stmt->execute([$_POST['name'], $_POST['email'], $hashed, $_POST['role_id'], $jalur_id, $jalur_id_2, $id]);
                $_SESSION['success'] = "Akun berhasil diperbarui!";
            } catch (PDOException $e) {
                $_SESSION['error'] = "Gagal memperbarui akun. Email mungkin sudah terdaftar.";
            }
        } else {
            $stmt = $conn->prepare("UPDATE users SET name=?, email=?, role_id=?, jalur_id=?, jalur_id_2=? WHERE id=?");
            try {
                $stmt->execute([$_POST['name'], $_POST['email'], $_POST['role_id'], $jalur_id, $jalur_id_2, $id]);
                $_SESSION['success'] = "Akun berhasil diperbarui!";
            } catch (PDOException $e) {
                $_SESSION['error'] = "Gagal memperbarui akun. Email mungkin sudah terdaftar.";
            }
        }
        header("Location: users.php");
        exit;
    }
    
    if (isset($_POST['delete_user'])) {
        $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND id != ?"); // Mencegah hapus diri sendiri
        $stmt->execute([$_POST['id'], $_SESSION['user_id']]);
        $_SESSION['success'] = "Akun berhasil dihapus!";
        header("Location: users.php");
        exit;
    }
}

// Ambil data users
$usersList = $conn->query("
    SELECT u.*, r.name as role_name, j.nama_jalur, j2.nama_jalur as nama_jalur_2 
    FROM users u 
    LEFT JOIN roles r ON u.role_id = r.id 
    LEFT JOIN jalur_wisata j ON u.jalur_id = j.id
    LEFT JOIN jalur_wisata j2 ON u.jalur_id_2 = j2.id
    ORDER BY u.created_at DESC
")->fetchAll();

$rolesList = $conn->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$jalurList = $conn->query("SELECT id, nama_jalur FROM jalur_wisata WHERE status = 1")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Kelola Akun Pegawai</title>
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
        <h4><i class="fas fa-users-cog text-primary"></i> Kelola Akun Sistem</h4>
        <button class="btn btn-primary rounded-pill shadow-sm px-4" data-bs-toggle="modal" data-bs-target="#modalTambah">
            <i class="fas fa-user-plus"></i> Buat Akun Baru
        </button>
    </div>
    
    <div class="card shadow-sm border-0 rounded-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th class="ps-3">No</th>
                            <th>Nama Lengkap</th>
                            <th>Email Login</th>
                            <th>Role / Jabatan</th>
                            <th>Akses Jalur (Jika Pengelola)</th>
                            <th class="pe-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($usersList as $i => $u): ?>
                        <tr>
                            <td class="ps-3"><?= $i+1 ?></td>
                            <td class="fw-bold"><?= htmlspecialchars($u['name']) ?></td>
                            <td><?= htmlspecialchars($u['email']) ?></td>
                            <td>
                                <?php if($u['role_name'] === 'Super Admin'): ?>
                                    <span class="badge bg-danger"><?= $u['role_name'] ?></span>
                                <?php elseif($u['role_name'] === 'Bendahara'): ?>
                                    <span class="badge bg-warning text-dark"><?= $u['role_name'] ?></span>
                                <?php elseif($u['role_name'] === 'Admin Medis'): ?>
                                    <span class="badge bg-primary"><i class="fas fa-user-md me-1"></i><?= $u['role_name'] ?></span>
                                <?php else: ?>
                                    <span class="badge bg-info text-dark"><?= $u['role_name'] ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if(in_array($u['role_name'], ['Admin Jalur', 'Admin Medis'], true) && ($u['nama_jalur'] || !empty($u['nama_jalur_2']))): ?>
                                    <?php if(!empty($u['nama_jalur'])): ?>
                                        <span class="badge bg-success bg-opacity-10 text-success border border-success me-1 mb-1">
                                            <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($u['nama_jalur']) ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if(!empty($u['nama_jalur_2'])): ?>
                                        <span class="badge bg-success bg-opacity-10 text-success border border-success mb-1">
                                            <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($u['nama_jalur_2']) ?>
                                        </span>
                                    <?php endif; ?>
                                <?php elseif($u['role_name'] === 'Admin Medis'): ?>
                                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary"><i class="fas fa-globe me-1"></i>Semua Jalur (Medis)</span>
                                <?php else: ?>
                                    <span class="text-muted fst-italic">Semua / Tidak Relevan</span>
                                <?php endif; ?>
                            </td>
                            <td class="pe-3 text-center">
                                <button class="btn btn-sm btn-outline-warning text-dark rounded-pill px-3 mb-1" data-bs-toggle="modal" data-bs-target="#modalEdit<?= $u['id'] ?>">
                                    <i class="fas fa-edit"></i> Edit
                                </button>
                                <?php if($u['id'] !== $_SESSION['user_id']): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin menghapus akun ini secara permanen?');">
                                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                        <button type="submit" name="delete_user" class="btn btn-sm btn-outline-danger rounded-pill px-3">
                                            <i class="fas fa-trash"></i> Hapus
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-muted small fst-italic">Akun Anda</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Tambah Akun -->
<div class="modal fade" id="modalTambah" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-user-plus"></i> Buat Akun Pegawai</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Nama Lengkap</label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Email Login</label>
                    <input type="email" name="email" class="form-control" placeholder="user@tngc.com" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Password Baru</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Role / Jabatan</label>
                    <select name="role_id" id="role_id" class="form-select" required>
                        <option value="">-- Pilih Role --</option>
                        <?php foreach($rolesList as $r): ?>
                            <option value="<?= $r['id'] ?>" data-name="<?= $r['name'] ?>"><?= $r['name'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- Container untuk Jalur (Muncul untuk Admin Jalur [wajib] & Admin Medis [opsional]) -->
                <div class="mb-3" id="jalurContainer" style="display: none;">
                    <label class="form-label small fw-bold text-success" id="labelJalur1"><i class="fas fa-map-marker-alt"></i> Jalur Wisata 1 / Utama (Wajib)</label>
                    <select name="jalur_id" id="input_jalur_id" class="form-select border-success mb-2">
                        <option value="">-- Semua Jalur / Pilih Jalur 1 --</option>
                        <?php foreach($jalurList as $j): ?>
                            <option value="<?= $j['id'] ?>"><?= htmlspecialchars($j['nama_jalur']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label small fw-bold text-success mt-1"><i class="fas fa-map-signs"></i> Jalur Wisata 2 (Opsional)</label>
                    <select name="jalur_id_2" id="input_jalur_id_2" class="form-select border-success">
                        <option value="">-- Tidak Ada --</option>
                        <?php foreach($jalurList as $j): ?>
                            <option value="<?= $j['id'] ?>"><?= htmlspecialchars($j['nama_jalur']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted d-block mt-1" id="hintJalurAdd">Admin Jalur wajib pilih minimal 1 jalur (maks 2). Untuk Admin Medis bersifat opsional (kosongkan jika akses semua jalur).</small>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="add_user" class="btn btn-primary rounded-pill px-4">Buat Akun</button>
            </div>
        </form>
    </div>
</div>

<?php foreach($usersList as $u): ?>
<!-- Modal Edit Akun -->
<div class="modal fade" id="modalEdit<?= $u['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow">
            <div class="modal-header bg-warning">
                <h5 class="modal-title text-dark"><i class="fas fa-user-edit"></i> Edit Akun Pegawai</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" value="<?= $u['id'] ?>">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Nama Lengkap</label>
                    <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($u['name']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Email Login</label>
                    <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($u['email']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Password Baru (Opsional)</label>
                    <input type="password" name="password" class="form-control" placeholder="Kosongkan jika tidak ingin mengubah password">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Role / Jabatan</label>
                    <select name="role_id" id="edit_role_id_<?= $u['id'] ?>" class="form-select" required onchange="toggleEditJalur(<?= $u['id'] ?>)">
                        <option value="">-- Pilih Role --</option>
                        <?php foreach($rolesList as $r): ?>
                            <option value="<?= $r['id'] ?>" data-name="<?= $r['name'] ?>" <?= $r['id'] == $u['role_id'] ? 'selected' : '' ?>><?= $r['name'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3" id="editJalurContainer_<?= $u['id'] ?>" style="<?= in_array($u['role_name'], ['Admin Jalur', 'Admin Medis'], true) ? 'display: block;' : 'display: none;' ?>">
                    <label class="form-label small fw-bold text-success" id="editLabelJalur1_<?= $u['id'] ?>"><i class="fas fa-map-marker-alt"></i> <?= $u['role_name'] === 'Admin Medis' ? 'Jalur Tugas 1 (Opsional - Kosongkan u/ Semua Jalur)' : 'Jalur Wisata 1 / Utama (Wajib)' ?></label>
                    <select name="jalur_id" id="edit_input_jalur_id_<?= $u['id'] ?>" class="form-select border-success mb-2" <?= $u['role_name'] === 'Admin Jalur' ? 'required' : '' ?>>
                        <option value="">-- Semua Jalur / Pilih Jalur 1 --</option>
                        <?php foreach($jalurList as $j): ?>
                            <option value="<?= $j['id'] ?>" <?= $j['id'] == $u['jalur_id'] ? 'selected' : '' ?>><?= htmlspecialchars($j['nama_jalur']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label small fw-bold text-success mt-1"><i class="fas fa-map-signs"></i> Jalur Wisata 2 (Opsional)</label>
                    <select name="jalur_id_2" id="edit_input_jalur_id_2_<?= $u['id'] ?>" class="form-select border-success">
                        <option value="">-- Tidak Ada --</option>
                        <?php foreach($jalurList as $j): ?>
                            <option value="<?= $j['id'] ?>" <?= (!empty($u['jalur_id_2']) && $j['id'] == $u['jalur_id_2']) ? 'selected' : '' ?>><?= htmlspecialchars($j['nama_jalur']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted d-block mt-1">Admin Jalur wajib pilih minimal 1 jalur (maks 2). Untuk Admin Medis opsional (kosongkan jika pegang semua jalur).</small>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="edit_user" class="btn btn-warning rounded-pill px-4 text-dark fw-bold">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>
<?php endforeach; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    document.getElementById('role_id').addEventListener('change', function() {
        const selectedOption = this.options[this.selectedIndex];
        const roleName = selectedOption.getAttribute('data-name');
        const jalurContainer = document.getElementById('jalurContainer');
        const inputJalur = document.getElementById('input_jalur_id');
        const inputJalur2 = document.getElementById('input_jalur_id_2');
        const labelJalur1 = document.getElementById('labelJalur1');
        
        if (roleName === 'Admin Jalur') {
            jalurContainer.style.display = 'block';
            inputJalur.required = true;
            if (labelJalur1) labelJalur1.innerHTML = '<i class="fas fa-map-marker-alt"></i> Jalur Wisata 1 / Utama (Wajib)';
        } else if (roleName === 'Admin Medis') {
            jalurContainer.style.display = 'block';
            inputJalur.required = false;
            if (labelJalur1) labelJalur1.innerHTML = '<i class="fas fa-map-marker-alt"></i> Jalur Tugas 1 (Opsional - Kosongkan u/ Semua Jalur)';
        } else {
            jalurContainer.style.display = 'none';
            inputJalur.required = false;
            inputJalur.value = '';
            if (inputJalur2) inputJalur2.value = '';
        }
    });

    function toggleEditJalur(id) {
        const selectElement = document.getElementById('edit_role_id_' + id);
        const selectedOption = selectElement.options[selectElement.selectedIndex];
        const roleName = selectedOption.getAttribute('data-name');
        const jalurContainer = document.getElementById('editJalurContainer_' + id);
        const inputJalur = document.getElementById('edit_input_jalur_id_' + id);
        const inputJalur2 = document.getElementById('edit_input_jalur_id_2_' + id);
        const labelJalur1 = document.getElementById('editLabelJalur1_' + id);
        
        if (roleName === 'Admin Jalur') {
            jalurContainer.style.display = 'block';
            inputJalur.required = true;
            if (labelJalur1) labelJalur1.innerHTML = '<i class="fas fa-map-marker-alt"></i> Jalur Wisata 1 / Utama (Wajib)';
        } else if (roleName === 'Admin Medis') {
            jalurContainer.style.display = 'block';
            inputJalur.required = false;
            if (labelJalur1) labelJalur1.innerHTML = '<i class="fas fa-map-marker-alt"></i> Jalur Tugas 1 (Opsional - Kosongkan u/ Semua Jalur)';
        } else {
            jalurContainer.style.display = 'none';
            inputJalur.required = false;
            inputJalur.value = '';
            if (inputJalur2) inputJalur2.value = '';
        }
    }
</script>
</body>
</html>
