<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

// Aksi tandai Alpha pada jadwal yang sudah lewat/hari ini namun belum ada absensi
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'set_alpha') {
        $jadwalId = (int)($_POST['jadwal_id'] ?? 0);
        $stmtJ = $pdo->prepare('
            SELECT js.id, js.user_id, js.tanggal, a.id AS absensi_id
            FROM jadwal_shift js
            LEFT JOIN absensi a ON a.jadwal_id = js.id
            WHERE js.id = ?
            LIMIT 1
        ');
        $stmtJ->execute([$jadwalId]);
        $jdw = $stmtJ->fetch();

        if ($jdw && empty($jdw['absensi_id'])) {
            $stmtIns = $pdo->prepare("
                INSERT INTO absensi (jadwal_id, user_id, tanggal, status_kehadiran, menit_terlambat, keterangan)
                VALUES (?, ?, ?, 'alpha', 0, 'Ditandai Alpha oleh Admin')
            ");
            $stmtIns->execute([$jdw['id'], $jdw['user_id'], $jdw['tanggal']]);
            set_flash('warning', 'Status jadwal berhasil ditandai sebagai Alpha.');
        }
        $qs = http_build_query([
            'dari'    => $_POST['return_dari'] ?? date('Y-m-01'),
            'sampai'  => $_POST['return_sampai'] ?? date('Y-m-t'),
            'user_id' => $_POST['return_user_id'] ?? 0,
            'status'  => $_POST['return_status'] ?? 'semua',
        ]);
        redirect('admin/laporan.php?' . $qs);
    }
}

$filterDari = trim((string)($_GET['dari'] ?? date('Y-m-01')));
$filterSampai = trim((string)($_GET['sampai'] ?? date('Y-m-t')));
$filterUser = (int)($_GET['user_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? 'semua'));

$allowedStatus = ['semua', 'hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alpha', 'belum_absen'];
if (!in_array($filterStatus, $allowedStatus, true)) {
    $filterStatus = 'semua';
}

$karyawanList = $pdo->query("SELECT id, kode_karyawan, nama_lengkap, jabatan FROM users WHERE role = 'karyawan' ORDER BY nama_lengkap ASC")->fetchAll();

$sql = "
    SELECT
        js.id AS jadwal_id,
        js.user_id,
        js.tanggal,
        js.catatan AS catatan_jadwal,
        u.kode_karyawan,
        u.nama_lengkap,
        u.jabatan,
        s.nama_shift,
        s.jam_masuk,
        s.jam_pulang,
        a.id AS absensi_id,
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
    WHERE js.tanggal BETWEEN ? AND ?
";
$params = [$filterDari, $filterSampai];

if ($filterUser > 0) {
    $sql .= ' AND js.user_id = ?';
    $params[] = $filterUser;
}

if ($filterStatus === 'belum_absen') {
    $sql .= ' AND a.id IS NULL';
} elseif ($filterStatus !== 'semua') {
    $sql .= ' AND a.status_kehadiran = ?';
    $params[] = $filterStatus;
}

$sql .= ' ORDER BY js.tanggal DESC, s.jam_masuk ASC, u.nama_lengkap ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rekapRows = $stmt->fetchAll();

// Hitung statistik ringkasan berdasarkan hasil filter
$stat = [
    'total'       => count($rekapRows),
    'hadir'       => 0,
    'terlambat'   => 0,
    'izin_grup'   => 0,
    'alpha'       => 0,
    'belum_absen' => 0,
    'total_menit' => 0,
];
foreach ($rekapRows as $r) {
    $st = $r['status_kehadiran'] ?? 'belum_absen';
    $stat['total_menit'] += (int)($r['menit_terlambat'] ?? 0);
    if ($st === 'hadir') {
        $stat['hadir']++;
    } elseif ($st === 'terlambat') {
        $stat['terlambat']++;
    } elseif (in_array($st, ['izin', 'sakit', 'cuti'], true)) {
        $stat['izin_grup']++;
    } elseif ($st === 'alpha') {
        $stat['alpha']++;
    } else {
        $stat['belum_absen']++;
    }
}

$exportQuery = http_build_query([
    'dari'    => $filterDari,
    'sampai'  => $filterSampai,
    'user_id' => $filterUser,
    'status'  => $filterStatus,
]);

$pageTitle = 'Laporan Rekap Absensi & Export PDF';
$activeMenu = 'laporan';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Laporan Rekap Absensi &amp; Bukti Selfie</h1>
        <p class="page-subtitle">Filter rekapitulasi kehadiran karyawan, tinjau foto selfie, dan unduh dokumen PDF melalui Dompdf.</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a
            href="<?= e(base_url('admin/export_laporan_pdf.php?' . $exportQuery . '&preview=1')) ?>"
            target="_blank"
            rel="noopener"
            class="btn btn-outline"
        >
            👁 Preview PDF
        </a>
        <a
            href="<?= e(base_url('admin/export_laporan_pdf.php?' . $exportQuery)) ?>"
            class="btn btn-primary"
        >
            ⬇ Download PDF (Dompdf)
        </a>
    </div>
</div>

<div class="card">
    <div class="card-body" style="padding:16px 20px;">
        <form method="get" action="<?= e(base_url('admin/laporan.php')) ?>" class="filter-bar">
            <div class="filter-item">
                <label class="form-label" style="margin-bottom:2px;">Dari Tanggal</label>
                <input type="date" name="dari" class="form-control" value="<?= e($filterDari) ?>" required>
            </div>
            <div class="filter-item">
                <label class="form-label" style="margin-bottom:2px;">Sampai Tanggal</label>
                <input type="date" name="sampai" class="form-control" value="<?= e($filterSampai) ?>" required>
            </div>
            <div class="filter-item" style="min-width:200px;flex:1;">
                <label class="form-label" style="margin-bottom:2px;">Karyawan</label>
                <select name="user_id" class="form-select">
                    <option value="0">Semua Karyawan</option>
                    <?php foreach ($karyawanList as $k): ?>
                        <option value="<?= (int)$k['id'] ?>" <?= $filterUser === (int)$k['id'] ? 'selected' : '' ?>>
                            <?= e($k['nama_lengkap']) ?> (<?= e($k['kode_karyawan']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item" style="min-width:165px;">
                <label class="form-label" style="margin-bottom:2px;">Status Kehadiran</label>
                <select name="status" class="form-select">
                    <option value="semua" <?= $filterStatus === 'semua' ? 'selected' : '' ?>>Semua Status</option>
                    <option value="hadir" <?= $filterStatus === 'hadir' ? 'selected' : '' ?>>Hadir Tepat Waktu</option>
                    <option value="terlambat" <?= $filterStatus === 'terlambat' ? 'selected' : '' ?>>Terlambat</option>
                    <option value="izin" <?= $filterStatus === 'izin' ? 'selected' : '' ?>>Izin</option>
                    <option value="sakit" <?= $filterStatus === 'sakit' ? 'selected' : '' ?>>Sakit</option>
                    <option value="cuti" <?= $filterStatus === 'cuti' ? 'selected' : '' ?>>Cuti</option>
                    <option value="alpha" <?= $filterStatus === 'alpha' ? 'selected' : '' ?>>Alpha</option>
                    <option value="belum_absen" <?= $filterStatus === 'belum_absen' ? 'selected' : '' ?>>Belum Absen</option>
                </select>
            </div>
            <div style="display:flex;gap:8px;">
                <button type="submit" class="btn btn-primary">Terapkan Filter</button>
                <a href="<?= e(base_url('admin/laporan.php')) ?>" class="btn btn-outline">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-card">
        <span class="stat-label">Total Jadwal</span>
        <span class="stat-value"><?= $stat['total'] ?></span>
        <span class="stat-note">Periode terpilih</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Hadir Tepat Waktu</span>
        <span class="stat-value" style="color:var(--success);"><?= $stat['hadir'] ?></span>
        <span class="stat-note">Sesuai jam masuk shift</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Terlambat</span>
        <span class="stat-value" style="color:var(--warning);"><?= $stat['terlambat'] ?></span>
        <span class="stat-note">Total <?= $stat['total_menit'] ?> menit keterlambatan</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Izin / Sakit / Cuti</span>
        <span class="stat-value" style="color:var(--info);"><?= $stat['izin_grup'] ?></span>
        <span class="stat-note">Permohonan disetujui</span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Alpha / Belum Absen</span>
        <span class="stat-value" style="color:var(--danger);"><?= $stat['alpha'] ?></span>
        <span class="stat-note"><?= $stat['belum_absen'] ?> jadwal belum absen</span>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">
            Detail Rekap Kehadiran (<?= e(tanggal_indo($filterDari)) ?> s/d <?= e(tanggal_indo($filterSampai)) ?>)
        </h2>
        <span style="font-size:0.82rem;color:var(--text-muted);">Klik thumbnail selfie untuk melihat ukuran penuh</span>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>No</th>
                    <th>Tanggal</th>
                    <th>Karyawan</th>
                    <th>Shift</th>
                    <th>Jam Masuk</th>
                    <th>Selfie Masuk</th>
                    <th>Jam Pulang</th>
                    <th>Selfie Pulang</th>
                    <th>Terlambat</th>
                    <th>Status</th>
                    <th>Keterangan / Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rekapRows)): ?>
                    <tr>
                        <td colspan="11" class="empty-state">Tidak ditemukan data jadwal/absensi untuk filter yang dipilih.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rekapRows as $idx => $row): ?>
                        <?php $st = $row['status_kehadiran'] ?? 'belum_absen'; ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td style="white-space:nowrap;font-weight:600;"><?= e(tanggal_indo($row['tanggal'], true)) ?></td>
                            <td>
                                <div style="font-weight:700;"><?= e($row['nama_lengkap']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e($row['kode_karyawan']) ?> · <?= e($row['jabatan']) ?></div>
                            </td>
                            <td style="white-space:nowrap;">
                                <div style="font-weight:600;"><?= e($row['nama_shift']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e(jam_indo($row['jam_masuk'])) ?> - <?= e(jam_indo($row['jam_pulang'])) ?></div>
                            </td>
                            <td style="white-space:nowrap;">
                                <?= $row['waktu_masuk'] ? e(date('H:i:s', strtotime($row['waktu_masuk']))) : '-' ?>
                            </td>
                            <td>
                                <?php if (!empty($row['foto_masuk'])): ?>
                                    <?php $srcIn = base_url($row['foto_masuk']); ?>
                                    <img
                                        src="<?= e($srcIn) ?>"
                                        alt="Selfie Masuk"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($srcIn) ?>', 'Selfie Masuk — <?= e($row['nama_lengkap']) ?> (<?= e(tanggal_indo($row['tanggal'])) ?> <?= e(jam_indo($row['waktu_masuk'])) ?>)')"
                                    >
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:0.8rem;">-</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <?= $row['waktu_pulang'] ? e(date('H:i:s', strtotime($row['waktu_pulang']))) : '-' ?>
                            </td>
                            <td>
                                <?php if (!empty($row['foto_pulang'])): ?>
                                    <?php $srcOut = base_url($row['foto_pulang']); ?>
                                    <img
                                        src="<?= e($srcOut) ?>"
                                        alt="Selfie Pulang"
                                        class="selfie-thumb"
                                        onclick="openSelfieModal('<?= e($srcOut) ?>', 'Selfie Pulang — <?= e($row['nama_lengkap']) ?> (<?= e(tanggal_indo($row['tanggal'])) ?> <?= e(jam_indo($row['waktu_pulang'])) ?>)')"
                                    >
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:0.8rem;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int)($row['menit_terlambat'] ?? 0) > 0): ?>
                                    <span style="color:var(--danger);font-weight:600;"><?= (int)$row['menit_terlambat'] ?> mnt</span>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td><?= badge_status($st) ?></td>
                            <td>
                                <?php if (!empty($row['keterangan'])): ?>
                                    <div style="font-size:0.8rem;color:var(--text-muted);max-width:190px;"><?= e($row['keterangan']) ?></div>
                                <?php elseif (!empty($row['catatan_jadwal'])): ?>
                                    <div style="font-size:0.8rem;color:var(--text-muted);max-width:190px;"><?= e($row['catatan_jadwal']) ?></div>
                                <?php endif; ?>

                                <?php if ($st === 'belum_absen' && $row['tanggal'] <= date('Y-m-d')): ?>
                                    <form method="post" action="<?= e(base_url('admin/laporan.php')) ?>" style="margin-top:4px;" onsubmit="return confirm('Tandai jadwal <?= e($row['nama_lengkap']) ?> tanggal <?= e(tanggal_indo($row['tanggal'])) ?> sebagai Alpha?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="set_alpha">
                                        <input type="hidden" name="jadwal_id" value="<?= (int)$row['jadwal_id'] ?>">
                                        <input type="hidden" name="return_dari" value="<?= e($filterDari) ?>">
                                        <input type="hidden" name="return_sampai" value="<?= e($filterSampai) ?>">
                                        <input type="hidden" name="return_user_id" value="<?= $filterUser ?>">
                                        <input type="hidden" name="return_status" value="<?= e($filterStatus) ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Tandai Alpha</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
