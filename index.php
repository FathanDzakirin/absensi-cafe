<?php
declare(strict_types=1);

require_once __DIR__ . '/config/koneksi.php';

if (is_logged_in()) {
    $role = $_SESSION['user']['role'] ?? 'karyawan';
    redirect($role === 'admin' ? 'admin/index.php' : 'karyawan/index.php');
}

$error = '';
$usernameInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $usernameInput = trim((string)($_POST['username'] ?? ''));
    $passwordInput = (string)($_POST['password'] ?? '');

    if ($usernameInput === '' || $passwordInput === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare('SELECT id, kode_karyawan, nama_lengkap, username, password_hash, role, jabatan, no_hp, status_aktif FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$usernameInput]);
        $account = $stmt->fetch();

        if (!$account || !password_verify($passwordInput, $account['password_hash'])) {
            $error = 'Username atau password yang Anda masukkan salah.';
        } elseif ((int)$account['status_aktif'] !== 1) {
            $error = 'Akun Anda berstatus nonaktif. Silakan hubungi Admin Cafe.';
        } else {
            session_regenerate_id(true);
            unset($account['password_hash']);
            $_SESSION['user'] = $account;

            set_flash('success', 'Selamat datang, ' . $account['nama_lengkap'] . '!');
            redirect($account['role'] === 'admin' ? 'admin/index.php' : 'karyawan/index.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Sistem Absensi Karyawan Cafe</title>
    <link rel="stylesheet" href="<?= e(base_url('assets/style.css')) ?>">
</head>
<body>
<div class="login-page">
    <div class="login-card">
        <div class="login-header">
            <div class="login-logo">☕</div>
            <h1 style="margin:0;font-size:1.3rem;">Absensi Karyawan Cafe</h1>
            <p style="margin:6px 0 0;font-size:0.86rem;opacity:0.86;">Silakan masuk menggunakan akun Anda</p>
        </div>

        <div class="login-body">
            <?php if ($flash = get_flash()): ?>
                <div class="alert alert-<?= e($flash['type']) ?>">
                    <?= e($flash['message']) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(base_url('index.php')) ?>" autocomplete="on">
                <?= csrf_field() ?>

                <div class="form-group">
                    <label class="form-label" for="username">Username</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        class="form-control"
                        placeholder="Masukkan username"
                        value="<?= e($usernameInput) ?>"
                        required
                        autofocus
                    >
                </div>

                <div class="form-group" style="margin-bottom:20px;">
                    <label class="form-label" for="password">Password</label>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-control"
                        placeholder="Masukkan password"
                        required
                    >
                </div>

                <button type="submit" class="btn btn-primary btn-block" style="padding:11px 16px;">
                    Masuk ke Aplikasi
                </button>
            </form>

            <div style="margin-top:18px;padding-top:14px;border-top:1px dashed var(--border);font-size:0.8rem;color:var(--text-muted);text-align:center;">
                <?= e(tanggal_indo(date('Y-m-d'), true)) ?> · Zona Waktu WITA
            </div>
        </div>
    </div>
</div>
</body>
</html>
