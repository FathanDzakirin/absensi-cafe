<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create' || $action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $namaShift = trim((string)($_POST['nama_shift'] ?? ''));
        $jamMasuk = trim((string)($_POST['jam_masuk'] ?? ''));
        $jamPulang = trim((string)($_POST['jam_pulang'] ?? ''));
        $toleransi = max(0, min(180, (int)($_POST['toleransi_terlambat_menit'] ?? 15)));
        $lewatTengahMalam = isset($_POST['melewati_tengah_malam']) || ($jamPulang !== '' && $jamMasuk !== '' && $jamPulang < $jamMasuk) ? 1 : 0;
        $statusAktif = isset($_POST['status_aktif']) ? 1 : 0;

        if ($namaShift === '' || $jamMasuk === '' || $jamPulang === '') {
            set_flash('danger', 'Nama shift, jam masuk, dan jam pulang wajib diisi.');
            redirect('admin/shifts.php' . ($action === 'update' ? '?edit=' . $id : ''));
        }

        try {
            if ($action === 'create') {
                $stmt = $pdo->prepare('
                    INSERT INTO shifts (nama_shift, jam_masuk, jam_pulang, toleransi_terlambat_menit, melewati_tengah_malam, status_aktif)
                    VALUES (?, ?, ?, ?, ?, ?)
                ');
                $stmt->execute([$namaShift, $jamMasuk, $jamPulang, $toleransi, $lewatTengahMalam, $statusAktif]);
                set_flash('success', 'Master shift "' . $namaShift . '" berhasil ditambahkan.');
            } else {
                $stmt = $pdo->prepare('
                    UPDATE shifts
                    SET nama_shift = ?, jam_masuk = ?, jam_pulang = ?, toleransi_terlambat_menit = ?, melewati_tengah_malam = ?, status_aktif = ?
                    WHERE id = ?
                ');
                $stmt->execute([$namaShift, $jamMasuk, $jamPulang, $toleransi, $lewatTengahMalam, $statusAktif, $id]);
                set_flash('success', 'Master shift "' . $namaShift . '" berhasil diperbarui.');
            }
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                set_flash('danger', 'Nama shift sudah terdaftar. Gunakan nama lain.');
            } else {
                set_flash('danger', 'Gagal menyimpan shift: ' . $e->getMessage());
            }
        }
        redirect('admin/shifts.php');
    }

    if ($action === 'toggle_status') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE shifts SET status_aktif = IF(status_aktif = 1, 0, 1) WHERE id = ?');
        $stmt->execute([$id]);
        set_flash('success', 'Status shift berhasil diperbarui.');
        redirect('admin/shifts.php');
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $stmt = $pdo->prepare('DELETE FROM shifts WHERE id = ?');
            $stmt->execute([$id]);
            set_flash('success', 'Master shift berhasil dihapus.');
        } catch (PDOException $e) {
            set_flash('warning', 'Shift tidak dapat dihapus karena sudah dipakai pada Jadwal Shift. Silakan ubah statusnya menjadi Nonaktif.');
        }
        redirect('admin/shifts.php');
    }
}

$editShift = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM shifts WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_GET['edit']]);
    $editShift = $stmt->fetch() ?: null;
}

$shifts = $pdo->query('SELECT * FROM shifts ORDER BY jam_masuk ASC')->fetchAll();

$pageTitle = 'Master Shift Cafe';
$activeMenu = 'shifts';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Master Jam Shift Operasional</h1>
        <p class="page-subtitle">Atur jam masuk, jam pulang, dan batas toleransi keterlambatan shift cafe.</p>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><?= $editShift ? 'Edit Master Shift' : 'Tambah Shift Baru' ?></h2>
            <?php if ($editShift): ?>
                <a href="<?= e(base_url('admin/shifts.php')) ?>" class="btn btn-sm btn-outline">Batal</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e(base_url('admin/shifts.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editShift ? 'update' : 'create' ?>">
                <?php if ($editShift): ?>
                    <input type="hidden" name="id" value="<?= (int)$editShift['id'] ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="nama_shift">Nama Shift</label>
                    <input
                        type="text"
                        id="nama_shift"
                        name="nama_shift"
                        class="form-control"
                        placeholder="Contoh: Opening (Pagi)"
                        value="<?= e($editShift['nama_shift'] ?? '') ?>"
                        required
                    >
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="jam_masuk">Jam Masuk</label>
                        <input
                            type="time"
                            id="jam_masuk"
                            name="jam_masuk"
                            class="form-control"
                            value="<?= e(isset($editShift['jam_masuk']) ? substr($editShift['jam_masuk'], 0, 5) : '07:00') ?>"
                            required
                        >
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="jam_pulang">Jam Pulang</label>
                        <input
                            type="time"
                            id="jam_pulang"
                            name="jam_pulang"
                            class="form-control"
                            value="<?= e(isset($editShift['jam_pulang']) ? substr($editShift['jam_pulang'], 0, 5) : '15:00') ?>"
                            required
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="toleransi">Toleransi Keterlambatan (Menit)</label>
                    <input
                        type="number"
                        id="toleransi"
                        name="toleransi_terlambat_menit"
                        class="form-control"
                        min="0"
                        max="180"
                        value="<?= (int)($editShift['toleransi_terlambat_menit'] ?? 15) ?>"
                        required
                    >
                    <div class="form-hint">Karyawan yang Clock-In melebihi jam masuk + toleransi akan tercatat Terlambat.</div>
                </div>

                <div class="form-group">
                    <label class="checkbox-row">
                        <input
                            type="checkbox"
                            name="melewati_tengah_malam"
                            value="1"
                            <?= ((int)($editShift['melewati_tengah_malam'] ?? 0) === 1) ? 'checked' : '' ?>
                        >
                        <span>Shift melewati tengah malam (lewat pukul 00:00)</span>
                    </label>
                </div>

                <div class="form-group">
                    <label class="checkbox-row">
                        <input
                            type="checkbox"
                            name="status_aktif"
                            value="1"
                            <?= ((int)($editShift['status_aktif'] ?? 1) === 1) ? 'checked' : '' ?>
                        >
                        <span>Shift Aktif</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <?= $editShift ? 'Simpan Perubahan Shift' : 'Tambah Shift' ?>
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Daftar Shift Operasional (<?= count($shifts) ?>)</h2>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Nama Shift</th>
                        <th>Jam Kerja</th>
                        <th>Toleransi</th>
                        <th>Lintas Malam</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($shifts as $s): ?>
                        <tr>
                            <td style="font-weight:700;"><?= e($s['nama_shift']) ?></td>
                            <td><?= e(jam_indo($s['jam_masuk'])) ?> - <?= e(jam_indo($s['jam_pulang'])) ?></td>
                            <td><?= (int)$s['toleransi_terlambat_menit'] ?> menit</td>
                            <td>
                                <?php if ((int)$s['melewati_tengah_malam'] === 1): ?>
                                    <span class="badge badge-info">Ya (+1 hari)</span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:0.82rem;">Tidak</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int)$s['status_aktif'] === 1): ?>
                                    <span class="badge badge-success">Aktif</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <a href="<?= e(base_url('admin/shifts.php?edit=' . (int)$s['id'])) ?>" class="btn btn-sm btn-outline">Edit</a>

                                    <form method="post" action="<?= e(base_url('admin/shifts.php')) ?>" style="display:inline;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline">
                                            <?= (int)$s['status_aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                        </button>
                                    </form>

                                    <form method="post" action="<?= e(base_url('admin/shifts.php')) ?>" style="display:inline;" onsubmit="return confirm('Hapus shift <?= e($s['nama_shift']) ?>?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
