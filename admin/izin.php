<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

// Proses Setujui / Tolak Pengajuan Izin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $izinId = (int)($_POST['izin_id'] ?? 0);
    $catatanAdmin = trim((string)($_POST['catatan_admin'] ?? ''));

    if (in_array($action, ['disetujui', 'ditolak'], true) && $izinId > 0) {
        $stmtGet = $pdo->prepare('SELECT * FROM pengajuan_izin WHERE id = ? LIMIT 1');
        $stmtGet->execute([$izinId]);
        $izinRow = $stmtGet->fetch();

        if (!$izinRow) {
            set_flash('danger', 'Data pengajuan izin tidak ditemukan.');
            redirect('admin/izin.php');
        }

        $pdo->beginTransaction();
        try {
            $stmtUpd = $pdo->prepare('
                UPDATE pengajuan_izin
                SET status_persetujuan = ?, catatan_admin = ?
                WHERE id = ?
            ');
            $stmtUpd->execute([$action, $catatanAdmin !== '' ? $catatanAdmin : null, $izinId]);

            // Jika disetujui, sinkronkan status kehadiran pada jadwal_shift karyawan di rentang tanggal izin
            if ($action === 'disetujui') {
                $stmtJadwal = $pdo->prepare('
                    SELECT js.id AS jadwal_id, js.tanggal, a.id AS absensi_id, a.waktu_masuk
                    FROM jadwal_shift js
                    LEFT JOIN absensi a ON a.jadwal_id = js.id
                    WHERE js.user_id = ? AND js.tanggal BETWEEN ? AND ?
                ');
                $stmtJadwal->execute([$izinRow['user_id'], $izinRow['tanggal_mulai'], $izinRow['tanggal_selesai']]);
                $jadwalTerkena = $stmtJadwal->fetchAll();

                $ketOtomatis = 'Pengajuan ' . strtoupper($izinRow['jenis_izin']) . ' disetujui: ' . mb_substr((string)$izinRow['alasan'], 0, 180);

                $stmtInsAbsen = $pdo->prepare('
                    INSERT INTO absensi (jadwal_id, user_id, tanggal, status_kehadiran, menit_terlambat, keterangan)
                    VALUES (?, ?, ?, ?, 0, ?)
                ');
                $stmtUpdAbsen = $pdo->prepare('
                    UPDATE absensi
                    SET status_kehadiran = ?, menit_terlambat = 0, keterangan = ?
                    WHERE id = ? AND waktu_masuk IS NULL
                ');

                foreach ($jadwalTerkena as $jt) {
                    if (empty($jt['absensi_id'])) {
                        $stmtInsAbsen->execute([
                            $jt['jadwal_id'],
                            $izinRow['user_id'],
                            $jt['tanggal'],
                            $izinRow['jenis_izin'],
                            $ketOtomatis,
                        ]);
                    } elseif (empty($jt['waktu_masuk'])) {
                        $stmtUpdAbsen->execute([
                            $izinRow['jenis_izin'],
                            $ketOtomatis,
                            $jt['absensi_id'],
                        ]);
                    }
                }
            }

            $pdo->commit();
            set_flash(
                $action === 'disetujui' ? 'success' : 'warning',
                'Pengajuan ' . $izinRow['jenis_izin'] . ' berhasil ' . $action . '.'
            );
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('danger', 'Gagal memproses pengajuan izin: ' . $e->getMessage());
        }
        redirect('admin/izin.php');
    }
}

$filterStatus = trim((string)($_GET['status'] ?? 'semua'));
$allowedStatus = ['semua', 'menunggu', 'disetujui', 'ditolak'];
if (!in_array($filterStatus, $allowedStatus, true)) {
    $filterStatus = 'semua';
}

$sql = "
    SELECT pi.*, u.kode_karyawan, u.nama_lengkap, u.jabatan
    FROM pengajuan_izin pi
    INNER JOIN users u ON u.id = pi.user_id
";
$params = [];
if ($filterStatus !== 'semua') {
    $sql .= ' WHERE pi.status_persetujuan = ?';
    $params[] = $filterStatus;
}
$sql .= " ORDER BY FIELD(pi.status_persetujuan, 'menunggu', 'disetujui', 'ditolak'), pi.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarIzin = $stmt->fetchAll();

$pageTitle = 'Persetujuan Izin Karyawan';
$activeMenu = 'izin';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Persetujuan Izin / Sakit / Cuti</h1>
        <p class="page-subtitle">Tinjau permohonan ketidakhadiran karyawan. Izin yang disetujui otomatis tercatat pada jadwal shift terkait.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php foreach (['semua' => 'Semua', 'menunggu' => 'Menunggu', 'disetujui' => 'Disetujui', 'ditolak' => 'Ditolak'] as $key => $lbl): ?>
            <a
                href="<?= e(base_url('admin/izin.php?status=' . $key)) ?>"
                class="btn btn-sm <?= $filterStatus === $key ? 'btn-primary' : 'btn-outline' ?>"
            >
                <?= e($lbl) ?>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Daftar Permohonan (<?= count($daftarIzin) ?>)</h2>
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Tgl Pengajuan</th>
                    <th>Karyawan</th>
                    <th>Jenis</th>
                    <th>Periode Izin</th>
                    <th>Alasan &amp; Lampiran</th>
                    <th>Status</th>
                    <th style="min-width:250px;">Tindakan Admin</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarIzin)): ?>
                    <tr>
                        <td colspan="7" class="empty-state">Tidak ada data pengajuan izin untuk filter ini.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarIzin as $iz): ?>
                        <?php
                        $durasiHari = (int)round((strtotime($iz['tanggal_selesai']) - strtotime($iz['tanggal_mulai'])) / 86400) + 1;
                        ?>
                        <tr>
                            <td style="white-space:nowrap;font-size:0.82rem;color:var(--text-muted);">
                                <?= e(date('d/m/Y H:i', strtotime($iz['created_at']))) ?>
                            </td>
                            <td>
                                <div style="font-weight:700;"><?= e($iz['nama_lengkap']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e($iz['kode_karyawan']) ?> · <?= e($iz['jabatan']) ?></div>
                            </td>
                            <td><?= badge_status($iz['jenis_izin']) ?></td>
                            <td style="white-space:nowrap;">
                                <div style="font-weight:600;">
                                    <?= e(tanggal_indo($iz['tanggal_mulai'])) ?>
                                    <?php if ($iz['tanggal_selesai'] !== $iz['tanggal_mulai']): ?>
                                        &ndash; <?= e(tanggal_indo($iz['tanggal_selesai'])) ?>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= $durasiHari ?> hari</div>
                            </td>
                            <td style="max-width:280px;">
                                <div><?= nl2br(e($iz['alasan'])) ?></div>
                                <?php if (!empty($iz['bukti_lampiran'])): ?>
                                    <div style="margin-top:6px;">
                                        <a
                                            href="<?= e(base_url($iz['bukti_lampiran'])) ?>"
                                            target="_blank"
                                            rel="noopener"
                                            class="btn btn-sm btn-outline"
                                        >
                                            📎 Lihat Bukti Lampiran
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= badge_status($iz['status_persetujuan']) ?>
                                <?php if (!empty($iz['catatan_admin'])): ?>
                                    <div style="font-size:0.78rem;color:var(--text-muted);margin-top:4px;">
                                        Catatan: <?= e($iz['catatan_admin']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($iz['status_persetujuan'] === 'menunggu'): ?>
                                    <form method="post" action="<?= e(base_url('admin/izin.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="izin_id" value="<?= (int)$iz['id'] ?>">
                                        <input
                                            type="text"
                                            name="catatan_admin"
                                            class="form-control"
                                            placeholder="Catatan admin (opsional)"
                                            style="margin-bottom:8px;padding:6px 10px;font-size:0.82rem;"
                                        >
                                        <div style="display:flex;gap:6px;">
                                            <button type="submit" name="action" value="disetujui" class="btn btn-sm btn-success">
                                                ✓ Setujui
                                            </button>
                                            <button type="submit" name="action" value="ditolak" class="btn btn-sm btn-danger" onclick="return confirm('Tolak pengajuan izin ini?')">
                                                ✕ Tolak
                                            </button>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <span style="font-size:0.82rem;color:var(--text-muted);">Telah diproses</span>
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
