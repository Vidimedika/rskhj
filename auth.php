<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
rme_start_session();

if (empty($_SESSION['rskhj_authenticated'])) {
    $isAjax = !empty($_GET['ajax'])
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

    if ($isAjax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'message' => 'Sesi login berakhir. Silakan login kembali.',
        ]);
        exit;
    }

    $loginUrl = rme_base_url() . '/login.php';
    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if ($requestUri !== '' && rme_safe_redirect_target($requestUri) === $requestUri) {
        $loginUrl .= '?next=' . rawurlencode($requestUri);
    }

    header('Location: ' . $loginUrl, true, 302);
    exit;
}

$nama_instansi = rme_hospital_name();

function rme_back_to_dashboard_bar(): string
{
    $url = htmlspecialchars(rme_base_url() . '/index.php', ENT_QUOTES, 'UTF-8');
    return '<div class="rme-back-dashboard" style="margin-bottom:12px;display:flex;justify-content:flex-start;">'
        . '<a href="' . $url . '" style="display:inline-flex;align-items:center;gap:7px;padding:7px 15px;background:#0f6e3a;border-left:4px solid #f58220;color:#ffffff;text-decoration:none;border-radius:8px;font-family:\'Segoe UI\',Tahoma,Arial,sans-serif;font-size:12px;font-weight:700;box-shadow:0 3px 8px rgba(15,110,58,0.22);transition:background 0.2s;" '
        . 'onmouseover="this.style.background=\'#d96b0c\'" onmouseout="this.style.background=\'#0f6e3a\'">'
        . '<span aria-hidden="true">&#8592;</span> Kembali ke Dashboard'
        . '</a>'
        . '</div>';
}

if (empty($_GET['ajax']) && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
    ob_start(static function (string $output): string {
        $contentType = implode(';', headers_list());
        if (stripos($contentType, 'application/json') !== false) {
            return $output;
        }
        $hospitalName = rme_hospital_name();
        $replacement = (stripos($contentType, 'text/html') !== false || $contentType === '')
            ? htmlspecialchars($hospitalName, ENT_QUOTES, 'UTF-8')
            : $hospitalName;

        return str_ireplace(
            [
                'RS. KARTIKA HUSADA JATIASIH',
                'RS KARTIKA HUSADA JATIASIH',
                'RS KARTIKA HUSADA',
                'RS ASSALAM CIBINONG',
                'RS ASSALAM',
                'RS JATIASIH',
            ],
            $replacement,
            $output
        );
    });
}
