<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['role'])) {
    header("Location: login.php");
    exit;
}

$isAdminJalur = ($_SESSION['role'] === 'Admin Jalur');
$isAdminMedis = ($_SESSION['role'] === 'Admin Medis');
$myJalurIds = ($isAdminJalur || $isAdminMedis) ? getAdminJalurIds() : [];
$isScopedJalur = $isAdminJalur || ($isAdminMedis && !empty($myJalurIds));
$canValidate = ($_SESSION['role'] === 'Super Admin' || $_SESSION['role'] === 'Bendahara');
$canDeleteExpired = ($canValidate || $isAdminJalur);

// Helper untuk mempertahankan filter URL saat redirect
$redirectBack = "bookings.php";
if (!empty($_POST['return_query'])) {
    $redirectBack .= "?" . ltrim($_POST['return_query'], '?');
}

// Proses Toggle Ceklis Sudah Setor via AJAX (PBPJWA ke Jalur / Cek Kesehatan ke Dokter) - Khusus Super Admin / Bendahara
if (isset($_POST['toggle_setor']) && $canValidate) {
    header('Content-Type: application/json');
    $id = (int)($_POST['booking_id'] ?? 0);
    $status_setor = (!empty($_POST['sudah_setor']) && $_POST['sudah_setor'] == '1') ? 1 : 0;
    $setor_type = ($_POST['setor_type'] ?? 'pbpjwa') === 'dokter' ? 'dokter' : 'pbpjwa';

    $stmtCek = $conn->prepare("SELECT status_pembayaran FROM bookings WHERE id = ?");
    $stmtCek->execute([$id]);
    $statusBayar = $stmtCek->fetchColumn();

    if ($statusBayar !== 'Paid') {
        echo json_encode(['status' => 'error', 'message' => 'Hanya pembayaran yang sudah Paid yang dapat diceklis Sudah Setor.']);
        exit;
    }

    $tglSetorNow = $status_setor ? date('Y-m-d H:i:s') : null;
    if ($setor_type === 'dokter') {
        $stmt = $conn->prepare("UPDATE bookings SET sudah_setor_dokter = ?, tanggal_setor_dokter = ? WHERE id = ?");
    } else {
        $stmt = $conn->prepare("UPDATE bookings SET sudah_setor = ?, tanggal_setor = ? WHERE id = ?");
    }

    if ($stmt->execute([$status_setor, $tglSetorNow, $id])) {
        echo json_encode([
            'status' => 'success',
            'setor_type' => $setor_type,
            'sudah_setor' => $status_setor,
            'tanggal_setor' => $tglSetorNow ? date('d M Y H:i', strtotime($tglSetorNow)) : ''
        ]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan status setor.']);
    }
    exit;
}

// AJAX: Ambil daftar transaksi Paid yang BELUM disetor per jalur (untuk Pop-up Proses Setor) - Khusus Super Admin / Bendahara
if (isset($_GET['ajax_belum_setor']) && $canValidate) {
    header('Content-Type: application/json');
    try {
        $setor_type = (isset($_GET['setor_type']) && $_GET['setor_type'] === 'dokter') ? 'dokter' : 'pbpjwa';
        $req_jalur_id = isset($_GET['jalur_id']) ? (int)$_GET['jalur_id'] : 0;
        $isValidDateAjax = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $pay_from = (isset($_GET['pay_start_date']) && $isValidDateAjax($_GET['pay_start_date'])) ? $_GET['pay_start_date'] : '';
        $pay_to = (isset($_GET['pay_end_date']) && $isValidDateAjax($_GET['pay_end_date'])) ? $_GET['pay_end_date'] : '';

        if ($setor_type === 'dokter') {
            $colSetorCond = "(b.sudah_setor_dokter = 0 OR b.sudah_setor_dokter IS NULL)";
            $itemCond = "(LOWER(ba.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba.nama_tiket) LIKE '%dokter%' OR LOWER(ba.nama_tiket) LIKE '%medis%' OR LOWER(ba.nama_tiket) LIKE '%sehat%')";
        } else {
            $colSetorCond = "(b.sudah_setor = 0 OR b.sudah_setor IS NULL)";
            $itemCond = "LOWER(ba.nama_tiket) LIKE '%pbpjwa%'";
        }

        $dateCond = "";
        $dateParams = [];
        if ($pay_from !== '') {
            $dateCond .= " AND DATE(b.tanggal_bayar) >= ?";
            $dateParams[] = $pay_from;
        }
        if ($pay_to !== '') {
            $dateCond .= " AND DATE(b.tanggal_bayar) <= ?";
            $dateParams[] = $pay_to;
        }

        // 1. Ringkasan belum setor per jalur
        $sqlSummaryJalur = "
            SELECT j.id, j.nama_jalur,
                   COUNT(DISTINCT agg.booking_id) AS jumlah_transaksi,
                   COALESCE(SUM(agg.nominal), 0) AS total_nominal
            FROM jalur_wisata j
            LEFT JOIN (
                SELECT b.id AS booking_id, b.jalur_id, SUM(ba.subtotal) AS nominal
                FROM bookings b
                JOIN booking_addons ba ON ba.booking_id = b.id
                WHERE b.status_pembayaran = 'Paid'
                  AND $colSetorCond
                  AND $itemCond
                  $dateCond
                GROUP BY b.id, b.jalur_id
                HAVING SUM(ba.subtotal) > 0
            ) agg ON agg.jalur_id = j.id
            GROUP BY j.id, j.nama_jalur
            ORDER BY j.nama_jalur ASC
        ";
        $stmtSumJalur = $conn->prepare($sqlSummaryJalur);
        $stmtSumJalur->execute($dateParams);
        $jalurSummary = [];
        foreach ($stmtSumJalur->fetchAll(PDO::FETCH_ASSOC) as $jr) {
            $jalurSummary[] = [
                'id' => (int)$jr['id'],
                'nama_jalur' => $jr['nama_jalur'],
                'jumlah_transaksi' => (int)$jr['jumlah_transaksi'],
                'total_nominal' => (float)$jr['total_nominal'],
            ];
        }
        $stmtSumJalur->closeCursor();

        // Jika jalur_id belum dipilih, pilih otomatis jalur pertama yang punya tagihan belum setor (jika ada)
        $selectedJalurId = $req_jalur_id;
        if ($selectedJalurId <= 0 && !empty($jalurSummary)) {
            foreach ($jalurSummary as $js) {
                if ($js['jumlah_transaksi'] > 0) {
                    $selectedJalurId = $js['id'];
                    break;
                }
            }
            if ($selectedJalurId <= 0) {
                $selectedJalurId = $jalurSummary[0]['id'];
            }
        }

        // 2. Ambil daftar transaksi belum setor untuk jalur terpilih
        $items = [];
        if ($selectedJalurId > 0) {
            $sqlItems = "
                SELECT b.id, b.kode_booking, b.tanggal_bayar, b.tanggal_masuk,
                       SUM(ba.subtotal) AS nominal,
                       GROUP_CONCAT(CONCAT(ba.nama_tiket, ' (x', ba.qty, ')') SEPARATOR ', ') AS rincian_item,
                       (SELECT COUNT(*) FROM peserta p1 WHERE p1.booking_id = b.id) AS jumlah_peserta,
                       (SELECT p2.nama_lengkap FROM peserta p2 WHERE p2.booking_id = b.id ORDER BY p2.is_ketua DESC, p2.id ASC LIMIT 1) AS nama_ketua
                FROM bookings b
                JOIN booking_addons ba ON ba.booking_id = b.id
                WHERE b.status_pembayaran = 'Paid'
                  AND b.jalur_id = ?
                  AND $colSetorCond
                  AND $itemCond
                  $dateCond
                GROUP BY b.id, b.kode_booking, b.tanggal_bayar, b.tanggal_masuk
                HAVING SUM(ba.subtotal) > 0
                ORDER BY b.tanggal_bayar ASC, b.id ASC
            ";
            $stmtItems = $conn->prepare($sqlItems);
            $stmtItems->execute(array_merge([$selectedJalurId], $dateParams));
            foreach ($stmtItems->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $items[] = [
                    'id' => (int)$it['id'],
                    'kode_booking' => $it['kode_booking'],
                    'nama_ketua' => $it['nama_ketua'] ?: '-',
                    'jumlah_peserta' => (int)$it['jumlah_peserta'],
                    'tanggal_bayar' => !empty($it['tanggal_bayar']) ? date('d M Y H:i', strtotime($it['tanggal_bayar'])) : '-',
                    'tanggal_masuk' => !empty($it['tanggal_masuk']) ? date('d M Y', strtotime($it['tanggal_masuk'])) : '-',
                    'rincian_item' => $it['rincian_item'] ?: '-',
                    'nominal' => (float)$it['nominal'],
                ];
            }
            $stmtItems->closeCursor();
        }

        echo json_encode([
            'status' => 'success',
            'setor_type' => $setor_type,
            'selected_jalur_id' => $selectedJalurId,
            'jalur_summary' => $jalurSummary,
            'items' => $items,
        ]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Gagal memuat data transaksi belum setor.']);
    }
    exit;
}

// Proses Tandai Sudah Setor Massal (PBPJWA ke Jalur / Cek Kesehatan ke Dokter) - Khusus Super Admin / Bendahara
if (isset($_POST['bulk_setor']) && $canValidate) {
    $ids = isset($_POST['booking_ids']) && is_array($_POST['booking_ids']) ? array_map('intval', $_POST['booking_ids']) : [];
    $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    $setor_type = ($_POST['setor_type'] ?? 'pbpjwa') === 'dokter' ? 'dokter' : 'pbpjwa';
    $setor_jalur_id = isset($_POST['setor_jalur_id']) ? (int)$_POST['setor_jalur_id'] : 0;

    if (!empty($ids)) {
        try {
            $conn->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $execParams = $ids;
            $jalurFilterSql = '';
            $namaJalurText = '';

            if ($setor_jalur_id > 0) {
                $jalurFilterSql = ' AND jalur_id = ?';
                $execParams[] = $setor_jalur_id;
                $stmtNmJ = $conn->prepare("SELECT nama_jalur FROM jalur_wisata WHERE id = ?");
                $stmtNmJ->execute([$setor_jalur_id]);
                $nmJ = $stmtNmJ->fetchColumn();
                $stmtNmJ->closeCursor();
                if ($nmJ) $namaJalurText = " ({$nmJ})";
            }

            if ($setor_type === 'dokter') {
                $itemExistsSql = "EXISTS (SELECT 1 FROM booking_addons ba WHERE ba.booking_id = bookings.id AND (LOWER(ba.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba.nama_tiket) LIKE '%dokter%' OR LOWER(ba.nama_tiket) LIKE '%medis%' OR LOWER(ba.nama_tiket) LIKE '%sehat%'))";
                $sumItemCond = "(LOWER(ba.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba.nama_tiket) LIKE '%dokter%' OR LOWER(ba.nama_tiket) LIKE '%medis%' OR LOWER(ba.nama_tiket) LIKE '%sehat%')";
                $belumCond = "(sudah_setor_dokter = 0 OR sudah_setor_dokter IS NULL)";
                $updateColSql = "sudah_setor_dokter = 1, tanggal_setor_dokter = COALESCE(tanggal_setor_dokter, NOW())";
                $labelJenis = 'Cek Kesehatan (Dokter)';
            } else {
                $itemExistsSql = "EXISTS (SELECT 1 FROM booking_addons ba WHERE ba.booking_id = bookings.id AND LOWER(ba.nama_tiket) LIKE '%pbpjwa%')";
                $sumItemCond = "LOWER(ba.nama_tiket) LIKE '%pbpjwa%'";
                $belumCond = "(sudah_setor = 0 OR sudah_setor IS NULL)";
                $updateColSql = "sudah_setor = 1, tanggal_setor = COALESCE(tanggal_setor, NOW())";
                $labelJenis = 'PBPJWA (Admin Jalur)';
            }

            // Hitung nominal valid sebelum update agar info notifikasi akurat
            $sqlNom = "
                SELECT COALESCE(SUM(ba.subtotal), 0)
                FROM bookings
                JOIN booking_addons ba ON ba.booking_id = bookings.id
                WHERE bookings.id IN ($placeholders)
                  AND bookings.status_pembayaran = 'Paid'
                  AND $belumCond
                  AND $sumItemCond
                  $jalurFilterSql
            ";
            $stmtNom = $conn->prepare($sqlNom);
            $stmtNom->execute($execParams);
            $nominalDisetor = (float)$stmtNom->fetchColumn();
            $stmtNom->closeCursor();

            $sqlUpd = "
                UPDATE bookings
                SET $updateColSql
                WHERE id IN ($placeholders)
                  AND status_pembayaran = 'Paid'
                  AND $belumCond
                  AND $itemExistsSql
                  $jalurFilterSql
            ";
            $stmt = $conn->prepare($sqlUpd);
            $stmt->execute($execParams);
            $affected = $stmt->rowCount();
            $conn->commit();

            if ($affected > 0) {
                $rpStr = number_format($nominalDisetor, 0, ',', '.');
                $_SESSION['success'] = "{$affected} transaksi{$namaJalurText} (Total Rp {$rpStr}) berhasil ditandai Sudah Setor {$labelJenis}!";
            } else {
                $_SESSION['error'] = "Tidak ada transaksi yang diperbarui (mungkin sudah disetor sebelumnya atau tidak memiliki item {$labelJenis}).";
            }
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $_SESSION['error'] = "Terjadi kesalahan saat memproses setoran massal. Silakan coba lagi.";
        }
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

// AJAX: Ambil daftar transaksi Expired untuk Pop-up Hapus Massal Expired - Super Admin / Bendahara / Admin Jalur
if (isset($_GET['ajax_expired_list']) && $canDeleteExpired) {
    header('Content-Type: application/json');
    try {
        $reqJalurExp = isset($_GET['jalur_id']) ? (int)$_GET['jalur_id'] : 0;
        $expWhere = "WHERE b.status_pembayaran = 'Expired'";
        $expParams = [];

        if ($isAdminJalur) {
            if (empty($myJalurIds)) {
                echo json_encode(['status' => 'success', 'items' => []]);
                exit;
            }
            if ($reqJalurExp > 0 && in_array($reqJalurExp, $myJalurIds, true)) {
                $expWhere .= " AND b.jalur_id = ?";
                $expParams[] = $reqJalurExp;
            } else {
                $inJ = implode(',', array_fill(0, count($myJalurIds), '?'));
                $expWhere .= " AND b.jalur_id IN ($inJ)";
                $expParams = array_merge($expParams, $myJalurIds);
            }
        } elseif ($reqJalurExp > 0) {
            $expWhere .= " AND b.jalur_id = ?";
            $expParams[] = $reqJalurExp;
        }

        $sqlExp = "
            SELECT b.id, b.kode_booking, b.created_at, b.tanggal_masuk, b.total_pembayaran,
                   COALESCE(j.nama_jalur, '-') AS nama_jalur,
                   (SELECT COUNT(*) FROM peserta p1 WHERE p1.booking_id = b.id) AS jumlah_peserta,
                   (SELECT p2.nama_lengkap FROM peserta p2 WHERE p2.booking_id = b.id ORDER BY p2.is_ketua DESC, p2.id ASC LIMIT 1) AS nama_ketua
            FROM bookings b
            LEFT JOIN jalur_wisata j ON b.jalur_id = j.id
            $expWhere
            ORDER BY b.created_at ASC, b.id ASC
        ";
        $stmtExp = $conn->prepare($sqlExp);
        $stmtExp->execute($expParams);
        $rows = [];
        foreach ($stmtExp->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => (int)$r['id'],
                'kode_booking' => $r['kode_booking'],
                'nama_jalur' => $r['nama_jalur'],
                'nama_ketua' => $r['nama_ketua'] ?: '-',
                'jumlah_peserta' => (int)$r['jumlah_peserta'],
                'created_at' => !empty($r['created_at']) ? date('d M Y H:i', strtotime($r['created_at'])) : '-',
                'tanggal_masuk' => !empty($r['tanggal_masuk']) ? date('d M Y', strtotime($r['tanggal_masuk'])) : '-',
                'total_pembayaran' => (float)$r['total_pembayaran'],
            ];
        }
        $stmtExp->closeCursor();
        echo json_encode(['status' => 'success', 'items' => $rows]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Gagal memuat daftar booking Expired.']);
    }
    exit;
}

// Proses Hapus Massal Booking Expired (Aman dalam Transaksi DB, hanya status Expired)
if (isset($_POST['bulk_delete_expired']) && $canDeleteExpired) {
    $ids = isset($_POST['expired_ids']) && is_array($_POST['expired_ids']) ? array_map('intval', $_POST['expired_ids']) : [];
    $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));

    if (!empty($ids)) {
        try {
            $conn->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $checkParams = $ids;
            $jalurScopeSql = '';
            if ($isAdminJalur) {
                if (empty($myJalurIds)) {
                    throw new Exception("Akses jalur tidak ditemukan.");
                }
                $inMyJ = implode(',', array_fill(0, count($myJalurIds), '?'));
                $jalurScopeSql = " AND jalur_id IN ($inMyJ)";
                $checkParams = array_merge($checkParams, $myJalurIds);
            }

            // Ambil hanya ID yang BENAR-BENAR berstatus Expired (dan dalam jalur akses jika Admin Jalur)
            $stmtValidExp = $conn->prepare("SELECT id, bukti_bayar FROM bookings WHERE id IN ($placeholders) AND status_pembayaran = 'Expired' $jalurScopeSql");
            $stmtValidExp->execute($checkParams);
            $validRows = $stmtValidExp->fetchAll(PDO::FETCH_ASSOC);
            $stmtValidExp->closeCursor();

            $validIds = [];
            $filesToUnlink = [];
            foreach ($validRows as $vr) {
                $validIds[] = (int)$vr['id'];
                if (!empty($vr['bukti_bayar'])) {
                    $filesToUnlink[] = '../' . $vr['bukti_bayar'];
                }
            }

            if (!empty($validIds)) {
                $delPlaceholders = implode(',', array_fill(0, count($validIds), '?'));
                $conn->prepare("DELETE FROM peserta WHERE booking_id IN ($delPlaceholders)")->execute($validIds);
                $conn->prepare("DELETE FROM booking_addons WHERE booking_id IN ($delPlaceholders)")->execute($validIds);
                $stmtDelB = $conn->prepare("DELETE FROM bookings WHERE id IN ($delPlaceholders) AND status_pembayaran = 'Expired'");
                $stmtDelB->execute($validIds);
                $deletedCount = $stmtDelB->rowCount();
                $conn->commit();

                foreach ($filesToUnlink as $fp) {
                    if (file_exists($fp)) @unlink($fp);
                }
                $_SESSION['success'] = "{$deletedCount} data pendaftaran Expired berhasil dihapus secara permanen!";
            } else {
                $conn->rollBack();
                $_SESSION['error'] = "Tidak ada data Expired valid yang dapat dihapus.";
            }
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $_SESSION['error'] = "Terjadi kesalahan saat menghapus massal data Expired.";
        }
    } else {
        $_SESSION['error'] = "Pilih minimal satu data Expired untuk dihapus.";
    }
    header("Location: $redirectBack");
    exit;
}

// Proses Hapus Booking Expired (Satuan)
if (isset($_POST['delete_booking'])) {
    if (!$canDeleteExpired) {
        $_SESSION['error'] = "Akses ditolak! Anda tidak memiliki hak menghapus data pendaftaran.";
        header("Location: $redirectBack");
        exit;
    }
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
if ($isScopedJalur) {
    $jalurOptions = array_values(array_filter($jalurOptions, fn($j) => in_array((int)$j['id'], $myJalurIds, true)));
}

// Hitung jumlah booking Expired yang tersedia dalam hak akses (untuk badge tombol Hapus Massal Expired)
$totalExpiredAvail = 0;
if ($canDeleteExpired) {
    if ($isAdminJalur) {
        if (!empty($myJalurIds)) {
            $inExpCnt = implode(',', array_fill(0, count($myJalurIds), '?'));
            $stmtExpCnt = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE status_pembayaran = 'Expired' AND jalur_id IN ($inExpCnt)");
            $stmtExpCnt->execute($myJalurIds);
            $totalExpiredAvail = (int)$stmtExpCnt->fetchColumn();
            $stmtExpCnt->closeCursor();
        }
    } else {
        $stmtExpCnt = $conn->query("SELECT COUNT(*) FROM bookings WHERE status_pembayaran = 'Expired'");
        $totalExpiredAvail = $stmtExpCnt ? (int)$stmtExpCnt->fetchColumn() : 0;
    }
}

// Filter
if ($isScopedJalur) {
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
$allowedSetorFilters = $canValidate ? ['0', '1', 'pbpjwa_1', 'pbpjwa_0', 'dokter_1', 'dokter_0'] : ($isAdminMedis ? ['dokter_1', 'dokter_0'] : ['pbpjwa_1', 'pbpjwa_0']);
$filter_setor = (isset($_GET['status_setor']) && in_array($_GET['status_setor'], $allowedSetorFilters, true)) ? $_GET['status_setor'] : '';
$search_kode = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$qsParams = [];
parse_str($_SERVER['QUERY_STRING'] ?? '', $qsParams);
unset($qsParams['open_setor']);
$currentQueryString = http_build_query($qsParams);

$whereClause = "WHERE 1=1";
$params = [];

if (!empty($filter_jalur)) {
    $whereClause .= " AND b.jalur_id = ?";
    $params[] = $filter_jalur;
} elseif ($isScopedJalur) {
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
if ($filter_setor === '1' || $filter_setor === 'pbpjwa_1') {
    $whereClause .= " AND b.status_pembayaran = 'Paid' AND b.sudah_setor = 1 AND EXISTS (SELECT 1 FROM booking_addons ba_s WHERE ba_s.booking_id = b.id AND LOWER(ba_s.nama_tiket) LIKE '%pbpjwa%')";
} elseif ($filter_setor === '0' || $filter_setor === 'pbpjwa_0') {
    $whereClause .= " AND b.status_pembayaran = 'Paid' AND (b.sudah_setor = 0 OR b.sudah_setor IS NULL) AND EXISTS (SELECT 1 FROM booking_addons ba_s WHERE ba_s.booking_id = b.id AND LOWER(ba_s.nama_tiket) LIKE '%pbpjwa%')";
} elseif ($filter_setor === 'dokter_1') {
    $whereClause .= " AND b.status_pembayaran = 'Paid' AND b.sudah_setor_dokter = 1 AND EXISTS (SELECT 1 FROM booking_addons ba_s WHERE ba_s.booking_id = b.id AND (LOWER(ba_s.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba_s.nama_tiket) LIKE '%dokter%' OR LOWER(ba_s.nama_tiket) LIKE '%medis%' OR LOWER(ba_s.nama_tiket) LIKE '%sehat%'))";
} elseif ($filter_setor === 'dokter_0') {
    $whereClause .= " AND b.status_pembayaran = 'Paid' AND (b.sudah_setor_dokter = 0 OR b.sudah_setor_dokter IS NULL) AND EXISTS (SELECT 1 FROM booking_addons ba_s WHERE ba_s.booking_id = b.id AND (LOWER(ba_s.nama_tiket) LIKE '%kesehatan%' OR LOWER(ba_s.nama_tiket) LIKE '%dokter%' OR LOWER(ba_s.nama_tiket) LIKE '%medis%' OR LOWER(ba_s.nama_tiket) LIKE '%sehat%'))";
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

// Ambil rincian add-ons secara batch untuk seluruh booking yang tampil (gabungkan case-insensitive)
$bookingAddonsMap = [];
$kolomAddons = [];
$addonCanonicalMap = [];
if (!empty($bookings)) {
    $bookingIds = array_map(fn($bk) => (int)$bk['id'], $bookings);
    $inIds = implode(',', array_fill(0, count($bookingIds), '?'));
    $stmtBatchAddons = $conn->prepare("SELECT booking_id, nama_tiket, qty, subtotal FROM booking_addons WHERE booking_id IN ($inIds) ORDER BY id ASC");
    $stmtBatchAddons->execute($bookingIds);
    foreach ($stmtBatchAddons->fetchAll(PDO::FETCH_ASSOC) as $ba) {
        $bid = (int)$ba['booking_id'];
        $namaNorm = normalizeNamaTiket($ba['nama_tiket']);
        $namaKey = strtolower($namaNorm);
        if (!isset($addonCanonicalMap[$namaKey])) {
            $addonCanonicalMap[$namaKey] = $namaNorm;
        }
        $nama = $addonCanonicalMap[$namaKey];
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

// Lengkapi tiap booking dengan nominal Tiket Masuk, PBPJWA, Cek Kesehatan & peta item untuk splitting
foreach ($bookings as &$bk) {
    $bid = (int)$bk['id'];
    $addonsRow = $bookingAddonsMap[$bid] ?? [];
    $sumAddons = 0.0;
    $sumPbpjwa = 0.0;
    $sumDokter = 0.0;
    foreach ($addonsRow as $adNama => $adInfo) {
        $subVal = (float)$adInfo['subtotal'];
        $sumAddons += $subVal;
        $cat = getItemSetorCategory($adNama);
        if ($cat === 'pbpjwa') $sumPbpjwa += $subVal;
        elseif ($cat === 'dokter') $sumDokter += $subVal;
    }
    $bk['tiket_masuk'] = (float)$bk['total_pembayaran'] - $sumAddons;
    $bk['addons_map'] = $addonsRow;
    $bk['pbpjwa_subtotal'] = $sumPbpjwa;
    $bk['dokter_subtotal'] = $sumDokter;
}
unset($bk);

// Hitung ringkasan setoran (PBPJWA ke Admin Jalur & Cek Kesehatan ke Dokter) & split per item
$summaryPaidCount = 0;
$summaryPaidTotal = 0.0;
$summaryPbpjwaSetor = 0.0;
$summaryPbpjwaBelum = 0.0;
$summaryPbpjwaSetorCount = 0;
$summaryPbpjwaBelumCount = 0;
$summaryDokterSetor = 0.0;
$summaryDokterBelum = 0.0;
$summaryDokterSetorCount = 0;
$summaryDokterBelumCount = 0;

$splitItems = [
    '__tiket_masuk__' => [
        'label' => 'Tiket Masuk (WNI/WNA)',
        'kategori' => 'lainnya',
        'tujuan' => 'Kas / BTNGC',
        'qty' => 0,
        'total' => 0.0,
        'sudah_setor' => null,
        'belum_setor' => null,
    ]
];
foreach ($kolomAddons as $ka) {
    $cat = getItemSetorCategory($ka);
    $tujuan = 'Kas / Lainnya';
    if ($cat === 'pbpjwa') $tujuan = 'Setor ke Admin Jalur';
    elseif ($cat === 'dokter') $tujuan = 'Setor ke Dokter';
    elseif (stripos($ka, 'PNBP') !== false) $tujuan = 'Kas Negara (PNBP)';
    elseif (stripos($ka, 'Asuransi') !== false) $tujuan = 'Pihak Asuransi';

    $splitItems[$ka] = [
        'label' => $ka,
        'kategori' => $cat,
        'tujuan' => $tujuan,
        'qty' => 0,
        'total' => 0.0,
        'sudah_setor' => ($cat === 'pbpjwa' || $cat === 'dokter') ? 0.0 : null,
        'belum_setor' => ($cat === 'pbpjwa' || $cat === 'dokter') ? 0.0 : null,
    ];
}

if ($canValidate || $isAdminJalur || $isAdminMedis) {
    foreach ($bookings as $bk) {
        if ($bk['status_pembayaran'] === 'Paid') {
            $amt = (float)$bk['total_pembayaran'];
            $isSetorPbpjwa = !empty($bk['sudah_setor']);
            $isSetorDokter = !empty($bk['sudah_setor_dokter']);
            $summaryPaidCount++;
            $summaryPaidTotal += $amt;

            if ($bk['pbpjwa_subtotal'] > 0) {
                if ($isSetorPbpjwa) {
                    $summaryPbpjwaSetor += $bk['pbpjwa_subtotal'];
                    $summaryPbpjwaSetorCount++;
                } else {
                    $summaryPbpjwaBelum += $bk['pbpjwa_subtotal'];
                    $summaryPbpjwaBelumCount++;
                }
            }

            if ($bk['dokter_subtotal'] > 0) {
                if ($isSetorDokter) {
                    $summaryDokterSetor += $bk['dokter_subtotal'];
                    $summaryDokterSetorCount++;
                } else {
                    $summaryDokterBelum += $bk['dokter_subtotal'];
                    $summaryDokterBelumCount++;
                }
            }

            // Akumulasi Tiket Masuk
            $tm = (float)$bk['tiket_masuk'];
            $splitItems['__tiket_masuk__']['qty'] += (int)$bk['jumlah_peserta'];
            $splitItems['__tiket_masuk__']['total'] += $tm;

            // Akumulasi per item Add-on
            foreach ($bk['addons_map'] as $namaItem => $infoItem) {
                $sub = (float)$infoItem['subtotal'];
                $cat = $splitItems[$namaItem]['kategori'];
                $splitItems[$namaItem]['qty'] += (int)$infoItem['qty'];
                $splitItems[$namaItem]['total'] += $sub;
                if ($cat === 'pbpjwa') {
                    if ($isSetorPbpjwa) $splitItems[$namaItem]['sudah_setor'] += $sub;
                    else $splitItems[$namaItem]['belum_setor'] += $sub;
                } elseif ($cat === 'dokter') {
                    if ($isSetorDokter) $splitItems[$namaItem]['sudah_setor'] += $sub;
                    else $splitItems[$namaItem]['belum_setor'] += $sub;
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
            <?php elseif($isAdminMedis): ?>
                <h4 class="text-primary fw-bold mb-1"><i class="fas fa-stethoscope"></i> Data Pemeriksaan Kesehatan (Admin Medis)</h4>
                <p class="text-muted small mb-0">Pantau data pendaki, nominal pemeriksaan kesehatan, dan status setoran dari Bendahara.</p>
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
            <?php if(!$isScopedJalur || count($myJalurIds) > 1): ?>
            <div>
                <label class="small fw-bold text-secondary mb-1">Filter Jalur:</label>
                <select name="jalur_id" class="form-select form-select-sm border-secondary" style="min-width: 170px;">
                    <option value=""><?= $isScopedJalur ? 'Semua Jalur Anda' : 'Semua Jalur Wisata' ?></option>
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
                <select name="status_setor" class="form-select form-select-sm border-success" style="min-width: 195px;">
                    <option value="">Semua Setoran</option>
                    <option value="pbpjwa_1" <?= ($filter_setor === 'pbpjwa_1' || $filter_setor === '1') ? 'selected' : '' ?>>PBPJWA (Jalur): Sudah Setor</option>
                    <option value="pbpjwa_0" <?= ($filter_setor === 'pbpjwa_0' || $filter_setor === '0') ? 'selected' : '' ?>>PBPJWA (Jalur): Belum Setor</option>
                    <option value="dokter_1" <?= ($filter_setor === 'dokter_1') ? 'selected' : '' ?>>Kesehatan (Dokter): Sudah Setor</option>
                    <option value="dokter_0" <?= ($filter_setor === 'dokter_0') ? 'selected' : '' ?>>Kesehatan (Dokter): Belum Setor</option>
                </select>
            </div>
            <?php elseif($isAdminMedis): ?>
            <div>
                <label class="small fw-bold text-info mb-1">Status Setor Kesehatan:</label>
                <select name="status_setor" class="form-select form-select-sm border-info" style="min-width: 195px;">
                    <option value="">Semua Setoran Kesehatan</option>
                    <option value="dokter_1" <?= ($filter_setor === 'dokter_1') ? 'selected' : '' ?>>Sudah Disetor Bendahara</option>
                    <option value="dokter_0" <?= ($filter_setor === 'dokter_0') ? 'selected' : '' ?>>Belum Disetor Bendahara</option>
                </select>
            </div>
            <?php else: ?>
            <div>
                <label class="small fw-bold text-success mb-1">Status Setor PBPJWA:</label>
                <select name="status_setor" class="form-select form-select-sm border-success" style="min-width: 185px;">
                    <option value="">Semua Setoran PBPJWA</option>
                    <option value="pbpjwa_1" <?= ($filter_setor === 'pbpjwa_1') ? 'selected' : '' ?>>Sudah Disetor Bendahara</option>
                    <option value="pbpjwa_0" <?= ($filter_setor === 'pbpjwa_0') ? 'selected' : '' ?>>Belum Disetor Bendahara</option>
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
                <button type="button" class="btn btn-sm btn-success fw-bold px-3 shadow-sm" onclick="openSetorModal('pbpjwa')">
                    <i class="fas fa-hand-holding-usd me-1"></i> Proses Setor (Per Jalur)
                </button>
                <button type="button" class="btn btn-sm btn-outline-success fw-bold px-3" onclick="setorTerpilih('pbpjwa')" title="Setor manual dari baris yang dicentang di tabel">
                    <i class="fas fa-route"></i> Setor PBPJWA Terpilih
                </button>
                <button type="button" class="btn btn-sm btn-outline-info fw-bold px-3" onclick="setorTerpilih('dokter')" title="Setor manual dari baris yang dicentang di tabel">
                    <i class="fas fa-user-md"></i> Setor Dokter Terpilih
                </button>
                <?php endif; ?>
                <?php if($canDeleteExpired): ?>
                <button type="button" class="btn btn-sm btn-danger fw-bold px-3 shadow-sm" onclick="openBulkDeleteExpiredModal()" title="Hapus banyak data Expired sekaligus secara aman">
                    <i class="fas fa-trash-alt me-1"></i> Hapus Massal Expired (<?= $totalExpiredAvail ?>)
                </button>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <?php if($canValidate): ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm bg-white h-100">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Total Lunas (Sesuai Filter)</small>
                        <strong class="fs-5 text-primary" id="sumPaidTotal">Rp <?= number_format($summaryPaidTotal, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-primary rounded-pill px-3 py-2" id="sumPaidCount"><?= $summaryPaidCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm bg-white h-100 border-start border-4 border-success">
                <div class="card-body py-2 px-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <small class="text-success fw-bold"><i class="fas fa-route me-1"></i> Setor PBPJWA (ke Admin Jalur)</small>
                        <button type="button" class="btn btn-xs btn-success py-0 px-2 rounded-pill" style="font-size: 0.7rem;" onclick="openSetorModal('pbpjwa')">
                            <i class="fas fa-bolt me-1"></i>Setor Per Jalur
                        </button>
                    </div>
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted">Sudah Setor (<span id="sumPbpjwaSetorCount"><?= $summaryPbpjwaSetorCount ?></span>):</span>
                        <strong class="text-success" id="sumPbpjwaSetor">Rp <?= number_format($summaryPbpjwaSetor, 0, ',', '.') ?></strong>
                    </div>
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted">Belum Setor (<span id="sumPbpjwaBelumCount"><?= $summaryPbpjwaBelumCount ?></span>):</span>
                        <strong class="text-warning" id="sumPbpjwaBelum">Rp <?= number_format($summaryPbpjwaBelum, 0, ',', '.') ?></strong>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm bg-white h-100 border-start border-4 border-info">
                <div class="card-body py-2 px-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <small class="text-info fw-bold"><i class="fas fa-user-md me-1"></i> Setor Cek Kesehatan (ke Dokter)</small>
                        <button type="button" class="btn btn-xs btn-info text-white py-0 px-2 rounded-pill" style="font-size: 0.7rem;" onclick="openSetorModal('dokter')">
                            <i class="fas fa-bolt me-1"></i>Setor Per Jalur
                        </button>
                    </div>
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted">Sudah Setor (<span id="sumDokterSetorCount"><?= $summaryDokterSetorCount ?></span>):</span>
                        <strong class="text-success" id="sumDokterSetor">Rp <?= number_format($summaryDokterSetor, 0, ',', '.') ?></strong>
                    </div>
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted">Belum Setor (<span id="sumDokterBelumCount"><?= $summaryDokterBelumCount ?></span>):</span>
                        <strong class="text-warning" id="sumDokterBelum">Rp <?= number_format($summaryDokterBelum, 0, ',', '.') ?></strong>
                    </div>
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
                                <th style="width: 190px;">Tujuan Split</th>
                                <th class="text-center" style="width: 100px;">Total Qty</th>
                                <th class="text-end" style="width: 170px;">Total Lunas (Rp)</th>
                                <th class="text-end text-success" style="width: 170px;">Sudah Setor (Rp)</th>
                                <th class="text-end text-warning pe-3" style="width: 170px;">Belum Setor (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($splitItems as $itemKey => $itemData): ?>
                                <?php if ($itemKey !== '__tiket_masuk__' && $itemData['total'] <= 0) continue; ?>
                                <tr data-split-key="<?= htmlspecialchars($itemKey) ?>" data-split-cat="<?= htmlspecialchars($itemData['kategori']) ?>">
                                    <td class="ps-3 fw-bold text-dark">
                                        <i class="fas <?= $itemKey === '__tiket_masuk__' ? 'fa-ticket-alt text-primary' : ($itemData['kategori'] === 'pbpjwa' ? 'fa-route text-success' : ($itemData['kategori'] === 'dokter' ? 'fa-user-md text-info' : 'fa-tag text-secondary')) ?> me-1"></i>
                                        <?= htmlspecialchars($itemData['label']) ?>
                                    </td>
                                    <td>
                                        <?php if ($itemData['kategori'] === 'pbpjwa'): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fas fa-route me-1"></i>Setor ke Admin Jalur</span>
                                        <?php elseif ($itemData['kategori'] === 'dokter'): ?>
                                            <span class="badge bg-info-subtle text-info border border-info-subtle"><i class="fas fa-user-md me-1"></i>Setor ke Dokter</span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border"><?= htmlspecialchars($itemData['tujuan']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center"><?= number_format($itemData['qty'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold">Rp <?= number_format($itemData['total'], 0, ',', '.') ?></td>
                                    <td class="text-end fw-bold text-success split-setor">
                                        <?= $itemData['sudah_setor'] !== null ? ('Rp ' . number_format($itemData['sudah_setor'], 0, ',', '.')) : '<span class="text-muted fw-normal">-</span>' ?>
                                    </td>
                                    <td class="text-end fw-bold text-warning pe-3 split-belum">
                                        <?= $itemData['belum_setor'] !== null ? ('Rp ' . number_format($itemData['belum_setor'], 0, ',', '.')) : '<span class="text-muted fw-normal">-</span>' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td class="ps-3" colspan="3">TOTAL UANG MASUK (PAID) &amp; TOTAL SETORAN JALUR + DOKTER</td>
                                <td class="text-end text-primary" id="splitGrandTotal">Rp <?= number_format($summaryPaidTotal, 0, ',', '.') ?></td>
                                <td class="text-end text-success" id="splitGrandSetor">Rp <?= number_format($summaryPbpjwaSetor + $summaryDokterSetor, 0, ',', '.') ?></td>
                                <td class="text-end text-warning pe-3" id="splitGrandBelum">Rp <?= number_format($summaryPbpjwaBelum + $summaryDokterBelum, 0, ',', '.') ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php elseif($isAdminMedis): ?>
    <!-- Ringkasan Dana Pemeriksaan Kesehatan Khusus Admin Medis -->
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-primary">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Total Dana Kesehatan (Sesuai Filter)</small>
                        <strong class="fs-5 text-primary">Rp <?= number_format($summaryDokterSetor + $summaryDokterBelum, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-primary rounded-pill px-3 py-2"><?= $summaryDokterSetorCount + $summaryDokterBelumCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-info">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Kesehatan Sudah Disetor Bendahara</small>
                        <strong class="fs-5 text-info">Rp <?= number_format($summaryDokterSetor, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-info text-dark rounded-pill px-3 py-2"><?= $summaryDokterSetorCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-warning">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Kesehatan Belum Disetor Bendahara</small>
                        <strong class="fs-5 text-warning">Rp <?= number_format($summaryDokterBelum, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-warning text-dark rounded-pill px-3 py-2"><?= $summaryDokterBelumCount ?> Transaksi</span>
                </div>
            </div>
        </div>
    </div>
    <?php else: ?>
    <!-- Ringkasan Dana PBPJWA Khusus Admin Jalur -->
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-primary">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">Total Dana PBPJWA (Sesuai Filter)</small>
                        <strong class="fs-5 text-primary">Rp <?= number_format($summaryPbpjwaSetor + $summaryPbpjwaBelum, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-primary rounded-pill px-3 py-2"><?= $summaryPbpjwaSetorCount + $summaryPbpjwaBelumCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-success">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">PBPJWA Sudah Disetor Bendahara</small>
                        <strong class="fs-5 text-success">Rp <?= number_format($summaryPbpjwaSetor, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-success rounded-pill px-3 py-2"><?= $summaryPbpjwaSetorCount ?> Transaksi</span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm bg-white border-start border-4 border-warning">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted fw-bold d-block">PBPJWA Belum Disetor Bendahara</small>
                        <strong class="fs-5 text-warning">Rp <?= number_format($summaryPbpjwaBelum, 0, ',', '.') ?></strong>
                    </div>
                    <span class="badge bg-warning text-dark rounded-pill px-3 py-2"><?= $summaryPbpjwaBelumCount ?> Transaksi</span>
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
                            <th><?= $isAdminJalur ? 'Dana PBPJWA (Rp)' : ($isAdminMedis ? 'Dana Kesehatan (Rp)' : 'Tagihan (Rp)') ?></th>
                            <th>Status Kunjungan</th>
                            <th>Status &amp; Tgl Bayar</th>
                            <?php if($canValidate): ?>
                            <th class="text-center" style="min-width: 215px;">Status Setor (Jalur &amp; Dokter)</th>
                            <?php elseif($isAdminMedis): ?>
                            <th class="text-center">Setor Kesehatan</th>
                            <?php else: ?>
                            <th class="text-center">Setor PBPJWA</th>
                            <?php endif; ?>
                            <th class="pe-4"><?= $canValidate ? 'Aksi / Bukti' : 'Aksi' ?></th>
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
                                <?php if ($isAdminJalur): ?>
                                    <?php if ($b['pbpjwa_subtotal'] > 0): ?>
                                        <div class="fw-bold text-success">Rp <?= number_format($b['pbpjwa_subtotal'], 0, ',', '.') ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem; line-height: 1.35;">
                                            <?php foreach ($b['addons_map'] as $adNama => $adInfo): ?>
                                                <?php if (getItemSetorCategory($adNama) === 'pbpjwa'): ?>
                                                    <div>&bull; <?= htmlspecialchars($adNama) ?> (x<?= (int)$adInfo['qty'] ?>)</div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small">Rp 0</span>
                                    <?php endif; ?>
                                <?php elseif ($isAdminMedis): ?>
                                    <?php if ($b['dokter_subtotal'] > 0): ?>
                                        <div class="fw-bold text-primary">Rp <?= number_format($b['dokter_subtotal'], 0, ',', '.') ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem; line-height: 1.35;">
                                            <?php foreach ($b['addons_map'] as $adNama => $adInfo): ?>
                                                <?php if (getItemSetorCategory($adNama) === 'dokter'): ?>
                                                    <div>&bull; <?= htmlspecialchars($adNama) ?> (x<?= (int)$adInfo['qty'] ?>)</div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted small">Rp 0</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div class="fw-bold text-dark">Rp <?= number_format($b['total_pembayaran'], 0, ',', '.') ?></div>
                                    <div class="text-muted" style="font-size: 0.75rem; line-height: 1.35;">
                                        <?php if ($b['tiket_masuk'] > 0): ?>
                                            <div>&bull; Tiket Masuk: <span class="text-dark">Rp <?= number_format($b['tiket_masuk'], 0, ',', '.') ?></span></div>
                                        <?php endif; ?>
                                        <?php foreach ($b['addons_map'] as $adNama => $adInfo): ?>
                                            <div>&bull; <?= htmlspecialchars($adNama) ?> (x<?= (int)$adInfo['qty'] ?>): <span class="text-dark">Rp <?= number_format($adInfo['subtotal'], 0, ',', '.') ?></span></div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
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
                            <td>
                                <?php if($b['status_pembayaran'] === 'Paid'): ?>
                                    <?php
                                    $isSetorPbpjwa = !empty($b['sudah_setor']);
                                    $isSetorDokter = !empty($b['sudah_setor_dokter']);
                                    $pbpjwaBreakdown = [];
                                    $dokterBreakdown = [];
                                    foreach ($b['addons_map'] as $adNama => $adInfo) {
                                        $catItem = getItemSetorCategory($adNama);
                                        if ($catItem === 'pbpjwa') $pbpjwaBreakdown[$adNama] = (float)$adInfo['subtotal'];
                                        elseif ($catItem === 'dokter') $dokterBreakdown[$adNama] = (float)$adInfo['subtotal'];
                                    }
                                    ?>
                                    <?php if ($b['pbpjwa_subtotal'] > 0 || $b['dokter_subtotal'] > 0): ?>
                                    <div class="d-flex flex-column gap-2" style="min-width: 195px;">
                                        <?php if ($b['pbpjwa_subtotal'] > 0): ?>
                                        <div class="border rounded px-2 py-1 bg-white">
                                            <div class="d-flex justify-content-between align-items-center gap-2">
                                                <div class="text-start">
                                                    <div class="fw-bold text-success" style="font-size: 0.72rem;"><i class="fas fa-route"></i> PBPJWA (Jalur)</div>
                                                    <div class="text-dark fw-semibold" style="font-size: 0.74rem;">Rp <?= number_format($b['pbpjwa_subtotal'], 0, ',', '.') ?></div>
                                                </div>
                                                <div class="d-flex flex-column align-items-end">
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input setor-checkbox" type="checkbox" role="switch"
                                                            id="setorCheck_pbpjwa_<?= $b['id'] ?>"
                                                            data-type="pbpjwa"
                                                            data-id="<?= $b['id'] ?>"
                                                            data-amount="<?= (float)$b['pbpjwa_subtotal'] ?>"
                                                            data-breakdown='<?= htmlspecialchars(json_encode($pbpjwaBreakdown), ENT_QUOTES, 'UTF-8') ?>'
                                                            <?= $isSetorPbpjwa ? 'checked' : '' ?>
                                                            style="cursor: pointer; width: 2.2em; height: 1.15em;">
                                                    </div>
                                                    <span id="setorLabel_pbpjwa_<?= $b['id'] ?>" class="badge mt-1 <?= $isSetorPbpjwa ? 'bg-success' : 'bg-secondary' ?>" style="font-size: 0.65rem;">
                                                        <?= $isSetorPbpjwa ? 'Sudah' : 'Belum' ?>
                                                    </span>
                                                </div>
                                            </div>
                                            <small id="setorTime_pbpjwa_<?= $b['id'] ?>" class="text-muted d-block text-end" style="font-size: 0.65rem;">
                                                <?= ($isSetorPbpjwa && !empty($b['tanggal_setor'])) ? date('d M Y H:i', strtotime($b['tanggal_setor'])) : '' ?>
                                            </small>
                                        </div>
                                        <?php endif; ?>

                                        <?php if ($b['dokter_subtotal'] > 0): ?>
                                        <div class="border rounded px-2 py-1 bg-white">
                                            <div class="d-flex justify-content-between align-items-center gap-2">
                                                <div class="text-start">
                                                    <div class="fw-bold text-info" style="font-size: 0.72rem;"><i class="fas fa-user-md"></i> Kesehatan (Dokter)</div>
                                                    <div class="text-dark fw-semibold" style="font-size: 0.74rem;">Rp <?= number_format($b['dokter_subtotal'], 0, ',', '.') ?></div>
                                                </div>
                                                <div class="d-flex flex-column align-items-end">
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input setor-checkbox" type="checkbox" role="switch"
                                                            id="setorCheck_dokter_<?= $b['id'] ?>"
                                                            data-type="dokter"
                                                            data-id="<?= $b['id'] ?>"
                                                            data-amount="<?= (float)$b['dokter_subtotal'] ?>"
                                                            data-breakdown='<?= htmlspecialchars(json_encode($dokterBreakdown), ENT_QUOTES, 'UTF-8') ?>'
                                                            <?= $isSetorDokter ? 'checked' : '' ?>
                                                            style="cursor: pointer; width: 2.2em; height: 1.15em;">
                                                    </div>
                                                    <span id="setorLabel_dokter_<?= $b['id'] ?>" class="badge mt-1 <?= $isSetorDokter ? 'bg-info text-dark' : 'bg-secondary' ?>" style="font-size: 0.65rem;">
                                                        <?= $isSetorDokter ? 'Sudah' : 'Belum' ?>
                                                    </span>
                                                </div>
                                            </div>
                                            <small id="setorTime_dokter_<?= $b['id'] ?>" class="text-muted d-block text-end" style="font-size: 0.65rem;">
                                                <?= ($isSetorDokter && !empty($b['tanggal_setor_dokter'])) ? date('d M Y H:i', strtotime($b['tanggal_setor_dokter'])) : '' ?>
                                            </small>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php else: ?>
                                        <div class="text-center"><span class="text-muted small">-</span></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div class="text-center"><span class="text-muted small">-</span></div>
                                <?php endif; ?>
                            </td>
                            <?php elseif($isAdminMedis): ?>
                            <td class="text-center">
                                <?php if($b['status_pembayaran'] === 'Paid' && $b['dokter_subtotal'] > 0): ?>
                                    <?php if(!empty($b['sudah_setor_dokter'])): ?>
                                        <span class="badge bg-info text-dark"><i class="fas fa-check"></i> Sudah Disetor</span>
                                        <?php if(!empty($b['tanggal_setor_dokter'])): ?>
                                            <br><small class="text-muted" style="font-size: 0.7rem;"><?= date('d M Y H:i', strtotime($b['tanggal_setor_dokter'])) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> Belum Disetor</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <?php else: ?>
                            <td class="text-center">
                                <?php if($b['status_pembayaran'] === 'Paid' && $b['pbpjwa_subtotal'] > 0): ?>
                                    <?php if(!empty($b['sudah_setor'])): ?>
                                        <span class="badge bg-success"><i class="fas fa-check"></i> Sudah Disetor</span>
                                        <?php if(!empty($b['tanggal_setor'])): ?>
                                            <br><small class="text-muted" style="font-size: 0.7rem;"><?= date('d M Y H:i', strtotime($b['tanggal_setor'])) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark"><i class="fas fa-clock"></i> Belum Disetor</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td class="pe-4">
                                <button type="button" class="btn btn-sm btn-primary text-white rounded-pill px-3 mb-1" data-bs-toggle="modal" data-bs-target="#modalPeserta<?= $b['id'] ?>">
                                    <i class="fas fa-users"></i> Detail
                                </button>
                                <?php if($canValidate && $b['bukti_bayar']): ?>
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
                                <?php if($canDeleteExpired && $b['status_pembayaran'] === 'Expired'): ?>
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
                            <tr><td colspan="10" class="text-center py-5 text-muted">Belum ada data pendaftaran.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Pop-up Lihat Bukti Dipindah ke Bawah Luar Tabel (Khusus Super Admin & Bendahara) -->
<?php foreach($bookings as $b): ?>
<?php if($canValidate && $b['bukti_bayar']): ?>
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
                                    <?php if (!$isAdminMedis): ?>
                                    <tr>
                                        <td class="text-muted">Status Setor PBPJWA</td>
                                        <td>:
                                            <?php if ($b['status_pembayaran'] === 'Paid' && $b['pbpjwa_subtotal'] > 0): ?>
                                                <?php if (!empty($b['sudah_setor'])): ?>
                                                    <span class="badge bg-success"><i class="fas fa-check"></i> Sudah Setor Jalur</span>
                                                    <?php if (!empty($b['tanggal_setor'])): ?>
                                                        <small class="text-muted">(<?= date('d M Y H:i', strtotime($b['tanggal_setor'])) ?>)</small>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span class="badge bg-warning text-dark">Belum Setor Jalur</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($canValidate || $isAdminMedis): ?>
                                    <tr>
                                        <td class="text-muted">Status Setor Kesehatan</td>
                                        <td>:
                                            <?php if ($b['status_pembayaran'] === 'Paid' && $b['dokter_subtotal'] > 0): ?>
                                                <?php if (!empty($b['sudah_setor_dokter'])): ?>
                                                    <span class="badge bg-info text-dark"><i class="fas fa-check"></i> Sudah Setor Dokter</span>
                                                    <?php if (!empty($b['tanggal_setor_dokter'])): ?>
                                                        <small class="text-muted">(<?= date('d M Y H:i', strtotime($b['tanggal_setor_dokter'])) ?>)</small>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Belum Setor Dokter</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($canValidate): ?>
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
                                    <?php endif; ?>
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
                        <i class="fas fa-receipt me-1"></i> <?= $isAdminJalur ? 'Rincian Dana PBPJWA Jalur' : ($isAdminMedis ? 'Rincian Dana Pemeriksaan Kesehatan' : 'Rincian Pembayaran per Item') ?>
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
                                    <?php if (!$isAdminJalur && !$isAdminMedis): ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-dark">
                                            <i class="fas fa-ticket-alt text-primary me-1"></i> Tiket Masuk (WNI/WNA)
                                        </td>
                                        <td class="text-end text-muted">-</td>
                                        <td class="text-center"><?= count($pesertaList) ?> Org &times; <?= $durasiBooking ?> Hari</td>
                                        <td class="text-end pe-3 fw-bold">Rp <?= number_format($b['tiket_masuk'], 0, ',', '.') ?></td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php
                                    $shownModalItems = 0;
                                    foreach($addonList as $ad):
                                        $adCat = getItemSetorCategory($ad['nama_tiket']);
                                        if ($isAdminJalur && $adCat !== 'pbpjwa') continue;
                                        if ($isAdminMedis && $adCat !== 'dokter') continue;
                                        $shownModalItems++;
                                    ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-secondary">
                                            <i class="fas <?= $adCat === 'pbpjwa' ? 'fa-route text-success' : ($adCat === 'dokter' ? 'fa-user-md text-info' : 'fa-tag text-secondary') ?> me-1"></i>
                                            <?= htmlspecialchars($ad['nama_tiket']) ?>
                                            <?php if (!$isAdminJalur && !$isAdminMedis && $adCat === 'pbpjwa'): ?>
                                                <span class="badge bg-success-subtle text-success ms-1" style="font-size: 0.68rem;">Setor Jalur</span>
                                            <?php elseif (!$isAdminJalur && !$isAdminMedis && $adCat === 'dokter'): ?>
                                                <span class="badge bg-info-subtle text-info ms-1" style="font-size: 0.68rem;">Setor Dokter</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">Rp <?= number_format((float)$ad['harga_satuan'], 0, ',', '.') ?></td>
                                        <td class="text-center"><?= (int)$ad['qty'] ?></td>
                                        <td class="text-end pe-3 fw-bold text-dark">Rp <?= number_format((float)$ad['subtotal'], 0, ',', '.') ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (($isAdminJalur || $isAdminMedis) && $shownModalItems === 0): ?>
                                    <tr>
                                        <td colspan="4" class="text-center text-muted py-2">Tidak ada item <?= $isAdminMedis ? 'Pemeriksaan Kesehatan' : 'PBPJWA' ?> pada transaksi ini.</td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot class="table-light">
                                    <tr>
                                        <td colspan="3" class="text-end fw-bold"><?= $isAdminJalur ? 'TOTAL DANA PBPJWA' : ($isAdminMedis ? 'TOTAL DANA PEMERIKSAAN KESEHATAN' : 'TOTAL TAGIHAN PEMBAYARAN') ?></td>
                                        <td class="text-end pe-3 fw-bold text-success fs-6">Rp <?= number_format((float)($isAdminJalur ? $b['pbpjwa_subtotal'] : ($isAdminMedis ? $b['dokter_subtotal'] : $b['total_pembayaran'])), 0, ',', '.') ?></td>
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

<!-- Modal Pop-up Proses Setor Massal Per Jalur (Auto-Select Belum Setor) -->
<div class="modal fade" id="modalSetorPerJalur" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <form method="POST" action="bookings.php" id="formModalSetorPerJalur" class="modal-content border-0 shadow-lg">
            <input type="hidden" name="bulk_setor" value="1">
            <input type="hidden" name="setor_type" id="modalSetorTypeInput" value="pbpjwa">
            <input type="hidden" name="setor_jalur_id" id="modalSetorJalurIdInput" value="">
            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">

            <div class="modal-header bg-success text-white" id="modalSetorHeader">
                <div>
                    <h5 class="modal-title fw-bold mb-0"><i class="fas fa-hand-holding-usd me-2"></i> Proses Setor Massal Per Jalur</h5>
                    <small class="opacity-75">Otomatis memilih seluruh transaksi lunas (Paid) yang belum disetor pada jalur terpilih.</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body bg-light">
                <!-- Pilihan Jenis Setoran & Jalur -->
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body py-3">
                        <div class="row g-3 align-items-end">
                            <div class="col-lg-4">
                                <label class="form-label small fw-bold text-dark mb-1">1. Jenis Setoran:</label>
                                <div class="btn-group w-100" role="group">
                                    <input type="radio" class="btn-check" name="modal_setor_type_radio" id="radioSetorPbpjwa" value="pbpjwa" checked autocomplete="off">
                                    <label class="btn btn-sm btn-outline-success fw-bold" for="radioSetorPbpjwa">
                                        <i class="fas fa-route me-1"></i> PBPJWA (Jalur)
                                    </label>
                                    <input type="radio" class="btn-check" name="modal_setor_type_radio" id="radioSetorDokter" value="dokter" autocomplete="off">
                                    <label class="btn btn-sm btn-outline-info fw-bold" for="radioSetorDokter">
                                        <i class="fas fa-user-md me-1"></i> Kesehatan (Dokter)
                                    </label>
                                </div>
                            </div>

                            <div class="col-lg-4">
                                <label class="form-label small fw-bold text-dark mb-1">2. Pilih Jalur Pendakian:</label>
                                <select id="modalSetorJalurSelect" class="form-select form-select-sm border-success fw-bold">
                                    <option value="">Memuat daftar jalur...</option>
                                </select>
                            </div>

                            <div class="col-lg-4">
                                <label class="form-label small fw-bold text-muted mb-1">3. Filter Tgl Bayar (Opsional):</label>
                                <div class="input-group input-group-sm">
                                    <input type="date" id="modalSetorPayFrom" class="form-control" title="Tgl Bayar Dari">
                                    <input type="date" id="modalSetorPayTo" class="form-control" title="Tgl Bayar Sampai">
                                    <button type="button" class="btn btn-outline-secondary" id="btnResetModalDate" title="Tampilkan Semua Tanggal">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Daftar Transaksi Belum Setor -->
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="small fw-bold text-dark" id="modalSetorListTitle">
                            <i class="fas fa-list-check text-success me-1"></i> Daftar Transaksi Belum Disetor
                        </span>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-warning text-dark" id="modalSetorTotalAvailBadge">0 Transaksi Belum Setor</span>
                            <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size: 0.75rem;" onclick="toggleAllModalSetor(true)">Pilih Semua</button>
                            <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2" style="font-size: 0.75rem;" onclick="toggleAllModalSetor(false)">Batal Semua</button>
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 340px; overflow-y: auto;">
                        <table class="table table-sm table-hover table-striped align-middle mb-0 small">
                            <thead class="table-dark sticky-top">
                                <tr>
                                    <th class="text-center" style="width: 42px;">
                                        <input type="checkbox" class="form-check-input" id="modalSetorCheckAll" checked title="Pilih / Batal Semua">
                                    </th>
                                    <th>Kode Booking</th>
                                    <th>Ketua Rombongan</th>
                                    <th class="text-center">Tgl Bayar</th>
                                    <th class="text-center">Tgl Naik</th>
                                    <th>Item Setoran</th>
                                    <th class="text-end pe-3">Nominal Setor (Rp)</th>
                                </tr>
                            </thead>
                            <tbody id="modalSetorTableBody">
                                <tr>
                                    <td colspan="7" class="text-center py-4 text-muted">Memuat data transaksi belum setor...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Ringkasan Total Transfer -->
                <div class="alert alert-success border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center mt-3 mb-0 py-2 px-3" id="modalSetorSummaryBox">
                    <div>
                        <div class="small text-muted">Tujuan Transfer: <strong class="text-dark" id="modalSetorTargetText">-</strong></div>
                        <div class="small">Transaksi Terpilih: <strong id="modalSetorSelectedCount">0</strong> transaksi siap ditandai sudah setor</div>
                    </div>
                    <div class="text-end">
                        <small class="text-muted d-block">Total Nominal yang Disetor:</small>
                        <strong class="fs-4 text-success" id="modalSetorSelectedTotal">Rp 0</strong>
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-white d-flex justify-content-between">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                <button type="button" class="btn btn-success fw-bold rounded-pill px-4" id="btnSubmitModalSetor" onclick="submitModalSetor()" disabled>
                    <i class="fas fa-check-double me-1"></i> Tandai Sudah Setor Sekarang
                </button>
            </div>
        </form>
    </div>
</div>

<form id="formSetorTerpilih" method="POST" action="bookings.php" style="display:none;">
    <input type="hidden" name="bulk_setor" value="1">
    <input type="hidden" name="setor_type" id="bulkSetorType" value="pbpjwa">
    <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">
    <div id="hiddenInputsSetor"></div>
</form>
<?php endif; ?>

<?php if($canDeleteExpired): ?>
<!-- Modal Pop-up Hapus Massal Data Expired -->
<div class="modal fade" id="modalHapusExpired" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <form method="POST" action="bookings.php" id="formBulkDeleteExpired" class="modal-content border-0 shadow-lg">
            <input type="hidden" name="bulk_delete_expired" value="1">
            <input type="hidden" name="return_query" value="<?= htmlspecialchars($currentQueryString) ?>">

            <div class="modal-header bg-danger text-white">
                <div>
                    <h5 class="modal-title fw-bold mb-0"><i class="fas fa-trash-alt me-2"></i> Hapus Massal Data Expired</h5>
                    <small class="opacity-75">Hanya data berstatus <strong>Expired</strong> yang tampil dan bisa dihapus. Data <strong>Paid</strong> &amp; <strong>Pending</strong> 100% aman.</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body bg-light">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 bg-white p-3 rounded border shadow-sm">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <?php if(!$isAdminJalur || count($myJalurIds) > 1): ?>
                        <label class="small fw-bold text-secondary mb-0">Filter Jalur:</label>
                        <select id="modalExpJalurSelect" class="form-select form-select-sm border-danger" style="min-width: 210px;" onchange="loadExpiredBookings()">
                            <option value="0"><?= $isAdminJalur ? 'Semua Jalur Anda' : 'Semua Jalur Wisata' ?></option>
                            <?php foreach($jalurOptions as $opt): ?>
                                <option value="<?= $opt['id'] ?>" <?= ($filter_jalur == $opt['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($opt['nama_jalur']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <span class="badge bg-danger rounded-pill px-3 py-2" id="modalExpAvailBadge">0 Data Expired</span>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-xs btn-outline-danger py-1 px-2 small" onclick="toggleAllExpired(true)">Pilih Semua</button>
                        <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 small" onclick="toggleAllExpired(false)">Batal Semua</button>
                    </div>
                </div>

                <div class="card border-0 shadow-sm">
                    <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                        <table class="table table-sm table-hover table-striped align-middle mb-0 small">
                            <thead class="table-dark sticky-top">
                                <tr>
                                    <th class="text-center" style="width: 42px;">
                                        <input type="checkbox" class="form-check-input" id="modalExpCheckAll" checked title="Pilih / Batal Semua">
                                    </th>
                                    <th>Kode Booking</th>
                                    <th>Jalur Pendakian</th>
                                    <th>Ketua &amp; Peserta</th>
                                    <th class="text-center">Tgl Daftar</th>
                                    <th class="text-center">Tgl Naik</th>
                                    <th class="text-end pe-3">Tagihan (Rp)</th>
                                </tr>
                            </thead>
                            <tbody id="modalExpTableBody">
                                <tr><td colspan="7" class="text-center py-4 text-muted">Memuat data booking Expired...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="alert alert-danger border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center mt-3 mb-0 py-2 px-3">
                    <div class="small">
                        <i class="fas fa-exclamation-triangle me-1"></i>
                        <strong>Perhatian:</strong> Penghapusan bersifat permanen (termasuk data peserta &amp; add-ons pada booking Expired terpilih).
                    </div>
                    <div class="fw-bold">
                        Terpilih: <span id="modalExpSelectedCount" class="fs-5">0</span> Data Expired
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-white d-flex justify-content-between">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                <button type="button" class="btn btn-danger fw-bold rounded-pill px-4" id="btnSubmitBulkDeleteExp" onclick="submitBulkDeleteExpired()" disabled>
                    <i class="fas fa-trash-alt me-1"></i> Hapus Permanen (0 Data)
                </button>
            </div>
        </form>
    </div>
</div>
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
        var pbpjwaSetor = 0, pbpjwaSetorCnt = 0, pbpjwaBelum = 0, pbpjwaBelumCnt = 0;
        var dokterSetor = 0, dokterSetorCnt = 0, dokterBelum = 0, dokterBelumCnt = 0;
        var itemTotals = {};

        document.querySelectorAll('.setor-checkbox').forEach(function(cb) {
            var type = cb.dataset.type || 'pbpjwa';
            var amt = parseFloat(cb.dataset.amount) || 0;
            var breakdown = {};
            try { breakdown = JSON.parse(cb.dataset.breakdown || '{}'); } catch (e) {}

            if (type === 'dokter') {
                if (cb.checked) { dokterSetor += amt; dokterSetorCnt++; }
                else { dokterBelum += amt; dokterBelumCnt++; }
            } else {
                if (cb.checked) { pbpjwaSetor += amt; pbpjwaSetorCnt++; }
                else { pbpjwaBelum += amt; pbpjwaBelumCnt++; }
            }

            Object.keys(breakdown).forEach(function(k) {
                if (!itemTotals[k]) itemTotals[k] = { setor: 0, belum: 0 };
                var val = parseFloat(breakdown[k]) || 0;
                if (cb.checked) itemTotals[k].setor += val;
                else itemTotals[k].belum += val;
            });
        });

        var setText = function(id, val) {
            var el = document.getElementById(id);
            if (el) el.textContent = val;
        };

        setText('sumPbpjwaSetor', formatRupiah(pbpjwaSetor));
        setText('sumPbpjwaSetorCount', pbpjwaSetorCnt);
        setText('sumPbpjwaBelum', formatRupiah(pbpjwaBelum));
        setText('sumPbpjwaBelumCount', pbpjwaBelumCnt);

        setText('sumDokterSetor', formatRupiah(dokterSetor));
        setText('sumDokterSetorCount', dokterSetorCnt);
        setText('sumDokterBelum', formatRupiah(dokterBelum));
        setText('sumDokterBelumCount', dokterBelumCnt);

        setText('splitGrandSetor', formatRupiah(pbpjwaSetor + dokterSetor));
        setText('splitGrandBelum', formatRupiah(pbpjwaBelum + dokterBelum));

        document.querySelectorAll('tr[data-split-key]').forEach(function(row) {
            var cat = row.getAttribute('data-split-cat');
            if (cat !== 'pbpjwa' && cat !== 'dokter') return;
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
            var type = checkbox.dataset.type || 'pbpjwa';
            var checked = checkbox.checked ? '1' : '0';
            checkbox.disabled = true;

            var formData = new FormData();
            formData.append('toggle_setor', '1');
            formData.append('booking_id', id);
            formData.append('setor_type', type);
            formData.append('sudah_setor', checked);

            fetch('bookings.php', {
                method: 'POST',
                body: formData
            })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                checkbox.disabled = false;
                if (data.status === 'success') {
                    var label = document.getElementById('setorLabel_' + type + '_' + id);
                    var timeEl = document.getElementById('setorTime_' + type + '_' + id);
                    if (data.sudah_setor == 1) {
                        label.className = 'badge mt-1 ' + (type === 'dokter' ? 'bg-info text-dark' : 'bg-success');
                        label.textContent = 'Sudah';
                        timeEl.textContent = data.tanggal_setor || '';
                    } else {
                        label.className = 'badge mt-1 bg-secondary';
                        label.textContent = 'Belum';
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

    function setorTerpilih(type) {
        type = (type === 'dokter') ? 'dokter' : 'pbpjwa';
        var checkboxes = document.querySelectorAll('.check-item:checked');
        if (checkboxes.length === 0) {
            Swal.fire('Perhatian', 'Pilih minimal satu data pembayaran (Paid) terlebih dahulu.', 'warning');
            return;
        }
        var labelTarget = type === 'dokter' ? 'Cek Kesehatan (ke Dokter)' : 'PBPJWA (ke Admin Jalur)';
        if (!confirm('Tandai ' + checkboxes.length + ' transaksi terpilih sebagai Sudah Setor ' + labelTarget + '?')) {
            return;
        }
        document.getElementById('bulkSetorType').value = type;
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

    // --- POP-UP PROSES SETOR MASSAL PER JALUR (AUTO-SELECT BELUM SETOR) ---
    var modalSetorInstance = null;
    var currentModalSetorType = 'pbpjwa';
    var currentModalJalurId = <?= (int)$filter_jalur ?>;
    var currentModalJalurMap = {};

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function(m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function openSetorModal(type, jalurIdOverride) {
        currentModalSetorType = (type === 'dokter') ? 'dokter' : 'pbpjwa';
        if (typeof jalurIdOverride !== 'undefined' && jalurIdOverride !== null) {
            currentModalJalurId = parseInt(jalurIdOverride, 10) || 0;
        }
        document.getElementById('radioSetorPbpjwa').checked = (currentModalSetorType === 'pbpjwa');
        document.getElementById('radioSetorDokter').checked = (currentModalSetorType === 'dokter');
        updateModalSetorTheme();

        var modalEl = document.getElementById('modalSetorPerJalur');
        if (!modalSetorInstance) {
            modalSetorInstance = new bootstrap.Modal(modalEl);
        }
        modalSetorInstance.show();
        loadBelumSetorData();
    }

    function updateModalSetorTheme() {
        var header = document.getElementById('modalSetorHeader');
        var sumBox = document.getElementById('modalSetorSummaryBox');
        var totalEl = document.getElementById('modalSetorSelectedTotal');
        var btnSubmit = document.getElementById('btnSubmitModalSetor');
        var selJalur = document.getElementById('modalSetorJalurSelect');
        document.getElementById('modalSetorTypeInput').value = currentModalSetorType;

        if (currentModalSetorType === 'dokter') {
            header.className = 'modal-header bg-info text-white';
            sumBox.className = 'alert alert-info border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center mt-3 mb-0 py-2 px-3';
            totalEl.className = 'fs-4 text-primary';
            btnSubmit.className = 'btn btn-info text-white fw-bold rounded-pill px-4';
            selJalur.className = 'form-select form-select-sm border-info fw-bold';
        } else {
            header.className = 'modal-header bg-success text-white';
            sumBox.className = 'alert alert-success border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center mt-3 mb-0 py-2 px-3';
            totalEl.className = 'fs-4 text-success';
            btnSubmit.className = 'btn btn-success fw-bold rounded-pill px-4';
            selJalur.className = 'form-select form-select-sm border-success fw-bold';
        }
    }

    function loadBelumSetorData() {
        var tbody = document.getElementById('modalSetorTableBody');
        var btnSubmit = document.getElementById('btnSubmitModalSetor');
        btnSubmit.disabled = true;
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin me-1"></i> Memuat transaksi belum setor...</td></tr>';

        var payFrom = document.getElementById('modalSetorPayFrom').value || '';
        var payTo = document.getElementById('modalSetorPayTo').value || '';
        var url = 'bookings.php?ajax_belum_setor=1'
            + '&setor_type=' + encodeURIComponent(currentModalSetorType)
            + '&jalur_id=' + encodeURIComponent(currentModalJalurId || 0)
            + '&pay_start_date=' + encodeURIComponent(payFrom)
            + '&pay_end_date=' + encodeURIComponent(payTo);

        fetch(url)
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.status !== 'success') {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-danger">' + escapeHtml(data.message || 'Gagal memuat data.') + '</td></tr>';
                    updateModalSetorSummary();
                    return;
                }

                // Isi dropdown jalur dengan info jumlah & nominal belum setor
                var sel = document.getElementById('modalSetorJalurSelect');
                sel.innerHTML = '';
                currentModalJalurMap = {};
                currentModalJalurId = parseInt(data.selected_jalur_id, 10) || 0;
                document.getElementById('modalSetorJalurIdInput').value = currentModalJalurId;

                (data.jalur_summary || []).forEach(function(j) {
                    currentModalJalurMap[j.id] = j.nama_jalur;
                    var opt = document.createElement('option');
                    opt.value = j.id;
                    if (j.jumlah_transaksi > 0) {
                        opt.textContent = j.nama_jalur + ' — ' + j.jumlah_transaksi + ' Trx Belum Setor (' + formatRupiah(j.total_nominal) + ')';
                    } else {
                        opt.textContent = j.nama_jalur + ' — Sudah Setor Semua (Rp 0)';
                    }
                    if (j.id === currentModalJalurId) opt.selected = true;
                    sel.appendChild(opt);
                });

                var items = data.items || [];
                document.getElementById('modalSetorTotalAvailBadge').textContent = items.length + ' Transaksi Belum Setor';
                var namaJalurAktif = currentModalJalurMap[currentModalJalurId] || '-';
                var labelJenis = currentModalSetorType === 'dokter' ? 'Cek Kesehatan (Dokter)' : 'PBPJWA (Admin Jalur)';
                document.getElementById('modalSetorListTitle').innerHTML =
                    '<i class="fas fa-list-check text-success me-1"></i> Belum Setor ' + escapeHtml(labelJenis) + ' — <strong>' + escapeHtml(namaJalurAktif) + '</strong>';

                if (items.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-success fw-bold"><i class="fas fa-check-circle me-1"></i> Semua transaksi pada jalur ' + escapeHtml(namaJalurAktif) + ' sudah disetor!</td></tr>';
                    document.getElementById('modalSetorCheckAll').checked = false;
                } else {
                    var html = '';
                    items.forEach(function(it) {
                        html += '<tr>'
                            + '<td class="text-center">'
                            + '<input type="checkbox" class="form-check-input modal-setor-cb" name="booking_ids[]" value="' + it.id + '" data-nominal="' + it.nominal + '" checked onchange="updateModalSetorSummary()">'
                            + '</td>'
                            + '<td><strong class="text-primary">' + escapeHtml(it.kode_booking) + '</strong></td>'
                            + '<td><strong>' + escapeHtml(it.nama_ketua) + '</strong><br><small class="text-muted">' + it.jumlah_peserta + ' Orang</small></td>'
                            + '<td class="text-center">' + escapeHtml(it.tanggal_bayar) + '</td>'
                            + '<td class="text-center">' + escapeHtml(it.tanggal_masuk) + '</td>'
                            + '<td><small>' + escapeHtml(it.rincian_item) + '</small></td>'
                            + '<td class="text-end pe-3 fw-bold text-dark">' + formatRupiah(it.nominal) + '</td>'
                            + '</tr>';
                    });
                    tbody.innerHTML = html;
                    document.getElementById('modalSetorCheckAll').checked = true;
                }
                updateModalSetorSummary();
            })
            .catch(function() {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-danger">Koneksi gagal saat mengambil data belum setor.</td></tr>';
                updateModalSetorSummary();
            });
    }

    function toggleAllModalSetor(checkedState) {
        var cbs = document.querySelectorAll('.modal-setor-cb');
        cbs.forEach(function(cb) { cb.checked = checkedState; });
        document.getElementById('modalSetorCheckAll').checked = (checkedState && cbs.length > 0);
        updateModalSetorSummary();
    }

    function updateModalSetorSummary() {
        var allCbs = document.querySelectorAll('.modal-setor-cb');
        var checkedCbs = document.querySelectorAll('.modal-setor-cb:checked');
        var totalNominal = 0;
        checkedCbs.forEach(function(cb) {
            totalNominal += parseFloat(cb.dataset.nominal) || 0;
        });

        var namaJalurAktif = currentModalJalurMap[currentModalJalurId] || '-';
        var targetLabel = currentModalSetorType === 'dokter'
            ? 'Dokter — Jalur ' + namaJalurAktif + ' (Cek Kesehatan)'
            : 'Admin Jalur ' + namaJalurAktif + ' (PBPJWA)';

        document.getElementById('modalSetorTargetText').textContent = targetLabel;
        document.getElementById('modalSetorSelectedCount').textContent = checkedCbs.length;
        document.getElementById('modalSetorSelectedTotal').textContent = formatRupiah(totalNominal);

        var checkAllEl = document.getElementById('modalSetorCheckAll');
        if (checkAllEl) {
            checkAllEl.checked = (allCbs.length > 0 && checkedCbs.length === allCbs.length);
        }

        var btnSubmit = document.getElementById('btnSubmitModalSetor');
        btnSubmit.disabled = (checkedCbs.length === 0);
        btnSubmit.innerHTML = '<i class="fas fa-check-double me-1"></i> Tandai Sudah Setor (' + checkedCbs.length + ' Trx)';
    }

    function submitModalSetor() {
        var checkedCbs = document.querySelectorAll('.modal-setor-cb:checked');
        if (checkedCbs.length === 0) {
            Swal.fire('Perhatian', 'Tidak ada transaksi yang dipilih untuk disetor.', 'warning');
            return;
        }
        var totalNominal = 0;
        checkedCbs.forEach(function(cb) { totalNominal += parseFloat(cb.dataset.nominal) || 0; });
        var namaJalurAktif = currentModalJalurMap[currentModalJalurId] || '-';
        var labelTujuan = currentModalSetorType === 'dokter'
            ? 'Dokter — Jalur ' + namaJalurAktif + ' (Cek Kesehatan)'
            : 'Admin Jalur ' + namaJalurAktif + ' (PBPJWA)';

        Swal.fire({
            icon: 'question',
            title: 'Konfirmasi Setoran',
            html: '<div class="text-start small">'
                + '<div class="mb-1"><strong>Tujuan:</strong> ' + escapeHtml(labelTujuan) + '</div>'
                + '<div class="mb-1"><strong>Jumlah Transaksi:</strong> ' + checkedCbs.length + ' transaksi</div>'
                + '<div class="mb-2"><strong>Total Nominal:</strong> <span class="text-success fw-bold fs-6">' + formatRupiah(totalNominal) + '</span></div>'
                + '<div class="text-muted">Pastikan dana sudah ditransfer sesuai nominal di atas.</div>'
                + '</div>',
            showCancelButton: true,
            confirmButtonColor: currentModalSetorType === 'dokter' ? '#0dcaf0' : '#198754',
            confirmButtonText: 'Ya, Tandai Sudah Setor!',
            cancelButtonText: 'Batal'
        }).then(function(result) {
            if (result.isConfirmed) {
                document.getElementById('btnSubmitModalSetor').disabled = true;
                document.getElementById('formModalSetorPerJalur').submit();
            }
        });
    }

    document.getElementById('radioSetorPbpjwa')?.addEventListener('change', function() {
        if (this.checked) {
            currentModalSetorType = 'pbpjwa';
            updateModalSetorTheme();
            loadBelumSetorData();
        }
    });
    document.getElementById('radioSetorDokter')?.addEventListener('change', function() {
        if (this.checked) {
            currentModalSetorType = 'dokter';
            updateModalSetorTheme();
            loadBelumSetorData();
        }
    });
    document.getElementById('modalSetorJalurSelect')?.addEventListener('change', function() {
        currentModalJalurId = parseInt(this.value, 10) || 0;
        document.getElementById('modalSetorJalurIdInput').value = currentModalJalurId;
        loadBelumSetorData();
    });
    document.getElementById('modalSetorPayFrom')?.addEventListener('change', loadBelumSetorData);
    document.getElementById('modalSetorPayTo')?.addEventListener('change', loadBelumSetorData);
    document.getElementById('btnResetModalDate')?.addEventListener('click', function() {
        document.getElementById('modalSetorPayFrom').value = '';
        document.getElementById('modalSetorPayTo').value = '';
        loadBelumSetorData();
    });
    document.getElementById('modalSetorCheckAll')?.addEventListener('change', function() {
        toggleAllModalSetor(this.checked);
    });

    <?php if (isset($_GET['open_setor']) && in_array($_GET['open_setor'], ['pbpjwa', 'dokter'], true)): ?>
    document.addEventListener('DOMContentLoaded', function() {
        openSetorModal(<?= json_encode($_GET['open_setor']) ?>, <?= (int)$filter_jalur ?>);
    });
    <?php endif; ?>
    <?php endif; ?>

    <?php if($canDeleteExpired): ?>
    // --- POP-UP HAPUS MASSAL DATA EXPIRED ---
    var modalHapusExpiredInstance = null;

    function escExpHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function(m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function fmtExpRp(angka) {
        return 'Rp ' + Math.round(angka || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function openBulkDeleteExpiredModal() {
        var modalEl = document.getElementById('modalHapusExpired');
        if (!modalHapusExpiredInstance) {
            modalHapusExpiredInstance = new bootstrap.Modal(modalEl);
        }
        modalHapusExpiredInstance.show();
        loadExpiredBookings();
    }

    function loadExpiredBookings() {
        var tbody = document.getElementById('modalExpTableBody');
        var btn = document.getElementById('btnSubmitBulkDeleteExp');
        btn.disabled = true;
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin me-1"></i> Memuat data Expired...</td></tr>';

        var selJalur = document.getElementById('modalExpJalurSelect');
        var jalurId = selJalur ? (selJalur.value || '0') : '0';

        fetch('bookings.php?ajax_expired_list=1&jalur_id=' + encodeURIComponent(jalurId))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.status !== 'success') {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-danger">' + escExpHtml(data.message || 'Gagal memuat data.') + '</td></tr>';
                    updateExpiredSummary();
                    return;
                }
                var items = data.items || [];
                document.getElementById('modalExpAvailBadge').textContent = items.length + ' Data Expired';

                if (items.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-success fw-bold"><i class="fas fa-check-circle me-1"></i> Tidak ada data booking Expired!</td></tr>';
                    document.getElementById('modalExpCheckAll').checked = false;
                } else {
                    var html = '';
                    items.forEach(function(it) {
                        html += '<tr>'
                            + '<td class="text-center">'
                            + '<input type="checkbox" class="form-check-input modal-exp-cb" name="expired_ids[]" value="' + it.id + '" checked onchange="updateExpiredSummary()">'
                            + '</td>'
                            + '<td><strong class="text-danger">' + escExpHtml(it.kode_booking) + '</strong></td>'
                            + '<td>' + escExpHtml(it.nama_jalur) + '</td>'
                            + '<td><strong>' + escExpHtml(it.nama_ketua) + '</strong><br><small class="text-muted">' + it.jumlah_peserta + ' Orang</small></td>'
                            + '<td class="text-center">' + escExpHtml(it.created_at) + '</td>'
                            + '<td class="text-center">' + escExpHtml(it.tanggal_masuk) + '</td>'
                            + '<td class="text-end pe-3">' + fmtExpRp(it.total_pembayaran) + '</td>'
                            + '</tr>';
                    });
                    tbody.innerHTML = html;
                    document.getElementById('modalExpCheckAll').checked = true;
                }
                updateExpiredSummary();
            })
            .catch(function() {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-danger">Koneksi gagal saat memuat data Expired.</td></tr>';
                updateExpiredSummary();
            });
    }

    function toggleAllExpired(state) {
        var cbs = document.querySelectorAll('.modal-exp-cb');
        cbs.forEach(function(cb) { cb.checked = state; });
        document.getElementById('modalExpCheckAll').checked = (state && cbs.length > 0);
        updateExpiredSummary();
    }

    function updateExpiredSummary() {
        var allCbs = document.querySelectorAll('.modal-exp-cb');
        var checkedCbs = document.querySelectorAll('.modal-exp-cb:checked');
        document.getElementById('modalExpSelectedCount').textContent = checkedCbs.length;
        var chkAll = document.getElementById('modalExpCheckAll');
        if (chkAll) chkAll.checked = (allCbs.length > 0 && checkedCbs.length === allCbs.length);
        var btn = document.getElementById('btnSubmitBulkDeleteExp');
        btn.disabled = (checkedCbs.length === 0);
        btn.innerHTML = '<i class="fas fa-trash-alt me-1"></i> Hapus Permanen (' + checkedCbs.length + ' Data)';
    }

    function submitBulkDeleteExpired() {
        var checkedCbs = document.querySelectorAll('.modal-exp-cb:checked');
        if (checkedCbs.length === 0) {
            Swal.fire('Perhatian', 'Pilih minimal satu data Expired untuk dihapus.', 'warning');
            return;
        }
        Swal.fire({
            icon: 'warning',
            title: 'Hapus ' + checkedCbs.length + ' Data Expired?',
            html: '<div class="text-start small">'
                + '<p class="mb-2">Anda akan menghapus permanen <strong>' + checkedCbs.length + ' transaksi berstatus Expired</strong> beserta data peserta terkait.</p>'
                + '<p class="mb-0 text-success"><i class="fas fa-shield-alt me-1"></i> Data berstatus <strong>Paid</strong> dan <strong>Pending</strong> tidak akan terpengaruh.</p>'
                + '</div>',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            confirmButtonText: 'Ya, Hapus Permanen!',
            cancelButtonText: 'Batal'
        }).then(function(result) {
            if (result.isConfirmed) {
                document.getElementById('btnSubmitBulkDeleteExp').disabled = true;
                document.getElementById('formBulkDeleteExpired').submit();
            }
        });
    }

    document.getElementById('modalExpCheckAll')?.addEventListener('change', function() {
        toggleAllExpired(this.checked);
    });
    <?php endif; ?>
</script>
</body>
</html>
