<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('karyawan');

$user = current_user();
$userId = (int)$user['id'];
$today = date('Y-m-d');

$filterBulan = trim((string)($_GET['bulan'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $filterBulan)) {
    $filterBulan = date('Y-m');
}
$awalBulan = $filterBulan . '-01';
$akhirBulan = date('Y-m-t', strtotime($awalBulan));

// Jadwal shift mendatang (mulai hari ini hingga 14 jadwal ke depan)
$stmtUpcoming = $pdo->prepare("
    SELECT
        js.tanggal,
        js.catatan,
        s.nama_shift,
        s.jam_masuk,
        s.jam_pulang,
        a.status_kehadiran
    FROM jadwal_shift js
    INNER JOIN shifts s ON s.id = js.shift_id
    LEFT JOIN absensi a ON a.jadwal_id = js.id
    WHERE js.user_id = ? AND js.tanggal >= ?
    ORDER BY js.tanggal ASC
    LIMIT 14
");
$stmtUpcoming->execute([$userId, $today]);
$jadwalMendatang = $stmtUpcoming->fetchAll();

// Riwayat absensi & jadwal pada bulan terpilih
$stmtRiwayat = $pdo->prepare("
    SELECT
        js.tanggal,
        js.catatan AS catatan_jadwal,
        s.nama_shift,
        s.jam_masuk,
        s.jam_pulang,
        a.waktu_masuk,
        a.foto_masuk,
        a.waktu_pulang,
        a.foto_pulang,
        a.status_kehadiran,
        a.menit_terlambat,
        a.keterangan
    FROM jadwal_shift js
    INNER JOIN shifts s ON s.id = js.shift_id
    LEFT JOIN absensi a ON a.jadwal_id = js.id
    WHERE js.user_id = ? AND js.tanggal BETWEEN ? AND ?
    ORDER BY js.tanggal DESC
");
$stmtRiwayat->execute([$userId, $awalBulan, $akhirBulan]);
$riwayatBulan = $stmtRiwayat->fetchAll();

$ringkas = ['hadir' => 0, 'terlambat' => 0, 'izin' => 0, 'alpha' => 0];
foreach ($riwayatBulan as $rb) {
    $st = $rb['status_kehadiran'] ?? 'belum_absen';
    if ($st === 'hadir') {
        $ringkas['hadir']++;
    } elseif ($st === 'terlambat') {
        $ringkas['terlambat']++;
    } elseif (in_array($st, ['izin', 'sakit', 'cuti'], true)) {
        $ringkas['izin']++;
    } elseif ($st === 'alpha') {
        $ringkas['alpha']++;
    }
}

$pageTitle = 'Jadwal & Riwayat Absensi';
$activeMenu = 'riwayat';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Jadwal Shift &amp; Riwayat Kehadiran Saya</h1>
        <p class="page-subtitle">Pantau jadwal kerja mendatang dan riwayat selfie kehadiran bulanan Anda.</p>
    </div>
    <div>
        <a href="<?= e(base_url('karyawan/index.php')) ?>" class="btn btn-primary">📸 Halaman Absen Hari Ini</a>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">🗓️ Jadwal Shift Mendatang (Mulai Hari Ini)</h2>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Shift</th>
                    <th>Jam Kerja</th>
                    <th>Catatan Admin</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($jadwalMendatang)): ?>
                    <tr>
                        <td colspan="5" class="empty-state">Belum ada jadwal shift mendatang yang diinput Admin.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($jadwalMendatang as $jm): ?>
                        <tr>
                            <td style="font-weight:700;">
                                <?= e(tanggal_indo($jm['tanggal'], true)) ?>
                                <?php if ($jm['tanggal'] === $today): ?>
                                    <span class="badge badge-primary">Hari Ini</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-weight:600;"><?= e($jm['nama_shift']) ?></td>
                            <td><?= e(jam_indo($jm['jam_masuk'])) ?> - <?= e(jam_indo($jm['jam_pulang'])) ?></td>
                            <td><?= e($jm['catatan'] ?: '-') ?></td>
                            <td><?= badge_status($jm['status_kehadiran'] ?? 'belum_absen') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Riwayat Kehadiran Bulan <?= e($filterBulan) ?></h2>
        <form method="get" action="<?= e(base_url('karyawan/riwayat.php')) ?>" style="display:flex;gap:8px;align-items:center;">
            <input type="month" name="bulan" class="form-control" value="<?= e($filterBulan) ?>" style="width:auto;padding:6px 10px;">
            <button type="submit" class="btn btn-sm btn-primary">Filter</button>
        </form>
    </div>

    <div class="card-body" style="padding-bottom:0;">
        <div class="stats-grid" style="margin-bottom:16px;">
            <div class="stat-card" style="padding:14px;">
                <span class="stat-label">Hadir Tepat Waktu</span>
                <span class="stat-value" style="font-size:1.45rem;color:var(--success);"><?= $ringkas['hadir'] ?></span>
            </div>
            <div class="stat-card" style="padding:14px;">
                <span class="stat-label">Terlambat</span>
                <span class="stat-value" style="font-size:1.45rem;color:var(--warning);"><?= $ringkas['terlambat'] ?></span>
            </div>
            <div class="stat-card" style="padding:14px;">
                <span class="stat-label">Izin / Sakit / Cuti</span>
                <span class="stat-value" style="font-size:1.45rem;color:var(--info);"><?= $ringkas['izin'] ?></span>
            </div>
            <div class="stat-card" style="padding:14px;">
                <span class="stat-label">Alpha</span>
                <span class="stat-value" style="font-size:1.45rem;color:var(--danger);"><?= $ringkas['alpha'] ?></span>
            </div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Shift</th>
                    <th>Clock-In</th>
                    <th>Selfie In</th>
                    <th>Clock-Out</th>
                    <th>Selfie Out</th>
                    <th>Terlambat</th>
                    <th>Status</th>
                    <th>Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($riwayatBulan)): ?>
                    <tr>
                        <td colspan="9" class="empty-state">Tidak ada riwayat jadwal/absensi pada bulan ini.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($riwayatBulan as $rw): ?>
                        <tr>
                            <td style="white-space:nowrap;font-weight:600;"><?= e(tanggal_indo($rw['tanggal'], true)) ?></td>
                            <td>
                                <div style="font-weight:600;"><?= e($rw['nama_shift']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e(jam_indo($rw['jam_masuk'])) ?> - <?= e(jam_indo($rw['jam_pulang'])) ?></div>
                            </td>
                            <td><?= $rw['waktu_masuk'] ? e(date('H:i:s', strtotime($rw['waktu_masuk']))) : '-' ?></td>
                            <td>
                                <?php if (!empty($rw['foto_masuk'])): ?>
                                    <?php $uIn = base_url($rw['foto_masuk']); ?>
                                    <img
                                        src="<?= e($uIn) ?>"
                                        alt="Selfie Masuk"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($uIn) ?>', 'Selfie Masuk — <?= e(tanggal_indo($rw['tanggal'])) ?>')"
                                    >
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td><?= $rw['waktu_pulang'] ? e(date('H:i:s', strtotime($rw['waktu_pulang']))) : '-' ?></td>
                            <td>
                                <?php if (!empty($rw['foto_pulang'])): ?>
                                    <?php $uOut = base_url($rw['foto_pulang']); ?>
                                    <img
                                        src="<?= e($uOut) ?>"
                                        alt="Selfie Pulang"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($uOut) ?>', 'Selfie Pulang — <?= e(tanggal_indo($rw['tanggal'])) ?>')"
                                    >
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= ((int)($rw['menit_terlambat'] ?? 0) > 0) ? ((int)$rw['menit_terlambat'] . ' mnt') : '-' ?>
                            </td>
                            <td><?= badge_status($rw['status_kehadiran'] ?? 'belum_absen') ?></td>
                            <td style="font-size:0.82rem;color:var(--text-muted);">
                                <?= e($rw['keterangan'] ?: ($rw['catatan_jadwal'] ?: '-')) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
