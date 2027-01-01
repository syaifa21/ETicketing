<?php
// Konfigurasi Keamanan Error & Header HTTP
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

// Admin Auto-Logout (30 Menit AFK)
if (isset($_SESSION['role'])) {
    $timeout_duration = 1800; // 30 menit (30 * 60)
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
        session_unset();
        session_destroy();
    } else {
        $_SESSION['last_activity'] = time();
    }
}

set_exception_handler(function($e) {
    error_log("Uncaught Exception: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo "<!DOCTYPE html><html lang='id'><head><meta charset='UTF-8'><title>Terjadi Kesalahan</title></head><body style='font-family:sans-serif;text-align:center;padding:50px;'><h2>Maaf, terjadi kesalahan pada sistem.</h2><p>Silakan muat ulang halaman atau coba beberapa saat lagi.</p></body></html>";
    exit;
});

$host     = "localhost";
$port     = "3306";
$username = "seedlocm_ticket";
$password = "btngc2026";
$dbname   = "seedlocm_eticketing";

try {
    // Membuat koneksi menggunakan PDO (PHP Data Objects)
    $conn = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $username, $password);
    
    // Set mode error PDO menjadi Exception
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Set default fetch mode menjadi array asosiatif (biar gampang dipanggil contoh: $row['nama_lengkap'])
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Nonaktifkan ONLY_FULL_GROUP_BY pada sesi koneksi agar query GROUP BY agregasi berjalan lancar di semua versi MySQL/MariaDB
    try {
        $conn->exec("SET SESSION sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))");
    } catch (PDOException $e) {}
    
    // Auto-migration for metode_pembayaran
    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN metode_pembayaran VARCHAR(50) DEFAULT 'Transfer/QRIS' AFTER total_pembayaran");
    } catch(PDOException $e) {}

    // Auto-migration for Custom Tickets
    $conn->exec("CREATE TABLE IF NOT EXISTS tiket_custom (
        id INT AUTO_INCREMENT PRIMARY KEY,
        jalur_id INT NOT NULL,
        nama_tiket VARCHAR(255) NOT NULL,
        harga_weekday DECIMAL(10,2) NOT NULL DEFAULT 0,
        harga_weekend DECIMAL(10,2) NOT NULL DEFAULT 0,
        tipe_satuan ENUM('Per Orang', 'Satuan') NOT NULL DEFAULT 'Per Orang',
        is_wajib TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (jalur_id) REFERENCES jalur_wisata(id) ON DELETE CASCADE
    )");

    $conn->exec("CREATE TABLE IF NOT EXISTS booking_addons (
        id INT AUTO_INCREMENT PRIMARY KEY,
        booking_id INT NOT NULL,
        nama_tiket VARCHAR(255) NOT NULL,
        harga_satuan DECIMAL(10,2) NOT NULL,
        qty INT NOT NULL,
        subtotal DECIMAL(10,2) NOT NULL,
        FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    )");
    // Auto-migration: Tiket Utama (mis. PNBP Hiking) pada tiket_custom
    try {
        $conn->exec("ALTER TABLE tiket_custom ADD COLUMN is_utama TINYINT(1) NOT NULL DEFAULT 0 AFTER is_wajib");
        // Hanya dijalankan sekali (saat kolom baru dibuat): PNBP Hiking otomatis jadi tiket utama & wajib
        $conn->exec("UPDATE tiket_custom SET is_utama = 1, is_wajib = 1 WHERE nama_tiket LIKE '%PNBP%'");
    } catch(PDOException $e) {}

    // Auto-migration: Asuransi dipindah menjadi Tiket Tambahan (tiket_custom)
    // Idempotent: setelah dipindah, harga_asuransi di jalur_wisata di-nol-kan.
    try {
        $jalurAsuransi = $conn->query("SELECT id, harga_asuransi FROM jalur_wisata WHERE harga_asuransi > 0")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jalurAsuransi as $ja) {
            $stmtAsr = $conn->prepare("INSERT INTO tiket_custom (jalur_id, nama_tiket, harga_weekday, harga_weekend, tipe_satuan, is_wajib, is_utama) VALUES (?, 'Asuransi', ?, ?, 'Per Orang', 1, 0)");
            $stmtAsr->execute([$ja['id'], $ja['harga_asuransi'], $ja['harga_asuransi']]);
            $conn->prepare("UPDATE jalur_wisata SET harga_asuransi = 0 WHERE id = ?")->execute([$ja['id']]);
        }
    } catch(PDOException $e) {}

    // Auto-migration for Blacklist NIK
    $conn->exec("CREATE TABLE IF NOT EXISTS blacklist_nik (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nik VARCHAR(20) NOT NULL UNIQUE,
        alasan TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    // Auto-migration for Pengaturan Tiket (Custom Ticket)
    $conn->exec("CREATE TABLE IF NOT EXISTS pengaturan_tiket (
        id INT AUTO_INCREMENT PRIMARY KEY,
        judul_tiket VARCHAR(255) NOT NULL DEFAULT 'E-Ticket Pendakian',
        subjudul_tiket VARCHAR(255) NOT NULL DEFAULT 'Taman Nasional Gunung Ciremai',
        logo_url VARCHAR(255) DEFAULT NULL,
        posisi_logo ENUM('kiri', 'tengah', 'kanan', 'sembunyi') NOT NULL DEFAULT 'kiri',
        syarat_ketentuan TEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    
    // Auto-migration for Peserta (if missing)
    $conn->exec("CREATE TABLE IF NOT EXISTS peserta (
        id INT AUTO_INCREMENT PRIMARY KEY,
        booking_id INT,
        jenis_identitas ENUM('KTP', 'SIM', 'Paspor', 'Kartu Pelajar') NOT NULL,
        no_identitas VARCHAR(50) NOT NULL,
        nama_lengkap VARCHAR(255) NOT NULL,
        tanggal_lahir DATE NOT NULL,
        jenis_kelamin ENUM('L', 'P') NOT NULL,
        alamat_asal TEXT NOT NULL,
        kewarganegaraan ENUM('WNI', 'WNA') DEFAULT 'WNI',
        is_ketua TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    )");
    
    // Auto-migration: Update ENUM status_kunjungan to include 'Di Gunung'
    try {
        $conn->exec("ALTER TABLE bookings MODIFY COLUMN status_kunjungan VARCHAR(50) DEFAULT 'Booking'");
        $conn->exec("UPDATE bookings SET status_kunjungan = 'Di Gunung' WHERE status_kunjungan = 'Sedang Mendaki'");
    } catch(PDOException $e) {}
    
    // Auto-migration: Tambah kolom alasan_penolakan
    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN alasan_penolakan TEXT DEFAULT NULL");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom tanggal_bayar, sudah_setor, tanggal_setor untuk Bendahara
    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN tanggal_bayar DATETIME DEFAULT NULL AFTER status_pembayaran");
        $conn->exec("UPDATE bookings SET tanggal_bayar = COALESCE(updated_at, created_at) WHERE (status_pembayaran = 'Paid' OR (bukti_bayar IS NOT NULL AND bukti_bayar != '')) AND tanggal_bayar IS NULL");
    } catch(PDOException $e) {}

    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN sudah_setor TINYINT(1) NOT NULL DEFAULT 0 AFTER tanggal_bayar");
    } catch(PDOException $e) {}

    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN tanggal_setor DATETIME DEFAULT NULL AFTER sudah_setor");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom setor Cek Kesehatan ke Dokter
    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN sudah_setor_dokter TINYINT(1) NOT NULL DEFAULT 0 AFTER tanggal_setor");
    } catch(PDOException $e) {}

    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN tanggal_setor_dokter DATETIME DEFAULT NULL AFTER sudah_setor_dokter");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom expired_at untuk fitur perpanjang batas waktu pembayaran
    try {
        $conn->exec("ALTER TABLE bookings ADD COLUMN expired_at DATETIME DEFAULT NULL AFTER tanggal_setor");
    } catch(PDOException $e) {}
    
    // Auto-migration: Tambah kolom wa_token
    try {
        $conn->exec("ALTER TABLE pengaturan_tiket ADD COLUMN wa_token VARCHAR(255) DEFAULT NULL");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom no_wa_admin untuk tujuan konfirmasi WA pembayaran
    try {
        $conn->exec("ALTER TABLE pengaturan_tiket ADD COLUMN no_wa_admin VARCHAR(30) DEFAULT '6285136472921' AFTER wa_token");
        $conn->exec("UPDATE pengaturan_tiket SET no_wa_admin = '6285136472921' WHERE no_wa_admin IS NULL OR no_wa_admin = ''");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom jalur_id_2 pada tabel users agar 1 Admin Jalur bisa memegang 2 jalur
    try {
        $conn->exec("ALTER TABLE users ADD COLUMN jalur_id_2 INT NULL AFTER jalur_id");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom durasi_hari pada jalur_wisata (default terkunci 2 hari)
    try {
        $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN durasi_hari INT NOT NULL DEFAULT 2 AFTER min_pengunjung");
    } catch(PDOException $e) {}

    // Auto-migration: Tambah kolom min_hari_booking pada jalur_wisata (batas H-berapa sebelum naik, default H-1; 0 = bisa Hari H)
    try {
        $conn->exec("ALTER TABLE jalur_wisata ADD COLUMN min_hari_booking INT NOT NULL DEFAULT 1 AFTER durasi_hari");
    } catch(PDOException $e) {}

    // Auto-migration: Pastikan role 'Admin Medis' (Pemeriksaan Kesehatan / Dokter) tersedia di tabel roles
    try {
        $stmtRoleMedis = $conn->query("SELECT COUNT(*) FROM roles WHERE name = 'Admin Medis'");
        if ($stmtRoleMedis && (int)$stmtRoleMedis->fetchColumn() === 0) {
            $conn->exec("INSERT INTO roles (name) VALUES ('Admin Medis')");
        }
    } catch(PDOException $e) {}

    // Auto-migration: Samakan penulisan nama add-on agar tidak pecah menjadi 2 baris karena beda huruf besar/kecil
    try {
        $conn->exec("UPDATE tiket_custom SET nama_tiket = 'pemeriksaan kesehatan' WHERE LOWER(TRIM(nama_tiket)) = 'pemeriksaan kesehatan' AND BINARY nama_tiket != 'pemeriksaan kesehatan'");
        $conn->exec("UPDATE booking_addons SET nama_tiket = 'pemeriksaan kesehatan' WHERE LOWER(TRIM(nama_tiket)) = 'pemeriksaan kesehatan' AND BINARY nama_tiket != 'pemeriksaan kesehatan'");
        $conn->exec("UPDATE tiket_custom SET nama_tiket = 'Tarif PBPJWA' WHERE LOWER(TRIM(nama_tiket)) = 'tarif pbpjwa' AND BINARY nama_tiket != 'Tarif PBPJWA'");
        $conn->exec("UPDATE booking_addons SET nama_tiket = 'Tarif PBPJWA' WHERE LOWER(TRIM(nama_tiket)) = 'tarif pbpjwa' AND BINARY nama_tiket != 'Tarif PBPJWA'");
    } catch(PDOException $e) {}
    
    // Insert default setting if empty
    $stmtCek = $conn->query("SELECT COUNT(*) FROM pengaturan_tiket");
    if ($stmtCek) {
        $cekSetting = $stmtCek->fetchColumn();
        if ($cekSetting == 0) {
            $conn->exec("INSERT INTO pengaturan_tiket (judul_tiket, subjudul_tiket, syarat_ketentuan) VALUES (
                'E-Ticket Pendakian', 
                'Taman Nasional Gunung Ciremai', 
                '1. Bawa sampah Anda turun kembali.\\n2. Wajib lapor di pos pendakian.\\n3. Jaga kelestarian alam.'
            )");
        }
    }
    
    // LAZY EVALUATION: Auto-Expired Pembayaran (Default 1 Jam, atau mengikuti expired_at jika diperpanjang admin)
    $conn->exec("UPDATE bookings SET status_pembayaran = 'Expired' WHERE status_pembayaran = 'Pending' AND (bukti_bayar IS NULL OR bukti_bayar = '') AND ((expired_at IS NOT NULL AND expired_at <= NOW()) OR (expired_at IS NULL AND GREATEST(created_at, updated_at) <= NOW() - INTERVAL 1 HOUR))");

    // Ambil logo dari Pengaturan Tiket untuk Favicon di seluruh halaman
    $default_favicon_svg = "data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 512 512'><path fill='%2310b981' d='M272 96c-78.6 0-145.1 51.5-167.7 122.5c33.6-17 71.5-26.5 111.7-26.5h88c8.8 0 16 7.2 16 16s-7.2 16-16 16H216c-16.6 0-32.7 1.9-48.3 5.4c-25.9 5.9-49.9 16.4-71.4 30.7c0 0 0 0 0 0C38.3 298.8 0 364.9 0 440v16c0 13.3 10.7 24 24 24s24-10.7 24-24v-16c0-48.7 20.7-92.5 53.8-123.2C121.6 392.3 190.3 448 272 448l1 0c132.1-.7 239-130.9 239-291.4c0-42.6-7.5-83.1-21.1-119.6c-2.6-6.9-9.6-11.2-17-10.4C425.9 32 390.7 96 272 96z'/></svg>";
    $favicon_root = $default_favicon_svg;
    $favicon_admin = $default_favicon_svg;
    $stmtFav = $conn->query("SELECT logo_url FROM pengaturan_tiket LIMIT 1");
    if ($stmtFav) {
        $favLogo = $stmtFav->fetchColumn();
        $stmtFav->closeCursor();
        if (!empty($favLogo) && file_exists(__DIR__ . '/' . $favLogo)) {
            $favicon_root = $favLogo;
            $favicon_admin = '../' . $favLogo;
        }
    }
    
} catch(PDOException $e) {
    // Log error secara internal tanpa membocorkan detail database ke pengunjung
    error_log("Koneksi Database Gagal: " . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(503);
    }
    die("Layanan sedang dalam pemeliharaan atau gangguan koneksi database. Silakan coba beberapa saat lagi.");
}

/**
 * Fungsi Global untuk Kirim Notifikasi WhatsApp via API Fonnte
 * Silakan ganti 'TOKEN_FONNTE_ANDA' dengan token asli dari https://md.fonnte.com/
 */
function kirimWA($nohp, $pesan) {
    global $conn;
    $stmt = $conn->query("SELECT wa_token FROM pengaturan_tiket LIMIT 1");
    $token = $stmt ? $stmt->fetchColumn() : null;
    
    if (empty($token)) {
        return false; // Jangan kirim kalau token kosong
    }
    
    $curl = curl_init();
    curl_setopt_array($curl, array(
      CURLOPT_URL => 'https://api.fonnte.com/send',
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_ENCODING => '',
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_TIMEOUT => 0,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_CUSTOMREQUEST => 'POST',
      CURLOPT_POSTFIELDS => array(
        'target' => $nohp,
        'message' => $pesan, 
        'countryCode' => '62', // Default Indonesia
      ),
      CURLOPT_HTTPHEADER => array(
        "Authorization: $token"
      ),
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response;
}

/**
 * Normalisasi nomor WhatsApp ke format internasional (628...) untuk link wa.me
 */
function formatWaNumber($no) {
    $digits = preg_replace('/[^0-9]/', '', (string)$no);
    if ($digits === '') {
        return '6285136472921';
    }
    if (strpos($digits, '0') === 0) {
        $digits = '62' . substr($digits, 1);
    } elseif (strpos($digits, '8') === 0) {
        $digits = '62' . $digits;
    }
    return $digits;
}

/**
 * Normalisasi nama item tiket/add-on agar beda kapitalisasi tidak memecah baris rekap/split.
 */
function normalizeNamaTiket($nama) {
    $clean = trim(preg_replace('/\s+/', ' ', (string)$nama));
    $lower = strtolower($clean);
    if ($lower === 'pemeriksaan kesehatan') {
        return 'pemeriksaan kesehatan';
    }
    if ($lower === 'tarif pbpjwa') {
        return 'Tarif PBPJWA';
    }
    return $clean;
}

/**
 * Deteksi kategori item add-on untuk keperluan splitting setoran:
 * - 'pbpjwa'  : disetor Bendahara ke Admin Jalur
 * - 'dokter'  : Cek Kesehatan, disetor Bendahara ke Dokter
 * - 'lainnya' : PNBP / Asuransi / Lainnya
 */
function getItemSetorCategory($namaTiket) {
    $name = strtolower((string)$namaTiket);
    if (strpos($name, 'pbpjwa') !== false) {
        return 'pbpjwa';
    }
    if (strpos($name, 'kesehatan') !== false || strpos($name, 'dokter') !== false || strpos($name, 'medis') !== false || strpos($name, 'sehat') !== false) {
        return 'dokter';
    }
    return 'lainnya';
}

/**
 * Mengambil daftar ID jalur (1 atau 2 jalur) yang dipegang oleh Admin Jalur / Admin Medis yang sedang login.
 */
function getAdminJalurIds() {
    global $conn;
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], ['Admin Jalur', 'Admin Medis'], true)) {
        return [];
    }
    $ids = [];
    if (!empty($_SESSION['user_id'])) {
        try {
            $stmt = $conn->prepare("SELECT jalur_id, jalur_id_2 FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$_SESSION['user_id']]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($u) {
                if (!empty($u['jalur_id'])) $ids[] = (int)$u['jalur_id'];
                if (!empty($u['jalur_id_2']) && (int)$u['jalur_id_2'] !== (int)$u['jalur_id']) {
                    $ids[] = (int)$u['jalur_id_2'];
                }
                $_SESSION['jalur_ids'] = $ids;
                $_SESSION['jalur_id'] = $ids[0] ?? null;
                return $ids;
            }
        } catch (PDOException $e) {}
    }
    if (!empty($_SESSION['jalur_ids']) && is_array($_SESSION['jalur_ids'])) {
        return array_values(array_unique(array_map('intval', $_SESSION['jalur_ids'])));
    }
    if (!empty($_SESSION['jalur_id'])) {
        return [(int)$_SESSION['jalur_id']];
    }
    return [];
}
?>
