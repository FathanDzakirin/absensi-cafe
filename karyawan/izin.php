<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('karyawan');

$user = current_user();
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $jenisIzin = trim((string)($_POST['jenis_izin'] ?? 'izin'));
    if (!in_array($jenisIzin, ['izin', 'sakit', 'cuti'], true)) {
        $jenisIzin = 'izin';
    }
    $tglMulai = trim((string)($_POST['tanggal_mulai'] ?? ''));
    $tglSelesai = trim((string)($_POST['tanggal_selesai'] ?? ''));
    $alasan = trim((string)($_POST['alasan'] ?? ''));

    if ($tglMulai === '' || $tglSelesai === '' || $alasan === '') {
        set_flash('danger', 'Jenis izin, rentang tanggal, dan alasan wajib diisi.');
        redirect('karyawan/izin.php');
    }

    if (strtotime($tglSelesai) < strtotime($tglMulai)) {
        set_flash('danger', 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.');
        redirect('karyawan/izin.php');
    }

    $lampiranPath = null;
    if (isset($_FILES['bukti_lampiran']) && $_FILES['bukti_lampiran']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['bukti_lampiran'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            set_flash('danger', 'Gagal mengunggah file bukti lampiran (kode error: ' . (int)$file['error'] . ').');
            redirect('karyawan/izin.php');
        }

        if ($file['size'] > 4 * 1024 * 1024) {
            set_flash('danger', 'Ukuran file bukti lampiran maksimal 4 MB.');
            redirect('karyawan/izin.php');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($file['tmp_name']);
        $allowedMimes = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'application/pdf' => 'pdf',
        ];

        if (!isset($allowedMimes[$mime])) {
            set_flash('danger', 'Format lampiran harus berupa gambar JPG, PNG, atau dokumen PDF.');
            redirect('karyawan/izin.php');
        }

        $ext = $allowedMimes[$mime];
        $uploadDir = BASE_PATH . '/uploads/izin';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            set_flash('danger', 'Gagal menyiapkan folder penyimpanan lampiran.');
            redirect('karyawan/izin.php');
        }

        $newName = sprintf('izin_%d_%s_%s.%s', $userId, date('Ymd_His'), bin2hex(random_bytes(4)), $ext);
        $dest = $uploadDir . '/' . $newName;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            set_flash('danger', 'Gagal memindahkan file lampiran ke server.');
            redirect('karyawan/izin.php');
        }

        $lampiranPath = 'uploads/izin/' . $newName;
    }

    $stmt = $pdo->prepare("
        INSERT INTO pengajuan_izin (user_id, jenis_izin, tanggal_mulai, tanggal_selesai, alasan, bukti_lampiran, status_persetujuan)
        VALUES (?, ?, ?, ?, ?, ?, 'menunggu')
    ");
    $stmt->execute([$userId, $jenisIzin, $tglMulai, $tglSelesai, $alasan, $lampiranPath]);

    set_flash('success', 'Permohonan ' . $jenisIzin . ' berhasil dikirim dan menunggu persetujuan Admin.');
    redirect('karyawan/izin.php');
}

$stmtList = $pdo->prepare('SELECT * FROM pengajuan_izin WHERE user_id = ? ORDER BY created_at DESC');
$stmtList->execute([$userId]);
$riwayatIzin = $stmtList->fetchAll();

$pageTitle = 'Pengajuan Izin / Sakit / Cuti';
$activeMenu = 'izin';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pengajuan Izin / Sakit / Cuti</h1>
        <p class="page-subtitle">Ajukan permohonan ketidakhadiran disertai bukti surat dokter atau keterangan pendukung.</p>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Form Permohonan Baru</h2>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e(base_url('karyawan/izin.php')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>

                <div class="form-group">
                    <label class="form-label" for="jenis_izin">Jenis Permohonan</label>
                    <select id="jenis_izin" name="jenis_izin" class="form-select" required>
                        <option value="izin">Izin Keperluan</option>
                        <option value="sakit">Sakit</option>
                        <option value="cuti">Cuti</option>
                    </select>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="tanggal_mulai">Tanggal Mulai</label>
                        <input
                            type="date"
                            id="tanggal_mulai"
                            name="tanggal_mulai"
                            class="form-control"
                            value="<?= e(date('Y-m-d')) ?>"
                            onchange="if(document.getElementById('tanggal_selesai').value < this.value) document.getElementById('tanggal_selesai').value = this.value;"
                            required
                        >
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="tanggal_selesai">Tanggal Selesai</label>
                        <input
                            type="date"
                            id="tanggal_selesai"
                            name="tanggal_selesai"
                            class="form-control"
                            value="<?= e(date('Y-m-d')) ?>"
                            required
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="alasan">Alasan Lengkap</label>
                    <textarea
                        id="alasan"
                        name="alasan"
                        class="form-control"
                        placeholder="Tuliskan alasan pengajuan izin/sakit/cuti secara jelas..."
                        required
                    ></textarea>
                </div>

                <div class="form-group">
                    <label class="form-label" for="bukti_lampiran">Bukti Lampiran / Surat Dokter (Opsional)</label>
                    <input
                        type="file"
                        id="bukti_lampiran"
                        name="bukti_lampiran"
                        class="form-control"
                        accept=".jpg,.jpeg,.png,.pdf"
                    >
                    <div class="form-hint">Format didukung: JPG, PNG, atau PDF (Maksimal 4 MB).</div>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    Kirim Permohonan Izin
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Riwayat Pengajuan Saya (<?= count($riwayatIzin) ?>)</h2>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tgl Pengajuan</th>
                        <th>Jenis</th>
                        <th>Periode</th>
                        <th>Alasan &amp; Bukti</th>
                        <th>Status &amp; Catatan Admin</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($riwayatIzin)): ?>
                        <tr>
                            <td colspan="5" class="empty-state">Anda belum pernah mengajukan permohonan izin/sakit/cuti.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($riwayatIzin as $iz): ?>
                            <tr>
                                <td style="white-space:nowrap;font-size:0.82rem;color:var(--text-muted);">
                                    <?= e(date('d/m/Y H:i', strtotime($iz['created_at']))) ?>
                                </td>
                                <td><?= badge_status($iz['jenis_izin']) ?></td>
                                <td style="white-space:nowrap;font-weight:600;">
                                    <?= e(tanggal_indo($iz['tanggal_mulai'])) ?>
                                    <?php if ($iz['tanggal_selesai'] !== $iz['tanggal_mulai']): ?>
                                        &ndash; <?= e(tanggal_indo($iz['tanggal_selesai'])) ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?= nl2br(e($iz['alasan'])) ?></div>
                                    <?php if (!empty($iz['bukti_lampiran'])): ?>
                                        <div style="margin-top:4px;">
                                            <a href="<?= e(base_url($iz['bukti_lampiran'])) ?>" target="_blank" rel="noopener" style="font-size:0.8rem;font-weight:600;">
                                                📎 Lihat Lampiran
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= badge_status($iz['status_persetujuan']) ?>
                                    <?php if (!empty($iz['catatan_admin'])): ?>
                                        <div style="font-size:0.8rem;color:var(--text-muted);margin-top:4px;">
                                            Admin: <?= e($iz['catatan_admin']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
