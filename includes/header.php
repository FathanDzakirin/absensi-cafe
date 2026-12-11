<?php
declare(strict_types=1);

$user = current_user();
$role = $user['role'] ?? '';
$pageTitle = $pageTitle ?? 'Sistem Absensi Karyawan Cafe';
$activeMenu = $activeMenu ?? '';

$pendingIzinCount = 0;
if ($role === 'admin' && isset($pdo)) {
    try {
        $pendingIzinCount = (int)$pdo->query("SELECT COUNT(*) FROM pengajuan_izin WHERE status_persetujuan = 'menunggu'")->fetchColumn();
    } catch (Throwable $e) {
        $pendingIzinCount = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — Absensi Cafe</title>
    <link rel="stylesheet" href="<?= e(base_url('assets/style.css')) ?>">
</head>
<body>
<header class="navbar">
    <div class="navbar-inner">
        <a class="brand-logo" href="<?= e(base_url($role === 'admin' ? 'admin/index.php' : 'karyawan/index.php')) ?>">
            <span class="brand-icon">☕</span>
            <span>Absensi Cafe</span>
        </a>

        <button type="button" class="nav-toggle" onclick="document.getElementById('navCollapse').classList.toggle('open')" aria-label="Menu">
            ☰
        </button>

        <div id="navCollapse" class="nav-collapse">
            <nav class="nav-menu">
                <?php if ($role === 'admin'): ?>
                    <a class="nav-link <?= $activeMenu === 'dashboard' ? 'active' : '' ?>" href="<?= e(base_url('admin/index.php')) ?>">Dashboard</a>
                    <a class="nav-link <?= $activeMenu === 'karyawan' ? 'active' : '' ?>" href="<?= e(base_url('admin/karyawan.php')) ?>">Karyawan</a>
                    <a class="nav-link <?= $activeMenu === 'shifts' ? 'active' : '' ?>" href="<?= e(base_url('admin/shifts.php')) ?>">Master Shift</a>
                    <a class="nav-link <?= $activeMenu === 'jadwal' ? 'active' : '' ?>" href="<?= e(base_url('admin/jadwal.php')) ?>">Jadwal Shift</a>
                    <a class="nav-link <?= $activeMenu === 'izin' ? 'active' : '' ?>" href="<?= e(base_url('admin/izin.php')) ?>">
                        <span>Persetujuan Izin</span>
                        <?php if ($pendingIzinCount > 0): ?>
                            <span class="nav-pill-count"><?= $pendingIzinCount ?></span>
                        <?php endif; ?>
                    </a>
                    <a class="nav-link <?= $activeMenu === 'laporan' ? 'active' : '' ?>" href="<?= e(base_url('admin/laporan.php')) ?>">Laporan &amp; PDF</a>
                <?php elseif ($role === 'karyawan'): ?>
                    <a class="nav-link <?= $activeMenu === 'absen' ? 'active' : '' ?>" href="<?= e(base_url('karyawan/index.php')) ?>">Absen Selfie</a>
                    <a class="nav-link <?= $activeMenu === 'riwayat' ? 'active' : '' ?>" href="<?= e(base_url('karyawan/riwayat.php')) ?>">Jadwal &amp; Riwayat</a>
                    <a class="nav-link <?= $activeMenu === 'izin' ? 'active' : '' ?>" href="<?= e(base_url('karyawan/izin.php')) ?>">Pengajuan Izin</a>
                <?php endif; ?>
            </nav>

            <?php if ($user): ?>
                <div class="nav-user">
                    <div class="nav-user-info">
                        <div class="nav-user-name"><?= e($user['nama_lengkap']) ?></div>
                        <div class="nav-user-role"><?= e($user['kode_karyawan']) ?> · <?= e($user['jabatan']) ?></div>
                    </div>
                    <a class="btn-logout" href="<?= e(base_url('logout.php')) ?>" onclick="return confirm('Keluar dari sesi aplikasi?')">Keluar</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</header>

<main class="container">
    <?php if ($flash = get_flash()): ?>
        <div class="alert alert-<?= e($flash['type']) ?>">
            <?= e($flash['message']) ?>
        </div>
    <?php endif; ?>
