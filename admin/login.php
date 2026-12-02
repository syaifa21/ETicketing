<?php
session_start();
require_once '../config.php';

if (isset($_SESSION['role'])) {
    header('Location: index.php');
    exit;
}

$error = '';

// Default Super Admin User Creation (Run sekali jika tabel users kosong)
$cek_user = $conn->query("SELECT COUNT(*) FROM users")->fetchColumn();
if ($cek_user == 0) {
    // Cari id role Super Admin
    $role_id = $conn->query("SELECT id FROM roles WHERE name = 'Super Admin'")->fetchColumn();
    if ($role_id) {
        $hashed = password_hash('admin123', PASSWORD_DEFAULT);
        $conn->query("INSERT INTO users (name, email, password, role_id) VALUES ('Administrator', 'admin@tngc.com', '$hashed', $role_id)");
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Proteksi Brute Force sederhana (Maksimal 5 percobaan gagal, kunci 5 menit)
    $lockout_time = 300;
    if (isset($_SESSION['login_locked_until']) && time() < $_SESSION['login_locked_until']) {
        $sisa = ceil(($_SESSION['login_locked_until'] - time()) / 60);
        $error = "Terlalu banyak percobaan gagal. Silakan coba lagi dalam $sisa menit.";
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $conn->prepare("SELECT u.*, r.name as role_name FROM users u JOIN roles r ON u.role_id = r.id WHERE u.email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            // Mencegah Session Fixation
            session_regenerate_id(true);
            unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name'] = $user['name'];
            $_SESSION['role'] = $user['role_name'];
            $_SESSION['jalur_id'] = $user['jalur_id'];
            $jalurIds = [];
            if (!empty($user['jalur_id'])) $jalurIds[] = (int)$user['jalur_id'];
            if (!empty($user['jalur_id_2']) && (int)$user['jalur_id_2'] !== (int)$user['jalur_id']) {
                $jalurIds[] = (int)$user['jalur_id_2'];
            }
            $_SESSION['jalur_ids'] = $jalurIds;
            $_SESSION['last_activity'] = time();
            header('Location: index.php');
            exit;
        } else {
            $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
            if ($_SESSION['login_attempts'] >= 5) {
                $_SESSION['login_locked_until'] = time() + $lockout_time;
                $_SESSION['login_attempts'] = 0;
                $error = 'Terlalu banyak percobaan login gagal. Akun dikunci sementara selama 5 menit.';
            } else {
                $error = 'Email atau Password salah!';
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
    <title>Login Admin E-Ticketing</title>
    <link rel="icon" href="<?= htmlspecialchars($favicon_admin) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
</head>

<body class="bg-light d-flex align-items-center justify-content-center" style="height: 100vh;">
    <div class="card shadow border-0" style="width: 400px; border-radius: 15px;">
        <div class="card-body p-4">
            <div class="text-center mb-4">
                <i class="fas fa-leaf text-success fa-3x mb-2"></i>
                <h4 class="text-success fw-bold">Admin Panel</h4>
                <p class="text-muted small">E-Ticketing TNGC</p>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger small"><i class="fas fa-exclamation-triangle"></i> <?= $error ?></div>
            <?php endif; ?>

            <form method="POST">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Email Address</label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-bold">Password</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <button type="submit" class="btn btn-success w-100 fw-bold">LOGIN <i
                        class="fas fa-sign-in-alt ms-1"></i></button>
            </form>
        </div>
    </div>
</body>

</html>