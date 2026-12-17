<?php
declare(strict_types=1);

function rme_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $cookiePath = rme_base_url();
    if ($cookiePath === '') {
        $cookiePath = '/';
    } else {
        $cookiePath .= '/';
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function rme_base_url(): string
{
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: ($_SERVER['DOCUMENT_ROOT'] ?? '');
    $projectRoot = realpath(__DIR__) ?: __DIR__;
    $docRoot = rtrim(str_replace('\\', '/', $docRoot), '/');
    $projectRoot = str_replace('\\', '/', $projectRoot);
    if ($docRoot !== '' && strpos(strtolower($projectRoot), strtolower($docRoot)) === 0) {
        $relative = substr($projectRoot, strlen($docRoot));
    } else {
        $relative = '';
    }

    return rtrim('/' . trim(str_replace('\\', '/', $relative), '/'), '/');
}

function rme_database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('RSKHJ_DB_HOST') ?: '192.168.10.29';
    $name = getenv('RSKHJ_DB_NAME') ?: 'rskhj';
    $user = getenv('RSKHJ_DB_USER') ?: 'root';
    $pass = getenv('RSKHJ_DB_PASSWORD');
    if ($pass === false) {
        $pass = '1nternet';
    }

    $dsn = "mysql:host={$host};dbname={$name};charset=utf8mb4";

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function rme_hospital_info(): array
{
    static $info = null;
    if ($info !== null) {
        return $info;
    }

    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['rskhj_hospital_info']) && is_array($_SESSION['rskhj_hospital_info'])) {
        $info = $_SESSION['rskhj_hospital_info'];
        return $info;
    }

    $info = [
        'nama_instansi' => 'RS KARTIKA HUSADA JATIASIH',
        'logo_data_uri' => '',
    ];

    try {
        $row = rme_database()->query('SELECT nama_instansi, logo FROM setting LIMIT 1')->fetch();
        if (is_array($row)) {
            if (!empty($row['nama_instansi']) && is_string($row['nama_instansi'])) {
                $info['nama_instansi'] = trim($row['nama_instansi']);
            }
            if (!empty($row['logo']) && is_string($row['logo'])) {
                $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                $detectedMime = $fileInfo->buffer($row['logo']);
                if (in_array($detectedMime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                    $info['logo_data_uri'] = 'data:' . $detectedMime . ';base64,' . base64_encode($row['logo']);
                }
            }
        }
    } catch (Throwable $e) {
        // Fallback ke logo lokal jika tabel setting belum tersedia.
    }

    if ($info['logo_data_uri'] === '' && is_file(__DIR__ . '/file_20250905231623.logorskhj.jpg')) {
        $info['logo_data_uri'] = rme_base_url() . '/file_20250905231623.logorskhj.jpg';
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['rskhj_hospital_info'] = $info;
    }

    return $info;
}

function rme_hospital_name(): string
{
    return rme_hospital_info()['nama_instansi'];
}

function rme_safe_redirect_target(?string $target): string
{
    $default = rme_base_url() . '/index.php';
    if (!is_string($target)) {
        return $default;
    }

    $target = trim($target);
    if ($target === '' || strpos($target, "\r") !== false || strpos($target, "\n") !== false) {
        return $default;
    }

    $base = rme_base_url();
    if ($base !== '') {
        if (strpos($target, $base . '/') !== 0) {
            return $default;
        }
    } elseif (strpos($target, '/') !== 0 || strpos($target, '//') === 0) {
        return $default;
    }

    if (preg_match('#/(login|logout)\.php(\?|$)#i', $target) === 1) {
        return $default;
    }

    return $target;
}
