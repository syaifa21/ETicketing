<?php
session_start();
require_once 'config.php';

// Validasi request harus POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die("Akses tidak diizinkan.");
}

// Fungsi pembantu AJAX Response
function responseJson($status, $message, $data = null)
{
    header('Content-Type: application/json');
    echo json_encode(['status' => $status, 'message' => $message, 'data' => $data]);
    exit;
}

// CAPTCHA Validation (reCAPTCHA v3)
$recaptcha_secret = '6Lco0KQtAAAAAJh-XEu5ncVUmOIeOrSODTcA8kgp';
$recaptcha_response = $_POST['g-recaptcha-response'] ?? '';

if (empty($recaptcha_response)) {
    responseJson('error', 'Token keamanan (CAPTCHA) tidak ditemukan.');
}

$verify_url = 'https://www.google.com/recaptcha/api/siteverify';
$verify_data = [
    'secret' => $recaptcha_secret,
    'response' => $recaptcha_response
];

$ch = curl_init($verify_url);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($verify_data));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Mencegah error SSL di XAMPP lokal
$verify_result = curl_exec($ch);
$curl_error = curl_error($ch);
curl_close($ch);

if ($verify_result === false) {
    responseJson('error', 'Gagal terhubung ke server reCAPTCHA: ' . $curl_error);
}

$captcha_success = json_decode($verify_result);

if (!$captcha_success || !$captcha_success->success || !isset($captcha_success->score) || $captcha_success->score < 0.5) {
    responseJson('error', 'Validasi keamanan (Anti-Bot) gagal. Anda terdeteksi sebagai robot. Silakan coba lagi.');
}

$jalur_id = $_POST['jalur_id'] ?? null;
$tanggal_masuk = $_POST['tanggal_masuk'] ?? null;
$tanggal_keluar = $_POST['tanggal_keluar'] ?? null;
$pesertaArr = $_POST['peserta'] ?? [];

$dMasuk = DateTime::createFromFormat('Y-m-d', $tanggal_masuk);
$dKeluar = DateTime::createFromFormat('Y-m-d', $tanggal_keluar);

if (!$dMasuk || $dMasuk->format('Y-m-d') !== $tanggal_masuk || !$dKeluar || $dKeluar->format('Y-m-d') !== $tanggal_keluar) {
    responseJson('error', 'Format tanggal tidak valid. Harus format YYYY-MM-DD tanpa manipulasi.');
}

$dMasuk->setTime(0, 0, 0);
$dKeluar->setTime(0, 0, 0);

if ($dKeluar < $dMasuk) {
    responseJson('error', 'Tanggal turun tidak boleh mendahului tanggal naik.');
}

$today = new DateTime('today');
if ($dMasuk < $today) {
    responseJson('error', 'Tanggal naik tidak boleh sebelum hari ini.');
}

$max_date = (clone $today)->modify('+3 months');
if ($dMasuk > $max_date) {
    responseJson('error', 'Pendaftaran maksimal hanya untuk 3 bulan ke depan.');
}

// Validasi Jumlah Rombongan Maksimal
$jumlah_peserta = count($pesertaArr);
if ($jumlah_peserta < 1 || $jumlah_peserta > 30) {
    responseJson('error', 'Jumlah peserta tidak valid (Max 30 orang).');
}

// Auto Migration untuk kolom no_whatsapp
try {
    $conn->exec("ALTER TABLE peserta ADD COLUMN no_whatsapp VARCHAR(20) DEFAULT NULL AFTER is_ketua");
} catch (PDOException $e) {
}

try {
    // 1. Memulai Transaksi Database (Crucial for Pessimistic Locking)
    $conn->beginTransaction();

    // 2. Validasi NIK (Format, Blacklist & Double Booking)
    $semua_nik = [];
    foreach ($pesertaArr as &$p) {
        // Sanitasi NIK untuk mencegah bypass spasi atau karakter spesial pada sistem double booking
        if (!empty($p['no_identitas'])) {
            $p['no_identitas'] = preg_replace('/[^a-zA-Z0-9]/', '', $p['no_identitas']);
        }

        if (isset($p['jenis_identitas']) && $p['jenis_identitas'] === 'KTP') {
            if (empty($p['no_identitas']) || !preg_match('/^\d{16}$/', $p['no_identitas'])) {
                throw new Exception("Pendaftaran ditolak! NIK (KTP) atas nama " . htmlspecialchars($p['nama_lengkap'] ?? 'Peserta') . " harus terdiri dari tepat 16 digit angka.");
            }
        }
        if (!empty($p['no_identitas'])) {
            $semua_nik[] = $p['no_identitas'];
        }
    }
    unset($p);

    // Cek Duplikat Identitas dalam 1 Rombongan
    if (count($semua_nik) !== count(array_unique($semua_nik))) {
        throw new Exception("Pendaftaran ditolak! Terdapat Nomor Identitas yang sama dalam satu rombongan. Setiap peserta harus memiliki identitas yang berbeda.");
    }

    if (!empty($semua_nik)) {
        $inQuery = implode(',', array_fill(0, count($semua_nik), '?'));

        // A. Cek Blacklist
        $stmtBlacklist = $conn->prepare("SELECT nik, alasan FROM blacklist_nik WHERE nik IN ($inQuery)");
        $stmtBlacklist->execute($semua_nik);
        $blacklisted = $stmtBlacklist->fetchAll();

        if (count($blacklisted) > 0) {
            $err_msg = "Pendaftaran ditolak! NIK berikut masuk dalam daftar Blacklist:\n";
            foreach ($blacklisted as $b) {
                $err_msg .= "- " . $b['nik'] . " (Alasan: " . $b['alasan'] . ")\n";
            }
            throw new Exception($err_msg);
        }

        // B. Cek Double Booking (NIK yang sama mendaftar di tanggal yang bentrok)
        $stmtDouble = $conn->prepare("
            SELECT p.no_identitas, p.nama_lengkap, b.kode_booking 
            FROM peserta p
            JOIN bookings b ON p.booking_id = b.id
            WHERE p.no_identitas IN ($inQuery)
            AND b.status_pembayaran != 'Expired'
            AND (
                (? <= b.tanggal_keluar AND ? >= b.tanggal_masuk)
            )
        ");
        $paramsDouble = array_merge($semua_nik, [$tanggal_masuk, $tanggal_keluar]);
        $stmtDouble->execute($paramsDouble);
        $double_bookings = $stmtDouble->fetchAll();

        if (count($double_bookings) > 0) {
            $err_msg = "Pendaftaran ditolak! Ditemukan peserta yang sudah terdaftar aktif pada rentang tanggal tersebut:\n";
            $seen = [];
            foreach ($double_bookings as $db) {
                if (!in_array($db['no_identitas'], $seen)) {
                    $err_msg .= "- " . $db['nama_lengkap'] . " (KTP: " . $db['no_identitas'] . ") di tiket " . $db['kode_booking'] . "\n";
                    $seen[] = $db['no_identitas'];
                }
            }
            throw new Exception($err_msg);
        }
    }

    // 4. Validasi Kuota, Batas H-Booking, Durasi, dan Minimal Pengunjung (Gunakan Pessimistic Locking FOR UPDATE)
    $stmtJalur = $conn->prepare("SELECT kuota_harian, harga_wni, harga_wni_weekend, harga_wna, harga_wna_weekend, min_pengunjung, durasi_hari, min_hari_booking, status FROM jalur_wisata WHERE id = ? FOR UPDATE");
    $stmtJalur->execute([$jalur_id]);
    $jalur = $stmtJalur->fetch();

    if (!$jalur) {
        throw new Exception("Jalur pendakian tidak ditemukan.");
    }

    // Validasi batas H-berapa booking sesuai pengaturan per jalur
    $min_hari_booking = max(0, (int) ($jalur['min_hari_booking'] ?? 1));
    $intervalMasuk = $today->diff($dMasuk);
    if ($intervalMasuk->invert == 1 || $intervalMasuk->days < $min_hari_booking) {
        if ($min_hari_booking === 0) {
            throw new Exception("Tanggal naik tidak boleh sebelum hari ini.");
        }
        throw new Exception("Pendaftaran untuk jalur ini maksimal dilakukan H-{$min_hari_booking} (minimal {$min_hari_booking} hari sebelum tanggal naik).");
    }

    $min_pengunjung = $jalur['min_pengunjung'] ?? 4;
    $durasi_jalur = max(1, (int) ($jalur['durasi_hari'] ?? 2));
    $durasi = (int) $dMasuk->diff($dKeluar)->days + 1;
    if ($durasi !== $durasi_jalur) {
        throw new Exception("Durasi booking untuk jalur ini terkunci tepat $durasi_jalur hari.");
    }

    // Validasi jumlah rombongan
    if (count($pesertaArr) < $min_pengunjung || count($pesertaArr) > 30) {
        throw new Exception("Jumlah anggota rombongan untuk jalur ini harus antara $min_pengunjung hingga 30 orang.");
    }

    if (!$jalur['status']) {
        throw new Exception("Jalur pendakian ini sedang ditutup.");
    }

    // 3. PESSIMISTIC LOCKING: Cek Kuota di Hari yang Sama
    // Kita gunakan FOR UPDATE untuk me-lock row pada transaksi terkait agar tidak ada race condition
    $stmtQuota = $conn->prepare("
        SELECT COALESCE(SUM(1), 0) as total_booked 
        FROM peserta p 
        JOIN bookings b ON p.booking_id = b.id 
        WHERE b.jalur_id = ? 
          AND b.tanggal_masuk = ? 
          AND b.status_pembayaran IN ('Pending', 'Paid', 'Approved', 'Selesai')
        FOR UPDATE
    ");
    $stmtQuota->execute([$jalur_id, $tanggal_masuk]);
    $booked = $stmtQuota->fetch();
    $total_booked = (int) $booked['total_booked'];

    // Validasi Sisa Kuota
    if (($total_booked + $jumlah_peserta) > $jalur['kuota_harian']) {
        throw new Exception("Maaf, kuota harian (" . $jalur['kuota_harian'] . ") untuk jalur ini pada tanggal tersebut tidak mencukupi. Sisa kuota saat ini: " . ($jalur['kuota_harian'] - $total_booked));
    }

    // 4. Generate Kode Booking Unik (Secure CSPRNG)
    $random_string = strtoupper(bin2hex(random_bytes(3))); // 6 karakter hex acak
    $kode_booking = "TNGC-" . $random_string . rand(10, 99);
    $total_pembayaran = 0;

    // 5. Insert Data Master Booking Terlebih Dahulu (Status: Pending)
    $stmtBooking = $conn->prepare("
        INSERT INTO bookings (kode_booking, jalur_id, tanggal_masuk, tanggal_keluar, status_pembayaran, status_kunjungan)
        VALUES (?, ?, ?, ?, 'Pending', 'Booking')
    ");
    $stmtBooking->execute([$kode_booking, $jalur_id, $tanggal_masuk, $tanggal_keluar]);
    $booking_id = $conn->lastInsertId(); // ID booking yang baru saja terbuat

    // 6. Siapkan Query Insert Peserta
    $stmtPeserta = $conn->prepare("
        INSERT INTO peserta (booking_id, jenis_identitas, no_identitas, nama_lengkap, tanggal_lahir, jenis_kelamin, alamat_asal, kewarganegaraan, is_ketua, no_whatsapp)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $uploads_dir = 'uploads/surat_izin/';
    $uploads_bukti_dir = 'uploads/bukti_bayar/';

    // Proses upload Bukti Pembayaran dipindah ke status.php
    $bukti_bayar_path = null;

    // Ambil daftar hari libur untuk kalkulasi
    $stmtLibur = $conn->query("SELECT tanggal FROM hari_libur");
    $liburArray = $stmtLibur->fetchAll(PDO::FETCH_COLUMN);

    // Hitung jumlah hari weekday dan weekend
    $start = new DateTime($tanggal_masuk);
    $end = new DateTime($tanggal_keluar);
    $weekdayCount = 0;
    $weekendCount = 0;

    // Hitung per hari kunjungan secara inklusif (termasuk hari keberangkatan dan kepulangan)
    $current = clone $start;
    while ($current <= $end) {
        $dateStr = $current->format('Y-m-d');
        $dayOfWeek = (int) $current->format('w'); // 0=Sunday, 6=Saturday

        if ($dayOfWeek === 0 || $dayOfWeek === 6 || in_array($dateStr, $liburArray)) {
            $weekendCount++;
        } else {
            $weekdayCount++;
        }
        $current->modify('+1 day');
    }

    // 7. Loop Data Peserta & Hitung Harga
    foreach ($pesertaArr as $index => $p) {
        $isWna = ($p['kewarganegaraan'] === 'WNA');
        $no_whatsapp = isset($p['no_whatsapp']) ? $p['no_whatsapp'] : null;

        $hargaWeekday = $isWna ? $jalur['harga_wna'] : $jalur['harga_wni'];
        $hargaWeekend = $isWna ? $jalur['harga_wna_weekend'] : $jalur['harga_wni_weekend'];

        // Kalkulasi Total Pembayaran Tiket Masuk: (Harga Weekday * jml hari) + (Harga Weekend * jml hari)
        // Asuransi kini menjadi Tiket Tambahan (tiket_custom)
        $total_pembayaran += ($hargaWeekday * $weekdayCount) + ($hargaWeekend * $weekendCount);

        // Simpan Data Peserta dengan Sanitasi XSS
        $stmtPeserta->execute([
            $booking_id,
            htmlspecialchars(strip_tags($p['jenis_identitas'])),
            htmlspecialchars(strip_tags($p['no_identitas'])),
            htmlspecialchars(strip_tags($p['nama_lengkap'])),
            htmlspecialchars(strip_tags($p['tanggal_lahir'])),
            htmlspecialchars(strip_tags($p['jenis_kelamin'])),
            htmlspecialchars(strip_tags($p['alamat_asal'])),
            htmlspecialchars(strip_tags($p['kewarganegaraan'])),
            $p['is_ketua'],
            $no_whatsapp ? htmlspecialchars(strip_tags($no_whatsapp)) : null
        ]);
    }

    // 7.5 Proses Layanan Tambahan (Add-ons)
    $addonsArr = $_POST['addons'] ?? [];

    // Paksa tiket wajib (PNBP Hiking, Asuransi, dll) walau tidak dikirim oleh klien
    $postedIds = [];
    foreach ($addonsArr as $a) {
        if (!empty($a['id']))
            $postedIds[] = (int) $a['id'];
    }
    $stmtWajib = $conn->prepare("SELECT id FROM tiket_custom WHERE jalur_id = ? AND is_wajib = 1");
    $stmtWajib->execute([$jalur_id]);
    foreach ($stmtWajib->fetchAll(PDO::FETCH_COLUMN) as $wid) {
        if (!in_array((int) $wid, $postedIds)) {
            $addonsArr[] = ['id' => $wid, 'checked' => 1, 'qty' => 1];
        }
    }

    if (!empty($addonsArr)) {
        $stmtAddonInsert = $conn->prepare("INSERT INTO booking_addons (booking_id, nama_tiket, harga_satuan, qty, subtotal) VALUES (?, ?, ?, ?, ?)");
        $stmtTiket = $conn->prepare("SELECT nama_tiket, harga_weekday, harga_weekend, tipe_satuan, is_wajib FROM tiket_custom WHERE id = ? AND jalur_id = ?");

        foreach ($addonsArr as $addon) {
            $addon_id = $addon['id'] ?? null;
            if (!$addon_id)
                continue;

            // Ambil data asli dari DB untuk keamanan harga
            $stmtTiket->execute([$addon_id, $jalur_id]);
            $tiketDb = $stmtTiket->fetch();

            if ($tiketDb) {
                $qty = 0;
                if ($tiketDb['tipe_satuan'] === 'Per Orang') {
                    if (!empty($addon['checked']) || $tiketDb['is_wajib']) {
                        $qty = count($pesertaArr);
                    }
                } else {
                    $qty = (int) ($addon['qty'] ?? 0);
                    if ($tiketDb['is_wajib'] && $qty < 1)
                        $qty = 1;
                }

                if ($qty > 0) {
                    // Tiket add-on dihitung sekali beli (tidak dikali jumlah hari)
                    $isWeekendEntry = in_array(date('w', strtotime($tanggal_masuk)), [0, 6]) || in_array($tanggal_masuk, $liburArray);
                    $finalHarga = $isWeekendEntry ? ($tiketDb['harga_weekend'] > 0 ? $tiketDb['harga_weekend'] : $tiketDb['harga_weekday']) : $tiketDb['harga_weekday'];
                    $addonSubtotal = $qty * $finalHarga;

                    $hargaSatuanInfo = $finalHarga;

                    $stmtAddonInsert->execute([
                        $booking_id,
                        $tiketDb['nama_tiket'],
                        $hargaSatuanInfo,
                        $qty,
                        $addonSubtotal
                    ]);

                    $total_pembayaran += $addonSubtotal;
                }
            }
        }
    }

    // 8. Update Grand Total Pembayaran & Bukti Bayar di tabel Booking
    $stmtUpdateTotal = $conn->prepare("UPDATE bookings SET total_pembayaran = ?, bukti_bayar = ? WHERE id = ?");
    $stmtUpdateTotal->execute([$total_pembayaran, $bukti_bayar_path, $booking_id]);

    // 9. Commit Transaksi (Simpan semua perubahan ke DB)
    $conn->commit();

    // Selesai, berikan URL tujuan
    $_SESSION['success'] = "Pendaftaran Berhasil! Kode Booking Anda: $kode_booking";
    responseJson('success', 'Pendaftaran berhasil.', ['redirect' => "status.php?kode=$kode_booking"]);

} catch (Exception $e) {
    // Jika ada yang error / kuota habis, batalkan seluruh transaksi (Rollback)
    $conn->rollBack();
    responseJson('error', $e->getMessage());
}
?>