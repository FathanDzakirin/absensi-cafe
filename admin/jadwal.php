<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_jadwal') {
        $editId = (int)($_POST['id'] ?? 0);
        $userId = (int)($_POST['user_id'] ?? 0);
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $tglMulai = trim((string)($_POST['tanggal_mulai'] ?? ''));
        $tglSelesai = trim((string)($_POST['tanggal_selesai'] ?? $tglMulai));
        if ($tglSelesai === '') {
            $tglSelesai = $tglMulai;
        }
        $catatan = trim((string)($_POST['catatan'] ?? ''));

        if ($userId <= 0 || $shiftId <= 0 || $tglMulai === '') {
            set_flash('danger', 'Karyawan, shift, dan tanggal wajib dipilih.');
            redirect('admin/jadwal.php');
        }

        if ($editId > 0) {
            try {
                $stmt = $pdo->prepare('UPDATE jadwal_shift SET user_id = ?, shift_id = ?, tanggal = ?, catatan = ? WHERE id = ?');
                $stmt->execute([$userId, $shiftId, $tglMulai, $catatan !== '' ? $catatan : null, $editId]);

                // Sinkronkan tanggal pada absensi jika sudah ada baris absensi terkait jadwal_id ini
                $stmtSync = $pdo->prepare('UPDATE absensi SET user_id = ?, tanggal = ? WHERE jadwal_id = ?');
                $stmtSync->execute([$userId, $tglMulai, $editId]);

                set_flash('success', 'Jadwal shift berhasil diperbarui.');
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    set_flash('danger', 'Karyawan tersebut sudah memiliki jadwal lain pada tanggal ' . tanggal_indo($tglMulai) . '.');
                } else {
                    set_flash('danger', 'Gagal memperbarui jadwal: ' . $e->getMessage());
                }
            }
            redirect('admin/jadwal.php');
        }

        // Mode tambah jadwal (mendukung 1 hari maupun rentang beberapa hari sekaligus)
        $tsStart = strtotime($tglMulai);
        $tsEnd = strtotime($tglSelesai);
        if ($tsStart === false || $tsEnd === false || $tsEnd < $tsStart) {
            set_flash('danger', 'Rentang tanggal jadwal tidak valid.');
            redirect('admin/jadwal.php');
        }

        $diffDays = (int)round(($tsEnd - $tsStart) / 86400);
        if ($diffDays > 31) {
            set_flash('danger', 'Rentang input jadwal sekaligus maksimal 31 hari.');
            redirect('admin/jadwal.php');
        }

        $savedCount = 0;
        $skippedAbsen = 0;

        $stmtCek = $pdo->prepare('
            SELECT js.id, a.id AS absensi_id
            FROM jadwal_shift js
            LEFT JOIN absensi a ON a.jadwal_id = js.id
            WHERE js.user_id = ? AND js.tanggal = ?
            LIMIT 1
        ');
        $stmtInsert = $pdo->prepare('
            INSERT INTO jadwal_shift (user_id, shift_id, tanggal, catatan)
            VALUES (?, ?, ?, ?)
        ');
        $stmtUpdateExisting = $pdo->prepare('
            UPDATE jadwal_shift SET shift_id = ?, catatan = ? WHERE id = ?
        ');

        for ($ts = $tsStart; $ts <= $tsEnd; $ts += 86400) {
            $curDate = date('Y-m-d', $ts);
            $stmtCek->execute([$userId, $curDate]);
            $existing = $stmtCek->fetch();

            if ($existing) {
                if (!empty($existing['absensi_id'])) {
                    $skippedAbsen++;
                    continue;
                }
                $stmtUpdateExisting->execute([$shiftId, $catatan !== '' ? $catatan : null, $existing['id']]);
                $savedCount++;
            } else {
                $stmtInsert->execute([$userId, $shiftId, $curDate, $catatan !== '' ? $catatan : null]);
                $savedCount++;
            }
        }

        $msg = $savedCount . ' jadwal shift berhasil disimpan.';
        if ($skippedAbsen > 0) {
            $msg .= ' (' . $skippedAbsen . ' tanggal dilewati karena karyawan sudah tercatat absensi).';
        }
        set_flash('success', $msg);
        redirect('admin/jadwal.php?dari=' . urlencode($tglMulai) . '&sampai=' . urlencode($tglSelesai));
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $stmt = $pdo->prepare('DELETE FROM jadwal_shift WHERE id = ?');
            $stmt->execute([$id]);
            set_flash('success', 'Jadwal shift berhasil dihapus.');
        } catch (PDOException $e) {
            set_flash('warning', 'Jadwal tidak dapat dihapus karena karyawan sudah memiliki data absensi pada jadwal tersebut.');
        }
        redirect('admin/jadwal.php');
    }
}

// Filter tampilan jadwal
$filterDari = trim((string)($_GET['dari'] ?? date('Y-m-d')));
$filterSampai = trim((string)($_GET['sampai'] ?? date('Y-m-d', strtotime('+14 days'))));
$filterUser = (int)($_GET['user_id'] ?? 0);

// Data Edit
$editJadwal = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM jadwal_shift WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_GET['edit']]);
    $editJadwal = $stmt->fetch() ?: null;
}

// Master Karyawan Aktif & Shift Aktif untuk dropdown
$karyawanList = $pdo->query("SELECT id, kode_karyawan, nama_lengkap, jabatan FROM users WHERE role = 'karyawan' AND status_aktif = 1 ORDER BY nama_lengkap ASC")->fetchAll();
$shiftList = $pdo->query("SELECT id, nama_shift, jam_masuk, jam_pulang FROM shifts WHERE status_aktif = 1 ORDER BY jam_masuk ASC")->fetchAll();

// Query daftar jadwal
$sql = "
    SELECT
        js.*,
        u.kode_karyawan,
        u.nama_lengkap,
        u.jabatan,
        s.nama_shift,
        s.jam_masuk,
        s.jam_pulang,
        a.id AS absensi_id,
        a.status_kehadiran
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
$sql .= ' ORDER BY js.tanggal ASC, s.jam_masuk ASC, u.nama_lengkap ASC';

$stmtJadwal = $pdo->prepare($sql);
$stmtJadwal->execute($params);
$daftarJadwal = $stmtJadwal->fetchAll();

$pageTitle = 'Penjadwalan Shift Karyawan';
$activeMenu = 'jadwal';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Jadwal Shift Karyawan</h1>
        <p class="page-subtitle">Karyawan wajib terdaftar di jadwal shift agar dapat melakukan Clock-In &amp; Clock-Out selfie.</p>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><?= $editJadwal ? 'Edit Jadwal Shift' : 'Input Jadwal Shift' ?></h2>
            <?php if ($editJadwal): ?>
                <a href="<?= e(base_url('admin/jadwal.php')) ?>" class="btn btn-sm btn-outline">Batal</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e(base_url('admin/jadwal.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_jadwal">
                <?php if ($editJadwal): ?>
                    <input type="hidden" name="id" value="<?= (int)$editJadwal['id'] ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="user_id">Pilih Karyawan</label>
                    <select id="user_id" name="user_id" class="form-select" required>
                        <option value="">-- Pilih Karyawan Aktif --</option>
                        <?php foreach ($karyawanList as $k): ?>
                            <option value="<?= (int)$k['id'] ?>" <?= ((int)($editJadwal['user_id'] ?? 0) === (int)$k['id']) ? 'selected' : '' ?>>
                                <?= e($k['nama_lengkap']) ?> (<?= e($k['kode_karyawan']) ?> · <?= e($k['jabatan']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label" for="shift_id">Pilih Jam Shift</label>
                    <select id="shift_id" name="shift_id" class="form-select" required>
                        <option value="">-- Pilih Shift --</option>
                        <?php foreach ($shiftList as $sh): ?>
                            <option value="<?= (int)$sh['id'] ?>" <?= ((int)($editJadwal['shift_id'] ?? 0) === (int)$sh['id']) ? 'selected' : '' ?>>
                                <?= e($sh['nama_shift']) ?> (<?= e(jam_indo($sh['jam_masuk'])) ?> - <?= e(jam_indo($sh['jam_pulang'])) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($editJadwal): ?>
                    <div class="form-group">
                        <label class="form-label" for="tanggal_mulai">Tanggal Shift</label>
                        <input
                            type="date"
                            id="tanggal_mulai"
                            name="tanggal_mulai"
                            class="form-control"
                            value="<?= e($editJadwal['tanggal']) ?>"
                            required
                        >
                    </div>
                <?php else: ?>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="tanggal_mulai">Dari Tanggal</label>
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
                            <label class="form-label" for="tanggal_selesai">Sampai Tanggal</label>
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
                    <div class="form-hint" style="margin-top:-8px;margin-bottom:12px;">
                        Biarkan tanggal sama untuk 1 hari, atau pilih rentang tanggal untuk penjadwalan beberapa hari sekaligus.
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="catatan">Catatan (Opsional)</label>
                    <input
                        type="text"
                        id="catatan"
                        name="catatan"
                        class="form-control"
                        placeholder="Contoh: Shift Bar Utama / Backup Kasir"
                        value="<?= e($editJadwal['catatan'] ?? '') ?>"
                    >
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <?= $editJadwal ? 'Simpan Perubahan Jadwal' : 'Simpan Jadwal Shift' ?>
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Daftar Jadwal Terdaftar (<?= count($daftarJadwal) ?>)</h2>
        </div>
        <div class="card-body" style="border-bottom:1px solid var(--border);background:#faf8f6;padding:14px 20px;">
            <form method="get" action="<?= e(base_url('admin/jadwal.php')) ?>" class="filter-bar">
                <div class="filter-item">
                    <label class="form-label" style="margin-bottom:2px;">Dari Tanggal</label>
                    <input type="date" name="dari" class="form-control" value="<?= e($filterDari) ?>">
                </div>
                <div class="filter-item">
                    <label class="form-label" style="margin-bottom:2px;">Sampai Tanggal</label>
                    <input type="date" name="sampai" class="form-control" value="<?= e($filterSampai) ?>">
                </div>
                <div class="filter-item" style="flex:1;min-width:170px;">
                    <label class="form-label" style="margin-bottom:2px;">Karyawan</label>
                    <select name="user_id" class="form-select">
                        <option value="0">Semua Karyawan</option>
                        <?php foreach ($karyawanList as $k): ?>
                            <option value="<?= (int)$k['id'] ?>" <?= $filterUser === (int)$k['id'] ? 'selected' : '' ?>>
                                <?= e($k['nama_lengkap']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button type="submit" class="btn btn-primary">Tampilkan</button>
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Karyawan</th>
                        <th>Shift</th>
                        <th>Catatan</th>
                        <th>Status Absen</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($daftarJadwal)): ?>
                        <tr>
                            <td colspan="6" class="empty-state">Tidak ada jadwal shift pada rentang tanggal yang dipilih.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($daftarJadwal as $jdw): ?>
                            <tr>
                                <td style="white-space:nowrap;font-weight:600;">
                                    <?= e(tanggal_indo($jdw['tanggal'], true)) ?>
                                </td>
                                <td>
                                    <div style="font-weight:700;"><?= e($jdw['nama_lengkap']) ?></div>
                                    <div style="font-size:0.78rem;color:var(--text-muted);"><?= e($jdw['kode_karyawan']) ?> · <?= e($jdw['jabatan']) ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:600;"><?= e($jdw['nama_shift']) ?></div>
                                    <div style="font-size:0.78rem;color:var(--text-muted);"><?= e(jam_indo($jdw['jam_masuk'])) ?> - <?= e(jam_indo($jdw['jam_pulang'])) ?></div>
                                </td>
                                <td><?= e($jdw['catatan'] ?: '-') ?></td>
                                <td><?= badge_status($jdw['status_kehadiran'] ?? 'belum_absen') ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;">
                                        <a href="<?= e(base_url('admin/jadwal.php?edit=' . (int)$jdw['id'] . '&dari=' . urlencode($filterDari) . '&sampai=' . urlencode($filterSampai))) ?>" class="btn btn-sm btn-outline">Edit</a>

                                        <?php if (empty($jdw['absensi_id'])): ?>
                                            <form method="post" action="<?= e(base_url('admin/jadwal.php')) ?>" style="display:inline;" onsubmit="return confirm('Hapus jadwal <?= e($jdw['nama_lengkap']) ?> tanggal <?= e(tanggal_indo($jdw['tanggal'])) ?>?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$jdw['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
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
