<?php
require_once 'config.php';

$filter_date = date('Y-m-d');
if (isset($_GET['date']) && is_string($_GET['date'])) {
    $d = DateTime::createFromFormat('Y-m-d', $_GET['date']);
    if ($d && $d->format('Y-m-d') === $_GET['date']) {
        $filter_date = $_GET['date'];
    }
}

// Ambil informasi kuota harian dan sisa kuota untuk tanggal yang dipilih
$stmtJalur = $conn->prepare("
    SELECT j.id, j.nama_jalur, j.kuota_harian, j.harga_wni, j.harga_wna,
           (SELECT COALESCE(COUNT(p.id), 0) 
            FROM peserta p 
            JOIN bookings b ON p.booking_id = b.id 
            WHERE b.jalur_id = j.id AND b.tanggal_masuk = ? AND b.status_pembayaran IN ('Pending', 'Paid', 'Approved', 'Selesai')
           ) as terisi_hari_ini
    FROM jalur_wisata j 
    WHERE j.status = 1
");
$stmtJalur->execute([$filter_date]);
$jalurList = $stmtJalur->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistem E-Ticketing TNGC - Taman Nasional Gunung Ciremai</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_root) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">
    <style>
        :root {
            --primary: #10b981;
            --primary-dark: #047857;
            --primary-light: rgba(16, 185, 129, 0.12);
            --bg-color: #f8fafc;
            --text-dark: #0f172a;
            --text-muted: #64748b;
            --card-bg: #ffffff;
            --border-color: #e2e8f0;
        }

        body {
            font-family: 'Outfit', sans-serif;
            background-color: var(--bg-color);
            color: var(--text-dark);
            overflow-x: hidden;
        }

        /* Navbar Glassmorphism */
        .navbar {
            background: rgba(15, 23, 42, 0.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            transition: all 0.3s ease;
            padding: 1rem 0;
        }

        .navbar-brand {
            font-weight: 800;
            font-size: 1.45rem;
            letter-spacing: -0.5px;
            color: white !important;
        }

        .nav-link {
            font-weight: 500;
            color: rgba(255, 255, 255, 0.85) !important;
            transition: all 0.25s ease;
            padding: 0.5rem 0.85rem !important;
            position: relative;
            font-size: 0.98rem;
        }

        .nav-link:hover {
            color: white !important;
        }

        .nav-link:not(.btn-nav-cta)::after {
            content: '';
            position: absolute;
            width: 0;
            height: 2px;
            bottom: 4px;
            left: 50%;
            background-color: var(--primary);
            transition: all 0.3s ease;
            transform: translateX(-50%);
            border-radius: 2px;
        }

        .nav-link:not(.btn-nav-cta):hover::after {
            width: 65%;
        }

        .btn-nav-cta {
            background: var(--primary);
            color: white !important;
            border-radius: 50px;
            padding: 0.5rem 1.35rem !important;
            font-weight: 600;
            box-shadow: 0 4px 14px rgba(16, 185, 129, 0.35);
            transition: all 0.3s ease;
        }

        .btn-nav-cta:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
            box-shadow: 0 6px 18px rgba(16, 185, 129, 0.45);
        }

        /* Hero Section */
        .hero {
            position: relative;
            background: url('https://images.unsplash.com/photo-1542273917363-3b1817f69a2d?auto=format&fit=crop&w=1920&q=80') center/cover no-repeat;
            min-height: 92vh;
            display: flex;
            align-items: center;
            padding: 110px 0 90px;
        }

        .hero::before {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(135deg, rgba(4, 120, 87, 0.84) 0%, rgba(15, 23, 42, 0.92) 100%);
            z-index: 1;
        }

        .hero-content {
            position: relative;
            z-index: 2;
            color: white;
        }

        .hero-badge {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.22);
            color: #ffffff;
            border-radius: 50px;
            padding: 0.5rem 1.15rem;
            font-size: 0.88rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 0.55rem;
            margin-bottom: 1.5rem;
            animation: fadeInUp 0.8s ease-out;
        }

        .hero-badge-dot {
            width: 8px;
            height: 8px;
            background: #34d399;
            border-radius: 50%;
            box-shadow: 0 0 0 4px rgba(52, 211, 153, 0.25);
        }

        .hero-title {
            font-size: clamp(2.6rem, 5vw, 4.5rem);
            font-weight: 800;
            line-height: 1.12;
            margin-bottom: 1.35rem;
            letter-spacing: -1px;
            text-shadow: 0 10px 30px rgba(0, 0, 0, 0.3);
            animation: fadeInUp 0.9s ease-out 0.1s backwards;
        }

        .hero-subtitle {
            font-size: 1.18rem;
            font-weight: 300;
            line-height: 1.7;
            color: rgba(255, 255, 255, 0.88);
            margin-bottom: 2.25rem;
            max-width: 600px;
            animation: fadeInUp 0.9s ease-out 0.2s backwards;
        }

        .hero-actions {
            animation: fadeInUp 0.9s ease-out 0.3s backwards;
        }

        .btn-glow {
            background: var(--primary);
            color: white;
            padding: 0.95rem 2.25rem;
            font-size: 1.05rem;
            font-weight: 600;
            border-radius: 50px;
            border: none;
            transition: all 0.35s ease;
            box-shadow: 0 8px 24px rgba(16, 185, 129, 0.4);
        }

        .btn-glow:hover {
            background: #0ea572;
            transform: translateY(-3px);
            box-shadow: 0 12px 28px rgba(16, 185, 129, 0.55);
            color: white;
        }

        .btn-glass {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.28);
            color: white;
            padding: 0.95rem 2.25rem;
            font-size: 1.05rem;
            font-weight: 500;
            border-radius: 50px;
            transition: all 0.35s ease;
        }

        .btn-glass:hover {
            background: rgba(255, 255, 255, 0.22);
            transform: translateY(-3px);
            color: white;
        }

        /* Section Headings */
        .section-title {
            font-weight: 800;
            font-size: clamp(1.85rem, 3vw, 2.35rem);
            color: var(--text-dark);
            margin-bottom: 0.6rem;
            letter-spacing: -0.5px;
        }

        .section-subtitle {
            color: var(--text-muted);
            font-size: 1.05rem;
            max-width: 620px;
            margin: 0 auto;
        }

        /* Filter Card (Overlapping Hero Cleanly) */
        .filter-wrapper {
            margin-top: -52px;
            position: relative;
            z-index: 10;
            margin-bottom: 3rem;
        }

        .filter-card {
            background: white;
            border-radius: 20px;
            padding: 1.6rem 2rem;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
            border: 1px solid rgba(226, 232, 240, 0.9);
        }

        .date-input-group {
            max-width: 410px;
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid var(--border-color);
            transition: border-color 0.25s ease, box-shadow 0.25s ease;
        }

        .date-input-group:focus-within {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.15);
        }

        .date-input {
            border: none !important;
            padding: 0.78rem 1rem;
            font-family: 'Outfit', sans-serif;
            font-size: 0.98rem;
            font-weight: 500;
            color: var(--text-dark);
        }

        .date-input:focus {
            box-shadow: none !important;
        }

        .btn-search {
            background: var(--text-dark);
            color: white;
            border: none;
            padding: 0.78rem 1.6rem;
            font-weight: 600;
            font-size: 0.98rem;
            transition: all 0.25s ease;
        }

        .btn-search:hover {
            background: var(--primary);
            color: white;
        }

        /* Quota Card */
        .quota-card {
            background: var(--card-bg);
            border-radius: 20px;
            border: 1px solid var(--border-color);
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.04);
            transition: all 0.35s ease;
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
        }

        .quota-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 18px 36px rgba(16, 185, 129, 0.12);
            border-color: rgba(16, 185, 129, 0.35);
        }

        .quota-card-body {
            padding: 2rem;
            display: flex;
            flex-direction: column;
            flex-grow: 1;
        }

        .card-icon-wrapper {
            width: 52px;
            height: 52px;
            border-radius: 14px;
            background: var(--primary-light);
            color: var(--primary-dark);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.45rem;
        }

        .jalur-title {
            font-weight: 700;
            font-size: 1.35rem;
            margin: 1.25rem 0 1.1rem;
            color: var(--text-dark);
        }

        .quota-stat {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.6rem;
            font-size: 0.94rem;
        }

        .quota-label {
            color: var(--text-muted);
            font-weight: 500;
        }

        .quota-value {
            font-weight: 700;
            color: var(--text-dark);
        }

        .badge-custom {
            padding: 0.5em 1em;
            border-radius: 50px;
            font-weight: 600;
            font-size: 0.82rem;
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
        }

        .progress-custom {
            height: 8px;
            border-radius: 10px;
            background-color: #e2e8f0;
            margin: 1.1rem 0 1.4rem;
            overflow: hidden;
        }

        .progress-bar-custom {
            height: 100%;
            border-radius: 10px;
            transition: width 0.8s ease-in-out;
        }

        .price-box {
            background: #f8fafc;
            border: 1px solid #f1f5f9;
            border-radius: 14px;
            padding: 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: auto;
        }

        .price-item {
            text-align: center;
            flex: 1;
        }

        .price-label {
            font-size: 0.72rem;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
            margin-bottom: 0.2rem;
            display: block;
        }

        .price-value {
            font-weight: 700;
            color: var(--text-dark);
            font-size: 1.02rem;
        }

        .price-divider {
            width: 1px;
            height: 34px;
            background: #cbd5e1;
            margin: 0 0.75rem;
        }

        /* Flowchart Section */
        .flowchart-section {
            background-color: white;
            padding: 5rem 0;
            border-top: 1px solid #f1f5f9;
        }

        .flow-card {
            background: #ffffff;
            border-radius: 18px;
            padding: 1.75rem 1.25rem;
            text-align: center;
            box-shadow: 0 6px 20px rgba(15, 23, 42, 0.04);
            height: 100%;
            border: 1px solid #f1f5f9;
            position: relative;
            z-index: 2;
            transition: all 0.3s ease;
        }

        .flow-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 14px 28px rgba(16, 185, 129, 0.12);
            border-color: rgba(16, 185, 129, 0.25);
        }

        .flow-icon {
            width: 64px;
            height: 64px;
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.55rem;
            margin: 0 auto 1.25rem;
            box-shadow: 0 8px 18px rgba(16, 185, 129, 0.25);
        }

        .flow-arrow {
            position: absolute;
            top: 50%;
            right: -18px;
            transform: translateY(-50%);
            font-size: 1.15rem;
            color: #cbd5e1;
            z-index: 3;
        }

        @media (max-width: 991px) {
            .flow-arrow {
                display: none;
            }
            .filter-wrapper {
                margin-top: -30px;
            }
            .date-input-group {
                max-width: 100%;
            }
        }

        /* Features/Benefits Section */
        .benefits-section {
            background-color: var(--bg-color);
            padding: 5rem 0;
            border-top: 1px solid var(--border-color);
        }

        .benefit-card {
            background: white;
            border-radius: 20px;
            border: 1px solid #f1f5f9;
            box-shadow: 0 6px 20px rgba(15, 23, 42, 0.03);
            text-align: center;
            padding: 2.25rem 1.75rem;
            height: 100%;
            transition: all 0.3s ease;
        }

        .benefit-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 14px 30px rgba(15, 23, 42, 0.07);
        }

        .benefit-icon {
            width: 72px;
            height: 72px;
            background: var(--primary-light);
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1.4rem;
            font-size: 1.85rem;
            color: var(--primary-dark);
            transition: all 0.3s ease;
        }

        .benefit-card:hover .benefit-icon {
            background: var(--primary);
            color: white;
            transform: scale(1.06);
            box-shadow: 0 10px 20px rgba(16, 185, 129, 0.25);
        }

        .benefit-title {
            font-weight: 700;
            font-size: 1.22rem;
            margin-bottom: 0.75rem;
            color: var(--text-dark);
        }

        .benefit-desc {
            color: var(--text-muted);
            line-height: 1.65;
            font-size: 0.96rem;
            margin-bottom: 0;
        }

        /* Footer */
        .footer {
            background: var(--text-dark);
            color: white;
            padding: 3.5rem 0 2rem;
        }

        .footer-brand {
            font-weight: 800;
            font-size: 1.6rem;
            margin-bottom: 0.75rem;
            letter-spacing: -0.5px;
        }

        .footer-text {
            color: rgba(255, 255, 255, 0.65);
            font-weight: 300;
            font-size: 0.96rem;
        }

        .social-link {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.08);
            color: rgba(255, 255, 255, 0.8);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            transition: all 0.25s ease;
        }

        .social-link:hover {
            background: var(--primary);
            color: white;
            transform: translateY(-2px);
        }

        /* Animations */
        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(24px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>

<body>

    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg fixed-top">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center" href="index.php">
                <i class="fas fa-leaf me-2 text-success"></i>
                TNGC Ticketing
            </a>
            <button class="navbar-toggler border-0 shadow-none" type="button" data-bs-toggle="collapse"
                data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon" style="filter: invert(1);"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-1 mt-3 mt-lg-0">
                    <li class="nav-item"><a class="nav-link" href="#beranda">Beranda</a></li>
                    <li class="nav-item"><a class="nav-link" href="#cek-kuota">Info Kuota</a></li>
                    <li class="nav-item"><a class="nav-link" href="status.php">Cek Status</a></li>
                    <li class="nav-item ms-lg-2"><a class="nav-link btn-nav-cta text-center" href="daftar.php">Daftar Sekarang</a></li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Hero Section -->
    <section class="hero" id="beranda">
        <div class="container">
            <div class="row">
                <div class="col-lg-8 hero-content">
                    <div class="hero-badge">
                        <span class="hero-badge-dot"></span>
                        Sistem Ticketing Resmi TNGC
                    </div>
                    <h1 class="hero-title">Eksplorasi Keindahan<br>Gunung Ciremai</h1>
                    <p class="hero-subtitle">Mulai petualangan Anda dengan mudah. Pesan tiket pendakian Taman Nasional
                        Gunung Ciremai secara online, cepat, dan aman tanpa harus antre.</p>
                    <div class="d-flex gap-3 flex-wrap hero-actions">
                        <a href="daftar.php" class="btn btn-glow d-inline-flex align-items-center">
                            <i class="fas fa-hiking me-2"></i> Daftar Pendakian
                        </a>
                        <a href="status.php" class="btn btn-glass d-inline-flex align-items-center">
                            <i class="fas fa-search me-2"></i> Cek Booking
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Filter Section (Overlapping Hero) -->
    <div class="container filter-wrapper" id="cek-kuota">
        <div class="row justify-content-center">
            <div class="col-lg-9 col-xl-8">
                <div class="filter-card">
                    <form method="GET" action="#cek-kuota"
                        class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                        <div class="text-center text-md-start">
                            <h5 class="fw-bold text-dark mb-1">Cek Ketersediaan Kuota</h5>
                            <p class="text-muted small mb-0">Pilih tanggal untuk melihat sisa kuota di setiap jalur pendakian.</p>
                        </div>
                        <div class="input-group date-input-group w-100">
                            <span class="input-group-text bg-white border-0 ps-3 pe-1">
                                <i class="fas fa-calendar-alt text-muted"></i>
                            </span>
                            <input type="date" name="date" class="form-control date-input"
                                value="<?= htmlspecialchars($filter_date) ?>" min="<?= date('Y-m-d') ?>" required>
                            <button type="submit" class="btn btn-search">Tampilkan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Quota Results Section -->
    <section class="container pb-5">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
            <div>
                <h4 class="fw-bold text-dark mb-0">Kuota Jalur Pendakian</h4>
            </div>
            <span class="badge bg-white text-secondary border px-3 py-2 rounded-pill fw-medium shadow-sm">
                <i class="far fa-calendar-check text-success me-1"></i>
                Tanggal: <strong class="text-dark"><?= date('d M Y', strtotime($filter_date)) ?></strong>
            </span>
        </div>

        <div class="row g-4 justify-content-center">
            <?php foreach ($jalurList as $j): ?>
                <?php
                $sisa_kuota = $j['kuota_harian'] - $j['terisi_hari_ini'];
                if ($sisa_kuota < 0) {
                    $sisa_kuota = 0;
                }
                $persentase = $j['kuota_harian'] > 0
                    ? min(100, ($j['terisi_hari_ini'] / $j['kuota_harian']) * 100)
                    : 0;

                // Warna progres dan badge
                $colorClass = 'bg-success';
                $textColor = 'text-success';
                $badgeBg = 'rgba(16, 185, 129, 0.12)';

                if ($sisa_kuota <= 10) {
                    $colorClass = 'bg-danger';
                    $textColor = 'text-danger';
                    $badgeBg = 'rgba(239, 68, 68, 0.12)';
                } elseif ($sisa_kuota <= 30) {
                    $colorClass = 'bg-warning';
                    $textColor = 'text-warning';
                    $badgeBg = 'rgba(245, 158, 11, 0.15)';
                }
                ?>
                <div class="col-md-6 col-xl-4">
                    <div class="quota-card">
                        <div class="quota-card-body">
                            <div class="d-flex justify-content-between align-items-center">
                                <div class="card-icon-wrapper">
                                    <i class="fas fa-map-signs"></i>
                                </div>
                                <span class="badge-custom <?= $textColor ?>" style="background: <?= $badgeBg ?>;">
                                    <i class="fas fa-ticket-alt"></i> <?= $sisa_kuota ?> Tersedia
                                </span>
                            </div>

                            <h3 class="jalur-title"><?= htmlspecialchars($j['nama_jalur']) ?></h3>

                            <div class="quota-stat">
                                <span class="quota-label">Kapasitas Harian</span>
                                <span class="quota-value"><?= $j['kuota_harian'] ?> Orang</span>
                            </div>
                            <div class="quota-stat">
                                <span class="quota-label">Terisi</span>
                                <span class="quota-value"><?= $j['terisi_hari_ini'] ?> Orang</span>
                            </div>

                            <div class="progress-custom">
                                <div class="progress-bar-custom <?= $colorClass ?>" role="progressbar"
                                    style="width: <?= $persentase ?>%" aria-valuenow="<?= $persentase ?>" aria-valuemin="0"
                                    aria-valuemax="100">
                                </div>
                            </div>

                            <div class="price-box">
                                <div class="price-item">
                                    <span class="price-label">Domestik (WNI)</span>
                                    <span class="price-value">Rp <?= number_format($j['harga_wni'], 0, ',', '.') ?></span>
                                </div>
                                <div class="price-divider"></div>
                                <div class="price-item">
                                    <span class="price-label">Mancanegara (WNA)</span>
                                    <span class="price-value">Rp <?= number_format($j['harga_wna'], 0, ',', '.') ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php if (empty($jalurList)): ?>
                <div class="col-12 text-center py-5">
                    <div class="p-5 bg-white rounded-4 shadow-sm border border-light d-inline-block">
                        <i class="fas fa-box-open fa-3x text-muted mb-3"></i>
                        <h4 class="fw-bold text-dark">Data Tidak Tersedia</h4>
                        <p class="text-muted mb-0">Saat ini tidak ada jalur pendakian yang aktif atau dibuka.</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Flowchart / Alur Pendaftaran -->
    <section class="flowchart-section">
        <div class="container">
            <div class="text-center mb-5">
                <h2 class="section-title">Alur Proses Pendaftaran</h2>
                <p class="section-subtitle">Pahami tahapan mudah dari mulai pendaftaran online hingga siap mendaki di pos tiket.</p>
            </div>

            <div class="row row-cols-1 row-cols-md-3 row-cols-lg-5 g-4 justify-content-center">
                <!-- Step 1 -->
                <div class="col position-relative">
                    <div class="flow-card">
                        <div class="flow-icon"><i class="fas fa-calendar-check"></i></div>
                        <h6 class="fw-bold text-dark mb-2">1. Pilih Jadwal</h6>
                        <p class="small text-muted mb-0">Tentukan jalur & tanggal pendakian.</p>
                    </div>
                    <i class="fas fa-chevron-right flow-arrow"></i>
                </div>
                <!-- Step 2 -->
                <div class="col position-relative">
                    <div class="flow-card">
                        <div class="flow-icon" style="background: linear-gradient(135deg, #3b82f6, #1d4ed8); box-shadow: 0 8px 18px rgba(59, 130, 246, 0.25);"><i class="fas fa-users"></i></div>
                        <h6 class="fw-bold text-dark mb-2">2. Isi Data Peserta</h6>
                        <p class="small text-muted mb-0">Lengkapi data diri dan KTP seluruh anggota.</p>
                    </div>
                    <i class="fas fa-chevron-right flow-arrow"></i>
                </div>
                <!-- Step 3 -->
                <div class="col position-relative">
                    <div class="flow-card">
                        <div class="flow-icon" style="background: linear-gradient(135deg, #f59e0b, #b45309); box-shadow: 0 8px 18px rgba(245, 158, 11, 0.25);"><i class="fas fa-wallet"></i></div>
                        <h6 class="fw-bold text-dark mb-2">3. Pembayaran</h6>
                        <p class="small text-muted mb-0">Transfer sesuai nominal tagihan rekap.</p>
                    </div>
                    <i class="fas fa-chevron-right flow-arrow"></i>
                </div>
                <!-- Step 4 -->
                <div class="col position-relative">
                    <div class="flow-card">
                        <div class="flow-icon" style="background: linear-gradient(135deg, #8b5cf6, #5b21b6); box-shadow: 0 8px 18px rgba(139, 92, 246, 0.25);"><i class="fas fa-clock"></i></div>
                        <h6 class="fw-bold text-dark mb-2">4. Verifikasi</h6>
                        <p class="small text-muted mb-0">Admin akan memvalidasi bukti bayar Anda.</p>
                    </div>
                    <i class="fas fa-chevron-right flow-arrow"></i>
                </div>
                <!-- Step 5 -->
                <div class="col position-relative">
                    <div class="flow-card">
                        <div class="flow-icon" style="background: linear-gradient(135deg, #10b981, #047857); box-shadow: 0 8px 18px rgba(16, 185, 129, 0.25);"><i class="fas fa-qrcode"></i></div>
                        <h6 class="fw-bold text-dark mb-2">5. Pos Pendakian</h6>
                        <p class="small text-muted mb-0">Tunjukkan E-Tiket (Barcode) ke petugas pos.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Benefits Section -->
    <section class="benefits-section">
        <div class="container">
            <div class="text-center mb-5">
                <h2 class="section-title">Mengapa Memesan Secara Online?</h2>
                <p class="section-subtitle">Nikmati berbagai kemudahan untuk pengalaman pendakian terbaik Anda dari
                    awal.</p>
            </div>
            <div class="row g-4 justify-content-center">
                <div class="col-md-4">
                    <div class="benefit-card">
                        <div class="benefit-icon">
                            <i class="fas fa-stopwatch"></i>
                        </div>
                        <h4 class="benefit-title">Cepat & Praktis</h4>
                        <p class="benefit-desc">Proses pendaftaran hanya memakan waktu kurang dari 5 menit. Tidak perlu
                            repot antre panjang di loket masuk.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="benefit-card">
                        <div class="benefit-icon">
                            <i class="fas fa-shield-halved"></i>
                        </div>
                        <h4 class="benefit-title">Aman & Terpercaya</h4>
                        <p class="benefit-desc">Pembayaran terverifikasi dengan transparan. Tiket langsung diterbitkan
                            berupa E-Ticket resmi yang dilengkapi QR Code.</p>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="benefit-card">
                        <div class="benefit-icon">
                            <i class="fas fa-tree"></i>
                        </div>
                        <h4 class="benefit-title">Ramah Lingkungan</h4>
                        <p class="benefit-desc">Dukung gerakan pelestarian alam tanpa tiket kertas (Paperless). Cukup
                            tunjukkan layar HP di gerbang pemeriksaan.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <div class="container text-center">
            <div class="footer-brand">
                <i class="fas fa-leaf text-success me-2"></i> TNGC Ticketing
            </div>
            <p class="footer-text mb-4">Sistem Informasi Pemesanan Tiket Pendakian<br>Taman Nasional Gunung Ciremai.</p>
            <div class="d-flex justify-content-center gap-3 mb-4">
                <a href="#" class="social-link" aria-label="Instagram"><i class="fab fa-instagram"></i></a>
                <a href="#" class="social-link" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>
                <a href="#" class="social-link" aria-label="YouTube"><i class="fab fa-youtube"></i></a>
            </div>
            <hr class="opacity-25 mb-4 border-secondary">
            <p class="mb-0 small text-white-50">&copy; <?= date('Y') ?> Taman Nasional Gunung Ciremai. Hak Cipta
                Dilindungi.</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Navbar scroll effect
        document.addEventListener("DOMContentLoaded", function () {
            const navbar = document.querySelector('.navbar');

            function updateNavbar() {
                if (window.scrollY > 50) {
                    navbar.style.background = 'rgba(15, 23, 42, 0.98)';
                    navbar.style.boxShadow = '0 4px 30px rgba(0, 0, 0, 0.1)';
                    navbar.style.padding = '0.75rem 0';
                } else {
                    navbar.style.background = 'rgba(15, 23, 42, 0.85)';
                    navbar.style.boxShadow = 'none';
                    navbar.style.padding = '1rem 0';
                }
            }

            window.addEventListener('scroll', updateNavbar);
            updateNavbar(); // Init

            // Smooth scroll for anchor links
            document.querySelectorAll('a[href^="#"]').forEach(anchor => {
                anchor.addEventListener('click', function (e) {
                    e.preventDefault();
                    const target = document.querySelector(this.getAttribute('href'));
                    if (target) {
                        window.scrollTo({
                            top: target.offsetTop - 70,
                            behavior: 'smooth'
                        });
                    }
                });
            });
        });
    </script>
</body>

</html>