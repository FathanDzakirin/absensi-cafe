<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

$today = date('Y-m-d');

// Statistik ringkas hari ini
$totalKaryawanAktif = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'karyawan' AND status_aktif = 1")->fetchColumn();

$stmtJadwalToday = $pdo->prepare('SELECT COUNT(*) FROM jadwal_shift WHERE tanggal = ?');
$stmtJadwalToday->execute([$today]);
$totalJadwalHariIni = (int)$stmtJadwalToday->fetchColumn();

$stmtRekapToday = $pdo->prepare("
    SELECT
        SUM(CASE WHEN status_kehadiran = 'hadir' THEN 1 ELSE 0 END) AS jml_hadir,
        SUM(CASE WHEN status_kehadiran = 'terlambat' THEN 1 ELSE 0 END) AS jml_terlambat,
        SUM(CASE WHEN status_kehadiran IN ('izin', 'sakit', 'cuti') THEN 1 ELSE 0 END) AS jml_izin,
        SUM(CASE WHEN status_kehadiran = 'alpha' THEN 1 ELSE 0 END) AS jml_alpha
    FROM absensi
    WHERE tanggal = ?
");
$stmtRekapToday->execute([$today]);
$rekapToday = $stmtRekapToday->fetch() ?: [];

$jmlHadir = (int)($rekapToday['jml_hadir'] ?? 0);
$jmlTerlambat = (int)($rekapToday['jml_terlambat'] ?? 0);
$jmlIzin = (int)($rekapToday['jml_izin'] ?? 0);
$jmlAlpha = (int)($rekapToday['jml_alpha'] ?? 0);
$jmlBelumAbsen = max(0, $totalJadwalHariIni - ($jmlHadir + $jmlTerlambat + $jmlIzin + $jmlAlpha));

$pendingIzin = (int)$pdo->query("SELECT COUNT(*) FROM pengajuan_izin WHERE status_persetujuan = 'menunggu'")->fetchColumn();

// Daftar jadwal & kehadiran hari ini beserta foto selfie
$stmtList = $pdo->prepare("
    SELECT
        js.id AS jadwal_id,
        js.tanggal,
        js.catatan AS catatan_jadwal,
        u.kode_karyawan,
        u.nama_lengkap,
        u.jabatan,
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
    INNER JOIN users u ON u.id = js.user_id
    INNER JOIN shifts s ON s.id = js.shift_id
    LEFT JOIN absensi a ON a.jadwal_id = js.id
    WHERE js.tanggal = ?
    ORDER BY s.jam_masuk ASC, u.nama_lengkap ASC
");
$stmtList->execute([$today]);
$daftarHariIni = $stmtList->fetchAll();

$pageTitle = 'Dashboard Admin';
$activeMenu = 'dashboard';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Dashboard Kehadiran Hari Ini</h1>
        <p class="page-subtitle"><?= e(tanggal_indo($today, true)) ?> — Pantau jadwal kerja dan bukti selfie karyawan secara langsung.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="<?= e(base_url('admin/jadwal.php')) ?>" class="btn btn-outline">+ Atur Jadwal Shift</a>
        <a href="<?= e(base_url('admin/laporan.php')) ?>" class="btn btn-primary">Rekap &amp; Export PDF</a>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-card">
        <span class="stat-label">Karyawan Aktif</span>
        <span class="stat-value"><?= $totalKaryawanAktif ?></span>
        <span class="stat-note">Total pegawai berstatus aktif</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Terjadwal Hari Ini</span>
        <span class="stat-value"><?= $totalJadwalHariIni ?></span>
        <span class="stat-note"><?= $jmlBelumAbsen ?> belum melakukan Clock-In</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Sudah Masuk</span>
        <span class="stat-value" style="color:var(--success);"><?= $jmlHadir + $jmlTerlambat ?></span>
        <span class="stat-note"><?= $jmlHadir ?> tepat waktu · <?= $jmlTerlambat ?> terlambat</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Izin / Alpha</span>
        <span class="stat-value"><?= $jmlIzin + $jmlAlpha ?></span>
        <span class="stat-note"><?= $jmlIzin ?> izin/sakit/cuti · <?= $jmlAlpha ?> alpha</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Izin Menunggu</span>
        <span class="stat-value" style="color:<?= $pendingIzin > 0 ? 'var(--warning)' : 'var(--brand-dark)' ?>;"><?= $pendingIzin ?></span>
        <span class="stat-note">
            <a href="<?= e(base_url('admin/izin.php')) ?>">Lihat permohonan izin &rarr;</a>
        </span>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Monitoring Shift &amp; Selfie Hari Ini (<?= e(tanggal_indo($today)) ?>)</h2>
        <span style="font-size:0.82rem;color:var(--text-muted);">Klik foto untuk memperbesar</span>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Shift</th>
                    <th>Clock-In</th>
                    <th>Selfie Masuk</th>
                    <th>Clock-Out</th>
                    <th>Selfie Pulang</th>
                    <th>Keterlambatan</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarHariIni)): ?>
                    <tr>
                        <td colspan="8" class="empty-state">
                            Belum ada karyawan yang dijadwalkan pada hari ini.
                            <div style="margin-top:10px;">
                                <a href="<?= e(base_url('admin/jadwal.php')) ?>" class="btn btn-sm btn-primary">Input Jadwal Sekarang</a>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarHariIni as $row): ?>
                        <?php $status = $row['status_kehadiran'] ?? 'belum_absen'; ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;"><?= e($row['nama_lengkap']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e($row['kode_karyawan']) ?> · <?= e($row['jabatan']) ?></div>
                            </td>
                            <td>
                                <div style="font-weight:600;"><?= e($row['nama_shift']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e(jam_indo($row['jam_masuk'])) ?> - <?= e(jam_indo($row['jam_pulang'])) ?></div>
                            </td>
                            <td><?= $row['waktu_masuk'] ? e(date('H:i:s', strtotime($row['waktu_masuk']))) : '-' ?></td>
                            <td>
                                <?php if (!empty($row['foto_masuk'])): ?>
                                    <?php $urlMasuk = base_url($row['foto_masuk']); ?>
                                    <img
                                        src="<?= e($urlMasuk) ?>"
                                        alt="Selfie Masuk"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($urlMasuk) ?>', 'Selfie Masuk — <?= e($row['nama_lengkap']) ?> (<?= e(jam_indo($row['waktu_masuk'])) ?>)')"
                                    >
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:0.8rem;">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= $row['waktu_pulang'] ? e(date('H:i:s', strtotime($row['waktu_pulang']))) : '-' ?></td>
                            <td>
                                <?php if (!empty($row['foto_pulang'])): ?>
                                    <?php $urlPulang = base_url($row['foto_pulang']); ?>
                                    <img
                                        src="<?= e($urlPulang) ?>"
                                        alt="Selfie Pulang"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($urlPulang) ?>', 'Selfie Pulang — <?= e($row['nama_lengkap']) ?> (<?= e(jam_indo($row['waktu_pulang'])) ?>)')"
                                    >
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:0.8rem;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int)($row['menit_terlambat'] ?? 0) > 0): ?>
                                    <span style="color:var(--danger);font-weight:600;"><?= (int)$row['menit_terlambat'] ?> menit</span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= badge_status($status) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
