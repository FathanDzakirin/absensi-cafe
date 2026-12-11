<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

$daftarJabatan = ['Owner/Admin', 'Head Barista', 'Barista', 'Kasir', 'Kitchen', 'Waiter'];
$currentAdminId = (int)($_SESSION['user']['id'] ?? 0);

// Handle POST Actions (Create, Update, Toggle Status, Reset Password)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create' || $action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $kode = strtoupper(trim((string)($_POST['kode_karyawan'] ?? '')));
        $nama = trim((string)($_POST['nama_lengkap'] ?? ''));
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $role = ($_POST['role'] ?? 'karyawan') === 'admin' ? 'admin' : 'karyawan';
        $jabatan = (string)($_POST['jabatan'] ?? 'Barista');
        if (!in_array($jabatan, $daftarJabatan, true)) {
            $jabatan = 'Barista';
        }
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $statusAktif = isset($_POST['status_aktif']) ? 1 : 0;

        if ($id === $currentAdminId && $statusAktif === 0) {
            set_flash('danger', 'Anda tidak dapat menonaktifkan akun Admin yang sedang Anda gunakan.');
            redirect('admin/karyawan.php?edit=' . $id);
        }

        if ($kode === '' || $nama === '' || $username === '') {
            set_flash('danger', 'Kode karyawan, nama lengkap, dan username wajib diisi.');
            redirect('admin/karyawan.php' . ($action === 'update' ? '?edit=' . $id : ''));
        }

        if ($action === 'create' && strlen($password) < 4) {
            set_flash('danger', 'Password akun baru minimal 4 karakter.');
            redirect('admin/karyawan.php');
        }

        try {
            if ($action === 'create') {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare('
                    INSERT INTO users (kode_karyawan, nama_lengkap, username, password_hash, role, jabatan, no_hp, status_aktif)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ');
                $stmt->execute([$kode, $nama, $username, $hash, $role, $jabatan, $noHp !== '' ? $noHp : null, $statusAktif]);
                set_flash('success', 'Data karyawan ' . $nama . ' berhasil ditambahkan.');
            } else {
                if ($password !== '') {
                    if (strlen($password) < 4) {
                        set_flash('danger', 'Password baru minimal 4 karakter.');
                        redirect('admin/karyawan.php?edit=' . $id);
                    }
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $stmt = $pdo->prepare('
                        UPDATE users
                        SET kode_karyawan = ?, nama_lengkap = ?, username = ?, password_hash = ?, role = ?, jabatan = ?, no_hp = ?, status_aktif = ?
                        WHERE id = ?
                    ');
                    $stmt->execute([$kode, $nama, $username, $hash, $role, $jabatan, $noHp !== '' ? $noHp : null, $statusAktif, $id]);
                } else {
                    $stmt = $pdo->prepare('
                        UPDATE users
                        SET kode_karyawan = ?, nama_lengkap = ?, username = ?, role = ?, jabatan = ?, no_hp = ?, status_aktif = ?
                        WHERE id = ?
                    ');
                    $stmt->execute([$kode, $nama, $username, $role, $jabatan, $noHp !== '' ? $noHp : null, $statusAktif, $id]);
                }
                set_flash('success', 'Data karyawan ' . $nama . ' berhasil diperbarui.');
            }
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                set_flash('danger', 'Kode karyawan atau username sudah digunakan oleh akun lain.');
            } else {
                set_flash('danger', 'Gagal menyimpan data: ' . $e->getMessage());
            }
        }
        redirect('admin/karyawan.php');
    }

    if ($action === 'toggle_status') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === $currentAdminId) {
            set_flash('danger', 'Tidak dapat menonaktifkan akun Anda sendiri.');
            redirect('admin/karyawan.php');
        }
        $stmt = $pdo->prepare('UPDATE users SET status_aktif = IF(status_aktif = 1, 0, 1) WHERE id = ?');
        $stmt->execute([$id]);
        set_flash('success', 'Status aktif akun berhasil diubah.');
        redirect('admin/karyawan.php');
    }

    if ($action === 'reset_password') {
        $id = (int)($_POST['id'] ?? 0);
        $defaultPass = 'password';
        $hash = password_hash($defaultPass, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $stmt->execute([$hash, $id]);
        set_flash('info', 'Password akun berhasil direset menjadi: ' . $defaultPass);
        redirect('admin/karyawan.php');
    }
}

// Data untuk Edit jika ada ?edit=ID
$editUser = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$editId]);
    $editUser = $stmt->fetch() ?: null;
}

// Auto-generate saran kode karyawan berikutnya
$totalKaryawan = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'karyawan'")->fetchColumn();
$suggestedKode = sprintf('KRY-%03d', $totalKaryawan + 1);

$users = $pdo->query('SELECT * FROM users ORDER BY role ASC, kode_karyawan ASC')->fetchAll();

$pageTitle = 'Manajemen Karyawan';
$activeMenu = 'karyawan';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Manajemen Karyawan &amp; Akun</h1>
        <p class="page-subtitle">Kelola akun login, jabatan, reset password, serta status aktif pegawai cafe.</p>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-header">
            <h2 class="card-title"><?= $editUser ? 'Edit Akun Karyawan' : 'Tambah Karyawan Baru' ?></h2>
            <?php if ($editUser): ?>
                <a href="<?= e(base_url('admin/karyawan.php')) ?>" class="btn btn-sm btn-outline">Batal</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e(base_url('admin/karyawan.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editUser ? 'update' : 'create' ?>">
                <?php if ($editUser): ?>
                    <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">
                <?php endif; ?>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="kode_karyawan">Kode Karyawan</label>
                        <input
                            type="text"
                            id="kode_karyawan"
                            name="kode_karyawan"
                            class="form-control"
                            value="<?= e($editUser['kode_karyawan'] ?? $suggestedKode) ?>"
                            required
                        >
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="role">Role Sistem</label>
                        <select id="role" name="role" class="form-select">
                            <option value="karyawan" <?= ($editUser['role'] ?? 'karyawan') === 'karyawan' ? 'selected' : '' ?>>Karyawan</option>
                            <option value="admin" <?= ($editUser['role'] ?? '') === 'admin' ? 'selected' : '' ?>>Admin</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="nama_lengkap">Nama Lengkap</label>
                    <input
                        type="text"
                        id="nama_lengkap"
                        name="nama_lengkap"
                        class="form-control"
                        placeholder="Contoh: Nadia Putri"
                        value="<?= e($editUser['nama_lengkap'] ?? '') ?>"
                        required
                    >
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="jabatan">Jabatan Cafe</label>
                        <select id="jabatan" name="jabatan" class="form-select">
                            <?php foreach ($daftarJabatan as $jbt): ?>
                                <option value="<?= e($jbt) ?>" <?= ($editUser['jabatan'] ?? 'Barista') === $jbt ? 'selected' : '' ?>>
                                    <?= e($jbt) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="no_hp">No. HP / WhatsApp</label>
                        <input
                            type="text"
                            id="no_hp"
                            name="no_hp"
                            class="form-control"
                            placeholder="0812xxxxxxxx"
                            value="<?= e($editUser['no_hp'] ?? '') ?>"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="username">Username Login</label>
                    <input
                        type="text"
                        id="username"
                        name="username"
                        class="form-control"
                        placeholder="username tanpa spasi"
                        value="<?= e($editUser['username'] ?? '') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">
                        <?= $editUser ? 'Password Baru (Opsional)' : 'Password Awal' ?>
                    </label>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-control"
                        placeholder="<?= $editUser ? 'Kosongkan jika tidak diubah' : 'Minimal 4 karakter' ?>"
                        <?= $editUser ? '' : 'required' ?>
                    >
                </div>

                <div class="form-group">
                    <label class="checkbox-row">
                        <input
                            type="checkbox"
                            name="status_aktif"
                            value="1"
                            <?= ((int)($editUser['status_aktif'] ?? 1) === 1) ? 'checked' : '' ?>
                        >
                        <span>Akun Aktif (dapat login &amp; dijadwalkan)</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <?= $editUser ? 'Simpan Perubahan' : 'Tambah Karyawan' ?>
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Daftar Akun (<?= count($users) ?>)</h2>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Kode &amp; Nama</th>
                        <th>Username</th>
                        <th>Role / Jabatan</th>
                        <th>No. HP</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;"><?= e($u['nama_lengkap']) ?></div>
                                <div style="font-size:0.78rem;color:var(--text-muted);"><?= e($u['kode_karyawan']) ?></div>
                            </td>
                            <td><code><?= e($u['username']) ?></code></td>
                            <td>
                                <div><?= e($u['jabatan']) ?></div>
                                <span class="badge <?= $u['role'] === 'admin' ? 'badge-primary' : 'badge-muted' ?>">
                                    <?= e(ucfirst($u['role'])) ?>
                                </span>
                            </td>
                            <td><?= e($u['no_hp'] ?: '-') ?></td>
                            <td>
                                <?php if ((int)$u['status_aktif'] === 1): ?>
                                    <span class="badge badge-success">Aktif</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <a href="<?= e(base_url('admin/karyawan.php?edit=' . (int)$u['id'])) ?>" class="btn btn-sm btn-outline">Edit</a>

                                    <form method="post" action="<?= e(base_url('admin/karyawan.php')) ?>" style="display:inline;" onsubmit="return confirm('Reset password <?= e($u['nama_lengkap']) ?> menjadi \'password\'?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="reset_password">
                                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline">Reset Pass</button>
                                    </form>

                                    <?php if ((int)$u['id'] !== $currentAdminId): ?>
                                        <form method="post" action="<?= e(base_url('admin/karyawan.php')) ?>" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                            <button type="submit" class="btn btn-sm <?= (int)$u['status_aktif'] === 1 ? 'btn-danger' : 'btn-success' ?>">
                                                <?= (int)$u['status_aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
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
