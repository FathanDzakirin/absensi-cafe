<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('karyawan');

$user = current_user();
$userId = (int)$user['id'];
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

/**
 * Simpan data Base64 JPEG dari kamera selfie browser ke folder uploads/selfie/
 */
function simpan_selfie_jpeg(string $base64Input, string $prefix, int $uid): string
{
    if (!preg_match('/^data:image\/jpeg;base64,(.+)$/', $base64Input, $matches)) {
        throw new RuntimeException('Format foto selfie tidak valid. Pastikan mengambil foto melalui kamera aplikasi.');
    }

    $binary = base64_decode($matches[1], true);
    if ($binary === false || strlen($binary) < 512) {
        throw new RuntimeException('Data gambar selfie rusak atau kosong.');
    }

    if (strlen($binary) > 5 * 1024 * 1024) {
        throw new RuntimeException('Ukuran foto selfie terlalu besar (maksimal 5 MB).');
    }

    $imgInfo = @getimagesizefromstring($binary);
    if ($imgInfo === false || ($imgInfo['mime'] ?? '') !== 'image/jpeg') {
        throw new RuntimeException('File yang dikirim bukan gambar JPEG yang valid.');
    }

    $dir = BASE_PATH . '/uploads/selfie';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Gagal menyiapkan direktori penyimpanan foto selfie.');
    }

    $filename = sprintf('%s_%d_%s_%s.jpg', $prefix, $uid, date('Ymd_His'), bin2hex(random_bytes(4)));
    $fullPath = $dir . '/' . $filename;

    if (file_put_contents($fullPath, $binary) === false) {
        throw new RuntimeException('Gagal menyimpan file foto selfie ke server.');
    }

    return 'uploads/selfie/' . $filename;
}

// Cek apakah ada shift lintas tengah malam dari hari kemarin yang sudah Clock-In tapi belum Clock-Out
$jadwalAktif = null;
if ((int)date('G') < 11) {
    $stmtOvernight = $pdo->prepare("
        SELECT
            js.id AS jadwal_id,
            js.tanggal,
            js.catatan AS catatan_jadwal,
            s.nama_shift,
            s.jam_masuk,
            s.jam_pulang,
            s.toleransi_terlambat_menit,
            s.melewati_tengah_malam,
            a.id AS absensi_id,
            a.waktu_masuk,
            a.foto_masuk,
            a.waktu_pulang,
            a.foto_pulang,
            a.status_kehadiran,
            a.menit_terlambat,
            a.keterangan
        FROM jadwal_shift js
        INNER JOIN shifts s ON s.id = js.shift_id
        INNER JOIN absensi a ON a.jadwal_id = js.id
        WHERE js.user_id = ?
          AND js.tanggal = ?
          AND s.melewati_tengah_malam = 1
          AND a.waktu_masuk IS NOT NULL
          AND a.waktu_pulang IS NULL
        LIMIT 1
    ");
    $stmtOvernight->execute([$userId, $yesterday]);
    $jadwalAktif = $stmtOvernight->fetch() ?: null;
}

// Jika tidak ada shift lintas malam yang menggantung, ambil jadwal hari ini
if (!$jadwalAktif) {
    $stmtToday = $pdo->prepare("
        SELECT
            js.id AS jadwal_id,
            js.tanggal,
            js.catatan AS catatan_jadwal,
            s.nama_shift,
            s.jam_masuk,
            s.jam_pulang,
            s.toleransi_terlambat_menit,
            s.melewati_tengah_malam,
            a.id AS absensi_id,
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
        WHERE js.user_id = ? AND js.tanggal = ?
        LIMIT 1
    ");
    $stmtToday->execute([$userId, $today]);
    $jadwalAktif = $stmtToday->fetch() ?: null;
}

// Proses POST Clock-In atau Clock-Out
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $mode = (string)($_POST['mode'] ?? '');
    $fotoBase64 = (string)($_POST['foto_base64'] ?? '');
    $keteranganInput = trim((string)($_POST['keterangan'] ?? ''));

    if (!$jadwalAktif) {
        set_flash('danger', 'Anda tidak memiliki jadwal shift aktif untuk melakukan absensi.');
        redirect('karyawan/index.php');
    }

    try {
        if ($mode === 'clock_in') {
            if (!empty($jadwalAktif['absensi_id'])) {
                set_flash('warning', 'Data absensi untuk shift ini sudah tercatat sebelumnya.');
                redirect('karyawan/index.php');
            }

            $fotoPath = simpan_selfie_jpeg($fotoBase64, 'in', $userId);

            $nowTs = time();
            $nowStr = date('Y-m-d H:i:s', $nowTs);
            $jadwalMasukTs = strtotime($jadwalAktif['tanggal'] . ' ' . $jadwalAktif['jam_masuk']);
            $batasToleransiTs = $jadwalMasukTs + ((int)$jadwalAktif['toleransi_terlambat_menit'] * 60);

            if ($nowTs > $batasToleransiTs) {
                $statusKehadiran = 'terlambat';
                $menitTerlambat = min(65535, max(1, (int)floor(($nowTs - $jadwalMasukTs) / 60)));
            } else {
                $statusKehadiran = 'hadir';
                $menitTerlambat = 0;
            }

            $stmtIns = $pdo->prepare('
                INSERT INTO absensi (jadwal_id, user_id, tanggal, waktu_masuk, foto_masuk, status_kehadiran, menit_terlambat, keterangan)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmtIns->execute([
                $jadwalAktif['jadwal_id'],
                $userId,
                $jadwalAktif['tanggal'],
                $nowStr,
                $fotoPath,
                $statusKehadiran,
                $menitTerlambat,
                $keteranganInput !== '' ? $keteranganInput : null,
            ]);

            $pesan = 'Clock-In berhasil pada pukul ' . date('H:i:s', $nowTs) . '.';
            if ($statusKehadiran === 'terlambat') {
                $pesan .= ' (Tercatat terlambat ' . $menitTerlambat . ' menit).';
                set_flash('warning', $pesan);
            } else {
                $pesan .= ' Selamat bekerja!';
                set_flash('success', $pesan);
            }
            redirect('karyawan/index.php');
        }

        if ($mode === 'clock_out') {
            if (empty($jadwalAktif['absensi_id']) || empty($jadwalAktif['waktu_masuk'])) {
                set_flash('danger', 'Anda belum melakukan Clock-In pada shift ini.');
                redirect('karyawan/index.php');
            }
            if (!empty($jadwalAktif['waktu_pulang'])) {
                set_flash('warning', 'Anda sudah melakukan Clock-Out pada shift ini.');
                redirect('karyawan/index.php');
            }

            $fotoPath = simpan_selfie_jpeg($fotoBase64, 'out', $userId);

            $masukTs = strtotime($jadwalAktif['waktu_masuk']);
            $nowTs = max(time(), $masukTs);
            $nowStr = date('Y-m-d H:i:s', $nowTs);

            $ketGabung = (string)($jadwalAktif['keterangan'] ?? '');
            if ($keteranganInput !== '') {
                $ketGabung = $ketGabung !== '' ? ($ketGabung . ' | Pulang: ' . $keteranganInput) : ('Pulang: ' . $keteranganInput);
            }

            $stmtUpd = $pdo->prepare('
                UPDATE absensi
                SET waktu_pulang = ?, foto_pulang = ?, keterangan = ?
                WHERE id = ? AND user_id = ?
            ');
            $stmtUpd->execute([
                $nowStr,
                $fotoPath,
                $ketGabung !== '' ? mb_substr($ketGabung, 0, 250) : null,
                $jadwalAktif['absensi_id'],
                $userId,
            ]);

            set_flash('success', 'Clock-Out berhasil pada pukul ' . date('H:i:s', $nowTs) . '. Terima kasih atas kerja keras Anda!');
            redirect('karyawan/index.php');
        }
    } catch (RuntimeException $e) {
        set_flash('danger', $e->getMessage());
        redirect('karyawan/index.php');
    } catch (PDOException $e) {
        set_flash('danger', 'Terjadi kesalahan database: ' . $e->getMessage());
        redirect('karyawan/index.php');
    }
}

// Cari jadwal berikutnya jika hari ini libur / tidak ada jadwal
$jadwalBerikutnya = null;
if (!$jadwalAktif) {
    $stmtNext = $pdo->prepare('
        SELECT js.tanggal, s.nama_shift, s.jam_masuk, s.jam_pulang
        FROM jadwal_shift js
        INNER JOIN shifts s ON s.id = js.shift_id
        WHERE js.user_id = ? AND js.tanggal > ?
        ORDER BY js.tanggal ASC
        LIMIT 1
    ');
    $stmtNext->execute([$userId, $today]);
    $jadwalBerikutnya = $stmtNext->fetch() ?: null;
}

// Tentukan tahap absensi
$tahapAbsen = 'tidak_ada_jadwal';
if ($jadwalAktif) {
    if (empty($jadwalAktif['absensi_id'])) {
        $tahapAbsen = 'butuh_clock_in';
    } elseif (in_array($jadwalAktif['status_kehadiran'], ['izin', 'sakit', 'cuti', 'alpha'], true) && empty($jadwalAktif['waktu_masuk'])) {
        $tahapAbsen = 'non_hadir';
    } elseif (empty($jadwalAktif['waktu_pulang'])) {
        $tahapAbsen = 'butuh_clock_out';
    } else {
        $tahapAbsen = 'selesai';
    }
}

$pageTitle = 'Absensi Selfie Hari Ini';
$activeMenu = 'absen';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Halo, <?= e($user['nama_lengkap']) ?>!</h1>
        <p class="page-subtitle"><?= e(tanggal_indo($today, true)) ?> — Absensi kehadiran menggunakan kamera selfie.</p>
    </div>
    <div>
        <a href="<?= e(base_url('karyawan/riwayat.php')) ?>" class="btn btn-outline">Lihat Jadwal &amp; Riwayat</a>
    </div>
</div>

<?php if ($tahapAbsen === 'tidak_ada_jadwal'): ?>
    <div class="card" style="max-width:640px;margin:0 auto;">
        <div class="card-body" style="text-align:center;padding:36px 24px;">
            <div style="font-size:3rem;margin-bottom:10px;">🗓️</div>
            <h2 style="margin:0 0 8px;color:var(--brand-dark);">Tidak Ada Jadwal Shift Hari Ini</h2>
            <p style="color:var(--text-muted);margin:0 auto 18px;max-width:440px;">
                Anda belum terdaftar pada jadwal kerja hari ini (<?= e(tanggal_indo($today)) ?>). Absensi hanya dapat dilakukan sesuai jadwal yang diinput Admin.
            </p>
            <?php if ($jadwalBerikutnya): ?>
                <div class="alert alert-info" style="display:inline-block;text-align:left;margin-bottom:18px;">
                    <strong>Jadwal Anda Berikutnya:</strong><br>
                    <?= e(tanggal_indo($jadwalBerikutnya['tanggal'], true)) ?> —
                    <?= e($jadwalBerikutnya['nama_shift']) ?> (<?= e(jam_indo($jadwalBerikutnya['jam_masuk'])) ?> - <?= e(jam_indo($jadwalBerikutnya['jam_pulang'])) ?>)
                </div>
            <?php endif; ?>
            <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
                <a href="<?= e(base_url('karyawan/riwayat.php')) ?>" class="btn btn-primary">Cek Jadwal Mendatang</a>
                <a href="<?= e(base_url('karyawan/izin.php')) ?>" class="btn btn-outline">Ajukan Izin / Cuti</a>
            </div>
        </div>
    </div>

<?php elseif ($tahapAbsen === 'non_hadir'): ?>
    <div class="card" style="max-width:640px;margin:0 auto;">
        <div class="card-body" style="text-align:center;padding:34px 24px;">
            <div style="margin-bottom:12px;"><?= badge_status($jadwalAktif['status_kehadiran']) ?></div>
            <h2 style="margin:0 0 8px;color:var(--brand-dark);">Status Kehadiran Tercatat: <?= e(strtoupper($jadwalAktif['status_kehadiran'])) ?></h2>
            <p style="color:var(--text-muted);margin:0 0 12px;">
                Shift: <strong><?= e($jadwalAktif['nama_shift']) ?></strong> (<?= e(jam_indo($jadwalAktif['jam_masuk'])) ?> - <?= e(jam_indo($jadwalAktif['jam_pulang'])) ?>)
            </p>
            <?php if (!empty($jadwalAktif['keterangan'])): ?>
                <p style="font-size:0.88rem;color:var(--text-muted);">Keterangan: <?= e($jadwalAktif['keterangan']) ?></p>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($tahapAbsen === 'selesai'): ?>
    <div class="card" style="max-width:680px;margin:0 auto;">
        <div class="card-header">
            <h2 class="card-title">✓ Shift Hari Ini Telah Selesai</h2>
            <?= badge_status($jadwalAktif['status_kehadiran']) ?>
        </div>
        <div class="card-body">
            <div style="margin-bottom:16px;padding:12px 16px;background:var(--brand-light);border-radius:10px;">
                <strong><?= e($jadwalAktif['nama_shift']) ?></strong>
                (<?= e(jam_indo($jadwalAktif['jam_masuk'])) ?> - <?= e(jam_indo($jadwalAktif['jam_pulang'])) ?>) ·
                Tanggal Jadwal: <?= e(tanggal_indo($jadwalAktif['tanggal'])) ?>
            </div>

            <div class="grid-equal">
                <div style="border:1px solid var(--border);border-radius:10px;padding:14px;text-align:center;">
                    <div style="font-size:0.8rem;color:var(--text-muted);font-weight:700;text-transform:uppercase;">Clock-In (Masuk)</div>
                    <div style="font-size:1.25rem;font-weight:800;margin:4px 0 10px;color:var(--brand-dark);">
                        <?= e(date('H:i:s', strtotime($jadwalAktif['waktu_masuk']))) ?>
                    </div>
                    <?php if (!empty($jadwalAktif['foto_masuk'])): ?>
                        <?php $inUrl = base_url($jadwalAktif['foto_masuk']); ?>
                        <img
                            src="<?= e($inUrl) ?>"
                            alt="Selfie Masuk"
                            style="width:140px;height:105px;object-fit:cover;border-radius:8px;cursor:pointer;border:1px solid var(--border);"
                            onclick="openSelfieModal('<?= e($inUrl) ?>', 'Selfie Clock-In Saya')"
                        >
                    <?php endif; ?>
                </div>

                <div style="border:1px solid var(--border);border-radius:10px;padding:14px;text-align:center;">
                    <div style="font-size:0.8rem;color:var(--text-muted);font-weight:700;text-transform:uppercase;">Clock-Out (Pulang)</div>
                    <div style="font-size:1.25rem;font-weight:800;margin:4px 0 10px;color:var(--brand-dark);">
                        <?= e(date('H:i:s', strtotime($jadwalAktif['waktu_pulang']))) ?>
                    </div>
                    <?php if (!empty($jadwalAktif['foto_pulang'])): ?>
                        <?php $outUrl = base_url($jadwalAktif['foto_pulang']); ?>
                        <img
                            src="<?= e($outUrl) ?>"
                            alt="Selfie Pulang"
                            style="width:140px;height:105px;object-fit:cover;border-radius:8px;cursor:pointer;border:1px solid var(--border);"
                            onclick="openSelfieModal('<?= e($outUrl) ?>', 'Selfie Clock-Out Saya')"
                        >
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

<?php else: ?>
    <?php $isClockIn = ($tahapAbsen === 'butuh_clock_in'); ?>
    <div class="grid-equal">
        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Informasi Jadwal Shift Aktif</h2>
                <span class="badge badge-primary"><?= e(tanggal_indo($jadwalAktif['tanggal'])) ?></span>
            </div>
            <div class="card-body">
                <div class="clock-live" id="liveClock"><?= date('H:i:s') ?></div>
                <div style="text-align:center;font-size:0.82rem;color:var(--text-muted);margin-bottom:18px;">Waktu Server Saat Ini (WITA)</div>

                <table class="table" style="margin-bottom:14px;">
                    <tbody>
                        <tr>
                            <th style="width:40%;">Nama Shift</th>
                            <td style="font-weight:700;"><?= e($jadwalAktif['nama_shift']) ?></td>
                        </tr>
                        <tr>
                            <th>Jam Kerja</th>
                            <td><?= e(jam_indo($jadwalAktif['jam_masuk'])) ?> - <?= e(jam_indo($jadwalAktif['jam_pulang'])) ?></td>
                        </tr>
                        <tr>
                            <th>Toleransi Terlambat</th>
                            <td><?= (int)$jadwalAktif['toleransi_terlambat_menit'] ?> menit</td>
                        </tr>
                        <?php if (!empty($jadwalAktif['catatan_jadwal'])): ?>
                            <tr>
                                <th>Catatan Admin</th>
                                <td><?= e($jadwalAktif['catatan_jadwal']) ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php if (!$isClockIn): ?>
                            <tr>
                                <th>Waktu Clock-In</th>
                                <td>
                                    <strong><?= e(date('H:i:s', strtotime($jadwalAktif['waktu_masuk']))) ?></strong>
                                    <?= badge_status($jadwalAktif['status_kehadiran']) ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>

                <?php if (!$isClockIn && !empty($jadwalAktif['foto_masuk'])): ?>
                    <div style="display:flex;align-items:center;gap:12px;padding:10px 12px;background:#faf8f5;border:1px solid var(--border);border-radius:10px;">
                        <img
                            src="<?= e(base_url($jadwalAktif['foto_masuk'])) ?>"
                            alt="Selfie Masuk"
                            class="selfie-thumb"
                            onclick="openSelfieModal('<?= e(base_url($jadwalAktif['foto_masuk'])) ?>', 'Selfie Clock-In')"
                        >
                        <div style="font-size:0.84rem;">
                            <div style="font-weight:700;">Bukti Clock-In Tersimpan</div>
                            <div style="color:var(--text-muted);">Silakan ambil foto selfie pulang saat mengakhiri shift.</div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h2 class="card-title">
                    <?= $isClockIn ? '📸 Kamera Selfie Clock-In (Masuk)' : '📸 Kamera Selfie Clock-Out (Pulang)' ?>
                </h2>
            </div>
            <div class="card-body">
                <div class="camera-wrapper">
                    <video id="cameraVideo" autoplay playsinline muted></video>
                    <img id="photoPreview" src="" alt="Hasil Selfie" style="display:none;">
                    <span class="camera-overlay-badge" id="cameraStatusBadge">Menyiapkan kamera...</span>
                </div>
                <canvas id="captureCanvas" width="640" height="480" style="display:none;"></canvas>

                <div style="display:flex;gap:10px;justify-content:center;margin-bottom:14px;flex-wrap:wrap;">
                    <button type="button" id="btnCapture" class="btn btn-outline" onclick="ambilFotoSelfie()">
                        📸 Ambil Foto Selfie
                    </button>
                    <button type="button" id="btnRetake" class="btn btn-outline" onclick="ulangiFotoSelfie()" style="display:none;">
                        🔄 Ulangi Foto
                    </button>
                    <label class="btn btn-outline" style="margin:0;cursor:pointer;" id="fallbackUploadLabel" title="Gunakan jika kamera langsung tidak diizinkan browser">
                        📁 Pilih/Kamera File
                        <input type="file" id="fallbackFileInput" accept="image/*" capture="user" style="display:none;" onchange="handleFallbackFile(this)">
                    </label>
                </div>

                <form method="post" action="<?= e(base_url('karyawan/index.php')) ?>" id="formAbsenSelfie" onsubmit="return validasiSebelumKirim()">
                    <?= csrf_field() ?>
                    <input type="hidden" name="mode" value="<?= $isClockIn ? 'clock_in' : 'clock_out' ?>">
                    <input type="hidden" name="foto_base64" id="fotoBase64Input" value="">

                    <div class="form-group">
                        <label class="form-label" for="keterangan">Catatan Tambahan (Opsional)</label>
                        <input
                            type="text"
                            id="keterangan"
                            name="keterangan"
                            class="form-control"
                            placeholder="<?= $isClockIn ? 'Contoh: Siap bertugas shift pagi' : 'Contoh: Closing bar selesai' ?>"
                        >
                    </div>

                    <button
                        type="submit"
                        id="btnSubmitAbsen"
                        class="btn <?= $isClockIn ? 'btn-success' : 'btn-warning' ?> btn-block"
                        style="padding:12px 16px;font-size:0.98rem;"
                        disabled
                    >
                        <?= $isClockIn ? '✓ Kirim Absen Clock-In Sekarang' : '✓ Kirim Absen Clock-Out Sekarang' ?>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
    // Jam live berjalan
    (function() {
        var clockEl = document.getElementById('liveClock');
        if (!clockEl) return;
        var parts = clockEl.textContent.trim().split(':');
        var d = new Date();
        d.setHours(parseInt(parts[0], 10) || 0, parseInt(parts[1], 10) || 0, parseInt(parts[2], 10) || 0);
        setInterval(function() {
            d.setSeconds(d.getSeconds() + 1);
            var hh = String(d.getHours()).padStart(2, '0');
            var mm = String(d.getMinutes()).padStart(2, '0');
            var ss = String(d.getSeconds()).padStart(2, '0');
            clockEl.textContent = hh + ':' + mm + ':' + ss;
        }, 1000);
    })();

    var videoEl = document.getElementById('cameraVideo');
    var previewEl = document.getElementById('photoPreview');
    var canvasEl = document.getElementById('captureCanvas');
    var badgeEl = document.getElementById('cameraStatusBadge');
    var fotoInput = document.getElementById('fotoBase64Input');
    var btnCapture = document.getElementById('btnCapture');
    var btnRetake = document.getElementById('btnRetake');
    var btnSubmit = document.getElementById('btnSubmitAbsen');
    var activeStream = null;

    async function mulaiKamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            badgeEl.textContent = 'Kamera live tidak didukung browser ini — gunakan tombol Pilih/Kamera File';
            btnCapture.disabled = true;
            return;
        }
        try {
            activeStream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
                audio: false
            });
            videoEl.srcObject = activeStream;
            badgeEl.textContent = 'Kamera Aktif — Silakan ambil selfie';
            btnCapture.disabled = false;
        } catch (err) {
            badgeEl.textContent = 'Izin kamera ditolak/tidak tersedia — gunakan Pilih/Kamera File';
            btnCapture.disabled = true;
        }
    }

    function ambilFotoSelfie() {
        if (!videoEl.videoWidth || !videoEl.videoHeight) {
            alert('Kamera belum siap. Tunggu sebentar atau gunakan tombol Pilih/Kamera File.');
            return;
        }
        var targetW = 640;
        var targetH = Math.round((videoEl.videoHeight / videoEl.videoWidth) * targetW) || 480;
        canvasEl.width = targetW;
        canvasEl.height = targetH;

        var ctx = canvasEl.getContext('2d');
        // Mirror horizontal agar sesuai tampilan selfie kamera depan
        ctx.save();
        ctx.translate(targetW, 0);
        ctx.scale(-1, 1);
        ctx.drawImage(videoEl, 0, 0, targetW, targetH);
        ctx.restore();

        // Tambahkan timestamp watermark kecil di pojok kiri bawah foto
        ctx.fillStyle = 'rgba(0, 0, 0, 0.55)';
        ctx.fillRect(0, targetH - 28, targetW, 28);
        ctx.fillStyle = '#ffffff';
        ctx.font = '13px sans-serif';
        ctx.fillText('Absensi Cafe · ' + new Date().toLocaleString('id-ID'), 10, targetH - 10);

        var jpegDataUrl = canvasEl.toDataURL('image/jpeg', 0.85);
        tampilkanPreview(jpegDataUrl);
    }

    function handleFallbackFile(input) {
        if (!input.files || !input.files[0]) return;
        var file = input.files[0];
        var reader = new FileReader();
        reader.onload = function(ev) {
            var img = new Image();
            img.onload = function() {
                var maxW = 640;
                var scale = img.width > maxW ? (maxW / img.width) : 1;
                var w = Math.round(img.width * scale);
                var h = Math.round(img.height * scale);
                canvasEl.width = w;
                canvasEl.height = h;
                var ctx = canvasEl.getContext('2d');
                ctx.drawImage(img, 0, 0, w, h);

                ctx.fillStyle = 'rgba(0, 0, 0, 0.55)';
                ctx.fillRect(0, h - 26, w, 26);
                ctx.fillStyle = '#ffffff';
                ctx.font = '12px sans-serif';
                ctx.fillText('Absensi Cafe · ' + new Date().toLocaleString('id-ID'), 10, h - 9);

                var jpegDataUrl = canvasEl.toDataURL('image/jpeg', 0.85);
                tampilkanPreview(jpegDataUrl);
            };
            img.src = ev.target.result;
        };
        reader.readAsDataURL(file);
    }

    function tampilkanPreview(jpegDataUrl) {
        fotoInput.value = jpegDataUrl;
        previewEl.src = jpegDataUrl;
        previewEl.style.display = 'block';
        videoEl.style.display = 'none';
        btnCapture.style.display = 'none';
        btnRetake.style.display = 'inline-flex';
        btnSubmit.disabled = false;
        badgeEl.textContent = '✓ Foto Selfie Siap Dikirim';
    }

    function ulangiFotoSelfie() {
        fotoInput.value = '';
        previewEl.src = '';
        previewEl.style.display = 'none';
        videoEl.style.display = 'block';
        btnCapture.style.display = 'inline-flex';
        btnRetake.style.display = 'none';
        btnSubmit.disabled = true;
        badgeEl.textContent = 'Kamera Aktif — Silakan ambil ulang selfie';
    }

    function validasiSebelumKirim() {
        if (!fotoInput.value || fotoInput.value.indexOf('data:image/jpeg;base64,') !== 0) {
            alert('Silakan ambil foto selfie terlebih dahulu sebelum mengirim absensi.');
            return false;
        }
        btnSubmit.disabled = true;
        btnSubmit.textContent = 'Menyimpan Absensi...';
        return true;
    }

    mulaiKamera();
    </script>
<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
