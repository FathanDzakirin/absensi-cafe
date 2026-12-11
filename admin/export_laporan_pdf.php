<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/koneksi.php';
require_role('admin');

$autoloadPath = BASE_PATH . '/vendor/autoload.php';
if (!is_file($autoloadPath)) {
    http_response_code(500);
    die('Library Dompdf belum terinstal. Jalankan "composer install" di folder proyek.');
}
require_once $autoloadPath;

use Dompdf\Dompdf;
use Dompdf\Options;

$filterDari = trim((string)($_GET['dari'] ?? date('Y-m-01')));
$filterSampai = trim((string)($_GET['sampai'] ?? date('Y-m-t')));
$filterUser = (int)($_GET['user_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? 'semua'));
$isPreview = isset($_GET['preview']) && $_GET['preview'] === '1';

$allowedStatus = ['semua', 'hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alpha', 'belum_absen'];
if (!in_array($filterStatus, $allowedStatus, true)) {
    $filterStatus = 'semua';
}

$filterUserLabel = 'Semua Karyawan';
if ($filterUser > 0) {
    $stmtU = $pdo->prepare('SELECT kode_karyawan, nama_lengkap FROM users WHERE id = ? LIMIT 1');
    $stmtU->execute([$filterUser]);
    if ($uRow = $stmtU->fetch()) {
        $filterUserLabel = $uRow['nama_lengkap'] . ' (' . $uRow['kode_karyawan'] . ')';
    }
}

$sql = "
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

$sql .= ' ORDER BY js.tanggal ASC, s.jam_masuk ASC, u.nama_lengkap ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Hitung ringkasan
$stat = [
    'total'       => count($rows),
    'hadir'       => 0,
    'terlambat'   => 0,
    'izin_grup'   => 0,
    'alpha'       => 0,
    'belum_absen' => 0,
    'total_menit' => 0,
];
foreach ($rows as $r) {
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

/**
 * Konversi file foto selfie lokal menjadi Base64 Data URI agar ter-embed tajam di Dompdf.
 * Mendukung penuh JPEG tanpa membutuhkan ekstensi GD, serta PNG/GIF bila GD aktif.
 */
function selfie_pdf_html(?string $relativePath): string
{
    if (!$relativePath) {
        return '<span style="color:#9ca3af;">-</span>';
    }

    $fullPath = BASE_PATH . '/' . ltrim($relativePath, '/');
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        return '<span style="color:#b91c1c;font-size:8px;">File tidak ditemukan</span>';
    }

    $imgInfo = @getimagesize($fullPath);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        return '<span style="color:#9ca3af;font-size:8px;">Format tidak valid</span>';
    }

    $mime = strtolower($imgInfo['mime']);
    if ($mime !== 'image/jpeg' && !extension_loaded('gd')) {
        return '<span style="color:#6b7280;font-size:8px;">[Foto Non-JPG]</span>';
    }

    $raw = @file_get_contents($fullPath);
    if ($raw === false) {
        return '<span style="color:#9ca3af;">-</span>';
    }

    $dataUri = 'data:' . $mime . ';base64,' . base64_encode($raw);
    return '<img src="' . $dataUri . '" style="width:44px;height:44px;border-radius:4px;border:1px solid #d6cfc7;">';
}

function pdf_status_label(string $status): string
{
    $styles = [
        'hadir'       => ['#dcfce7', '#166534', 'HADIR'],
        'terlambat'   => ['#fef3c7', '#92400e', 'TERLAMBAT'],
        'izin'        => ['#e0f2fe', '#075985', 'IZIN'],
        'sakit'       => ['#e0f2fe', '#075985', 'SAKIT'],
        'cuti'        => ['#f3ebe4', '#4e3524', 'CUTI'],
        'alpha'       => ['#fee2e2', '#991b1b', 'ALPHA'],
        'belum_absen' => ['#f3f4f6', '#4b5563', 'BELUM ABSEN'],
    ];
    [$bg, $fg, $txt] = $styles[$status] ?? ['#f3f4f6', '#374151', strtoupper($status)];
    return '<span style="display:inline-block;padding:3px 7px;border-radius:10px;font-size:8.5px;font-weight:bold;background:' . $bg . ';color:' . $fg . ';">' . htmlspecialchars($txt) . '</span>';
}

$adminName = $_SESSION['user']['nama_lengkap'] ?? 'Administrator Cafe';
$waktuCetak = tanggal_indo(date('Y-m-d')) . ' ' . date('H:i') . ' WITA';

ob_start();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Rekap Absensi Karyawan Cafe</title>
    <style>
        @page {
            margin: 22px 26px;
        }
        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 10px;
            color: #1f2937;
            margin: 0;
            padding: 0;
        }
        .header-table {
            width: 100%;
            border-bottom: 2px solid #6f4e37;
            padding-bottom: 10px;
            margin-bottom: 12px;
        }
        .report-title {
            font-size: 16px;
            font-weight: bold;
            color: #4e3524;
            margin: 0 0 3px 0;
        }
        .report-subtitle {
            font-size: 10px;
            color: #6b7280;
            margin: 0;
        }
        .meta-box {
            text-align: right;
            font-size: 9.5px;
            color: #374151;
            line-height: 1.45;
        }
        .summary-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 6px 0;
            margin: 0 -6px 14px -6px;
        }
        .summary-cell {
            border: 1px solid #e5e0d8;
            background: #faf8f5;
            border-radius: 6px;
            padding: 7px 10px;
            width: 20%;
        }
        .summary-label {
            font-size: 8.5px;
            text-transform: uppercase;
            color: #6b7280;
            font-weight: bold;
        }
        .summary-val {
            font-size: 15px;
            font-weight: bold;
            color: #4e3524;
            margin-top: 2px;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
        }
        table.data-table th {
            background-color: #6f4e37;
            color: #ffffff;
            font-size: 8.8px;
            font-weight: bold;
            text-transform: uppercase;
            padding: 7px 6px;
            border: 1px solid #5c3f2b;
            text-align: left;
        }
        table.data-table td {
            padding: 6px;
            border: 1px solid #e5e0d8;
            vertical-align: middle;
            font-size: 9.3px;
        }
        table.data-table tr:nth-child(even) td {
            background-color: #fcfbfa;
        }
        .text-center {
            text-align: center !important;
        }
        .muted {
            color: #6b7280;
            font-size: 8.3px;
        }
        .footer-sign {
            width: 100%;
            margin-top: 20px;
        }
    </style>
</head>
<body>

<table class="header-table">
    <tr>
        <td style="width:62%;">
            <div class="report-title">LAPORAN REKAPITULASI ABSENSI KARYAWAN CAFE</div>
            <p class="report-subtitle">Sistem Absensi Wajib Jadwal Shift &amp; Verifikasi Foto Selfie</p>
        </td>
        <td class="meta-box" style="width:38%;">
            <div><strong>Periode:</strong> <?= e(tanggal_indo($filterDari)) ?> s/d <?= e(tanggal_indo($filterSampai)) ?></div>
            <div><strong>Filter Karyawan:</strong> <?= e($filterUserLabel) ?></div>
            <div><strong>Dicetak pada:</strong> <?= e($waktuCetak) ?></div>
        </td>
    </tr>
</table>

<table class="summary-table">
    <tr>
        <td class="summary-cell">
            <div class="summary-label">Total Jadwal</div>
            <div class="summary-val"><?= $stat['total'] ?></div>
        </td>
        <td class="summary-cell">
            <div class="summary-label">Hadir Tepat Waktu</div>
            <div class="summary-val" style="color:#15803d;"><?= $stat['hadir'] ?></div>
        </td>
        <td class="summary-cell">
            <div class="summary-label">Terlambat</div>
            <div class="summary-val" style="color:#b45309;"><?= $stat['terlambat'] ?> <span style="font-size:9px;font-weight:normal;">(<?= $stat['total_menit'] ?> mnt)</span></div>
        </td>
        <td class="summary-cell">
            <div class="summary-label">Izin / Sakit / Cuti</div>
            <div class="summary-val" style="color:#0369a1;"><?= $stat['izin_grup'] ?></div>
        </td>
        <td class="summary-cell">
            <div class="summary-label">Alpha / Belum Absen</div>
            <div class="summary-val" style="color:#b91c1c;"><?= $stat['alpha'] ?> <span style="font-size:9px;font-weight:normal;">(+<?= $stat['belum_absen'] ?> blm)</span></div>
        </td>
    </tr>
</table>

<table class="data-table">
    <thead>
        <tr>
            <th class="text-center" style="width:24px;">No</th>
            <th style="width:82px;">Tanggal</th>
            <th style="width:125px;">Karyawan</th>
            <th style="width:100px;">Shift</th>
            <th class="text-center" style="width:52px;">Masuk</th>
            <th class="text-center" style="width:56px;">Selfie In</th>
            <th class="text-center" style="width:52px;">Pulang</th>
            <th class="text-center" style="width:56px;">Selfie Out</th>
            <th class="text-center" style="width:52px;">Telat</th>
            <th class="text-center" style="width:68px;">Status</th>
            <th>Keterangan</th>
        </tr>
    </thead>
    <tbody>
        <?php if (empty($rows)): ?>
            <tr>
                <td colspan="11" class="text-center" style="padding:20px;color:#6b7280;">
                    Tidak terdapat data jadwal maupun kehadiran pada periode filter ini.
                </td>
            </tr>
        <?php else: ?>
            <?php foreach ($rows as $i => $r): ?>
                <?php
                $st = $r['status_kehadiran'] ?? 'belum_absen';
                $ket = trim((string)($r['keterangan'] ?: ($r['catatan_jadwal'] ?? '')));
                ?>
                <tr>
                    <td class="text-center"><?= $i + 1 ?></td>
                    <td><?= e(tanggal_indo($r['tanggal'], true)) ?></td>
                    <td>
                        <strong><?= e($r['nama_lengkap']) ?></strong><br>
                        <span class="muted"><?= e($r['kode_karyawan']) ?> · <?= e($r['jabatan']) ?></span>
                    </td>
                    <td>
                        <strong><?= e($r['nama_shift']) ?></strong><br>
                        <span class="muted"><?= e(jam_indo($r['jam_masuk'])) ?> - <?= e(jam_indo($r['jam_pulang'])) ?></span>
                    </td>
                    <td class="text-center"><?= $r['waktu_masuk'] ? e(date('H:i', strtotime($r['waktu_masuk']))) : '-' ?></td>
                    <td class="text-center"><?= selfie_pdf_html($r['foto_masuk'] ?? null) ?></td>
                    <td class="text-center"><?= $r['waktu_pulang'] ? e(date('H:i', strtotime($r['waktu_pulang']))) : '-' ?></td>
                    <td class="text-center"><?= selfie_pdf_html($r['foto_pulang'] ?? null) ?></td>
                    <td class="text-center">
                        <?= ((int)($r['menit_terlambat'] ?? 0) > 0) ? ((int)$r['menit_terlambat'] . ' mnt') : '-' ?>
                    </td>
                    <td class="text-center"><?= pdf_status_label($st) ?></td>
                    <td><?= e($ket !== '' ? $ket : '-') ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </tbody>
</table>

<table class="footer-sign">
    <tr>
        <td style="width:70%;vertical-align:bottom;font-size:8.5px;color:#6b7280;">
            Dokumen ini digenerate otomatis oleh Sistem Absensi Karyawan Cafe menggunakan Dompdf.
        </td>
        <td style="width:30%;text-align:center;font-size:9.5px;">
            <div>Mengetahui,</div>
            <div style="margin-bottom:44px;">Owner / Admin Cafe</div>
            <div style="font-weight:bold;text-decoration:underline;"><?= e($adminName) ?></div>
        </td>
    </tr>
</table>

</body>
</html>
<?php
$html = (string)ob_get_clean();

$options = new Options();
$options->set('isRemoteEnabled', false);
$options->set('isHtml5ParserEnabled', true);
$options->set('chroot', BASE_PATH);
$options->set('defaultFont', 'Helvetica');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'landscape');
$dompdf->render();

$filename = sprintf('Laporan_Absensi_Cafe_%s_sd_%s.pdf', $filterDari, $filterSampai);
$dompdf->stream($filename, ['Attachment' => !$isPreview]);
exit;
