<?php
declare(strict_types=1);

// Set zona waktu aplikasi (WITA +08:00, sesuaikan ke Asia/Jakarta untuk WIB atau Asia/Jayapura untuk WIT)
date_default_timezone_set('Asia/Makassar');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Konfigurasi Database MySQL XAMPP
// Override kredensial lewat config/koneksi.local.php (tidak di-commit), lihat koneksi.local.example.php
if (is_file(__DIR__ . '/koneksi.local.php')) {
    require __DIR__ . '/koneksi.local.php';
}
defined('DB_HOST') || define('DB_HOST', '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', '3306');
defined('DB_NAME') || define('DB_NAME', 'db_absensi_cafe');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', ''); // default XAMPP: tanpa password

// Deteksi otomatis BASE_PATH dan BASE_URL (mendukung Apache XAMPP maupun PHP built-in server)
$appRoot = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
define('BASE_PATH', $appRoot);

$docRootRaw = $_SERVER['DOCUMENT_ROOT'] ?? '';
$docRoot = $docRootRaw !== '' ? rtrim(str_replace('\\', '/', realpath($docRootRaw) ?: $docRootRaw), '/') : '';

if ($docRoot !== '' && str_starts_with(strtolower($appRoot), strtolower($docRoot))) {
    $detectedBaseUrl = substr($appRoot, strlen($docRoot));
} else {
    $detectedBaseUrl = '/absensi-cafe';
}
define('BASE_URL', rtrim($detectedBaseUrl, '/'));

function base_url(string $path = ''): string
{
    $cleanPath = ltrim($path, '/');
    if ($cleanPath === '') {
        return BASE_URL !== '' ? BASE_URL . '/' : '/';
    }
    return (BASE_URL !== '' ? BASE_URL : '') . '/' . $cleanPath;
}

// Inisialisasi Koneksi PDO
try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    http_response_code(500);
    die(
        '<div style="font-family:sans-serif;max-width:600px;margin:40px auto;padding:24px;border:1px solid #fecaca;background:#fef2f2;border-radius:12px;color:#991b1b;">'
        . '<h3 style="margin-top:0;">Gagal Terhubung ke Database MySQL</h3>'
        . '<p>Pastikan service <strong>MySQL</strong> di XAMPP Control Panel sudah aktif dan database <code>' . htmlspecialchars(DB_NAME) . '</code> sudah diimpor.</p>'
        . '<p style="font-size:13px;color:#b91c1c;">Detail: ' . htmlspecialchars($e->getMessage()) . '</p>'
        . '</div>'
    );
}

// Helper Escape HTML (Anti-XSS)
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Helper Redirect
function redirect(string $path): never
{
    header('Location: ' . base_url($path));
    exit;
}

// Helper CSRF Protection
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('Sesi formulir tidak valid atau telah kedaluwarsa (CSRF). Silakan muat ulang halaman.');
    }
}

// Helper Flash Message
function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

// Helper Autentikasi & Role Guard
function is_logged_in(): bool
{
    return isset($_SESSION['user']) && !empty($_SESSION['user']['id']);
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): void
{
    global $pdo;

    if (!is_logged_in()) {
        redirect('index.php');
    }

    // Sinkronisasi status aktif akun secara berkala setiap request
    $stmt = $pdo->prepare('SELECT id, kode_karyawan, nama_lengkap, username, role, jabatan, no_hp, status_aktif FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$_SESSION['user']['id']]);
    $freshUser = $stmt->fetch();

    if (!$freshUser || (int)$freshUser['status_aktif'] !== 1) {
        $_SESSION = [];
        session_destroy();
        session_start();
        set_flash('danger', 'Akun Anda telah dinonaktifkan atau tidak ditemukan.');
        redirect('index.php');
    }

    $_SESSION['user'] = $freshUser;
}

function require_role(string $role): void
{
    require_login();
    $userRole = $_SESSION['user']['role'] ?? '';
    if ($userRole !== $role) {
        if ($userRole === 'admin') {
            redirect('admin/index.php');
        }
        redirect('karyawan/index.php');
    }
}

// Helper Format Tanggal & Jam Indonesia
function tanggal_indo(?string $date, bool $withDay = false): string
{
    if (!$date) {
        return '-';
    }
    $ts = strtotime($date);
    if ($ts === false) {
        return e($date);
    }

    $hari = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];
    $bulan = [
        1  => 'Jan',
        2  => 'Feb',
        3  => 'Mar',
        4  => 'Apr',
        5  => 'Mei',
        6  => 'Jun',
        7  => 'Jul',
        8  => 'Agu',
        9  => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    $tglStr = date('d', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    if ($withDay) {
        return $hari[(int)date('N', $ts)] . ', ' . $tglStr;
    }
    return $tglStr;
}

function jam_indo(?string $timeOrDatetime): string
{
    if (!$timeOrDatetime) {
        return '-';
    }
    $ts = strtotime($timeOrDatetime);
    if ($ts === false) {
        return substr($timeOrDatetime, 0, 5);
    }
    return date('H:i', $ts);
}

function badge_status(string $status): string
{
    $map = [
        'hadir'       => ['badge-success', 'Hadir'],
        'terlambat'   => ['badge-warning', 'Terlambat'],
        'izin'        => ['badge-info', 'Izin'],
        'sakit'       => ['badge-info', 'Sakit'],
        'cuti'        => ['badge-primary', 'Cuti'],
        'alpha'       => ['badge-danger', 'Alpha'],
        'belum_absen' => ['badge-muted', 'Belum Absen'],
        'menunggu'    => ['badge-warning', 'Menunggu'],
        'disetujui'   => ['badge-success', 'Disetujui'],
        'ditolak'     => ['badge-danger', 'Ditolak'],
    ];
    $key = strtolower(trim($status));
    [$cls, $label] = $map[$key] ?? ['badge-muted', ucfirst($key)];
    return '<span class="badge ' . $cls . '">' . e($label) . '</span>';
}
