<?php
session_start();
require_once 'config.php';


// Ambil data jalur wisata yang berstatus Buka (1)
$stmt = $conn->query("SELECT * FROM jalur_wisata WHERE status = 1");
$jalurList = $stmt->fetchAll();

// Ambil data hari libur untuk perhitungan weekend/libur di sisi frontend
$stmtLibur = $conn->query("SELECT tanggal FROM hari_libur");
$liburList = $stmtLibur->fetchAll(PDO::FETCH_COLUMN);
$liburJson = json_encode($liburList);

// Ambil Pengaturan Tiket (Custom Ticket)
$stmtT = $conn->query("SELECT * FROM pengaturan_tiket LIMIT 1");
$setting = $stmtT ? $stmtT->fetch() : false;
if (!$setting) {
    $setting = [
        'syarat_ketentuan' => "1. Bawa sampah Anda turun kembali.\n2. Wajib lapor di pos pendakian.\n3. Jaga kelestarian alam."
    ];
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Formulir Registrasi Pendakian - TNGC</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_root) ?>">
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- FontAwesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">
    <!-- Google reCAPTCHA v3 -->
    <script src="https://www.google.com/recaptcha/api.js?render=6Lco0KQtAAAAAPnGlK6qYe_t2Su8dCN6ojFMUmju"></script>

    <style>
        :root {
            --primary: #10b981;
            --primary-dark: #047857;
            --bg-color: #f8fafc;
            --text-dark: #0f172a;
            --text-muted: #64748b;
        }

        body {
            background-color: var(--bg-color);
            font-family: 'Outfit', sans-serif;
            color: var(--text-dark);
        }

        .navbar-custom {
            background: rgba(15, 23, 42, 0.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            padding: 1rem 0;
        }

        .navbar-brand {
            font-weight: 700;
            color: white !important;
            transition: all 0.3s ease;
        }

        .navbar-brand:hover {
            color: var(--primary) !important;
        }

        .form-card {
            background: #fff;
            border-radius: 20px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            padding: 2rem;
            margin-bottom: 1.5rem;
            border: 1px solid rgba(0, 0, 0, 0.05);
        }

        .header-title {
            color: var(--text-dark);
            font-weight: 800;
            margin-bottom: 10px;
            letter-spacing: -0.5px;
        }

        .peserta-item {
            background: #fdfdfd;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 15px;
            transition: all 0.3s;
        }

        .peserta-item:hover {
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.05);
            border-color: var(--primary);
        }

        .qris-box {
            border: 2px dashed var(--primary);
            border-radius: 15px;
            background: rgba(16, 185, 129, 0.05);
            padding: 20px;
            text-align: center;
        }

        .btn-add {
            border-radius: 50px;
            font-weight: 600;
            padding: 8px 20px;
        }

        .text-success {
            color: var(--primary) !important;
        }

        .border-success {
            border-color: var(--primary) !important;
        }

        .bg-success {
            background-color: var(--primary) !important;
        }

        .btn-success {
            background-color: var(--primary);
            border-color: var(--primary);
        }

        .btn-success:hover {
            background-color: var(--primary-dark);
            border-color: var(--primary-dark);
        }

        .btn-outline-success {
            color: var(--primary);
            border-color: var(--primary);
        }

        .btn-outline-success:hover {
            background-color: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        /* Wizard Steps */
        .wizard-progress {
            display: flex;
            justify-content: space-between;
            margin-bottom: 30px;
            position: relative;
        }

        .wizard-progress::before {
            content: "";
            background-color: #e2e8f0;
            position: absolute;
            top: 50%;
            left: 0;
            transform: translateY(-50%);
            width: 100%;
            height: 4px;
            z-index: 1;
            border-radius: 2px;
        }

        .wizard-step-indicator {
            position: relative;
            z-index: 2;
            background-color: white;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            border: 4px solid #e2e8f0;
            color: #94a3b8;
            transition: all 0.3s ease;
        }

        .wizard-step-indicator.active {
            border-color: var(--primary);
            background-color: var(--primary);
            color: white;
            box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.2);
        }

        .wizard-step-indicator.completed {
            border-color: var(--primary);
            background-color: var(--primary);
            color: white;
        }

        .wizard-step-title {
            position: absolute;
            top: 45px;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.75rem;
            font-weight: 600;
            color: #64748b;
            white-space: nowrap;
        }

        .wizard-step-indicator.active .wizard-step-title {
            color: var(--primary);
        }

        .step-content {
            display: none;
            animation: fadeIn 0.4s ease-in-out;
        }

        .step-content.active {
            display: block;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>

<body>

    <nav class="navbar navbar-dark navbar-custom mb-5 shadow-sm sticky-top">
        <div class="container">
            <a class="navbar-brand" href="index.php"><i class="fas fa-arrow-left me-2"></i> Kembali ke
                Beranda</a>
        </div>
    </nav>

    <div class="container mb-5">
        <div class="text-center mb-4">
            <h2 class="header-title">Formulir Registrasi Pendakian</h2>
            <p class="text-muted">Isi data rombongan Anda dengan lengkap dan benar.</p>
        </div>

        <!-- Tampilkan Notifikasi jika ada Error -->
        <div id="alertContainer">
            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                    <strong><i class="fas fa-exclamation-circle me-2"></i>Error!</strong><br>
                    <?= nl2br(htmlspecialchars($_SESSION['error'])) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>
        </div>

        <form action="booking_proses.php" method="POST" enctype="multipart/form-data" id="bookingForm">
            <div class="row">
                <!-- Left Column: Form -->
                <div class="col-lg-8">
                    <!-- Wizard Progress Indicator -->
                    <div class="wizard-progress mb-4 px-3">
                        <div class="wizard-step-indicator active" id="indicator-1">1<span
                                class="wizard-step-title">Jadwal</span></div>
                        <div class="wizard-step-indicator" id="indicator-2">2<span
                                class="wizard-step-title">Peserta</span></div>
                        <div class="wizard-step-indicator" id="indicator-3">3<span
                                class="wizard-step-title">Layanan</span></div>
                        <div class="wizard-step-indicator" id="indicator-4">4<span
                                class="wizard-step-title">Rekap</span></div>
                    </div>

                    <!-- STEP 1: JADWAL & JALUR -->
                    <div class="step-content active" id="step-1">
                        <div class="form-card">
                            <h5 class="mb-4 text-success border-bottom pb-2"><i class="fas fa-route"></i> Pilihan Jalur
                            </h5>
                            <div class="row">
                                <div class="col-md-12 mb-3">
                                    <label class="form-label fw-bold">Pilih Jalur Pendakian</label>
                                    <select name="jalur_id" id="jalur_id" class="form-select form-select-lg" required>
                                        <option value="">-- Pilih Jalur --</option>
                                        <?php foreach ($jalurList as $j):
                                            $minHariOpt = max(0, (int) ($j['min_hari_booking'] ?? 1));
                                            $labelMinHariOpt = $minHariOpt === 0 ? 'Bisa Hari H' : 'Maks. H-' . $minHariOpt;
                                        ?>
                                            <option value="<?= $j['id'] ?>" data-wni="<?= $j['harga_wni'] ?>"
                                                data-wna="<?= $j['harga_wna'] ?>"
                                                data-wni-weekend="<?= $j['harga_wni_weekend'] ?>"
                                                data-wna-weekend="<?= $j['harga_wna_weekend'] ?>"
                                                data-min="<?= $j['min_pengunjung'] ?>"
                                                data-durasi="<?= max(1, (int) ($j['durasi_hari'] ?? 2)) ?>"
                                                data-min-hari="<?= $minHariOpt ?>">
                                                <?= htmlspecialchars($j['nama_jalur']) ?>
                                                (Kuota: <?= $j['kuota_harian'] ?>) - Min. <?= $j['min_pengunjung'] ?>
                                                Org | <?= max(1, (int) ($j['durasi_hari'] ?? 2)) ?> Hari | <?= $labelMinHariOpt ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (empty($jalurList)): ?>
                                        <small class="text-danger mt-2 d-block"><i class="fas fa-exclamation-circle"></i>
                                            Belum
                                            ada jalur yang buka. Silakan hubungi admin.</small>
                                    <?php endif; ?>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label fw-bold">Tanggal Naik <span id="badgeMinHari"
                                            class="badge bg-warning text-dark fw-normal ms-1">Sesuai Jalur</span></label>
                                    <input type="date" name="tanggal_masuk" id="tanggal_masuk" class="form-control"
                                        required min="<?= date('Y-m-d') ?>"
                                        max="<?= date('Y-m-d', strtotime('+3 months')) ?>">
                                    <small id="infoMinHari" class="text-muted d-block mt-1"><i
                                            class="fas fa-info-circle"></i> Batas maksimal booking (H-berapa) mengikuti aturan jalur yang dipilih.</small>
                                    <div id="kuotaInfo" class="mt-2 text-primary fw-bold small" style="display: none;">
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label fw-bold">Tanggal Turun <span id="badgeDurasiKunci"
                                            class="badge bg-secondary fw-normal ms-1"><i class="fas fa-lock"></i>
                                            Terkunci Sesuai Jalur</span></label>
                                    <input type="date" name="tanggal_keluar" id="tanggal_keluar"
                                        class="form-control bg-light" required readonly tabindex="-1"
                                        style="pointer-events: none;" min="<?= date('Y-m-d') ?>"
                                        max="<?= date('Y-m-d', strtotime('+4 months')) ?>">
                                    <small id="infoDurasiKunci" class="text-muted d-block mt-1"><i
                                            class="fas fa-info-circle"></i> Tanggal turun otomatis terkunci sesuai
                                        durasi jalur yang dipilih.</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- END STEP 1 -->

                    <!-- STEP 2: PESERTA -->
                    <div class="step-content" id="step-2">
                        <div class="form-card">
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-4">
                                <h5 class="text-success mb-0"><i class="fas fa-users"></i> Data Anggota Rombongan</h5>
                                <button type="button" class="btn btn-outline-success btn-sm btn-add"
                                    id="btnTambahPeserta">
                                    <i class="fas fa-plus"></i> Tambah Anggota
                                </button>
                            </div>

                            <div id="pesertaContainer">
                                <!-- Form Peserta akan di-generate via JS -->
                                <div class="text-center text-muted py-4" id="placeholderPeserta">
                                    <i class="fas fa-arrow-up fa-2x mb-2"></i><br>
                                    Silakan pilih Jalur Pendakian terlebih dahulu untuk memunculkan form pengisian data
                                    peserta.
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- END STEP 2 -->

                    <!-- STEP 3: SYARAT & KETENTUAN -->
                    <div class="step-content" id="step-3">
                        <div class="form-card mb-4">
                            <h5 class="text-success border-bottom pb-2 mb-3"><i class="fas fa-file-contract"></i> Syarat
                                & Ketentuan Pendakian</h5>
                            <div class="p-3 bg-light rounded border mb-3"
                                style="max-height: 200px; overflow-y: auto; white-space: pre-wrap; font-size: 0.9rem;">
                                <?= htmlspecialchars($setting['syarat_ketentuan']) ?></div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="agree_terms" required>
                                <label class="form-check-label fw-bold" for="agree_terms">
                                    Saya telah membaca dan menyetujui seluruh syarat & ketentuan yang berlaku.
                                </label>
                            </div>
                        </div>

                        <!-- Layanan Tambahan (Add-ons) -->
                        <div id="addonsSection" class="form-card" style="display: none;">
                            <h5 class="text-success border-bottom pb-2 mb-3"><i class="fas fa-tags"></i> Tiket Utama
                                &amp; Tiket Tambahan</h5>
                            <div id="addonsContainer" class="row">
                                <!-- Dirender via JS -->
                            </div>
                        </div>
                    </div>
                    <!-- END STEP 3 -->

                    <!-- STEP 4: REKAP PEMBAYARAN -->
                    <div class="step-content" id="step-4">
                        <div class="form-card">
                            <h5 class="text-success border-bottom pb-2 mb-3"><i class="fas fa-receipt"></i> Rekap
                                Pembayaran</h5>
                            <div class="alert alert-warning mb-4 shadow-sm border-warning">
                                <strong><i class="fas fa-exclamation-triangle"></i> Pastikan data benar sebelum
                                    lanjut!</strong><br>
                                Harap periksa kembali rincian peserta dan tagihan Anda.
                            </div>

                            <div id="rekapDetailContainer" class="bg-light p-3 rounded border mb-4">
                                <!-- Konten rekap akan di-render via Javascript -->
                            </div>

                            <div id="checkoutSection">
                                <!-- CAPTCHA Info (v3) -->
                                <div class="p-3 border rounded bg-white shadow-sm mb-4"
                                    style="border-left: 4px solid #10b981 !important;">
                                    <small class="text-muted"><i class="fas fa-shield-alt text-success"></i> Dilindungi
                                        oleh reCAPTCHA. <a href="https://policies.google.com/privacy"
                                            target="_blank">Privasi</a> - <a href="https://policies.google.com/terms"
                                            target="_blank">Ketentuan</a></small>
                                </div>

                                <button type="button" class="btn btn-success btn-lg w-100 mt-4 rounded-pill shadow-sm"
                                    id="btnSubmitAjax">
                                    <i class="fas fa-lock"></i> Kunci Kuota & Lanjut
                                </button>
                            </div>
                        </div>
                    </div>
                    <!-- END STEP 4 -->



                    <!-- Wizard Navigation Buttons -->
                    <div class="d-flex justify-content-between mt-4 mb-5">
                        <button type="button" class="btn btn-outline-secondary px-4 d-none rounded-pill fw-bold"
                            id="btnPrev"><i class="fas fa-arrow-left me-2"></i> Kembali</button>
                        <button type="button" class="btn btn-success px-4 ms-auto rounded-pill fw-bold shadow-sm"
                            id="btnNext">Selanjutnya <i class="fas fa-arrow-right ms-2"></i></button>
                    </div>
                </div>

                <!-- Right Column: Ringkasan Harga -->
                <div class="col-lg-4">
                    <div class="form-card sticky-top" style="top: 100px;">
                        <h5 class="text-success border-bottom pb-2"><i class="fas fa-file-invoice-dollar"></i> Ringkasan
                            Biaya</h5>
                        <div class="mt-4">
                            <p class="d-flex justify-content-between text-muted mb-1">
                                <span>Total Peserta:</span>
                                <strong id="txtTotalPeserta">0 Orang</strong>
                            </p>
                            <hr>
                            <p class="d-flex justify-content-between text-muted mb-1">
                                <span>Tiket Masuk WNI:</span>
                                <span id="txtHargaWni">Rp 0</span>
                            </p>
                            <p class="d-flex justify-content-between text-muted mb-1 border-bottom pb-2">
                                <span>Tiket Masuk WNA:</span>
                                <span id="txtHargaWna">Rp 0</span>
                            </p>
                            <p class="text-muted small text-center mt-2 mb-0" id="txtDurasi">
                                <i class="fas fa-clock"></i> Durasi: 0 Hari (0 Weekday, 0 Weekend)
                            </p>
                            <!-- Detail breakdown container -->
                            <div id="detailBreakdown" class="mt-3 p-2 bg-light rounded small text-secondary"
                                style="display: none; border-left: 3px solid #198754;">
                                <!-- To be filled by JS -->
                            </div>
                            <p class="d-flex justify-content-between fw-bold fs-5 mt-3 text-dark border-top pt-2">
                                <span>Total Tagihan:</span>
                                <span id="txtTotal" class="text-success">Rp 0</span>
                            </p>
                        </div>

                        <p class="text-center small text-danger mt-3 fw-bold" id="txtSyaratMin">
                            * Pilih Jalur untuk memulai pendaftaran.
                        </p>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {

            function showInlineAlert(message, type = 'danger') {
                const alertContainer = document.getElementById('alertContainer');
                alertContainer.innerHTML = `
                    <div class="alert alert-${type} alert-dismissible fade show shadow-sm" role="alert">
                        <strong><i class="fas fa-info-circle me-2"></i>Perhatian!</strong> ${message}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                `;
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }

            const container = document.getElementById('pesertaContainer');
            const placeholder = document.getElementById('placeholderPeserta');
            const btnTambah = document.getElementById('btnTambahPeserta');
            const selectJalur = document.getElementById('jalur_id');
            const tglMasuk = document.getElementById('tanggal_masuk');
            const tglKeluar = document.getElementById('tanggal_keluar');

            let minPeserta = 0;
            let durasiHari = 2;
            let minHariBooking = 1;
            const serverTodayStr = "<?= date('Y-m-d') ?>";
            const maxPeserta = 30;
            let participantCount = 0;
            const hariLibur = <?= $liburJson ?>;
            let currentSisaKuota = 999;

            function getMinBookingDateStr(daysOffset) {
                const parts = serverTodayStr.split('-').map(Number);
                const d = new Date(parts[0], parts[1] - 1, parts[2] + Math.max(0, daysOffset));
                const yyyy = d.getFullYear();
                const mm = String(d.getMonth() + 1).padStart(2, '0');
                const dd = String(d.getDate()).padStart(2, '0');
                return `${yyyy}-${mm}-${dd}`;
            }

            // --- WIZARD LOGIC ---
            let currentStep = 1;
            const totalSteps = 4;
            const btnPrev = document.getElementById('btnPrev');
            const btnNext = document.getElementById('btnNext');
            const checkoutSection = document.getElementById('checkoutSection');

            function showStep(step) {
                // Hide all steps
                document.querySelectorAll('.step-content').forEach(el => el.classList.remove('active'));
                document.querySelectorAll('.wizard-step-indicator').forEach(el => {
                    el.classList.remove('active');
                    if (parseInt(el.innerText) < step) el.classList.add('completed');
                    else el.classList.remove('completed');
                });

                // Show current step
                document.getElementById('step-' + step).classList.add('active');
                document.getElementById('indicator-' + step).classList.add('active');

                // Toggle Buttons
                if (step === 1) {
                    btnPrev.classList.add('d-none');
                } else {
                    btnPrev.classList.remove('d-none');
                }

                if (step === totalSteps) {
                    btnNext.classList.add('d-none');
                    renderRekapPembayaran();
                } else {
                    btnNext.classList.remove('d-none');
                }
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }

            function validateStep(step) {
                if (step === 1) {
                    if (selectJalur.value === '') {
                        showInlineAlert('Silakan pilih Jalur Pendakian terlebih dahulu.', 'warning');
                        return false;
                    }
                    if (!tglMasuk.value || !tglKeluar.value) {
                        showInlineAlert('Silakan isi Tanggal Naik dan Tanggal Turun.', 'warning');
                        return false;
                    }
                    const minAllowedDate = getMinBookingDateStr(minHariBooking);
                    if (tglMasuk.value < minAllowedDate) {
                        const msgMinHari = minHariBooking === 0
                            ? 'Tanggal naik tidak boleh sebelum hari ini.'
                            : `Pendaftaran untuk jalur ini maksimal dilakukan H-${minHariBooking} (minimal ${minHariBooking} hari sebelum tanggal naik).`;
                        showInlineAlert(msgMinHari, 'danger');
                        return false;
                    }
                    const start = new Date(tglMasuk.value + 'T00:00:00');
                    const end = new Date(tglKeluar.value + 'T00:00:00');
                    const diffTime = end.getTime() - start.getTime();
                    const diffDays = Math.round(diffTime / (1000 * 60 * 60 * 24)) + 1;
                    if (diffDays !== durasiHari) {
                        showInlineAlert(`Durasi pendakian untuk jalur ini terkunci tepat ${durasiHari} hari.`, 'danger');
                        return false;
                    }
                }
                if (step === 1 || step === 2) {
                    if (participantCount > currentSisaKuota) {
                        showInlineAlert(`Maaf, sisa kuota pada tanggal tersebut hanya ${currentSisaKuota} orang. Kurangi peserta atau pilih tanggal lain.`, 'danger');
                        return false;
                    }
                }

                if (step === 2) {
                    if (participantCount < minPeserta) {
                        showInlineAlert(`Jalur ini mensyaratkan rombongan minimal ${minPeserta} orang. Silakan tambah anggota.`, 'warning');
                        return false;
                    }
                    // Validate HTML required fields inside step 2
                    const step2Inputs = document.getElementById('step-2').querySelectorAll('input[required], select[required]');
                    let isValid = true;
                    step2Inputs.forEach(input => {
                        if (!input.value) {
                            input.classList.add('is-invalid');
                            isValid = false;
                        } else {
                            input.classList.remove('is-invalid');
                        }
                    });
                    if (!isValid) {
                        showInlineAlert('Mohon lengkapi semua data anggota rombongan yang ditandai merah.', 'danger');
                        return false;
                    }
                }

                if (step === 3) {
                    if (!document.getElementById('agree_terms').checked) {
                        showInlineAlert('Anda harus menyetujui Syarat & Ketentuan sebelum melanjutkan.', 'danger');
                        return false;
                    }
                }
                return true;
            }

            btnNext.addEventListener('click', function () {
                if (validateStep(currentStep)) {
                    currentStep++;
                    if (currentStep > totalSteps) currentStep = totalSteps;
                    showStep(currentStep);
                }
            });

            btnPrev.addEventListener('click', function () {
                currentStep--;
                if (currentStep < 1) currentStep = 1;
                showStep(currentStep);
            });
            // --- END WIZARD LOGIC ---

            function checkSisaKuota() {
                const jalur = selectJalur.value;
                const tgl = tglMasuk.value;
                const kuotaInfo = document.getElementById('kuotaInfo');

                if (jalur && tgl) {
                    fetch(`check_kuota.php?jalur_id=${jalur}&tanggal_masuk=${tgl}`)
                        .then(r => r.json())
                        .then(data => {
                            if (data.status === 'success') {
                                currentSisaKuota = data.sisa_kuota;
                                kuotaInfo.style.display = 'block';
                                if (data.sisa_kuota <= 0) {
                                    kuotaInfo.className = 'mt-2 text-danger fw-bold small';
                                    kuotaInfo.innerHTML = `<i class="fas fa-times-circle"></i> Kuota penuh!`;
                                } else {
                                    kuotaInfo.className = 'mt-2 text-success fw-bold small';
                                    kuotaInfo.innerHTML = `<i class="fas fa-check-circle"></i> Sisa Kuota: ${data.sisa_kuota} orang`;
                                }
                            }
                        });
                } else {
                    kuotaInfo.style.display = 'none';
                    currentSisaKuota = 999;
                }
            }

            // Otomatis kunci tanggal turun sesuai durasi jalur (Tanggal Naik + (durasiHari - 1))
            function setLockedTanggalKeluar(tglMasukStr) {
                if (!tglMasukStr) {
                    tglKeluar.value = '';
                    return;
                }
                const parts = tglMasukStr.split('-').map(Number);
                const d = new Date(parts[0], parts[1] - 1, parts[2] + Math.max(0, durasiHari - 1));
                const yyyy = d.getFullYear();
                const mm = String(d.getMonth() + 1).padStart(2, '0');
                const dd = String(d.getDate()).padStart(2, '0');
                const lockedStr = `${yyyy}-${mm}-${dd}`;
                tglKeluar.min = lockedStr;
                tglKeluar.max = lockedStr;
                tglKeluar.value = lockedStr;
            }

            tglMasuk.addEventListener('change', function () {
                checkSisaKuota();
                setLockedTanggalKeluar(this.value);
                calculateTotal();
            });

            tglKeluar.addEventListener('change', function () {
                setLockedTanggalKeluar(tglMasuk.value);
                calculateTotal();
            });

            function isWeekendOrHoliday(dateStr) {
                const d = new Date(dateStr);
                const day = d.getDay();
                if (day === 0 || day === 6) return true;
                if (hariLibur.includes(dateStr)) return true;
                return false;
            }

            function calculateDays() {
                if (!tglMasuk.value || !tglKeluar.value) return { total: 0, weekday: 0, weekend: 0 };

                const start = new Date(tglMasuk.value);
                const end = new Date(tglKeluar.value);

                let weekdayCount = 0;
                let weekendCount = 0;

                // Hitung per hari kunjungan secara inklusif (termasuk hari keberangkatan dan kepulangan)
                let current = new Date(start);
                while (current <= end) {
                    const dateStr = current.toISOString().split('T')[0];
                    if (isWeekendOrHoliday(dateStr)) {
                        weekendCount++;
                    } else {
                        weekdayCount++;
                    }
                    current.setDate(current.getDate() + 1);
                }

                return {
                    total: weekdayCount + weekendCount,
                    weekday: weekdayCount,
                    weekend: weekendCount
                };
            }

            let participantIndex = 0;

            function updateIdentitasValidasi(selectElem, index) {
                const inputElem = document.getElementById('no_identitas_' + index);
                if (selectElem.value === 'KTP') {
                    inputElem.setAttribute('pattern', '\\d{16}');
                    inputElem.setAttribute('title', 'NIK KTP harus terdiri dari 16 digit angka');
                    inputElem.setAttribute('minlength', '16');
                    inputElem.setAttribute('maxlength', '16');
                    inputElem.setAttribute('oninput', "this.value = this.value.replace(/[^0-9]/g, '');");
                } else {
                    inputElem.removeAttribute('pattern');
                    inputElem.setAttribute('title', 'Masukkan nomor identitas yang valid');
                    inputElem.removeAttribute('minlength');
                    inputElem.removeAttribute('maxlength');
                    inputElem.removeAttribute('oninput');
                }
            }

            function addPeserta() {
                const isKetua = (participantIndex === 0);
                const title = isKetua ? 'Ketua Rombongan' : `Anggota`;
                const badge = isKetua ? '<span class="badge bg-danger ms-2">Ketua</span>' : '';
                const btnHapus = isKetua ? '' : `<button type="button" class="btn btn-sm btn-outline-danger float-end btn-hapus"><i class="fas fa-trash"></i> Hapus</button>`;
                const waField = isKetua ? `
                        <div class="col-md-12 mb-3 mt-2">
                            <label class="form-label small fw-bold text-success"><i class="fab fa-whatsapp"></i> No WhatsApp (Khusus Ketua, u/ Notifikasi)</label>
                            <input type="text" name="peserta[${participantIndex}][no_whatsapp]" class="form-control border-success" placeholder="Contoh: 08123456789" required>
                        </div>` : '';

                const html = `
                <div class="peserta-item shadow-sm" id="peserta-item-${participantIndex}">
                    <h6 class="mb-3 text-secondary fw-bold">${title} ${badge} ${btnHapus}</h6>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Nama Lengkap</label>
                            <input type="text" name="peserta[${participantIndex}][nama_lengkap]" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Kewarganegaraan</label>
                            <select name="peserta[${participantIndex}][kewarganegaraan]" class="form-select select-kewarganegaraan" required>
                                <option value="WNI">Warga Negara Indonesia (WNI)</option>
                                <option value="WNA">Warga Negara Asing (WNA)</option>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">Jenis Identitas</label>
                            <select name="peserta[${participantIndex}][jenis_identitas]" class="form-select" onchange="updateIdentitasValidasi(this, ${participantIndex})" required>
                                <option value="KTP">KTP</option>
                                <option value="SIM">SIM</option>
                                <option value="Kartu Pelajar">Kartu Pelajar</option>
                                <option value="Paspor">Paspor</option>
                            </select>
                        </div>
                        <div class="col-md-8 mb-3">
                            <label class="form-label small fw-bold">No Identitas</label>
                            <input type="text" name="peserta[${participantIndex}][no_identitas]" id="no_identitas_${participantIndex}" class="form-control" required pattern="\\d{16}" title="NIK KTP harus terdiri dari 16 digit angka" minlength="16" maxlength="16" oninput="this.value = this.value.replace(/[^0-9]/g, '');">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Tanggal Lahir</label>
                            <input type="date" name="peserta[${participantIndex}][tanggal_lahir]" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">Jenis Kelamin</label>
                            <select name="peserta[${participantIndex}][jenis_kelamin]" class="form-select" required>
                                <option value="L">Laki-laki</option>
                                <option value="P">Perempuan</option>
                            </select>
                        </div>
                        <div class="col-md-12 mb-2">
                            <label class="form-label small fw-bold">Alamat Asal Lengkap</label>
                            <textarea name="peserta[${participantIndex}][alamat_asal]" class="form-control" rows="2" required></textarea>
                        </div>
                        ${waField}
                    </div>
                    <input type="hidden" name="peserta[${participantIndex}][is_ketua]" value="${isKetua ? 1 : 0}">
                </div>`;

                if (participantCount === 0) {
                    container.innerHTML = ''; // Hapus placeholder
                }

                container.insertAdjacentHTML('beforeend', html);

                const newItem = document.getElementById(`peserta-item-${participantIndex}`);
                const btnH = newItem.querySelector('.btn-hapus');
                if (btnH) {
                    btnH.addEventListener('click', function () {
                        if (participantCount <= minPeserta) {
                            showInlineAlert(`Jalur ini mensyaratkan minimal ${minPeserta} orang. Tidak bisa dihapus lagi.`, 'warning');
                            return;
                        }
                        newItem.remove();
                        participantCount--;
                        calculateTotal();

                        if (participantCount === 0) {
                            container.appendChild(placeholder);
                        }
                    });
                }

                newItem.querySelector('.select-kewarganegaraan').addEventListener('change', calculateTotal);

                participantCount++;
                participantIndex++;
                calculateTotal();
            }

            function calculateTotal() {
                document.getElementById('txtTotalPeserta').innerText = participantCount + ' Orang';

                if (selectJalur.selectedIndex <= 0 || participantCount === 0 || !tglMasuk.value || !tglKeluar.value) {
                    document.getElementById('txtTotal').innerText = 'Rp 0';
                    document.getElementById('txtDurasi').innerHTML = '<i class="fas fa-clock"></i> Durasi: 0 Hari';
                    document.getElementById('detailBreakdown').style.display = 'none';
                    return;
                }

                const opt = selectJalur.options[selectJalur.selectedIndex];
                const wni = parseFloat(opt.getAttribute('data-wni')) || 0;
                const wna = parseFloat(opt.getAttribute('data-wna')) || 0;
                const wni_weekend = parseFloat(opt.getAttribute('data-wni-weekend')) || wni;
                const wna_weekend = parseFloat(opt.getAttribute('data-wna-weekend')) || wna;

                const days = calculateDays();
                document.getElementById('txtDurasi').innerHTML = `<i class="fas fa-clock"></i> Durasi: ${days.total} Hari (${days.weekday} Biasa, ${days.weekend} Libur)`;

                // Tampilkan base price di UI
                document.getElementById('txtHargaWni').innerText = 'Rp ' + wni.toLocaleString('id-ID') + (days.weekend > 0 ? ' / ' + wni_weekend.toLocaleString('id-ID') : '');
                document.getElementById('txtHargaWna').innerText = 'Rp ' + wna.toLocaleString('id-ID') + (days.weekend > 0 ? ' / ' + wna_weekend.toLocaleString('id-ID') : '');

                let total = 0;
                let countWni = 0;
                let countWna = 0;
                document.querySelectorAll('.select-kewarganegaraan').forEach(s => {
                    if (s.value === 'WNA') countWna++;
                    else countWni++;
                });

                let costWniWeekday = countWni * days.weekday * wni;
                let costWniWeekend = countWni * days.weekend * wni_weekend;
                let costWnaWeekday = countWna * days.weekday * wna;
                let costWnaWeekend = countWna * days.weekend * wna_weekend;

                total = costWniWeekday + costWniWeekend + costWnaWeekday + costWnaWeekend;

                // Build breakdown HTML
                let breakdownHtml = '<strong>Rincian Biaya:</strong><br>';
                if (countWni > 0) {
                    if (days.weekday > 0) breakdownHtml += `- WNI (Biasa): ${countWni} org x ${days.weekday} hr x Rp ${wni.toLocaleString('id-ID')} = Rp ${costWniWeekday.toLocaleString('id-ID')}<br>`;
                    if (days.weekend > 0) breakdownHtml += `- WNI (Libur): ${countWni} org x ${days.weekend} hr x Rp ${wni_weekend.toLocaleString('id-ID')} = Rp ${costWniWeekend.toLocaleString('id-ID')}<br>`;
                }
                if (countWna > 0) {
                    if (days.weekday > 0) breakdownHtml += `- WNA (Biasa): ${countWna} org x ${days.weekday} hr x Rp ${wna.toLocaleString('id-ID')} = Rp ${costWnaWeekday.toLocaleString('id-ID')}<br>`;
                    if (days.weekend > 0) breakdownHtml += `- WNA (Libur): ${countWna} org x ${days.weekend} hr x Rp ${wna_weekend.toLocaleString('id-ID')} = Rp ${costWnaWeekend.toLocaleString('id-ID')}<br>`;
                }

                // Hitung Add-ons
                document.querySelectorAll('.addon-input').forEach(input => {
                    let qty = 0;
                    let isPerOrang = input.getAttribute('data-tipe') === 'Per Orang';

                    if (input.type === 'checkbox') {
                        if (input.checked) {
                            qty = isPerOrang ? participantCount : 1;
                        }
                    } else if (input.type === 'number') {
                        qty = parseInt(input.value) || 0;
                    }

                    if (qty > 0) {
                        let hWd = parseFloat(input.getAttribute('data-weekday')) || 0;
                        let hWe = parseFloat(input.getAttribute('data-weekend')) || 0;
                        let nama = input.getAttribute('data-nama');

                        let isWeekendEntry = isWeekendOrHoliday(tglMasuk.value);
                        let finalHarga = isWeekendEntry ? (hWe > 0 ? hWe : hWd) : hWd;

                        let addonTotal = qty * finalHarga;

                        total += addonTotal;

                        if (addonTotal > 0) {
                            let typeHari = isWeekendEntry ? 'Libur' : 'Biasa';
                            breakdownHtml += `- ${nama} (${typeHari}): ${qty} x Rp ${finalHarga.toLocaleString('id-ID')} = Rp ${addonTotal.toLocaleString('id-ID')}<br>`;
                        }
                    }
                });

                document.getElementById('detailBreakdown').innerHTML = breakdownHtml;
                document.getElementById('detailBreakdown').style.display = 'block';

                document.getElementById('txtTotal').innerText = 'Rp ' + total.toLocaleString('id-ID');
            }

            function loadAddons(jalur_id) {
                const section = document.getElementById('addonsSection');
                const container = document.getElementById('addonsContainer');

                if (!jalur_id) {
                    section.style.display = 'none';
                    container.innerHTML = '';
                    calculateTotal();
                    return;
                }

                fetch(`get_tiket.php?jalur_id=${jalur_id}`)
                    .then(res => res.json())
                    .then(data => {
                        if (data.length === 0) {
                            section.style.display = 'none';
                            container.innerHTML = '';
                        } else {
                            section.style.display = 'block';
                            let html = '';
                            // Tiket Utama (mis. PNBP Hiking) ditampilkan paling atas
                            data.sort((a, b) => (parseInt(b.is_utama) || 0) - (parseInt(a.is_utama) || 0));
                            data.forEach((t, index) => {
                                let utamaBadge = t.is_utama == 1 ? '<span class="badge bg-success ms-1">Tiket Utama</span>' : '';
                                let badgeInfo = t.tipe_satuan === 'Per Orang' ? 'Per Org' : 'Satuan/Kendaraan';
                                let attr = `data-nama="${t.nama_tiket}" data-weekday="${t.harga_weekday}" data-weekend="${t.harga_weekend}" data-tipe="${t.tipe_satuan}"`;

                                html += `<div class="col-md-6 mb-3">
                                    <div class="p-3 border rounded shadow-sm bg-white h-100 position-relative">
                                        <div class="fw-bold text-dark">${t.nama_tiket} ${utamaBadge}<span class="badge bg-light text-dark border ms-1">${badgeInfo}</span></div>
                                        <div class="small text-muted mb-2">Wd: Rp ${parseFloat(t.harga_weekday).toLocaleString('id-ID')} | We: Rp ${parseFloat(t.harga_weekend).toLocaleString('id-ID')}</div>
                                        
                                        <input type="hidden" name="addons[${index}][id]" value="${t.id}">
                                        <input type="hidden" name="addons[${index}][nama_tiket]" value="${t.nama_tiket}">
                                        <input type="hidden" name="addons[${index}][tipe_satuan]" value="${t.tipe_satuan}">
                                        `;

                                if (t.is_wajib == 1) {
                                    html += `<div class="form-check mt-2">
                                                <input class="form-check-input addon-input border-danger" type="checkbox" name="addons[${index}][checked]" value="1" checked onclick="return false;" ${attr}>
                                                <label class="form-check-label text-danger fw-bold small"><i class="fas fa-lock"></i> Wajib</label>
                                             </div>`;
                                } else {
                                    if (t.tipe_satuan === 'Per Orang') {
                                        html += `<div class="form-check mt-2">
                                                    <input class="form-check-input addon-input border-primary" type="checkbox" name="addons[${index}][checked]" value="1" onchange="calculateTotal()" ${attr}>
                                                    <label class="form-check-label text-primary fw-bold small">Tambahkan untuk semua peserta</label>
                                                 </div>`;
                                    } else {
                                        html += `<div class="mt-2 d-flex align-items-center">
                                                    <label class="small fw-bold me-2">Jumlah:</label>
                                                    <input type="number" name="addons[${index}][qty]" class="form-control form-control-sm w-50 addon-input" min="0" value="0" onchange="calculateTotal()" ${attr}>
                                                 </div>`;
                                    }
                                }
                                html += `</div></div>`;
                            });
                            container.innerHTML = html;
                        }
                        calculateTotal();
                    })
                    .catch(e => {
                        console.error('Failed to fetch addons', e);
                        calculateTotal();
                    });
            }

            // Listener saat Jalur diubah
            selectJalur.addEventListener('change', function () {
                const badgeDurasi = document.getElementById('badgeDurasiKunci');
                const infoDurasi = document.getElementById('infoDurasiKunci');
                const badgeMinHari = document.getElementById('badgeMinHari');
                const infoMinHari = document.getElementById('infoMinHari');
                if (this.selectedIndex > 0) {
                    const selectedOption = this.options[this.selectedIndex];
                    minPeserta = parseInt(selectedOption.getAttribute('data-min')) || 4;
                    durasiHari = Math.max(1, parseInt(selectedOption.getAttribute('data-durasi')) || 2);
                    const parsedMinHari = parseInt(selectedOption.getAttribute('data-min-hari'), 10);
                    minHariBooking = isNaN(parsedMinHari) ? 1 : Math.max(0, parsedMinHari);

                    const durasiDesc = durasiHari > 1 ? `${durasiHari} Hari ${durasiHari - 1} Malam` : '1 Hari (PP)';
                    const minDateAllowed = getMinBookingDateStr(minHariBooking);
                    const minHariLabel = minHariBooking === 0 ? 'Bisa Hari H (H-0)' : `Maks. H-${minHariBooking}`;
                    const minHariDesc = minHariBooking === 0
                        ? 'Pendaftaran jalur ini diperbolehkan hingga <strong>Hari H (H-0)</strong>.'
                        : `Pendaftaran jalur ini maksimal dilakukan <strong>H-${minHariBooking}</strong> (${minHariBooking} hari sebelum naik).`;

                    tglMasuk.min = minDateAllowed;
                    if (badgeMinHari) badgeMinHari.textContent = minHariLabel;
                    if (infoMinHari) infoMinHari.innerHTML = `<i class="fas fa-info-circle"></i> ${minHariDesc}`;

                    const syaratHtml = `* Minimal <strong>${minPeserta}</strong> orang. Durasi terkunci <strong>${durasiHari} hari</strong> (${durasiDesc}). Batas booking: <strong>${minHariLabel}</strong>.`;
                    document.getElementById('txtSyaratMin').innerHTML = syaratHtml;
                    if (badgeDurasi) badgeDurasi.innerHTML = `<i class="fas fa-lock"></i> Terkunci ${durasiHari} Hari`;
                    if (infoDurasi) infoDurasi.innerHTML = `<i class="fas fa-info-circle"></i> Durasi pendakian untuk jalur ini otomatis terkunci <strong>${durasiHari} hari</strong> (${durasiDesc}).`;

                    // Jika tanggal naik yang sudah dipilih lebih cepat dari batas H-berapa jalur baru, reset & beri peringatan
                    if (tglMasuk.value && tglMasuk.value < minDateAllowed) {
                        tglMasuk.value = '';
                        tglKeluar.value = '';
                        document.getElementById('kuotaInfo').style.display = 'none';
                        currentSisaKuota = 999;
                        showInlineAlert(`Tanggal naik direset karena jalur ini menerapkan batas booking ${minHariLabel}. Silakan pilih tanggal naik minimal ${minDateAllowed}.`, 'warning');
                    } else if (tglMasuk.value) {
                        setLockedTanggalKeluar(tglMasuk.value);
                        checkSisaKuota();
                    }

                    // Jika peserta saat ini kurang dari syarat minimal, tambahkan elemen baru secara dinamis
                    while (participantCount < minPeserta) {
                        addPeserta();
                    }

                    loadAddons(this.value);
                } else {
                    minPeserta = 0;
                    durasiHari = 2;
                    minHariBooking = 1;
                    tglMasuk.min = serverTodayStr;
                    document.getElementById('txtSyaratMin').innerHTML = `* Pilih Jalur untuk melihat syarat pendaftaran.`;
                    if (badgeMinHari) badgeMinHari.textContent = 'Sesuai Jalur';
                    if (infoMinHari) infoMinHari.innerHTML = `<i class="fas fa-info-circle"></i> Batas maksimal booking (H-berapa) mengikuti aturan jalur yang dipilih.`;
                    if (badgeDurasi) badgeDurasi.innerHTML = `<i class="fas fa-lock"></i> Terkunci Sesuai Jalur`;
                    if (infoDurasi) infoDurasi.innerHTML = `<i class="fas fa-info-circle"></i> Tanggal turun otomatis terkunci sesuai durasi jalur yang dipilih.`;
                    loadAddons(null);
                }
            });

            // Tombol tambah peserta
            btnTambah.addEventListener('click', function () {
                if (selectJalur.selectedIndex <= 0) {
                    showInlineAlert('Pilih jalur pendakian terlebih dahulu.', 'warning');
                    return;
                }
                if (participantCount < maxPeserta) {
                    addPeserta();
                } else {
                    showInlineAlert(`Maksimal rombongan adalah ${maxPeserta} orang.`, 'info');
                }
            });

            function renderRekapPembayaran() {
                const jalurText = selectJalur.options[selectJalur.selectedIndex]?.text || '';
                const tglM = tglMasuk.value;
                const tglK = tglKeluar.value;
                const totalWni = parseInt(document.getElementById('txtHargaWni').innerText.replace(/\D/g, '')) || 0;
                const totalWna = parseInt(document.getElementById('txtHargaWna').innerText.replace(/\D/g, '')) || 0;
                const totalTagihan = document.getElementById('txtTotal').innerText;
                const durasiText = document.getElementById('txtDurasi').innerText;
                const detailAddonsHtml = document.getElementById('detailBreakdown').innerHTML;

                let html = `
                    <table class="table table-borderless table-sm mb-0">
                        <tr><td class="text-muted" width="40%">Jalur</td><td class="fw-bold">: ${jalurText}</td></tr>
                        <tr><td class="text-muted">Tgl Naik - Tgl Turun</td><td class="fw-bold">: ${tglM} s/d ${tglK}</td></tr>
                        <tr><td class="text-muted">Waktu</td><td class="fw-bold">: ${durasiText}</td></tr>
                        <tr><td class="text-muted">Total Peserta</td><td class="fw-bold">: ${participantCount} Orang</td></tr>
                    </table>
                    
                    <div class="mt-3">
                        <h6 class="fw-bold text-dark border-bottom pb-1"><i class="fas fa-users"></i> Daftar Rombongan</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped small">
                                <thead>
                                    <tr><th>No</th><th>Nama Lengkap</th><th>No Identitas</th></tr>
                                </thead>
                                <tbody>
                `;

                // Ambil daftar peserta dari input form
                for (let i = 1; i <= participantCount; i++) {
                    const namaInput = document.querySelector(`input[name="peserta[${i}][nama_lengkap]"]`);
                    const nikInput = document.querySelector(`input[name="peserta[${i}][no_identitas]"]`);
                    if (namaInput && nikInput) {
                        html += `<tr>
                                    <td>${i}</td>
                                    <td>${namaInput.value || '-'}</td>
                                    <td>${nikInput.value || '-'}</td>
                                 </tr>`;
                    }
                }

                html += `
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <hr>
                    <table class="table table-sm mb-0">
                        <tr><td>Tiket Masuk WNI</td><td class="text-end">Rp ${totalWni.toLocaleString('id-ID')}</td></tr>
                        <tr><td>Tiket Masuk WNA</td><td class="text-end">Rp ${totalWna.toLocaleString('id-ID')}</td></tr>
                    </table>
                    ${detailAddonsHtml ? `<div class="mt-2 pt-2 border-top">${detailAddonsHtml}</div>` : ''}
                    <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center">
                        <span class="fw-bold fs-5">Total Bayar</span>
                        <span class="fw-bold fs-4 text-success">${totalTagihan}</span>
                    </div>
                    <div class="mt-2 text-center text-danger small fw-bold">
                        * Catatan: Biaya di atas belum termasuk biaya layanan jasa Mitra pengelola.
                    </div>
                `;
                document.getElementById('rekapDetailContainer').innerHTML = html;
            }

            // Validasi & AJAX Submit
            document.getElementById('btnSubmitAjax').addEventListener('click', function (e) {
                e.preventDefault();

                if (participantCount < minPeserta) {
                    showInlineAlert(`Jalur ini mensyaratkan rombongan minimal ${minPeserta} orang. Silakan tambah anggota.`, 'danger');
                    return;
                }
                const minAllowedSubmitDate = getMinBookingDateStr(minHariBooking);
                if (!tglMasuk.value || tglMasuk.value < minAllowedSubmitDate) {
                    const msgMinHari = minHariBooking === 0
                        ? 'Tanggal naik tidak boleh sebelum hari ini.'
                        : `Pendaftaran untuk jalur ini maksimal dilakukan H-${minHariBooking} (minimal ${minHariBooking} hari sebelum tanggal naik).`;
                    showInlineAlert(msgMinHari, 'danger');
                    return;
                }
                const start = new Date(tglMasuk.value + 'T00:00:00');
                const end = new Date(tglKeluar.value + 'T00:00:00');

                const diffTime = end.getTime() - start.getTime();
                const diffDays = Math.round(diffTime / (1000 * 60 * 60 * 24)) + 1;

                if (diffDays !== durasiHari) {
                    showInlineAlert(`Durasi pendakian untuk jalur ini terkunci tepat ${durasiHari} hari.`, 'danger');
                    return;
                }

                // Kirim via AJAX
                const form = document.getElementById('bookingForm');
                const formData = new FormData(form);
                const btn = this;
                const originalText = btn.innerHTML;

                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Memproses...';
                btn.disabled = true;

                // Eksekusi reCAPTCHA v3 secara invisible
                grecaptcha.ready(function () {
                    grecaptcha.execute('6Lco0KQtAAAAAPnGlK6qYe_t2Su8dCN6ojFMUmju', { action: 'submit' }).then(function (token) {
                        formData.append('g-recaptcha-response', token);

                        fetch('booking_proses.php', {
                            method: 'POST',
                            body: formData
                        })
                            .then(response => response.json())
                            .then(data => {
                                if (data.status === 'success') {
                                    window.location.href = data.data.redirect;
                                } else {
                                    showInlineAlert(data.message, 'danger');
                                    btn.innerHTML = originalText;
                                    btn.disabled = false;
                                }
                            })
                            .catch(error => {
                                console.error('Error:', error);
                                showInlineAlert('Terjadi kesalahan pada sistem. Silakan coba lagi.', 'danger');
                                btn.innerHTML = originalText;
                                btn.disabled = false;
                            });
                    });
                });
            });
        });
    </script>
</body>

</html>