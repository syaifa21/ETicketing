<?php
if (!isset($_SESSION['role'])) {
    return;
}
$canValidate = ($_SESSION['role'] === 'Super Admin' || $_SESSION['role'] === 'Bendahara');
$isAdminMedis = ($_SESSION['role'] === 'Admin Medis');
?>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
    :root {
        --primary: #10b981; 
        --primary-dark: #047857; 
        --bg-color: #f8fafc; 
        --text-dark: #0f172a; 
        --text-muted: #64748b; 
        --sidebar-width: 260px;
    }
    body {
        font-family: 'Outfit', sans-serif !important;
        background-color: var(--bg-color) !important;
        color: var(--text-dark);
        padding-left: var(--sidebar-width);
    }
    .sidebar-admin {
        background: #1e293b !important;
        position: fixed;
        top: 0;
        left: 0;
        bottom: 0;
        width: var(--sidebar-width);
        z-index: 1030;
        overflow-y: auto;
        box-shadow: 4px 0 10px rgba(0,0,0,0.1);
        transition: all 0.3s;
    }
    .sidebar-admin .brand-logo {
        padding: 20px;
        font-size: 1.5rem;
        font-weight: 700;
        color: white;
        text-decoration: none;
        display: block;
        border-bottom: 1px solid rgba(255,255,255,0.05);
        margin-bottom: 15px;
    }
    .sidebar-admin .nav-link {
        color: #94a3b8 !important;
        padding: 12px 20px;
        font-weight: 500;
        transition: all 0.3s;
        border-radius: 0 25px 25px 0;
        margin-right: 15px;
        margin-bottom: 5px;
    }
    .sidebar-admin .nav-link:hover, .sidebar-admin .nav-link.active {
        color: white !important;
        background-color: var(--primary);
        box-shadow: 0 4px 10px rgba(16, 185, 129, 0.3);
    }
    .sidebar-admin .nav-link i {
        width: 25px;
        text-align: center;
        margin-right: 10px;
    }
    .sidebar-footer {
        position: absolute;
        bottom: 0;
        width: 100%;
        padding: 20px;
        border-top: 1px solid rgba(255,255,255,0.05);
        background: #0f172a;
    }
    /* Mobile & Tablet responsive */
    .mobile-header {
        display: none;
        position: fixed;
        top: 0; left: 0; right: 0;
        height: 60px;
        background: #1e293b;
        z-index: 1020;
        align-items: center;
        justify-content: space-between;
        padding: 0 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    }
    .sidebar-overlay {
        display: none;
        position: fixed; top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0,0,0,0.5);
        z-index: 1025;
    }
    @media (max-width: 991px) {
        body { padding-left: 0 !important; padding-top: 60px !important; }
        .sidebar-admin {
            transform: translateX(-100%);
        }
        .sidebar-admin.show {
            transform: translateX(0);
        }
        .sidebar-admin.show + .sidebar-overlay {
            display: block;
        }
        .mobile-header {
            display: flex !important;
        }
        /* Make sure cards and tables don't overflow on small screens */
        .card { overflow: hidden; }
        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    }
    .card {
        border-radius: 15px !important;
        border: none !important;
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06) !important;
    }
    .btn-primary, .bg-primary { background-color: #3b82f6 !important; border-color: #3b82f6 !important; }
    .btn-success, .bg-success { background-color: var(--primary) !important; border-color: var(--primary) !important; }
    .text-success { color: var(--primary) !important; }
    .btn-outline-success { color: var(--primary) !important; border-color: var(--primary) !important; }
    .btn-outline-success:hover { background-color: var(--primary) !important; color: white !important; }
    .table thead th { background-color: #1e293b !important; color: white !important; font-weight: 600; border-bottom: none; }
    .table { border-radius: 10px; overflow: hidden; }
</style>

<!-- Mobile Header Toggle -->
<div class="mobile-header">
    <a href="index.php" class="text-white text-decoration-none fw-bold fs-5">
        <i class="fas fa-leaf text-success me-2"></i>Admin TNGC
    </a>
    <button class="btn btn-outline-light btn-sm rounded" onclick="document.getElementById('adminSidebar').classList.toggle('show'); document.getElementById('sidebarOverlay').classList.toggle('show');">
        <i class="fas fa-bars"></i>
    </button>
</div>

<!-- Sidebar Overlay -->
<div class="sidebar-overlay" id="sidebarOverlay" onclick="document.getElementById('adminSidebar').classList.remove('show'); this.classList.remove('show');"></div>

<div class="sidebar-admin d-flex flex-column" id="adminSidebar">
    <a href="index.php" class="brand-logo">
        <i class="fas fa-leaf text-success me-2"></i>Admin TNGC
    </a>
    <ul class="nav flex-column mb-auto">
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'index.php' ? 'active' : '' ?>" href="index.php">
                <i class="fas fa-tachometer-alt"></i> Dashboard
            </a>
        </li>
        <?php if(!$isAdminMedis): ?>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'scanner.php' ? 'active' : '' ?>" href="scanner.php">
                <i class="fas fa-qrcode"></i> Scanner Tiket
            </a>
        </li>
        <?php endif; ?>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'kuota.php' ? 'active' : '' ?>" href="kuota.php">
                <i class="fas fa-calendar-check"></i> Pantau Kuota
            </a>
        </li>
        
        <?php if($canValidate): ?>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'bookings.php' ? 'active' : '' ?>" href="bookings.php">
                <i class="fas fa-money-check-alt"></i> Data Pembayaran
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'monitoring.php' ? 'active' : '' ?>" href="monitoring.php">
                <i class="fas fa-chart-line"></i> Monitoring
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'rekap.php' ? 'active' : '' ?>" href="rekap.php">
                <i class="fas fa-chart-bar"></i> Rekap Kunjungan
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'libur.php' ? 'active' : '' ?>" href="libur.php">
                <i class="fas fa-calendar-alt"></i> Kalender Libur
            </a>
        </li>
        <?php elseif($isAdminMedis): ?>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'bookings.php' ? 'active' : '' ?>" href="bookings.php">
                <i class="fas fa-stethoscope"></i> Data Kesehatan
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'monitoring.php' ? 'active' : '' ?>" href="monitoring.php">
                <i class="fas fa-chart-line"></i> Monitoring
            </a>
        </li>
        <?php else: ?>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'bookings.php' ? 'active' : '' ?>" href="bookings.php">
                <i class="fas fa-users"></i> Data Pengunjung
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'monitoring.php' ? 'active' : '' ?>" href="monitoring.php">
                <i class="fas fa-chart-line"></i> Monitoring
            </a>
        </li>
        <?php endif; ?>
        
        <?php if($_SESSION['role'] === 'Super Admin'): ?>
        <li class="nav-item mt-3">
            <small class="text-muted ms-4 mb-2 d-block fw-bold text-uppercase" style="font-size: 0.75rem;">Sistem</small>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'jalur.php' ? 'active' : '' ?>" href="jalur.php">
                <i class="fas fa-map-marked-alt"></i> Kelola Jalur
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'blacklist.php' ? 'active' : '' ?>" href="blacklist.php">
                <i class="fas fa-ban"></i> Kelola Blacklist
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'pengaturan_tiket.php' ? 'active' : '' ?>" href="pengaturan_tiket.php">
                <i class="fas fa-ticket-alt"></i> Pengaturan Tiket
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= basename($_SERVER['PHP_SELF']) == 'users.php' ? 'active' : '' ?>" href="users.php">
                <i class="fas fa-users-cog"></i> Kelola Akun
            </a>
        </li>
        <?php endif; ?>
    </ul>
    
    <div class="sidebar-footer text-white">
        <div class="d-flex align-items-center mb-3">
            <div class="bg-success rounded-circle d-flex align-items-center justify-content-center me-3" style="width: 40px; height: 40px;">
                <i class="fas fa-user text-white"></i>
            </div>
            <div>
                <strong class="d-block text-truncate" style="max-width: 150px;"><?= htmlspecialchars($_SESSION['name']) ?></strong>
                <span class="badge bg-secondary"><?= $_SESSION['role'] ?></span>
            </div>
        </div>
        <a href="logout.php" class="btn btn-outline-danger w-100 rounded-pill"><i class="fas fa-sign-out-alt"></i> Logout</a>
    </div>
</div>
<!-- Add a wrapper top margin for desktop to replace navbar spacing -->
<div class="mt-4 pt-2"></div>
