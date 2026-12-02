<?php
session_start();
require_once '../config.php';

// Cek login dan role Super Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Super Admin') {
    header("Location: index.php");
    exit;
}

// Mengambil data pengaturan tiket saat ini
$stmt = $conn->query("SELECT * FROM pengaturan_tiket LIMIT 1");
$setting = $stmt ? $stmt->fetch() : false;

// Default fallback jika tabel kosong / belum terbuat
if (!$setting) {
    $setting = [
        'id' => 1,
        'judul_tiket' => 'E-Ticket Pendakian',
        'subjudul_tiket' => 'Taman Nasional Gunung Ciremai',
        'logo_url' => '',
        'posisi_logo' => 'kiri',
        'syarat_ketentuan' => '',
        'wa_token' => '',
        'no_wa_admin' => '6285136472921'
    ];
}

// Jika form disubmit
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $judul_tiket = $_POST['judul_tiket'];
    $subjudul_tiket = $_POST['subjudul_tiket'];
    $posisi_logo = $_POST['posisi_logo'];
    $syarat_ketentuan = $_POST['syarat_ketentuan'];
    $wa_token = $_POST['wa_token'] ?? null;
    $no_wa_admin = formatWaNumber($_POST['no_wa_admin'] ?? '6285136472921');
    
    $logo_url = $setting['logo_url']; // Default tetapkan yang lama

    // Proses upload logo jika ada
    if (isset($_FILES['logo_file']) && $_FILES['logo_file']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png'];
        $filename = $_FILES['logo_file']['name'];
        $tmp_name = $_FILES['logo_file']['tmp_name'];
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        // Validasi MIME Type & Ukuran File (Maks 2MB)
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $tmp_name);
        finfo_close($finfo);
        $allowed_mimes = ['image/jpeg', 'image/png'];

        if ($_FILES['logo_file']['size'] > 2 * 1024 * 1024) {
            $error = "Ukuran file logo maksimal 2MB.";
        } elseif (in_array($ext, $allowed) && in_array($mime_type, $allowed_mimes)) {
            // Hapus logo lama jika ada
            if ($logo_url && file_exists("../" . $logo_url)) {
                unlink("../" . $logo_url);
            }
            
            $newName = "logo_tiket_" . time() . "." . $ext;
            $destination = "../uploads/" . $newName;
            
            // Pastikan folder uploads ada
            if (!is_dir("../uploads")) {
                mkdir("../uploads", 0755, true);
            }
            
            if (move_uploaded_file($tmp_name, $destination)) {
                $logo_url = "uploads/" . $newName;
            }
        } else {
            $error = "Format file logo tidak valid. Gunakan file gambar JPG atau PNG asli.";
        }
    }
    
    // Hapus logo jika dicentang
    if (isset($_POST['hapus_logo']) && $_POST['hapus_logo'] == '1') {
        if ($logo_url && file_exists("../" . $logo_url)) {
            unlink("../" . $logo_url);
        }
        $logo_url = null;
    }

    // Pastikan tabel ada, jika belum ada insert dulu
    $cek = $conn->query("SELECT COUNT(*) FROM pengaturan_tiket");
    if ($cek && $cek->fetchColumn() == 0) {
        $conn->exec("INSERT INTO pengaturan_tiket (judul_tiket, subjudul_tiket, syarat_ketentuan) VALUES ('', '', '')");
        $setting['id'] = $conn->lastInsertId();
    }

    if (!isset($error)) {
        $updateStmt = $conn->prepare("UPDATE pengaturan_tiket SET 
            judul_tiket = ?, 
            subjudul_tiket = ?, 
            logo_url = ?, 
            posisi_logo = ?, 
            syarat_ketentuan = ?,
            wa_token = ?,
            no_wa_admin = ?
            WHERE id = ?");
        
        $updateStmt->execute([
            $judul_tiket, 
            $subjudul_tiket, 
            $logo_url, 
            $posisi_logo, 
            $syarat_ketentuan, 
            $wa_token,
            $no_wa_admin,
            $setting['id']
        ]);
        
        $_SESSION['success'] = "Pengaturan tiket berhasil diperbarui!";
        header("Location: pengaturan_tiket.php");
        exit;
    }
}

$page_title = "Pengaturan Tiket - Admin TNGC";
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title ?></title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Outfit', sans-serif; background-color: #f8fafc; }
        .main-content { margin-left: 260px; padding: 30px; }
        .form-card { background: white; border-radius: 15px; padding: 25px; box-shadow: 0 4px 6px rgba(0,0,0,0.02); }
        .logo-preview { width: 100px; height: 100px; object-fit: contain; background: #f1f5f9; border: 1px dashed #cbd5e1; border-radius: 10px; padding: 5px; }
        @media (max-width: 768px) { .main-content { margin-left: 0; } }
    </style>
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="fw-bold text-dark"><i class="fas fa-ticket-alt me-2 text-primary"></i> Pengaturan Desain Tiket</h2>
    </div>

    <?php if(isset($_SESSION['success'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="fas fa-check-circle me-2"></i> <?= $_SESSION['success']; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if(isset($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="fas fa-exclamation-circle me-2"></i> <?= $error; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-8">
            <div class="form-card">
                <form action="" method="POST" enctype="multipart/form-data">
                    
                    <h5 class="text-success border-bottom pb-2 mb-4"><i class="fas fa-heading"></i> Teks Kop Tiket</h5>
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Judul Tiket (Baris 1)</label>
                            <input type="text" name="judul_tiket" class="form-control" value="<?= htmlspecialchars($setting['judul_tiket'] ?? '') ?>" required>
                            <small class="text-muted">Contoh: E-Ticket Pendakian</small>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Sub-judul (Baris 2)</label>
                            <input type="text" name="subjudul_tiket" class="form-control" value="<?= htmlspecialchars($setting['subjudul_tiket'] ?? '') ?>" required>
                            <small class="text-muted">Contoh: Taman Nasional Gunung Ciremai</small>
                        </div>
                    </div>

                    <h5 class="text-success border-bottom pb-2 mb-4 mt-4"><i class="fas fa-image"></i> Logo Instansi</h5>
                    <div class="row mb-4 align-items-center">
                        <div class="col-md-3 text-center mb-3">
                            <?php if ($setting['logo_url']): ?>
                                <img src="../<?= htmlspecialchars($setting['logo_url']) ?>" alt="Logo" class="logo-preview mb-2">
                                <div class="form-check d-flex justify-content-center">
                                    <input class="form-check-input me-2" type="checkbox" name="hapus_logo" value="1" id="hapusLogo">
                                    <label class="form-check-label text-danger small" for="hapusLogo">Hapus Logo</label>
                                </div>
                            <?php else: ?>
                                <div class="logo-preview d-flex align-items-center justify-content-center text-muted mx-auto">
                                    <i class="fas fa-image fa-2x"></i>
                                </div>
                                <span class="small text-muted d-block mt-2">Belum ada logo</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-5 mb-3">
                            <label class="form-label fw-bold">Upload Logo Baru</label>
                            <input type="file" name="logo_file" class="form-control" accept=".jpg,.jpeg,.png">
                            <small class="text-muted">Format: PNG transparan (Rekomendasi 200x200px)</small>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Posisi Logo</label>
                            <select name="posisi_logo" class="form-select">
                                <option value="kiri" <?= $setting['posisi_logo'] == 'kiri' ? 'selected' : '' ?>>Kiri KOP</option>
                                <option value="tengah" <?= $setting['posisi_logo'] == 'tengah' ? 'selected' : '' ?>>Tengah (Atas KOP)</option>
                                <option value="kanan" <?= $setting['posisi_logo'] == 'kanan' ? 'selected' : '' ?>>Kanan KOP</option>
                                <option value="sembunyi" <?= $setting['posisi_logo'] == 'sembunyi' ? 'selected' : '' ?>>Sembunyikan Logo</option>
                            </select>
                        </div>
                    </div>

                    <h5 class="text-success border-bottom pb-2 mb-4 mt-4"><i class="fab fa-whatsapp"></i> Konfirmasi & Integrasi WhatsApp</h5>
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Nomor WhatsApp Admin (Konfirmasi Bayar)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-success text-white"><i class="fab fa-whatsapp"></i></span>
                                <input type="text" name="no_wa_admin" class="form-control border-success" placeholder="Contoh: 6285136472921" value="<?= htmlspecialchars($setting['no_wa_admin'] ?? '6285136472921') ?>" required>
                            </div>
                            <small class="text-muted">Nomor tujuan saat pendaki mengirim konfirmasi bukti pembayaran (<code>wa.me/...</code>). Gunakan awalan <code>62</code> atau <code>08</code>.</small>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">API Token WhatsApp (Fonnte - Opsional)</label>
                            <input type="text" name="wa_token" class="form-control border-success" placeholder="Contoh: XyZ123..." value="<?= htmlspecialchars($setting['wa_token'] ?? '') ?>">
                            <small class="text-muted">Token dari <a href="https://md.fonnte.com/" target="_blank">Fonnte</a> untuk kirim WA otomatis dari sistem.</small>
                        </div>
                    </div>

                    <h5 class="text-success border-bottom pb-2 mb-4 mt-4"><i class="fas fa-list-ol"></i> Syarat & Ketentuan (Catatan Bawah)</h5>
                    <div class="mb-4">
                        <label class="form-label fw-bold">Teks Catatan Pendakian</label>
                        <textarea name="syarat_ketentuan" class="form-control" rows="5" required><?= htmlspecialchars($setting['syarat_ketentuan'] ?? '') ?></textarea>
                        <small class="text-muted">Gunakan enter untuk membuat baris baru. Teks ini akan tercetak di bagian bawah tiket PDF.</small>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg rounded-pill shadow-sm px-5">
                        <i class="fas fa-save me-2"></i> Simpan Pengaturan
                    </button>
                </form>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="alert alert-info shadow-sm">
                <h5><i class="fas fa-lightbulb"></i> Tips Kustomisasi</h5>
                <hr>
                <ul class="small mb-0 ps-3">
                    <li class="mb-2">Logo yang transparan (PNG) lebih disarankan agar menyatu dengan latar belakang tiket.</li>
                    <li class="mb-2">Gunakan posisi logo <strong>Kiri</strong> untuk desain resmi formal.</li>
                    <li class="mb-2">Jangan membuat Syarat & Ketentuan terlalu panjang karena dapat menyebabkan tiket melampaui 1 halaman saat dicetak.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
