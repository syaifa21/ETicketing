<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header("Location: login.php");
    exit;
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$myJalurIds = $isAdminJalur ? getAdminJalurIds() : [];
$canValidate = ($_SESSION['role'] === 'Super Admin' || $_SESSION['role'] === 'Bendahara');

// Helper untuk mempertahankan filter URL saat redirect
$redirectBack = "bookings.php";
if (!empty($_POST['return_query'])) {
    $redirectBack .= "?" . ltrim($_POST['return_query'], '?');
}

// Proses Toggle Ceklis Sudah Setor via AJAX - Khusus Super Admin / Bendahara
if (isset($_POST['toggle_setor']) && $canValidate) {
    header('Content-Type: application/json');
    $id = (int)($_POST['booking_id'] ?? 0);
    $status_setor = (!empty($_POST['sudah_setor']) && $_POST['sudah_setor'] == '1') ? 1 : 0;

    $stmtCek = $conn->prepare("SELECT status_pembayaran FROM bookings WHERE id = ?");
    $stmtCek->execute([$id]);
    $statusBayar = $stmtCek->fetchColumn();

    if ($statusBayar !== 'Paid') {
        echo json_encode(['status' => 'error', 'message' => 'Hanya pembayaran yang sudah Paid yang dapat diceklis Sudah Setor.']);
        exit;
    }

    $stmt = $conn->prepare("UPDATE bookings SET sudah_setor = ?, tanggal_setor = ? WHERE id = ?");
    $tglSetorNow = $status_setor ? date('Y-m-d H:i:s') : null;
    if ($stmt->execute([$status_setor, $tglSetorNow, $id])) {
        echo json_encode([
            'status' => 'success',
            'sudah_setor' => $status_setor,
            'tanggal_setor' => $tglSetorNow ? date('d M Y H:i', strtotime($tglSetorNow)) : ''
        ]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan status setor.']);
    }
    exit;
}

// Proses Tandai Sudah Setor Massal - Khusus Super Admin / Bendahara
if (isset($_POST['bulk_setor']) && $canValidate) {
    $ids = isset($_POST['booking_ids']) && is_array($_POST['booking_ids']) ? array_map('intval', $_POST['booking_ids']) : [];
    $ids = array_filter($ids, fn($v) => $v > 0);
    if (!empty($ids)) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("UPDATE bookings SET sudah_setor = 1, tanggal_setor = COALESCE(tanggal_setor, NOW()) WHERE id IN ($placeholders) AND status_pembayaran = 'Paid'");
        $stmt->execute(array_values($ids));
        $_SESSION['success'] = $stmt->rowCount() . " data pembayaran berhasil ditandai Sudah Setor!";
    } else {
        $_SESSION['error'] = "Pilih minimal satu data pembayaran (Paid) terlebih dahulu.";
    }
    header("Location: $redirectBack");
    exit;
}

// Helper untuk membuat isi pesan WA konfirmasi pembayaran berhasil
function buildPesanKonfirmasiBayar($namaKetua, $kodeBooking) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
    $base_url = $protocol . $_SERVER['HTTP_HOST'] . str_replace("/admin/bookings.php", "", $_SERVER['PHP_SELF']);
    $pesan = "Halo " . $namaKetua . ",\n\n";
    $pesan .= "Pembayaran tiket pendakian TNGC dengan Kode Booking *" . $kodeBooking . "* telah BERHASIL dikonfirmasi.\n\n";
    $pesan .= "Silakan cek dan *Download E-Ticket* PDF Anda melalui tautan berikut:\n";
    $pesan .= $base_url . "/status.php?kode=" . $kodeBooking . "\n\n";
    $pesan .= "Simpan E-Ticket tersebut dan tunjukkan kepada petugas di basecamp.\nTerima Kasih dan Hati-hati di jalan!\n\n~ Admin TNGC";
    return $pesan;
}

// Proses Kirim Ulang Notifikasi WA Pembayaran Berhasil Dikonfirmasi - Khusus Super Admin / Bendahara
if (isset($_POST['resend_notif']) && $canValidate) {
    $id = (int)($_POST['booking_id'] ?? 0);
    $stmtBk = $conn->prepare("SELECT id, kode_booking, status_pembayaran FROM bookings WHERE id = ?");
    $stmtBk->execute([$id]);
    $bk = $stmtBk->fetch();

    if (!$bk) {
        $_SESSION['error'] = "Data booking tidak ditemukan.";
    } elseif ($bk['status_pembayaran'] !== 'Paid') {
        $_SESSION['error'] = "Notifikasi konfirmasi hanya dapat dikirim untuk pembayaran yang sudah berstatus Paid.";
    } else {
        // Ambil data ketua / peserta yang memiliki nomor WA
        $stmtWa = $conn->prepare("SELECT nama_lengkap, no_whatsapp FROM peserta WHERE booking_id = ? ORDER BY is_ketua DESC, id ASC");
        $stmtWa->execute([$id]);
        $pesertaRows = $stmtWa->fetchAll();

        $namaTarget = '-';
        $noWaTarget = '';
        foreach ($pesertaRows as $pr) {
            if ($namaTarget === '-') $namaTarget = $pr['nama_lengkap'];
            if (!empty($pr['no_whatsapp'])) {
                $namaTarget = $pr['nama_lengkap'];
                $noWaTarget = trim((string)$pr['no_whatsapp']);
                break;
            }
        }

        if ($noWaTarget === '') {
            $_SESSION['error'] = "Nomor WhatsApp ketua/peserta untuk booking {$bk['kode_booking']} tidak tersedia.";
        } else {
            $pesan = buildPesanKonfirmasiBayar($namaTarget, $bk['kode_booking']);
            $waDirectUrl = "https://wa.me/" . formatWaNumber($noWaTarget) . "?text=" . rawurlencode($pesan);

            // Cek apakah token Fonnte tersedia
            $stmtTok = $conn->query("SELECT wa_token FROM pengaturan_tiket LIMIT 1");
            $waToken = $stmtTok ? trim((string)$stmtTok->fetchColumn()) : '';

            if ($waToken !== '') {
                $res = kirimWA($noWaTarget, $pesan);
                $decoded = is_string($res) ? json_decode($res, true) : null;
                if (is_array($decoded) && !empty($decoded['status'])) {
                    $_SESSION['success'] = "Notifikasi WA konfirmasi pembayaran berhasil dikirim ulang ke {$namaTarget} ({$noWaTarget})!";
                } else {
                    $reason = (is_array($decoded) && !empty($decoded['reason'])) ? $decoded['reason'] : 'Gagal mengirim via API Fonnte.';
                    $_SESSION['wa_fallback_url'] = $waDirectUrl;
                    $_SESSION['wa_fallback_msg'] = "Pengiriman via API WA gagal ({$reason}). Anda dapat mengirim langsung via WhatsApp Web/App.";
                }
            } else {
                // Token Fonnte belum diisi -> arahkan via WhatsApp langsung (wa.me)
                $_SESSION['wa_fallback_url'] = $waDirectUrl;
                $_SESSION['wa_fallback_msg'] = "Token API Fonnte belum diatur. Klik tombol di bawah untuk mengirim pesan konfirmasi langsung ke WhatsApp {$namaTarget} ({$noWaTarget}).";
            }
        }
    }
    header("Location: $redirectBack");
    exit;
}

// Helper untuk membuat isi pesan WA pengingat pembayaran (belum upload bukti bayar)
function buildPesanTagihanBayar($namaKetua, $bk) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
    $base_url = $protocol . $_SERVER['HTTP_HOST'] . str_replace("/admin/bookings.php", "", $_SERVER['PHP_SELF']);
    $expTs = !empty($bk['expired_at'])
        ? strtotime($bk['expired_at'])
        : max(strtotime($bk['created_at']), strtotime($bk['updated_at'])) + 3600;
    $batasWaktu = date('d/m/Y H:i', $expTs) . ' WIB';

    $pesan = "Halo " . $namaKetua . ",\n\n";
    $pesan .= "Pengingat pembayaran tiket pendakian Taman Nasional Gunung Ciremai (TNGC):\n\n";
    $pesan .= "*Kode Booking:* " . $bk['kode_booking'] . "\n";
    $pesan .= "*Jalur:* " . ($bk['nama_jalur'] ?? '-') . "\n";
    $pesan .= "*Tanggal Naik:* " . date('d/m/Y', strtotime($bk['tanggal_masuk'])) . "\n";
    $pesan .= "*Total Tagihan:* Rp " . number_format((float)$bk['total_pembayaran'], 0, ',', '.') . "\n";
    $pesan .= "*Batas Waktu:* " . $batasWaktu . "\n\n";
    $pesan .= "Silakan melakukan transfer ke:\n";
    $pesan .= "*Bank BSI: 7771471239*\n";
    $pesan .= "a.n. RPL147 PS UTK DFTR PENDAKIAN\n\n";
    $pesan .= "Setelah transfer, segera unggah bukti pembayaran melalui tautan berikut agar kuota tidak hangus:\n";
    $pesan .= $base_url . "/status.php?kode=" . $bk['kode_booking'] . "\n\n";
    $pesan .= "Terima kasih!\n~ Admin TNGC";
    return $pesan;
}

// Proses Kirim Notifikasi WA Pengingat Pembayaran (Belum Upload Bukti) - Khusus Super Admin / Bendahara
if (isset($_POST['send_payment_reminder']) && $canValidate) {
    $id = (int)($_POST['booking_id'] ?? 0);
    $stmtBk = $conn->prepare("
        SELECT b.id, b.kode_booking, b.status_pembayaran, b.bukti_bayar, b.tanggal_masuk, b.total_pembayaran, b.expired_at, b.created_at, b.updated_at, j.nama_jalur
        FROM bookings b
        LEFT JOIN jalur_wisata j ON b.jalur_id = j.id
        WHERE b.id = ?
    ");
    $stmtBk->execute([$id]);
    $bk = $stmtBk->fetch();

    if (!$bk) {
        $_SESSION['error'] = "Data booking tidak ditemukan.";
    } elseif ($bk['status_pembayaran'] !== 'Pending' || !empty($bk['bukti_bayar'])) {
        $_SESSION['error'] = "Notifikasi pengingat bayar hanya untuk booking berstatus Pending yang belum mengunggah bukti pembayaran.";
    } else {
        $stmtWa = $conn->prepare("SELECT nama_lengkap, no_whatsapp FROM peserta WHERE booking_id = ? ORDER BY is_ketua DESC, id ASC");
        $stmtWa->execute([$id]);
        $pesertaRows = $stmtWa->fetchAll();

        $namaTarget = '-';
        $noWaTarget = '';
        foreach ($pesertaRows as $pr) {
            if ($namaTarget === '-') $namaTarget = $pr['nama_lengkap'];
            if (!empty($pr['no_whatsapp'])) {
                $namaTarget = $pr['nama_lengkap'];
                $noWaTarget = trim((string)$pr['no_whatsapp']);
                break;
            }
        }

        if ($noWaTarget === '') {
            $_SESSION['error'] = "Nomor WhatsApp ketua/peserta untuk booking {$bk['kode_booking']} tidak tersedia.";
        } else {
            $pesan = buildPesanTagihanBayar($namaTarget, $bk);
            $waDirectUrl = "https://wa.me/" . formatWaNumber($noWaTarget) . "?text=" . rawurlencode($pesan);

            $stmtTok = $conn->query("SELECT wa_token FROM pengaturan_tiket LIMIT 1");
            $waToken = $stmtTok ? trim((string)$stmtTok->fetchColumn()) : '';

            if ($waToken !== '') {
                $res = kirimWA($noWaTarget, $pesan);
                $decoded = is_string($res) ? json_decode($res, true) : null;
                if (is_array($decoded) && !empty($decoded['status'])) {
                    $_SESSION['success'] = "Notifikasi pengingat pembayaran berhasil dikirim via WA ke {$namaTarget} ({$noWaTarget})!";
                } else {
                    $reason = (is_array($decoded) && !empty($decoded['reason'])) ? $decoded['reason'] : 'Gagal mengirim via API Fonnte.';
                    $_SESSION['wa_fallback_url'] = $waDirectUrl;
                    $_SESSION['wa_fallback_msg'] = "Pengiriman via API WA gagal ({$reason}). Klik tombol di bawah untuk mengirim pengingat bayar langsung via WhatsApp.";
                }
            } else {
                $_SESSION['wa_fallback_url'] = $waDirectUrl;
                $_SESSION['wa_fallback_msg'] = "Token API Fonnte belum diatur. Klik tombol di bawah untuk mengirim pengingat pembayaran langsung ke WhatsApp {$namaTarget} ({$noWaTarget}).";
            }
        }
    }
    header("Location: $redirectBack");
    exit;
}

// Proses ACC Pembayaran (Update Status menjadi Paid) - Khusus Super Admin / Bendahara
if (isset($_POST['acc_booking']) && $canValidate) {
    $id = $_POST['booking_id'];
    $stmt = $conn->prepare("UPDATE bookings SET status_pembayaran = 'Paid', tanggal_bayar = COALESCE(tanggal_bayar, NOW()) WHERE id = ?");
    
    if ($stmt->execute([$id])) {
        // Ambil nomor WA ketua rombongan
        $stmt_wa = $conn->prepare("SELECT b.kode_booking, p.no_whatsapp, p.nama_lengkap FROM bookings b JOIN peserta p ON b.id = p.booking_id WHERE b.id = ? AND p.is_ketua = 1");
        $stmt_wa->execute([$id]);
        $ketua = $stmt_wa->fetch();
        
        if ($ketua && !empty($ketua['no_whatsapp'])) {
            $pesan = buildPesanKonfirmasiBayar($ketua['nama_lengkap'], $ketua['kode_booking']);
            kirimWA($ketua['no_whatsapp'], $pesan);
        }

        $_SESSION['success'] = "Pembayaran berhasil disetujui! Notifikasi WhatsApp (jika token valid) telah dikirim.";
    } else {
        $_SESSION['error'] = "Gagal menyetujui pembayaran.";
    }
    header("Location: $redirectBack");
    exit;
}

// Proses Tolak Bukti Pembayaran
if (isset($_POST['reject_booking']) && $canValidate) {
    $id = $_POST['booking_id'];
    $alasan = $_POST['alasan_penolakan'];
    
    // Hapus file fisik bukti bayar lama jika ada
    $stmtB = $conn->prepare("SELECT bukti_bayar FROM bookings WHERE id = ?");
    $stmtB->execute([$id]);
    $oldBukti = $stmtB->fetchColumn();
    if ($oldBukti && file_exists('../' . $oldBukti)) {
        unlink('../' . $oldBukti);
    }

    $stmt = $conn->prepare("UPDATE bookings SET bukti_bayar = NULL, tanggal_bayar = NULL, expired_at = NULL, alasan_penolakan = ?, updated_at = NOW() WHERE id = ?");
    
    if ($stmt->execute([$alasan, $id])) {
        $_SESSION['success'] = "Bukti pembayaran ditolak. Pendaki dapat mengupload ulang.";
    } else {
        $_SESSION['error'] = "Gagal menolak pembayaran.";
    }
    header("Location: $redirectBack");
    exit;
}

// Proses Perpanjang Batas Waktu Expire (Re-aktivasi Expired / Tambah Waktu Pending) - Khusus Super Admin / Bendahara
if (isset($_POST['extend_expire']) && $canValidate) {
    $id = (int)($_POST['booking_id'] ?? 0);
    $hours = (int)($_POST['extend_hours'] ?? 3);
    $allowedHours = [1, 3, 6, 12, 24];
    if (!in_array($hours, $allowedHours, true)) {
        $hours = 3;
    }

    $stmtCek = $conn->prepare("SELECT id, kode_booking, status_pembayaran, bukti_bayar, expired_at, created_at, updated_at FROM bookings WHERE id = ?");
    $stmtCek->execute([$id]);
    $bkExp = $stmtCek->fetch();

    if (!$bkExp) {
        $_SESSION['error'] = "Data booking tidak ditemukan.";
    } elseif ($bkExp['status_pembayaran'] === 'Paid') {
        $_SESSION['error'] = "Booking {$bkExp['kode_booking']} sudah berstatus Paid (Lunas).";
    } else {
        // Hitung waktu expire baru (jika sudah lewat/Expired mulai dari sekarang, jika masih aktif ditambah dari sisa waktu)
        $nowTs = time();
        $baseTs = $nowTs;
        if ($bkExp['status_pembayaran'] === 'Pending') {
            $currentExpTs = !empty($bkExp['expired_at'])
                ? strtotime($bkExp['expired_at'])
                : max(strtotime($bkExp['created_at']), strtotime($bkExp['updated_at'])) + 3600;
            if ($currentExpTs > $nowTs) {
                $baseTs = $currentExpTs;
            }
        }
        $newExpiredAt = date('Y-m-d H:i:s', $baseTs + ($hours * 3600));

        $stmtExt = $conn->prepare("UPDATE bookings SET status_pembayaran = 'Pending', expired_at = ?, updated_at = NOW() WHERE id = ?");
        if ($stmtExt->execute([$newExpiredAt, $id])) {
            $formattedExp = date('d M Y H:i', strtotime($newExpiredAt));
            $_SESSION['success'] = "Batas waktu pembayaran booking {$bkExp['kode_booking']} berhasil diperpanjang +{$hours} jam (aktif sampai {$formattedExp}). Pendaki kini dapat mengunggah bukti transfer.";
        } else {
            $_SESSION['error'] = "Gagal memperpanjang batas waktu pembayaran.";
        }
    }
    header("Location: $redirectBack");
    exit;
}

// Proses Hapus Booking Expired
if (isset($_POST['delete_booking'])) {
    $id = (int)$_POST['booking_id'];
    
    // Pastikan hanya yang statusnya Expired yang bisa dihapus (dan sesuai jalur jika Admin Jalur)
    $stmtCek = $conn->prepare("SELECT status_pembayaran, bukti_bayar, jalur_id FROM bookings WHERE id = ?");
    $stmtCek->execute([$id]);
    $bData = $stmtCek->fetch();

    if ($bData && $isAdminJalur && !in_array((int)$bData['jalur_id'], $myJalurIds, true)) {
        $_SESSION['error'] = "Akses ditolak! Anda hanya dapat menghapus data pada jalur Anda sendiri.";
    } elseif ($bData && $bData['status_pembayaran'] === 'Expired') {
        if (!empty($bData['bukti_bayar']) && file_exists('../' . $bData['bukti_bayar'])) {
            unlink('../' . $bData['bukti_bayar']);
        }
        $conn->prepare("DELETE FROM peserta WHERE booking_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM booking_addons WHERE booking_id = ?")->execute([$id]);
        $conn->prepare("DELETE FROM bookings WHERE id = ?")->execute([$id]);
        
        $_SESSION['success'] = "Data pendaftaran yang expired berhasil dihapus!";
    } else {
        $_SESSION['error'] = "Gagal menghapus! Hanya pendaftaran yang Expired yang dapat dihapus.";
    }
    header("Location: $redirectBack");
    exit;
}

// Ambil daftar jalur untuk dropdown filter
$jalurOptions = $conn->query("SELECT id, nama_jalur FROM jalur_wisata ORDER BY nama_jalur ASC")->fetchAll();
if ($isAdminJalur) {
    $jalurOptions = array_values(array_filter($jalurOptions, fn($j) => in_array((int)$j['id'], $myJalurIds, true)));
}

// Filter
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
$currentQueryString = $_SERVER['QUERY_STRING'] ?? '';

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

// Ambil semua data booking
$orderBy = (!empty($pay_start_date) || !empty($pay_end_date))
    ? "ORDER BY b.tanggal_bayar DESC, b.id DESC"
    : "ORDER BY b.created_at DESC";

$stmt = $conn->prepare("
    SELECT b.*, j.nama_jalur, 
           (SELECT COUNT(*) FROM peserta WHERE booking_id = b.id) as jumlah_peserta
    FROM bookings b
    LEFT JOIN jalur_wisata j ON b.jalur_id = j.id
    $whereClause
    $orderBy
");
$stmt->execute($params);
$bookings = $stmt->fetchAll();

// Ambil rincian add-ons secara batch untuk seluruh booking yang tampil
$bookingAddonsMap = [];
$kolomAddons = [];
if (!empty($bookings)) {
    $bookingIds = array_map(fn($bk) => (int)$bk['id'], $bookings);
    $inIds = implode(',', array_fill(0, count($bookingIds), '?'));
    $stmtBatchAddons = $conn->prepare("SELECT booking_id, nama_tiket, qty, subtotal FROM booking_addons WHERE booking_id IN ($inIds) ORDER BY id ASC");
    $stmtBatchAddons->execute($bookingIds);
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

// Lengkapi tiap booking dengan nominal Tiket Masuk & peta item untuk splitting
foreach ($bookings as &$bk) {
    $bid = (int)$bk['id'];
    $addonsRow = $bookingAddonsMap[$bid] ?? [];
    $sumAddons = 0.0;
    foreach ($addonsRow as $adInfo) {
        $sumAddons += $adInfo['subtotal'];
    }
    $bk['tiket_masuk'] = (float)$bk['total_pembayaran'] - $sumAddons;
    $bk['addons_map'] = $addonsRow;
}
unset($bk);

// Hitung ringkasan setoran & split per item untuk Bendahara / Super Admin
$summaryPaidCount = 0;
$summaryPaidTotal = 0;
$summarySetorCount = 0;
$summarySetorTotal = 0;
$summaryBelumSetorCount = 0;
$summaryBelumSetorTotal = 0;
$splitItems = [
    '__tiket_masuk__' => [
        'label' => 'Tiket Masuk (WNI/WNA)',
        'qty' => 0,
        'total' => 0.0,
        'sudah_setor' => 0.0,
        'belum_setor' => 0.0,
    ]
];
foreach ($kolomAddons as $ka) {
    $splitItems[$ka] = [
        'label' => $ka,
        'qty' => 0,
        'total' => 0.0,
        'sudah_setor' => 0.0,
        'belum_setor' => 0.0,
    ];
}

if ($canValidate) {
    foreach ($bookings as $bk) {
        if ($bk['status_pembayaran'] === 'Paid') {
            $amt = (float)$bk['total_pembayaran'];
            $isSetor = !empty($bk['sudah_setor']);
            $summaryPaidCount++;
            $summaryPaidTotal += $amt;
            if ($isSetor) {
                $summarySetorCount++;
                $summarySetorTotal += $amt;
            } else {
                $summaryBelumSetorCount++;
                $summaryBelumSetorTotal += $amt;
            }

            // Akumulasi Tiket Masuk
            $tm = (float)$bk['tiket_masuk'];
            $splitItems['__tiket_masuk__']['qty'] += (int)$bk['jumlah_peserta'];
            $splitItems['__tiket_masuk__']['total'] += $tm;
            if ($isSetor) {
                $splitItems['__tiket_masuk__']['sudah_setor'] += $tm;
            } else {
                $splitItems['__tiket_masuk__']['belum_setor'] += $tm;
            }

            // Akumulasi per item Add-on
            foreach ($bk['addons_map'] as $namaItem => $infoItem) {
                $sub = (float)$infoItem['subtotal'];
                $splitItems[$namaItem]['qty'] += (int)$infoItem['qty'];
                $splitItems[$namaItem]['total'] += $sub;
                if ($isSetor) {
                    $splitItems[$namaItem]['sudah_setor'] += $sub;
                } else {
                    $splitItems[$namaItem]['belum_setor'] += $sub;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - Data Pendaftaran</title>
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
    <?php if (isset($_SESSION['wa_fallback_url'])): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                var waUrl = <?= json_encode($_SESSION['wa_fallback_url']) ?>;
                Swal.fire({
                    icon: 'info',
                    title: 'Kirim Notifikasi via WhatsApp',
                    text: <?= json_encode($_SESSION['wa_fallback_msg'] ?? 'Klik tombol di bawah untuk membuka WhatsApp.') ?>,
                    showCancelButton: true,
                    confirmButtonColor: '#10b981',
                    confirmButtonText: '<i class="fab fa-whatsapp"></i> Buka WhatsApp',
                    cancelButtonText: 'Tutup'
                }).then(function(result) {
                    if (result.isConfirmed) {
                        window.open(waUrl, '_blank');
                    }
                });
            });
        </script>
        <?php unset($_SESSION['wa_fallback_url'], $_SESSION['wa_fallback_msg']); ?>
    <?php endif; ?>

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-3">
        <div>
            <?php if($canValidate): ?>
                <h4 class="text-primary fw-bold mb-1"><i class="fas fa-money-check-alt"></i> Validasi Pembayaran</h4>
                <p class="text-muted small mb-0">Hanya Super Admin & Bendahara yang dapat menyetujui (ACC) bukti pembayaran.</p>
            <?php else: ?>
                <h4 class="text-info fw-bold mb-1"><i class="fas fa-users"></i> Data Pengunjung Jalur Anda</h4>
                <p class="text-muted small mb-0">Anda hanya dapat melihat pengunjung yang mendaftar di jalur wisata ini.</p>
            <?php endif; ?>
        </div>
        
        <!-- Filter Form -->
        <form method="GET" class="d-flex flex-wrap align-items-end bg-white border p-3 rounded shadow-sm gap-2 w-100">
            <div>
                <label class="small fw-bold text-primary mb-1"><i class="fas fa-search"></i> Cari Kode Booking:</label>
                <input type="text" name="q" value="<?= htmlspecialchars($search_kode) ?>" class="form-control form-control-sm border-primary" placeholder="Kode TNGC-... / Nama / NIK" style="min-width: 200px;">
            </div>
            <?php if(!$isAdminJalur || count($myJalurIds) > 1): ?>
            <div>
                <label class="small fw-bold text-secondary mb-1">Filter Jalur:</label>
                <select name="jalur_id" class="form-select form-select-sm border-secondary" style="min-width: 170px;">
                    <option value=""><?= $isAdminJalur ? 'Semua Jalur Anda' : 'Semua Jalur Wisata' ?></option>
                    <?php foreach($jalurOptions as $opt): ?>
                        <option value="<?= $opt['id'] ?>" <?= ($filter_jalur == $opt['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($opt['nama_jalur']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <?php if($canValidate): ?>
            <div>
                <label class="small fw-bold text-success mb-1"><i class="fas fa-calendar-check"></i> Tgl Bayar (Dari):</label>
                <input type="date" name="pay_start_date" value="<?= htmlspecialchars($pay_start_date) ?>" class="form-control form-control-sm border-success">
            </div>
            <div>
                <label class="small fw-bold text-success mb-1">Tgl Bayar (Sampai):</label>
                <input type="date" name="pay_end_date" value="<?= htmlspecialchars($pay_end_date) ?>" class="form-control form-control-sm border-success">
            </div>
            <div>
                <label class="small fw-bold text-success mb-1">Status Setor:</label>
                <select name="status_setor" class="form-select form-select-sm border-success" style="min-width: 140px;">
                    <option value="">Semua Setoran</option>
                    <option value="1" <?= ($filter_setor === '1') ? 'selected' : '' ?>>Sudah Setor</option>
                    <option value="0" <?= ($filter_setor === '0') ? 'selected' : '' ?>>Belum Setor</option>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label class="small fw-bold text-secondary mb-1">Tgl Naik (Dari):</label>
                <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Tgl Naik (Sampai):</label>
                <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" class="form-control form-control-sm border-secondary">
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Status Kunjungan:</label>
                <select name="status_kunjungan" class="form-select form-select-sm border-secondary" style="min-width: 140px;">
                    <option value="">Semua Status</option>
                    <option value="Booking" <?= ($filter_status == 'Booking') ? 'selected' : '' ?>>Belum Check-in</option>
                    <option value="Di Gunung" <?= ($filter_status == 'Di Gunung') ? 'selected' : '' ?>>Di Gunung</option>
                    <option value="Selesai" <?= ($filter_status == 'Selesai') ? 'selected' : '' ?>>Selesai</option>
                </select>
            </div>
            <div>
                <label class="small fw-bold text-secondary mb-1">Status Pembayaran:</label>
                <select name="status_pembayaran" class="form-select form-select-sm border-secondary" style="min-width: 140px;">
                    <option value="">Semua Status</option>
                    <option value="Pending" <?= ($filter_bayar == 'Pending') ? 'selected' : '' ?>>Pending</option>
                    <option value="Paid" <?= ($filter_bayar == 'Paid') ? 'selected' : '' ?>>Paid</option>
                    <option value="Expired" <?= ($filter_bayar == 'Expired') ? 'selected' : '' ?>>Expired</option>
                </select>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-sm btn-primary px-3"><i class="fas fa-search"></i> Terapkan</button>
                <?php if(!empty($currentQueryString)): ?>
                <a href="bookings.php" class="btn btn-sm btn-outline-secondary px-3"><i class="fas fa-undo"></i> Reset</a>
                <?php endif; ?>
                <a href="export.php?q=<?= urlencode($search_kode) ?>&jalur_id=<?= urlencode($filter_jalur) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>&pay_start_date=<?= urlencode($pay_start_date) ?>&pay_end_date=<?= urlencode($pay_end_date) ?>&status_kunjungan=<?= urlencode($filter_status) ?>&status_pembayaran=<?= urlencode($filter_bayar) ?>&status_setor=<?= urlencode($filter_setor) ?>" class="btn btn-sm btn-success px-3" target="_blank">
                    <i class="fas fa-file-excel"></i> Export Excel
                </a>
                <a href="cetak_massal.php?jalur_id=<?= urlencode($filter_jalur) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>&status_kunjungan=<?= urlencode($filter_status) ?>" class="btn btn-sm btn-dark px-3" target="_blank">
                    <i class="fas fa-print"></i> Cetak Semua Filter
                </a>
                <button type="button" class="btn btn-sm btn-secondary px-3" onclick="cetakTerpilih()">
                    <i class="fas fa-check-square"></i> Cetak Terpilih
                </button>
                <?php if($canValidate): ?>
                <button type="button" class="btn btn-sm btn-outline-success fw-bold px-3" onclick="setorTerpilih()">
                    <i class="fas fa-hand-holding-usd"></i> Tandai Sudah Setor
                </button>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <?php if($canValidate): ?>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Total Lunas (Sesuai Filter)</small>
                        <strong class="fs-5 text-primary" id="sumPaidTotal">Rp <?= number_format($summaryPaidTotal, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-primary rounded-pill px-3 py-2" id="sumPaidCount"><?= $summaryPaidCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Sudah Setor</small>
                        <strong class="fs-5 text-success" id="sumSetorTotal">Rp <?= number_format($summarySetorTotal, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-success rounded-pill px-3 py-2" id="sumSetorCount"><?= $summarySetorCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Belum Setor</small>
                        <strong class="fs-5 text-warning" id="sumBelumSetorTotal">Rp <?= number_format($summaryBelumSetorTotal, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-warning text-dark rounded-pill px-3 py-2" id="sumBelumSetorCount"><?= $summaryBelumSetorCount ?> Transaksi</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Rincian Split Uang Masuk per Item -->
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white border-bottom py-2 px-3 d-flex justify-content-between align-items-center">
            <span class="fw-bold text-dark small">
                <i class="fas fa-sitemap text-success me-1"></i> Rincian Split Uang Masuk per Item (Transaksi Lunas / Paid)
            </span>
            <button class="btn btn-sm btn-link text-decoration-none p-0 small fw-bold" type="button" data-bs-toggle="collapse" data-bs-target="#collapseSplitItem" aria-expanded="true">
                <i class="fas fa-chevron-down"></i> Sembunyikan / Tampilkan
            </button>
        </div>
        <div class="collapse show" id="collapseSplitItem">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Item Pembayaran / Pos Split</th>
                                <th class="text-center" style="width: 110px;">Total Qty</th>
                                <th class="text-end" style="width: 180px;">Total Lunas (Rp)</th>
                                <th class="text-end text-success" style="width: 180px;">Sudah Setor (Rp)</th>
                                <th class="text-end text-warning pe-3" style="width: 180px;">Belum Setor (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($splitItems as $itemKey => $itemData): ?>
                                <?php if ($itemKey !== '__tiket_masuk__' && $itemData['total'] <= 0) continue; ?>
                                <tr data-split-key="<?= htmlspecialchars($itemKey) ?>">
                                    <td class="ps-3 fw-bold text-dark">
                                        <i class="fas <?= $itemKey === '__tiket_masuk__' ? 'fa-ticket-alt text-primary' : 'fa-tag text-success' ?> me-1"></i>
                                        <?= htmlspecialchars($itemData['label']) ?>
                                    </td>
                                    <td class="text-center"><?= number_format($itemData['qty'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold">Rp <?= number_format($itemData['total'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold text-success split-setor">Rp <?= number_format($itemData['sudah_setor'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold text-warning pe-3 split-belum">Rp <?= number_format($itemData['belum_setor'], 0, ',', '.') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td class="ps-3" colspan="2">TOTAL UANG MASUK (PAID)</td>
                                <td class="text-end text-primary" id="splitGrandTotal">Rp <?= number_format($summaryPaidTotal, 0, ',', '.') ?></td>
                                <td class="text-end text-success" id="splitGrandSetor">Rp <?= number_format($summarySetorTotal, 0, ',', '.') ?></td>
                                <td class="text-end text-warning pe-3" id="splitGrandBelum">Rp <?= number_format($summaryBelumSetorTotal, 0, ',', '.') ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    
    <div class="card mt-3 shadow-sm border-0 rounded-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-striped align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th class="ps-4" style="width: 40px;">
                                <input class="form-check-input border-secondary" type="checkbox" id="checkAll" title="Pilih Semua">
                            </th>
                            <th>Tgl Pendaftaran</th>
                            <th>Kode Booking</th>
                            <th>Jalur & Tanggal</th>
                            <th>Total Peserta</th>
                            <th>Tagihan (Rp)</th>
                            <th>Status Kunjungan</th>
                            <th>Status &amp; Tgl Bayar</th>
                            <?php if($canValidate): ?>
                            <th class="text-center">Sudah Setor</th>
                            <?php endif; ?>
                            <th class="pe-4">Aksi / Bukti</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($bookings as $b): ?>
                        <tr>
                            <td class="ps-4">
                                <?php if($b['status_pembayaran'] === 'Paid'): ?>
                                    <input class="form-check-input border-secondary check-item" type="checkbox" value="<?= $b['id'] ?>">
                                <?php else: ?>
                                    <input class="form-check-input border-secondary" type="checkbox" disabled title="Belum Paid">
                                <?php endif; ?>
                            </td>
                            <td><?= date('d M Y H:i', strtotime($b['created_at'])) ?></td>
                            <td><strong class="text-primary"><?= htmlspecialchars($b['kode_booking']) ?></strong></td>
                            <td>
                                <?= htmlspecialchars($b['nama_jalur']) ?><br>
                                <small class="text-muted"><i class="fas fa-calendar-alt"></i> Naik: <?= date('d M Y', strtotime($b['tanggal_masuk'])) ?><?php if (!empty($b['tanggal_keluar'])): ?> | Turun: <?= date('d M Y', strtotime($b['tanggal_keluar'])) ?><?php endif; ?></small>
                            </td>
                            <td><?= $b['jumlah_peserta'] ?> Orang</td>
                            <td>
                                <div class="fw-bold text-dark">Rp <?= number_format($b['total_pembayaran'], 0, ',', '.') ?></div>
                                <div class="text-muted" style="font-size: 0.75rem; line-height: 1.35;">
                                    <?php if ($b['tiket_masuk'] > 0): ?>
                                        <div>&bull; Tiket Masuk: <span class="text-dark">Rp <?= number_format($b['tiket_masuk'], 0, ',', '.') ?></span></div>
                                    <?php endif; ?>
                                    <?php foreach ($b['addons_map'] as $adNama => $adInfo): ?>
                                        <div>&bull; <?= htmlspecialchars($adNama) ?> (x<?= (int)$adInfo['qty'] ?>): <span class="text-dark">Rp <?= number_format($adInfo['subtotal'], 0, ',', '.') ?></span></div>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <?php if($b['status_kunjungan'] === 'Booking'): ?>
                                    <span class="badge bg-secondary"><i class="fas fa-clock"></i> Belum Check-in</span>
                                <?php elseif($b['status_kunjungan'] === 'Di Gunung'): ?>
                                    <span class="badge bg-primary"><i class="fas fa-hiking"></i> Di Gunung</span>
                                <?php else: ?>
                                    <span class="badge bg-success"><i class="fas fa-check-double"></i> Selesai</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if($b['status_pembayaran'] === 'Pending'): ?>
                                    <span class="badge bg-warning text-dark rounded-pill px-3"><i class="fas fa-clock"></i> Pending</span>
                                <?php elseif($b['status_pembayaran'] === 'Paid'): ?>
                                    <span class="badge bg-success rounded-pill px-3"><i class="fas fa-check-circle"></i> Paid</span>
                                <?php else: ?>
                                    <span class="badge bg-danger rounded-pill px-3"><i class="fas fa-times-circle"></i> Expired</span>
                                <?php endif; ?>
                                <?php if(!empty($b['tanggal_bayar'])): ?>
                                    <br><small class="text-muted"><i class="fas fa-money-bill-wave"></i> <?= date('d M Y H:i', strtotime($b['tanggal_bayar'])) ?></small>
                                <?php elseif($b['status_pembayaran'] === 'Pending' && empty($b['bukti_bayar']) && !empty($b['expired_at'])): ?>
                                    <br><small class="text-warning fw-bold"><i class="fas fa-hourglass-half"></i> s/d <?= date('d M H:i', strtotime($b['expired_at'])) ?></small>
                                <?php endif; ?>
                            </td>
                            <?php if($canValidate): ?>
                            <td class="text-center">
                                <?php if($b['status_pembayaran'] === 'Paid'): ?>
                                    <?php
                                    $isSetor = !empty($b['sudah_setor']);
                                    $rowBreakdown = ['__tiket_masuk__' => (float)$b['tiket_masuk']];
                                    foreach ($b['addons_map'] as $adNama => $adInfo) {
                                        $rowBreakdown[$adNama] = (float)$adInfo['subtotal'];
                                    }
                                    ?>
                                    <div class="d-inline-flex flex-column align-items-center">
                                        <div class="form-check form-switch d-flex align-items-center justify-content-center m-0">
                                            <input class="form-check-input setor-checkbox" type="checkbox" role="switch"
                                                id="setorCheck<?= $b['id'] ?>"
                                                data-id="<?= $b['id'] ?>"
                                                data-amount="<?= (float)$b['total_pembayaran'] ?>"
                                                data-breakdown='<?= htmlspecialchars(json_encode($rowBreakdown), ENT_QUOTES, 'UTF-8') ?>'
                                                <?= $isSetor ? 'checked' : '' ?>
                                                style="cursor: pointer; width: 2.4em; height: 1.25em;">
                                        </div>
                                        <span id="setorLabel<?= $b['id'] ?>" class="badge mt-1 <?= $isSetor ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= $isSetor ? 'Sudah Setor' : 'Belum Setor' ?>
                                        </span>
                                        <small id="setorTime<?= $b['id'] ?>" class="text-muted" style="font-size: 0.7rem;">
                                            <?= ($isSetor && !empty($b['tanggal_setor'])) ? date('d M Y H:i', strtotime($b['tanggal_setor'])) : '' ?>
                                        </small>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td class="pe-4">
                                <button type="button" class="btn btn-sm btn-primary text-white rounded-pill px-3 mb-1" data-bs-toggle="modal" data-bs-target="#modalPeserta<?= $b['id'] ?>">
                                    <i class="fas fa-users"></i> Detail
                                </button>
                                <?php if($b['bukti_bayar']): ?>
                                    <button type="button" class="btn btn-sm btn-info text-white rounded-pill px-3 mb-1" data-bs-toggle="modal" data-bs-target="#modalBukti<?= $b['id'] ?>">
                                        <i class="fas fa-image"></i> Bukti
                                    </button>
                                <?php endif; ?>
                                
                                <!-- Tombol Cetak Tiket & Kirim Ulang Notif WA untuk yang sudah Paid -->
                                <?php if($b['status_pembayaran'] === 'Paid'): ?>
                                    <a href="cetak_massal.php?kode=<?= htmlspecialchars($b['kode_booking']) ?>" target="_blank" class="btn btn-sm btn-outline-dark rounded-pill px-3 mb-1">
                                        <i class="fas fa-print"></i> Cetak
                                    </a>
                                    <?php if($canValidate): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Kirim ulang notifikasi WhatsApp pembayaran berhasil dikonfirmasi untuk booking <?= htmlspecialchars($b['kode_booking']) ?>?');">
                                            <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                                            <button type="submit" name="resend_notif" class="btn btn-sm btn-outline-success rounded-pill px-3 mb-1" title="Kirim Ulang Notif WA Pembayaran Berhasil Dikonfirmasi">
                                                <i class="fab fa-whatsapp"></i> Kirim Ulang Notif
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                                
                                <!-- Tombol ACC hanya muncul jika status masih Pending dan user punya akses -->
                                <?php if($b['status_pembayaran'] === 'Pending' && $b['bukti_bayar'] && $canValidate): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin uang sudah masuk ke rekening/QRIS dan ingin menyetujui pembayaran ini?');">
                                        <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                                        <button type="submit" name="acc_booking" class="btn btn-sm btn-success rounded-pill px-3 mb-1">
                                            <i class="fas fa-check"></i> ACC Bayar
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <!-- Tombol Notif Pengingat Pembayaran untuk Pending yang belum upload bukti bayar (Super Admin & Bendahara) -->
                                <?php if($canValidate && $b['status_pembayaran'] === 'Pending' && empty($b['bukti_bayar'])): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Kirim notifikasi WhatsApp pengingat pembayaran untuk booking <?= htmlspecialchars($b['kode_booking']) ?>?');">
                                        <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                                        <button type="submit" name="send_payment_reminder" class="btn btn-sm btn-outline-success rounded-pill px-3 mb-1" title="Kirim Notif WA Pengingat Pembayaran">
                                            <i class="fab fa-whatsapp"></i> Notif Bayar
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <!-- Tombol Perpanjang Expire untuk Expired / Pending tanpa bukti bayar (Super Admin & Bendahara) -->
                                <?php if($canValidate && ($b['status_pembayaran'] === 'Expired' || ($b['status_pembayaran'] === 'Pending' && empty($b['bukti_bayar'])))): ?>
                                    <button type="button" class="btn btn-sm btn-warning text-dark rounded-pill px-3 mb-1"
                                        onclick="openExtendModal(<?= (int)$b['id'] ?>, '<?= htmlspecialchars($b['kode_booking'], ENT_QUOTES) ?>', '<?= htmlspecialchars($b['status_pembayaran'], ENT_QUOTES) ?>')"
                                        title="Perpanjang batas waktu pembayaran / aktifkan kembali booking">
                                        <i class="fas fa-history"></i> Perpanjang
                                    </button>
                                <?php endif; ?>

                                <!-- Tombol Hapus untuk Expired -->
                                <?php if($b['status_pembayaran'] === 'Expired'): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Apakah Anda yakin ingin menghapus data booking yang expired ini secara permanen?');">
                                        <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                                        <button type="submit" name="delete_booking" class="btn btn-sm btn-outline-danger rounded-pill px-3 mb-1">
                                            <i class="fas fa-trash"></i> Hapus
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        
                        <?php if(empty($bookings)): ?>
                            <tr><td colspan="<?= $canValidate ? 10 : 9 ?>" class="text-center py-5 text-muted">Belum ada data pendaftaran.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Pop-up Lihat Bukti Dipindah ke Bawah Luar Tabel -->
<?php foreach($bookings as $b): ?>
<?php if($b['bukti_bayar']): ?>
<div class="modal fade" id="modalBukti<?= $b['id'] ?>" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="fas fa-receipt"></i> Bukti Pembayaran - <?= $b['kode_booking'] ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center bg-light">
                <?php $ext = strtolower(pathinfo($b['bukti_bayar'], PATHINFO_EXTENSION)); ?>
                <?php if($ext === 'pdf'): ?>
                    <embed src="../<?= htmlspecialchars($b['bukti_bayar']) ?>" type="application/pdf" width="100%" height="500px" />
                <?php else: ?>
                    <img src="../<?= htmlspecialchars($b['bukti_bayar']) ?>" class="img-fluid rounded border shadow-sm" alt="Bukti Bayar" style="max-height: 70vh;">
                <?php endif; ?>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                <?php if($b['status_pembayaran'] === 'Pending' && $canValidate): ?>
                    <div class="d-flex gap-2">
                        <!-- Form Tolak -->
                        <form method="POST" class="d-inline" onsubmit="return confirm('Tolak bukti pembayaran ini dan minta pendaki upload ulang?');">
                            <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                            <div class="input-group">
                                <select name="alasan_penolakan" class="form-select form-select-sm" style="max-width: 200px;" required>
                                    <option value="">Pilih Alasan Ditolak...</option>
                                    <option value="Bukti transfer buram/tidak terbaca">Bukti buram</option>
                                    <option value="Nominal transfer tidak sesuai tagihan">Nominal tidak sesuai</option>
                                    <option value="Bukan bukti transfer yang valid">Bukan bukti valid</option>
                                    <option value="Dana belum masuk ke mutasi rekening">Dana belum masuk mutasi</option>
                                </select>
                                <button type="submit" name="reject_booking" class="btn btn-sm btn-danger px-3"><i class="fas fa-times"></i> Tolak</button>
                            </div>
                        </form>
                        
                        <!-- Form ACC -->
                        <form method="POST" class="d-inline" onsubmit="return confirm('ACC Pembayaran ini?');">
                            <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                            <button type="submit" name="acc_booking" class="btn btn-success rounded-pill px-4"><i class="fas fa-check"></i> Setujui</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal Detail Peserta & Pembayaran -->
<div class="modal fade" id="modalPeserta<?= $b['id'] ?>" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-file-invoice-dollar me-1"></i> Detail Pendaftaran &amp; Pembayaran - <?= htmlspecialchars($b['kode_booking']) ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <?php
                // Ambil data peserta untuk booking ini
                $stmtPeserta = $conn->prepare("SELECT * FROM peserta WHERE booking_id = ? ORDER BY is_ketua DESC, id ASC");
                $stmtPeserta->execute([$b['id']]);
                $pesertaList = $stmtPeserta->fetchAll();
                
                // Ambil data addons
                $stmtAddons = $conn->prepare("SELECT * FROM booking_addons WHERE booking_id = ? ORDER BY id ASC");
                $stmtAddons->execute([$b['id']]);
                $addonList = $stmtAddons->fetchAll();

                // Cari info ketua & No WA
                $ketuaNama = '-';
                $ketuaWa = '';
                foreach ($pesertaList as $ps) {
                    if (!empty($ps['is_ketua'])) {
                        $ketuaNama = $ps['nama_lengkap'];
                        $ketuaWa = trim((string)($ps['no_whatsapp'] ?? ''));
                        break;
                    }
                }
                if ($ketuaWa === '' && !empty($pesertaList)) {
                    foreach ($pesertaList as $ps) {
                        if (!empty($ps['no_whatsapp'])) {
                            $ketuaWa = trim((string)$ps['no_whatsapp']);
                            break;
                        }
                    }
                }
                $ketuaWaLink = $ketuaWa !== '' ? ('https://wa.me/' . formatWaNumber($ketuaWa)) : '';

                // Hitung durasi hari
                $durasiBooking = 1;
                if (!empty($b['tanggal_masuk']) && !empty($b['tanggal_keluar'])) {
                    $dt1 = new DateTime($b['tanggal_masuk']);
                    $dt2 = new DateTime($b['tanggal_keluar']);
                    $durasiBooking = max(1, (int)$dt1->diff($dt2)->days + 1);
                }
                ?>

                <!-- Ringkasan Informasi Booking & Pembayaran -->
                <div class="row g-3 mb-3">
                    <div class="col-lg-6">
                        <div class="card border shadow-none h-100">
                            <div class="card-header bg-white fw-bold text-primary py-2 small">
                                <i class="fas fa-info-circle me-1"></i> Informasi Booking &amp; Kontak
                            </div>
                            <div class="card-body py-2 px-3 small">
                                <table class="table table-sm table-borderless mb-0">
                                    <tr>
                                        <td class="text-muted" style="width: 40%;">Kode Booking</td>
                                        <td class="fw-bold text-primary">: <?= htmlspecialchars($b['kode_booking']) ?></td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Jalur Pendakian</td>
                                        <td class="fw-bold">: <?= htmlspecialchars($b['nama_jalur']) ?></td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Jadwal Pendakian</td>
                                        <td>: <strong><?= date('d M Y', strtotime($b['tanggal_masuk'])) ?></strong> s/d <strong><?= !empty($b['tanggal_keluar']) ? date('d M Y', strtotime($b['tanggal_keluar'])) : '-' ?></strong> (<?= $durasiBooking ?> Hari)</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Ketua Rombongan</td>
                                        <td class="fw-bold">: <?= htmlspecialchars($ketuaNama) ?> (<?= count($pesertaList) ?> Orang)</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Nomor WhatsApp</td>
                                        <td>:
                                            <?php if ($ketuaWa !== ''): ?>
                                                <strong class="text-dark"><?= htmlspecialchars($ketuaWa) ?></strong>
                                                <a href="<?= htmlspecialchars($ketuaWaLink) ?>" target="_blank" class="btn btn-xs btn-success py-0 px-2 ms-1 rounded-pill" style="font-size: 0.72rem;">
                                                    <i class="fab fa-whatsapp"></i> Chat WA
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Status Kunjungan</td>
                                        <td>: <span class="badge bg-secondary"><?= htmlspecialchars($b['status_kunjungan'] ?? 'Booking') ?></span></td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="card border shadow-none h-100">
                            <div class="card-header bg-white fw-bold text-success py-2 small">
                                <i class="fas fa-money-check-alt me-1"></i> Status &amp; Detail Pembayaran
                            </div>
                            <div class="card-body py-2 px-3 small">
                                <table class="table table-sm table-borderless mb-0">
                                    <tr>
                                        <td class="text-muted" style="width: 42%;">Status Pembayaran</td>
                                        <td>:
                                            <?php if($b['status_pembayaran'] === 'Paid'): ?>
                                                <span class="badge bg-success">Paid (Lunas)</span>
                                            <?php elseif($b['status_pembayaran'] === 'Pending'): ?>
                                                <span class="badge bg-warning text-dark">Pending</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">Expired</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Metode Pembayaran</td>
                                        <td class="fw-bold">: <?= htmlspecialchars($b['metode_pembayaran'] ?? 'Transfer/QRIS') ?></td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Tgl Pendaftaran</td>
                                        <td>: <?= !empty($b['created_at']) ? date('d M Y H:i', strtotime($b['created_at'])) : '-' ?></td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Tgl Bayar / Upload Bukti</td>
                                        <td class="fw-bold">: <?= !empty($b['tanggal_bayar']) ? date('d M Y H:i', strtotime($b['tanggal_bayar'])) : '-' ?></td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Status Setor</td>
                                        <td>:
                                            <?php if ($b['status_pembayaran'] === 'Paid'): ?>
                                                <?php if (!empty($b['sudah_setor'])): ?>
                                                    <span class="badge bg-success"><i class="fas fa-check"></i> Sudah Setor</span>
                                                    <?php if (!empty($b['tanggal_setor'])): ?>
                                                        <small class="text-muted">(<?= date('d M Y H:i', strtotime($b['tanggal_setor'])) ?>)</small>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Belum Setor</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted">Bukti Pembayaran</td>
                                        <td>:
                                            <?php if (!empty($b['bukti_bayar'])): ?>
                                                <a href="../<?= htmlspecialchars($b['bukti_bayar']) ?>" target="_blank" class="btn btn-xs btn-info text-white py-0 px-2 rounded-pill" style="font-size: 0.72rem;">
                                                    <i class="fas fa-external-link-alt"></i> Buka File Bukti
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">Belum diunggah</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php if (!empty($b['alasan_penolakan'])): ?>
                                    <tr>
                                        <td class="text-muted">Alasan Ditolak</td>
                                        <td class="text-danger fw-bold">: <?= htmlspecialchars($b['alasan_penolakan']) ?></td>
                                    </tr>
                                    <?php endif; ?>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Rincian Tagihan / Split per Item -->
                <div class="card border shadow-none mb-3">
                    <div class="card-header bg-white fw-bold text-success py-2 small">
                        <i class="fas fa-receipt me-1"></i> Rincian Pembayaran per Item
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle bg-white mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-3">Item Pembayaran</th>
                                        <th class="text-end" style="width: 160px;">Harga Satuan</th>
                                        <th class="text-center" style="width: 120px;">Jumlah (Qty)</th>
                                        <th class="text-end pe-3" style="width: 170px;">Subtotal (Rp)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="ps-3 fw-bold text-dark">
                                            <i class="fas fa-ticket-alt text-primary me-1"></i> Tiket Masuk (WNI/WNA)
                                        </td>
                                        <td class="text-end text-muted">-</td>
                                        <td class="text-center"><?= count($pesertaList) ?> Org &times; <?= $durasiBooking ?> Hari</td>
                                        <td class="text-end pe-3 fw-bold">Rp <?= number_format($b['tiket_masuk'], 0, ',', '.') ?></td>
                                    </tr>
                                    <?php foreach($addonList as $ad): ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-secondary">
                                            <i class="fas fa-tag text-success me-1"></i> <?= htmlspecialchars($ad['nama_tiket']) ?>
                                        </td>
                                        <td class="text-end">Rp <?= number_format((float)$ad['harga_satuan'], 0, ',', '.') ?></td>
                                        <td class="text-center"><?= (int)$ad['qty'] ?></td>
                                        <td class="text-end pe-3 fw-bold text-dark">Rp <?= number_format((float)$ad['subtotal'], 0, ',', '.') ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot class="table-light">
                                    <tr>
                                        <td colspan="3" class="text-end fw-bold">TOTAL TAGIHAN PEMBAYARAN</td>
                                        <td class="text-end pe-3 fw-bold text-success fs-6">Rp <?= number_format((float)$b['total_pembayaran'], 0, ',', '.') ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Daftar Peserta -->
                <h6 class="fw-bold text-primary mb-2 small"><i class="fas fa-users me-1"></i> Daftar Peserta / Anggota Rombongan</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-striped align-middle bg-white small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>No</th>
                                <th>Nama Lengkap</th>
                                <th>Peran</th>
                                <th>Identitas</th>
                                <th>No. WhatsApp</th>
                                <th>L/P</th>
                                <th>Tgl Lahir</th>
                                <th>Asal</th>
                                <th>WNI/WNA</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($pesertaList as $idx => $p): ?>
                            <tr>
                                <td><?= $idx+1 ?></td>
                                <td class="fw-bold"><?= htmlspecialchars($p['nama_lengkap']) ?></td>
                                <td>
                                    <?php if($p['is_ketua']): ?>
                                        <span class="badge bg-danger">Ketua</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Anggota</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($p['jenis_identitas']) ?>: <br><small class="text-muted"><?= htmlspecialchars($p['no_identitas']) ?></small></td>
                                <td>
                                    <?php if(!empty($p['no_whatsapp'])): ?>
                                        <a href="https://wa.me/<?= htmlspecialchars(formatWaNumber($p['no_whatsapp'])) ?>" target="_blank" class="text-success fw-bold text-decoration-none">
                                            <i class="fab fa-whatsapp"></i> <?= htmlspecialchars($p['no_whatsapp']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $p['jenis_kelamin'] ?></td>
                                <td><?= date('d M Y', strtotime($p['tanggal_lahir'])) ?></td>
                                <td><?= nl2br(htmlspecialchars($p['alamat_asal'])) ?></td>
                                <td><?= $p['kewarganegaraan'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <div>
                    <?php if($b['status_pembayaran'] === 'Paid' && $canValidate): ?>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Kirim ulang notifikasi WhatsApp pembayaran berhasil dikonfirmasi untuk booking <?= htmlspecialchars($b['kode_booking']) ?>?');">
                            <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                            <button type="submit" name="resend_notif" class="btn btn-success rounded-pill px-4">
                                <i class="fab fa-whatsapp me-1"></i> Kirim Ulang Notif Konfirmasi
                            </button>
                        </form>
                    <?php elseif($canValidate && ($b['status_pembayaran'] === 'Expired' || ($b['status_pembayaran'] === 'Pending' && empty($b['bukti_bayar'])))): ?>
                        <?php if($b['status_pembayaran'] === 'Pending' && empty($b['bukti_bayar'])): ?>
                            <form method="POST" class="d-inline me-1" onsubmit="return confirm('Kirim notifikasi WhatsApp pengingat pembayaran untuk booking <?= htmlspecialchars($b['kode_booking']) ?>?');">
                                <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                                <button type="submit" name="send_payment_reminder" class="btn btn-success rounded-pill px-4">
                                    <i class="fab fa-whatsapp me-1"></i> Kirim Notif Bayar
                                </button>
                            </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-warning text-dark fw-bold rounded-pill px-4"
                            data-bs-dismiss="modal"
                            onclick="openExtendModal(<?= (int)$b['id'] ?>, '<?= htmlspecialchars($b['kode_booking'], ENT_QUOTES) ?>', '<?= htmlspecialchars($b['status_pembayaran'], ENT_QUOTES) ?>')">
                            <i class="fas fa-history me-1"></i> Perpanjang Batas Expire
                        </button>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<form id="formCetakTerpilih" method="POST" action="cetak_massal.php" target="_blank" style="display:none;">
    <div id="hiddenInputsCetak"></div>
</form>

<?php if($canValidate): ?>
<!-- Modal Perpanjang Batas Waktu Expire -->
<div class="modal fade" id="modalPerpanjangExpire" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="bookings.php" class="modal-content border-0 shadow">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title fw-bold"><i class="fas fa-history me-1"></i> Perpanjang Batas Waktu Pembayaran</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="booking_id" id="extendBookingId" value="">
                <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
                <p class="mb-3 small text-muted">
                    Kode Booking: <strong class="text-primary fs-6" id="extendKodeText">-</strong><br>
                    Status Saat Ini: <span class="badge bg-secondary" id="extendStatusBadge">-</span>
                </p>
                <div class="mb-3">
                    <label class="form-label fw-bold small">Tambahan Durasi Waktu Pembayaran:</label>
                    <select name="extend_hours" class="form-select border-warning fw-bold" required>
                        <option value="1">+ 1 Jam</option>
                        <option value="3" selected>+ 3 Jam (Rekomendasi)</option>
                        <option value="6">+ 6 Jam</option>
                        <option value="12">+ 12 Jam</option>
                        <option value="24">+ 24 Jam (1 Hari)</option>
                    </select>
                </div>
                <div class="alert alert-info small mb-0">
                    <i class="fas fa-info-circle me-1"></i> Jika booking berstatus <strong>Expired</strong>, status otomatis dikembalikan menjadi <strong>Pending</strong> sehingga pendaki bisa langsung mengunggah bukti transfer melalui halaman Cek Status.
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                <button type="submit" name="extend_expire" class="btn btn-warning text-dark fw-bold rounded-pill px-4">
                    <i class="fas fa-check me-1"></i> Perpanjang Sekarang
                </button>
            </div>
        </form>
    </div>
</div>

<form id="formSetorTerpilih" method="POST" action="bookings.php" style="display:none;">
    <input type="hidden" name="bulk_setor" value="1">
    <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
    <div id="hiddenInputsSetor"></div>
</form>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    document.getElementById('checkAll')?.addEventListener('change', function() {
        var checkboxes = document.querySelectorAll('.check-item');
        for (var checkbox of checkboxes) {
            checkbox.checked = this.checked;
        }
    });

    function cetakTerpilih() {
        var checkboxes = document.querySelectorAll('.check-item:checked');
        if (checkboxes.length === 0) {
            alert('Pilih minimal satu data (Paid) untuk dicetak.');
            return;
        }
        
        var hiddenDiv = document.getElementById('hiddenInputsCetak');
        hiddenDiv.innerHTML = '';
        
        checkboxes.forEach(function(cb) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'booking_ids[]';
            input.value = cb.value;
            hiddenDiv.appendChild(input);
        });
        
        document.getElementById('formCetakTerpilih').submit();
    }

    <?php if($canValidate): ?>
    function openExtendModal(id, kode, status) {
        document.getElementById('extendBookingId').value = id;
        document.getElementById('extendKodeText').textContent = kode;
        var badge = document.getElementById('extendStatusBadge');
        badge.textContent = status;
        badge.className = 'badge ' + (status === 'Expired' ? 'bg-danger' : 'bg-warning text-dark');
        var modal = new bootstrap.Modal(document.getElementById('modalPerpanjangExpire'));
        modal.show();
    }

    function formatRupiah(angka) {
        return 'Rp ' + Math.round(angka).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function updateSummarySetor() {
        var totalSetor = 0, countSetor = 0;
        var totalBelum = 0, countBelum = 0;
        var itemTotals = {};

        document.querySelectorAll('.setor-checkbox').forEach(function(cb) {
            var amt = parseFloat(cb.dataset.amount) || 0;
            var breakdown = {};
            try { breakdown = JSON.parse(cb.dataset.breakdown || '{}'); } catch (e) {}

            if (cb.checked) {
                totalSetor += amt;
                countSetor++;
            } else {
                totalBelum += amt;
                countBelum++;
            }

            Object.keys(breakdown).forEach(function(k) {
                if (!itemTotals[k]) itemTotals[k] = { setor: 0, belum: 0 };
                var val = parseFloat(breakdown[k]) || 0;
                if (cb.checked) itemTotals[k].setor += val;
                else itemTotals[k].belum += val;
            });
        });

        var elSetorTotal = document.getElementById('sumSetorTotal');
        var elSetorCount = document.getElementById('sumSetorCount');
        var elBelumTotal = document.getElementById('sumBelumSetorTotal');
        var elBelumCount = document.getElementById('sumBelumSetorCount');
        if (elSetorTotal) elSetorTotal.textContent = formatRupiah(totalSetor);
        if (elSetorCount) elSetorCount.textContent = countSetor + ' Transaksi';
        if (elBelumTotal) elBelumTotal.textContent = formatRupiah(totalBelum);
        if (elBelumCount) elBelumCount.textContent = countBelum + ' Transaksi';

        var elSplitSetor = document.getElementById('splitGrandSetor');
        var elSplitBelum = document.getElementById('splitGrandBelum');
        if (elSplitSetor) elSplitSetor.textContent = formatRupiah(totalSetor);
        if (elSplitBelum) elSplitBelum.textContent = formatRupiah(totalBelum);

        document.querySelectorAll('tr[data-split-key]').forEach(function(row) {
            var key = row.getAttribute('data-split-key');
            var st = itemTotals[key] ? itemTotals[key].setor : 0;
            var bl = itemTotals[key] ? itemTotals[key].belum : 0;
            var tdSetor = row.querySelector('.split-setor');
            var tdBelum = row.querySelector('.split-belum');
            if (tdSetor) tdSetor.textContent = formatRupiah(st);
            if (tdBelum) tdBelum.textContent = formatRupiah(bl);
        });
    }

    document.querySelectorAll('.setor-checkbox').forEach(function(cb) {
        cb.addEventListener('change', function() {
            var checkbox = this;
            var id = checkbox.dataset.id;
            var checked = checkbox.checked ? '1' : '0';
            checkbox.disabled = true;

            var formData = new FormData();
            formData.append('toggle_setor', '1');
            formData.append('booking_id', id);
            formData.append('sudah_setor', checked);

            fetch('bookings.php', {
                method: 'POST',
                body: formData
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                checkbox.disabled = false;
                if (data.status === 'success') {
                    var label = document.getElementById('setorLabel' + id);
                    var timeEl = document.getElementById('setorTime' + id);
                    if (data.sudah_setor == 1) {
                        label.className = 'badge mt-1 bg-success';
                        label.textContent = 'Sudah Setor';
                        timeEl.textContent = data.tanggal_setor || '';
                    } else {
                        label.className = 'badge mt-1 bg-secondary';
                        label.textContent = 'Belum Setor';
                        timeEl.textContent = '';
                    }
                    updateSummarySetor();
                } else {
                    checkbox.checked = !checkbox.checked;
                    Swal.fire('Gagal', data.message || 'Gagal memperbarui status setor.', 'error');
                }
            })
            .catch(function() {
                checkbox.disabled = false;
                checkbox.checked = !checkbox.checked;
                Swal.fire('Error', 'Koneksi gagal saat menyimpan status setor.', 'error');
            });
        });
    });

    function setorTerpilih() {
        var checkboxes = document.querySelectorAll('.check-item:checked');
        if (checkboxes.length === 0) {
            Swal.fire('Perhatian', 'Pilih minimal satu data pembayaran (Paid) terlebih dahulu.', 'warning');
            return;
        }
        if (!confirm('Tandai ' + checkboxes.length + ' transaksi terpilih sebagai Sudah Setor?')) {
            return;
        }
        var hiddenDiv = document.getElementById('hiddenInputsSetor');
        hiddenDiv.innerHTML = '';
        checkboxes.forEach(function(cb) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'booking_ids[]';
            input.value = cb.value;
            hiddenDiv.appendChild(input);
        });
        document.getElementById('formSetorTerpilih').submit();
    }
    <?php endif; ?>
</script>
</body>
</html>
