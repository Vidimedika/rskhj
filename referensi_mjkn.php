<?php
require_once __DIR__ . '/auth.php';

// 1. KONFIGURASI KONEKSI
try {
    $pdo = rme_database();
} catch (PDOException $e) {
    die("Koneksi Gagal: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

function isValidDateYmd($dateStr) {
    if (!is_string($dateStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $dateStr);
    return $dt && $dt->format('Y-m-d') === $dateStr;
}

function fetchMjknChartData(PDO $pdo, $tgl1, $tgl2, $kd_poli = 'semua', $kd_dokter = 'semua', $jenis_kunjungan = 'semua') {
    $nb1 = str_replace('-', '', $tgl1) . '000000';
    $nb2 = str_replace('-', '', $tgl2) . '999999';
    $params = ['nb1' => $nb1, 'nb2' => $nb2, 'tgl1' => $tgl1, 'tgl2' => $tgl2];
    $sql = "SELECT
                r.tanggalperiksa,
                COUNT(*) AS total_daftar,
                SUM(CASE WHEN r.status = 'Checkin' THEN 1 ELSE 0 END) AS total_checkin,
                SUM(CASE WHEN r.status = 'Belum' THEN 1 ELSE 0 END) AS total_belum,
                SUM(CASE WHEN r.status = 'Batal' THEN 1 ELSE 0 END) AS total_batal
            FROM referensi_mobilejkn_bpjs r
            LEFT JOIN maping_poli_bpjs mp ON r.kodepoli = mp.kd_poli_bpjs
            LEFT JOIN maping_dokter_dpjpvclaim md ON r.kodedokter = md.kd_dokter_bpjs
            WHERE r.nobooking BETWEEN :nb1 AND :nb2
              AND r.tanggalperiksa BETWEEN :tgl1 AND :tgl2";

    if ($kd_poli !== 'semua' && $kd_poli !== '') {
        $sql .= " AND r.kodepoli = :kd_poli";
        $params['kd_poli'] = $kd_poli;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $sql .= " AND r.kodedokter = :kd_dokter";
        $params['kd_dokter'] = $kd_dokter;
    }
    if ($jenis_kunjungan !== 'semua' && $jenis_kunjungan !== '') {
        $sql .= " AND r.jeniskunjungan = :jenis_kunjungan";
        $params['jenis_kunjungan'] = $jenis_kunjungan;
    }

    $sql .= " GROUP BY r.tanggalperiksa ORDER BY r.tanggalperiksa ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $result = [
        'labels'  => [],
        'daftar'  => [],
        'checkin' => [],
        'belum'   => [],
        'batal'   => [],
        'totals'  => [
            'daftar'  => 0,
            'checkin' => 0,
            'belum'   => 0,
            'batal'   => 0,
        ],
    ];

    foreach ($rows as $rc) {
        $jml_daftar  = (int)$rc['total_daftar'];
        $jml_checkin = (int)$rc['total_checkin'];
        $jml_belum   = (int)$rc['total_belum'];
        $jml_batal   = (int)$rc['total_batal'];

        $result['labels'][]  = date('d/m', strtotime($rc['tanggalperiksa']));
        $result['daftar'][]  = $jml_daftar;
        $result['checkin'][] = $jml_checkin;
        $result['belum'][]   = $jml_belum;
        $result['batal'][]   = $jml_batal;

        $result['totals']['daftar']  += $jml_daftar;
        $result['totals']['checkin'] += $jml_checkin;
        $result['totals']['belum']   += $jml_belum;
        $result['totals']['batal']   += $jml_batal;
    }

    return $result;
}

// 2. LOGIKA FILTER
$tgl1            = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-d');
$tgl2            = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp = $tgl1;
    $tgl1 = $tgl2;
    $tgl2 = $tmp;
}
$kd_poli         = $_GET['kd_poli'] ?? 'semua';
$kd_dokter       = $_GET['kd_dokter'] ?? 'semua';
$status_mjkn     = $_GET['status'] ?? 'semua';
if (!in_array($status_mjkn, ['semua', 'Belum', 'Checkin', 'Batal', 'Gagal'], true)) {
    $status_mjkn = 'semua';
}
$jenis_kunjungan = $_GET['jenis_kunjungan'] ?? 'semua';
$allowed_jenis   = [
    'semua',
    '1 (Rujukan FKTP)',
    '2 (Rujukan Internal)',
    '3 (Kontrol)',
    '4 (Rujukan Antar RS)',
];
if (!in_array($jenis_kunjungan, $allowed_jenis, true)) {
    $jenis_kunjungan = 'semua';
}

$raw_chart_tgl1 = $_GET['chart_tgl1'] ?? '';
$raw_chart_tgl2 = $_GET['chart_tgl2'] ?? '';
$is_custom_chart_period = isValidDateYmd($raw_chart_tgl1) && isValidDateYmd($raw_chart_tgl2);
if ($is_custom_chart_period) {
    $chart_tgl1 = $raw_chart_tgl1;
    $chart_tgl2 = $raw_chart_tgl2;
} else {
    $chart_tgl1 = ($tgl1 === $tgl2) ? date('Y-m-01', strtotime($tgl2)) : $tgl1;
    $chart_tgl2 = $tgl2;
}
if ($chart_tgl1 > $chart_tgl2) {
    $tmp_tgl = $chart_tgl1;
    $chart_tgl1 = $chart_tgl2;
    $chart_tgl2 = $tmp_tgl;
}

// Endpoint AJAX untuk filter periode grafik
if (($_GET['ajax'] ?? '') === 'chart_mjkn') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $chart_data = fetchMjknChartData($pdo, $chart_tgl1, $chart_tgl2, $kd_poli, $kd_dokter, $jenis_kunjungan);
        echo json_encode([
            'ok'            => true,
            'chart_tgl1'    => $chart_tgl1,
            'chart_tgl2'    => $chart_tgl2,
            'periode_label' => 'Periode: ' . date('d-m-Y', strtotime($chart_tgl1)) . ' s/d ' . date('d-m-Y', strtotime($chart_tgl2)),
            'labels'        => $chart_data['labels'],
            'daftar'        => $chart_data['daftar'],
            'checkin'       => $chart_data['checkin'],
            'belum'         => $chart_data['belum'],
            'batal'         => $chart_data['batal'],
            'totals'        => $chart_data['totals'],
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// 3. DATA DROPDOWN & TABEL UTAMA
$list_poli   = [];
$list_dokter = [];
$data_mjkn   = [];
$rekap_status_mjkn = [
    'Belum'   => 0,
    'Checkin' => 0,
    'Batal'   => 0,
    'Gagal'   => 0,
];
$rekap_poli_mjkn = [];
$mjkn_chart_labels  = [];
$mjkn_chart_daftar  = [];
$mjkn_chart_checkin = [];
$mjkn_chart_belum   = [];
$mjkn_chart_batal   = [];
$mjkn_chart_totals  = [
    'daftar'  => 0,
    'checkin' => 0,
    'belum'   => 0,
    'batal'   => 0,
];

try {
    $need_separate_dropdown = ($kd_poli !== 'semua' || $kd_dokter !== 'semua' || $status_mjkn !== 'semua' || $jenis_kunjungan !== 'semua');
    if ($need_separate_dropdown) {
        // Dropdown Poli dari data MJKN pada periode terpilih
        $stmt_poli = $pdo->prepare("SELECT DISTINCT r.kodepoli, COALESCE(mp.nm_poli_bpjs, r.kodepoli) AS nm_poli_bpjs
                                    FROM referensi_mobilejkn_bpjs r
                                    LEFT JOIN maping_poli_bpjs mp ON r.kodepoli = mp.kd_poli_bpjs
                                    WHERE r.tanggalperiksa BETWEEN :tgl1 AND :tgl2
                                    ORDER BY nm_poli_bpjs ASC");
        $stmt_poli->execute(['tgl1' => $tgl1, 'tgl2' => $tgl2]);
        $list_poli = $stmt_poli->fetchAll(PDO::FETCH_ASSOC);

        if ($kd_poli !== 'semua' && !in_array($kd_poli, array_column($list_poli, 'kodepoli'), true)) {
            $kd_poli = 'semua';
        }

        // Dropdown Dokter dari data MJKN pada periode terpilih
        $sql_dok = "SELECT DISTINCT r.kodedokter, COALESCE(md.nm_dokter_bpjs, r.kodedokter) AS nm_dokter_bpjs
                    FROM referensi_mobilejkn_bpjs r
                    LEFT JOIN maping_dokter_dpjpvclaim md ON r.kodedokter = md.kd_dokter_bpjs
                    WHERE r.tanggalperiksa BETWEEN :tgl1 AND :tgl2";
        $params_dok = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
        if ($kd_poli !== 'semua') {
            $sql_dok .= " AND r.kodepoli = :kd_poli";
            $params_dok['kd_poli'] = $kd_poli;
        }
        $sql_dok .= " ORDER BY nm_dokter_bpjs ASC";
        $stmt_dok = $pdo->prepare($sql_dok);
        $stmt_dok->execute($params_dok);
        $list_dokter = $stmt_dok->fetchAll(PDO::FETCH_ASSOC);

        if ($kd_dokter !== 'semua' && !in_array($kd_dokter, array_column($list_dokter, 'kodedokter'), true)) {
            $kd_dokter = 'semua';
        }
    }

    // Query Utama Referensi Pendaftaran Mobile JKN (PRIMARY KEY nobooking range)
    $nb_q1 = str_replace('-', '', $tgl1) . '000000';
    $nb_q2 = str_replace('-', '', $tgl2) . '999999';
    $params_mjkn = ['nb1' => $nb_q1, 'nb2' => $nb_q2, 'tgl1' => $tgl1, 'tgl2' => $tgl2];
    $sql_mjkn = "SELECT
                    r.nobooking,
                    r.no_rawat,
                    r.norm,
                    COALESCE(p.nm_pasien, '-') AS nm_pasien,
                    r.nohp,
                    r.nomorkartu,
                    r.nik,
                    r.tanggalperiksa,
                    r.kodepoli,
                    r.kodedokter,
                    COALESCE(mp.nm_poli_bpjs, r.kodepoli) AS nm_poli_bpjs,
                    COALESCE(md.nm_dokter_bpjs, r.kodedokter) AS nm_dokter_bpjs,
                    r.jampraktek,
                    r.jeniskunjungan,
                    r.nomorreferensi,
                    r.status
                FROM referensi_mobilejkn_bpjs r
                LEFT JOIN pasien p ON r.norm = p.no_rkm_medis
                LEFT JOIN maping_poli_bpjs mp ON r.kodepoli = mp.kd_poli_bpjs
                LEFT JOIN maping_dokter_dpjpvclaim md ON r.kodedokter = md.kd_dokter_bpjs
                WHERE r.nobooking BETWEEN :nb1 AND :nb2
                  AND r.tanggalperiksa BETWEEN :tgl1 AND :tgl2";

    if ($kd_poli !== 'semua') {
        $sql_mjkn .= " AND r.kodepoli = :kd_poli";
        $params_mjkn['kd_poli'] = $kd_poli;
    }
    if ($kd_dokter !== 'semua') {
        $sql_mjkn .= " AND r.kodedokter = :kd_dokter";
        $params_mjkn['kd_dokter'] = $kd_dokter;
    }
    if ($status_mjkn !== 'semua') {
        $sql_mjkn .= " AND r.status = :status";
        $params_mjkn['status'] = $status_mjkn;
    }
    if ($jenis_kunjungan !== 'semua') {
        $sql_mjkn .= " AND r.jeniskunjungan = :jenis_kunjungan";
        $params_mjkn['jenis_kunjungan'] = $jenis_kunjungan;
    }

    $sql_mjkn .= " ORDER BY r.tanggalperiksa ASC, r.no_rawat ASC";
    $stmt_mjkn = $pdo->prepare($sql_mjkn);
    $stmt_mjkn->execute($params_mjkn);
    $data_mjkn = $stmt_mjkn->fetchAll(PDO::FETCH_ASSOC);

    $poli_seen = [];
    $dok_seen  = [];
    $daily_chart_map = [];
    $can_derive_chart = ($chart_tgl1 === $tgl1 && $chart_tgl2 === $tgl2 && $status_mjkn === 'semua');

    foreach ($data_mjkn as $row_mjkn) {
        $st = $row_mjkn['status'] ?? '';
        if (isset($rekap_status_mjkn[$st])) {
            $rekap_status_mjkn[$st]++;
        }
        $nm_poli = !empty($row_mjkn['nm_poli_bpjs']) ? $row_mjkn['nm_poli_bpjs'] : '-';
        if (!isset($rekap_poli_mjkn[$nm_poli])) {
            $rekap_poli_mjkn[$nm_poli] = ['total' => 0, 'Checkin' => 0, 'Belum' => 0, 'Batal' => 0, 'Gagal' => 0];
        }
        $rekap_poli_mjkn[$nm_poli]['total']++;
        if (isset($rekap_poli_mjkn[$nm_poli][$st])) {
            $rekap_poli_mjkn[$nm_poli][$st]++;
        }

        if (!$need_separate_dropdown) {
            $kp = $row_mjkn['kodepoli'] ?? '';
            if ($kp !== '' && !isset($poli_seen[$kp])) {
                $poli_seen[$kp] = $nm_poli;
            }
            $kd = $row_mjkn['kodedokter'] ?? '';
            if ($kd !== '' && !isset($dok_seen[$kd])) {
                $dok_seen[$kd] = $row_mjkn['nm_dokter_bpjs'] ?? $kd;
            }
        }

        if ($can_derive_chart) {
            $tgl_row = $row_mjkn['tanggalperiksa'] ?? '';
            if ($tgl_row !== '') {
                if (!isset($daily_chart_map[$tgl_row])) {
                    $daily_chart_map[$tgl_row] = ['daftar' => 0, 'checkin' => 0, 'belum' => 0, 'batal' => 0];
                }
                $daily_chart_map[$tgl_row]['daftar']++;
                if ($st === 'Checkin') $daily_chart_map[$tgl_row]['checkin']++;
                elseif ($st === 'Belum') $daily_chart_map[$tgl_row]['belum']++;
                elseif ($st === 'Batal') $daily_chart_map[$tgl_row]['batal']++;
            }
        }
    }

    if (!$need_separate_dropdown) {
        asort($poli_seen, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($poli_seen as $kp => $np) {
            $list_poli[] = ['kodepoli' => $kp, 'nm_poli_bpjs' => $np];
        }
        asort($dok_seen, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($dok_seen as $kd => $nd) {
            $list_dokter[] = ['kodedokter' => $kd, 'nm_dokter_bpjs' => $nd];
        }
    }

    uasort($rekap_poli_mjkn, function ($a, $b) {
        return $b['total'] <=> $a['total'];
    });

    // Data Grafik Trend Harian MJKN (reuse hasil query utama jika periode sama)
    if ($can_derive_chart) {
        ksort($daily_chart_map);
        foreach ($daily_chart_map as $tgl_row => $cnt) {
            $mjkn_chart_labels[]  = date('d/m', strtotime($tgl_row));
            $mjkn_chart_daftar[]  = $cnt['daftar'];
            $mjkn_chart_checkin[] = $cnt['checkin'];
            $mjkn_chart_belum[]   = $cnt['belum'];
            $mjkn_chart_batal[]   = $cnt['batal'];
            $mjkn_chart_totals['daftar']  += $cnt['daftar'];
            $mjkn_chart_totals['checkin'] += $cnt['checkin'];
            $mjkn_chart_totals['belum']   += $cnt['belum'];
            $mjkn_chart_totals['batal']   += $cnt['batal'];
        }
    } else {
        $chart_mjkn_data    = fetchMjknChartData($pdo, $chart_tgl1, $chart_tgl2, $kd_poli, $kd_dokter, $jenis_kunjungan);
        $mjkn_chart_labels  = $chart_mjkn_data['labels'];
        $mjkn_chart_daftar  = $chart_mjkn_data['daftar'];
        $mjkn_chart_checkin = $chart_mjkn_data['checkin'];
        $mjkn_chart_belum   = $chart_mjkn_data['belum'];
        $mjkn_chart_batal   = $chart_mjkn_data['batal'];
        $mjkn_chart_totals  = $chart_mjkn_data['totals'];
    }
} catch (Exception $e) {
    $error_msg = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Referensi Mobile JKN - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css" rel="stylesheet">

    <style>
        body { background-color: #f4f7f5; font-size: 0.78rem; padding-bottom: 50px; }
        .header-title { background: #0f7541; color: white; padding: 15px; border-radius: 8px 8px 0 0; border-bottom: 4px solid #e67e22; }
        .table thead { background-color: #0f7541; color: white; vertical-align: middle; }
        .rekap-box { background: #fff; border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; height: 100%; border-top: 3px solid #0f7541; }
        .btn-kh-hijau { background-color: #0f7541; color: white; border: none; }
        .btn-kh-hijau:hover { background-color: #0b5730; color: white; }
        .btn-kh-oranye { background-color: #e67e22; color: white; border: none; }
        .btn-kh-oranye:hover { background-color: #d35400; color: white; }
        .text-kh-hijau { color: #0f7541 !important; }
        .border-kh-hijau { border-bottom: 2px solid #0f7541 !important; }
        .page-item.active .page-link { background-color: #0f7541 !important; border-color: #0f7541 !important; }
        .page-link { color: #0f7541; }
        .mjkn-table th, .mjkn-table td { white-space: nowrap; font-size: 0.75rem; vertical-align: middle; }
        .stat-card { border-radius: 10px; padding: 14px 16px; color: #fff; text-align: center; box-shadow: 0 3px 10px rgba(0,0,0,0.06); }
        .stat-val { font-size: 1.45rem; font-weight: 700; line-height: 1.15; display: block; }
        .stat-label { font-size: 0.75rem; opacity: 0.92; font-weight: 600; }
    </style>
</head>
<body>

<div class="container-fluid py-4">
    <?= rme_back_to_dashboard_bar() ?>
    <?php if (isset($error_msg)): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="card shadow-sm mb-4">
        <div class="header-title text-center">
            <h5 class="mb-0 fw-bold"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h5>
            <h5 class="mb-0 fw-bold">REFERENSI PENDAFTARAN MOBILE JKN</h5>
            <small class="fw-medium">Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($tgl1)), ENT_QUOTES, 'UTF-8') ?> s/d <?= htmlspecialchars(date('d-m-Y', strtotime($tgl2)), ENT_QUOTES, 'UTF-8') ?></small>
        </div>

        <div class="card-body">
            <!-- Form Filter -->
            <form method="GET" class="row g-2 mb-3 p-3 bg-white rounded border">
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Dari Tanggal</label>
                    <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Sampai Tanggal</label>
                    <input type="date" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Poliklinik</label>
                    <select name="kd_poli" class="form-select form-select-sm">
                        <option value="semua">Semua Poli</option>
                        <?php foreach ($list_poli as $p): ?>
                            <option value="<?= htmlspecialchars($p['kodepoli'], ENT_QUOTES, 'UTF-8') ?>" <?= $kd_poli === $p['kodepoli'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['nm_poli_bpjs'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Dokter</label>
                    <select name="kd_dokter" class="form-select form-select-sm">
                        <option value="semua">Semua Dokter</option>
                        <?php foreach ($list_dokter as $d): ?>
                            <option value="<?= htmlspecialchars($d['kodedokter'], ENT_QUOTES, 'UTF-8') ?>" <?= $kd_dokter === $d['kodedokter'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['nm_dokter_bpjs'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Jenis Kunjungan</label>
                    <select name="jenis_kunjungan" class="form-select form-select-sm">
                        <option value="semua" <?= $jenis_kunjungan === 'semua' ? 'selected' : '' ?>>Semua Jenis</option>
                        <?php foreach (array_slice($allowed_jenis, 1) as $jk): ?>
                            <option value="<?= htmlspecialchars($jk, ENT_QUOTES, 'UTF-8') ?>" <?= $jenis_kunjungan === $jk ? 'selected' : '' ?>>
                                <?= htmlspecialchars($jk, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1">
                    <label class="form-label fw-bold small mb-1">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="semua" <?= $status_mjkn === 'semua' ? 'selected' : '' ?>>Semua</option>
                        <option value="Belum" <?= $status_mjkn === 'Belum' ? 'selected' : '' ?>>Belum</option>
                        <option value="Checkin" <?= $status_mjkn === 'Checkin' ? 'selected' : '' ?>>Checkin</option>
                        <option value="Batal" <?= $status_mjkn === 'Batal' ? 'selected' : '' ?>>Batal</option>
                        <option value="Gagal" <?= $status_mjkn === 'Gagal' ? 'selected' : '' ?>>Gagal</option>
                    </select>
                </div>
                <div class="col-md-1 d-flex align-items-end gap-1">
                    <button type="submit" class="btn btn-kh-hijau btn-sm w-100 fw-bold">Tampilkan</button>
                </div>
            </form>

            <!-- Ringkasan Status -->
            <div class="row g-3 mb-3">
                <div class="col-6 col-md-3">
                    <div class="stat-card" style="background: #e67e22;">
                        <span class="stat-val"><?= number_format(count($data_mjkn), 0, ',', '.') ?></span>
                        <span class="stat-label">Total Daftar MJKN</span>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-card" style="background: #16a34a;">
                        <span class="stat-val"><?= number_format($rekap_status_mjkn['Checkin'], 0, ',', '.') ?></span>
                        <span class="stat-label">Checkin</span>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-card" style="background: #f59e0b; color: #1f2937;">
                        <span class="stat-val"><?= number_format($rekap_status_mjkn['Belum'], 0, ',', '.') ?></span>
                        <span class="stat-label">Belum</span>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-card" style="background: #dc2626;">
                        <span class="stat-val"><?= number_format($rekap_status_mjkn['Batal'], 0, ',', '.') ?></span>
                        <span class="stat-label">Batal<?= $rekap_status_mjkn['Gagal'] > 0 ? ' (Gagal: ' . (int)$rekap_status_mjkn['Gagal'] . ')' : '' ?></span>
                    </div>
                </div>
            </div>

            <!-- Tabel Referensi Pendaftaran Mobile JKN -->
            <div class="rekap-box shadow-sm bg-white mb-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div>
                        <span class="fw-bold text-kh-hijau small d-block">DATA REFERENSI PENDAFTARAN MOBILE JKN</span>
                        <div class="d-flex flex-wrap gap-1 mt-1">
                            <span class="badge bg-success">Total: <?= count($data_mjkn) ?></span>
                            <span class="badge bg-warning text-dark">Belum: <?= $rekap_status_mjkn['Belum'] ?></span>
                            <span class="badge bg-primary">Checkin: <?= $rekap_status_mjkn['Checkin'] ?></span>
                            <span class="badge bg-danger">Batal: <?= $rekap_status_mjkn['Batal'] ?></span>
                            <?php if ($rekap_status_mjkn['Gagal'] > 0): ?>
                                <span class="badge bg-dark">Gagal: <?= $rekap_status_mjkn['Gagal'] ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <select id="filterStatusMjkn" class="form-select form-select-sm py-0" style="width: auto; font-size: 0.75rem;">
                            <option value="">Filter Status: Semua</option>
                            <option value="Belum">Belum</option>
                            <option value="Checkin">Checkin</option>
                            <option value="Batal">Batal</option>
                            <option value="Gagal">Gagal</option>
                        </select>
                        <a href="?" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size: 0.75rem;">Reset</a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table id="mjknTable" class="table table-hover table-bordered table-sm w-100 mb-0 mjkn-table">
                        <thead class="text-center">
                            <tr>
                                <th>No</th>
                                <th>No.Rawat</th>
                                <th>No.RM</th>
                                <th>Nama Pasien</th>
                                <th>No.HP</th>
                                <th>No.Kartu</th>
                                <th>NIK</th>
                                <th>Tanggal</th>
                                <th>Poliklinik</th>
                                <th>Dokter</th>
                                <th>Jam Praktek</th>
                                <th>Jenis Kunjungan</th>
                                <th>Nomor Referensi</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($data_mjkn as $mjkn): ?>
                                <?php
                                    $st_val = $mjkn['status'] ?? '-';
                                    $badge_status = 'bg-secondary';
                                    if ($st_val === 'Belum') {
                                        $badge_status = 'bg-warning text-dark';
                                    } elseif ($st_val === 'Checkin') {
                                        $badge_status = 'bg-success';
                                    } elseif ($st_val === 'Batal') {
                                        $badge_status = 'bg-danger';
                                    } elseif ($st_val === 'Gagal') {
                                        $badge_status = 'bg-dark';
                                    }
                                ?>
                                <tr>
                                    <td class="text-center"><?= $no++ ?></td>
                                    <td><?= htmlspecialchars($mjkn['no_rawat'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="fw-bold text-kh-hijau"><?= htmlspecialchars($mjkn['norm'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nm_pasien'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nohp'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nomorkartu'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nik'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center"><?= htmlspecialchars($mjkn['tanggalperiksa'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nm_poli_bpjs'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nm_dokter_bpjs'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center"><?= htmlspecialchars($mjkn['jampraktek'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['jeniskunjungan'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($mjkn['nomorreferensi'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center"><span class="badge <?= $badge_status ?>"><?= htmlspecialchars($st_val, ENT_QUOTES, 'UTF-8') ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Rekapitulasi Per Poliklinik -->
            <?php if (!empty($rekap_poli_mjkn)): ?>
            <div class="row g-3 mb-4">
                <div class="col-12">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-2">REKAPITULASI MOBILE JKN PER POLIKLINIK</span>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered mb-0">
                                <thead class="text-center">
                                    <tr>
                                        <th class="text-start">Poliklinik</th>
                                        <th>Daftar</th>
                                        <th>Checkin</th>
                                        <th>Belum</th>
                                        <th>Batal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rekap_poli_mjkn as $poli_name => $rp): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($poli_name, ENT_QUOTES, 'UTF-8') ?></td>
                                            <td class="text-center fw-bold"><?= (int)$rp['total'] ?></td>
                                            <td class="text-center text-success fw-bold"><?= (int)$rp['Checkin'] ?></td>
                                            <td class="text-center text-warning fw-bold"><?= (int)$rp['Belum'] ?></td>
                                            <td class="text-center text-danger fw-bold"><?= (int)$rp['Batal'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr class="fw-bold table-light">
                                        <td>Total Keseluruhan</td>
                                        <td class="text-center"><?= count($data_mjkn) ?></td>
                                        <td class="text-center text-success"><?= $rekap_status_mjkn['Checkin'] ?></td>
                                        <td class="text-center text-warning"><?= $rekap_status_mjkn['Belum'] ?></td>
                                        <td class="text-center text-danger"><?= $rekap_status_mjkn['Batal'] ?></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Grafik Trend Pendaftaran Mobile JKN -->
            <div class="row g-3" id="grafikTrendMjkn">
                <div class="col-12">
                    <div class="rekap-box shadow-sm bg-white">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <span class="fw-bold text-kh-hijau small d-block">GRAFIK TREND PENDAFTARAN MOBILE JKN</span>
                                <small class="text-muted" id="mjknChartPeriodeText">
                                    Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($chart_tgl1)), ENT_QUOTES, 'UTF-8') ?> s/d <?= htmlspecialchars(date('d-m-Y', strtotime($chart_tgl2)), ENT_QUOTES, 'UTF-8') ?>
                                    <?= (!$is_custom_chart_period && $tgl1 === $tgl2) ? '(Bulan Berjalan)' : '' ?>
                                </small>
                            </div>
                            <form method="GET" action="#grafikTrendMjkn" id="formFilterChartMjkn" class="d-flex flex-wrap align-items-center gap-1">
                                <input type="hidden" name="tgl1" value="<?= htmlspecialchars($tgl1, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="tgl2" value="<?= htmlspecialchars($tgl2, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="kd_poli" value="<?= htmlspecialchars($kd_poli, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="kd_dokter" value="<?= htmlspecialchars($kd_dokter, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="status" value="<?= htmlspecialchars($status_mjkn, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="jenis_kunjungan" value="<?= htmlspecialchars($jenis_kunjungan, ENT_QUOTES, 'UTF-8') ?>">
                                <span class="small fw-bold text-muted">Periode:</span>
                                <input type="date" id="chartTgl1" name="chart_tgl1" class="form-control form-control-sm py-0" style="width: auto; font-size: 0.75rem;" value="<?= htmlspecialchars($chart_tgl1, ENT_QUOTES, 'UTF-8') ?>" required>
                                <span class="small text-muted">s/d</span>
                                <input type="date" id="chartTgl2" name="chart_tgl2" class="form-control form-control-sm py-0" style="width: auto; font-size: 0.75rem;" value="<?= htmlspecialchars($chart_tgl2, ENT_QUOTES, 'UTF-8') ?>" required>
                                <button type="submit" id="btnFilterChartMjkn" class="btn btn-kh-hijau btn-sm py-0 px-2 fw-bold" style="font-size: 0.75rem;">Tampilkan</button>
                            </form>
                            <div class="d-flex flex-wrap gap-1">
                                <span class="badge" id="badgeChartDaftar" style="background-color: #e67e22;">Daftar: <?= number_format($mjkn_chart_totals['daftar'], 0, ',', '.') ?></span>
                                <span class="badge bg-success" id="badgeChartCheckin">Checkin: <?= number_format($mjkn_chart_totals['checkin'], 0, ',', '.') ?></span>
                                <span class="badge bg-warning text-dark" id="badgeChartBelum">Belum: <?= number_format($mjkn_chart_totals['belum'], 0, ',', '.') ?></span>
                                <span class="badge bg-danger" id="badgeChartBatal">Batal: <?= number_format($mjkn_chart_totals['batal'], 0, ',', '.') ?></span>
                            </div>
                        </div>
                        <div id="mjknChartWrap" class="<?= empty($mjkn_chart_labels) ? 'd-none' : '' ?>" style="position: relative; height: 340px; width: 100%;">
                            <canvas id="chartTrendMjkn"></canvas>
                        </div>
                        <div id="mjknChartEmpty" class="text-center text-muted small py-4 <?= !empty($mjkn_chart_labels) ? 'd-none' : '' ?>">
                            Tidak ada data pendaftaran Mobile JKN pada periode ini.
                        </div>
                    </div>
                </div>
            </div>

            <div style="text-align:center; font-size:11px; color:#555; margin-top:30px; border-top:1px solid #ddd; padding-top:10px">
                © <?= date('Y') ?> <b>VIDI MEDIKA KONSULTAN IT</b>. SMART IT FOR HEALTH.
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>

<script>
$(document).ready(function() {
    var mjknTable = $('#mjknTable').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        scrollX: true,
        order: [[1, 'asc']],
        dom: '<"d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"Bf>rt<"d-flex flex-wrap justify-content-between align-items-center mt-2"ip>',
        buttons: [
            {
                extend: 'excelHtml5',
                text: 'Export Excel',
                className: 'btn btn-kh-oranye btn-sm fw-bold',
                title: 'REFERENSI PENDAFTARAN MOBILE JKN',
                messageTop: <?= json_encode($nama_instansi . "\nPeriode: " . date("d-m-Y", strtotime($tgl1)) . " s/d " . date("d-m-Y", strtotime($tgl2)) . "\n") ?>,
                filename: 'Referensi_MJKN_<?= htmlspecialchars($tgl1, ENT_QUOTES, 'UTF-8') ?>_sd_<?= htmlspecialchars($tgl2, ENT_QUOTES, 'UTF-8') ?>',
                exportOptions: {
                    columns: ':visible',
                    format: {
                        body: function (data, row, column, node) {
                            return node.innerText || node.textContent;
                        }
                    }
                }
            }
        ],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ data',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data Referensi Mobile JKN',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    $('#filterStatusMjkn').on('change', function() {
        var val = $(this).val();
        mjknTable.column(13).search(val ? '^' + val + '$' : '', true, false).draw();
    });

    var mjknChartCanvas = document.getElementById('chartTrendMjkn');
    if (mjknChartCanvas && typeof Chart !== 'undefined') {
        var mjknChartLabels  = <?= json_encode($mjkn_chart_labels) ?>;
        var mjknChartDaftar  = <?= json_encode($mjkn_chart_daftar) ?>;
        var mjknChartCheckin = <?= json_encode($mjkn_chart_checkin) ?>;
        var mjknChartBelum   = <?= json_encode($mjkn_chart_belum) ?>;
        var mjknChartBatal   = <?= json_encode($mjkn_chart_batal) ?>;
        var showZeroBarLabel = mjknChartLabels.length <= 16;

        function makeBarDataLabels(textColor) {
            return {
                display: function(ctx) {
                    var val = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                    return val > 0 || showZeroBarLabel;
                },
                anchor: function(ctx) {
                    var val = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                    var yMax = ctx.chart.scales.y ? ctx.chart.scales.y.max : 100;
                    return (val >= yMax * 0.14) ? 'center' : 'end';
                },
                align: function(ctx) {
                    var val = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                    var yMax = ctx.chart.scales.y ? ctx.chart.scales.y.max : 100;
                    return (val >= yMax * 0.14) ? 'center' : 'top';
                },
                offset: 1,
                clamp: true,
                color: function(ctx) {
                    var val = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                    var yMax = ctx.chart.scales.y ? ctx.chart.scales.y.max : 100;
                    if (val === 0) return '#9ca3af';
                    return (val >= yMax * 0.14) ? '#ffffff' : textColor;
                },
                font: {
                    weight: 'bold',
                    size: 10
                },
                formatter: function(val) {
                    return Number(val || 0).toLocaleString('id-ID');
                }
            };
        }

        var mjknTrendChart = new Chart(mjknChartCanvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: mjknChartLabels,
                datasets: [
                    {
                        label: 'Checkin',
                        data: mjknChartCheckin,
                        backgroundColor: 'rgba(22, 163, 74, 0.85)',
                        borderRadius: 4,
                        order: 2,
                        datalabels: makeBarDataLabels('#15803d')
                    },
                    {
                        label: 'Belum',
                        data: mjknChartBelum,
                        backgroundColor: 'rgba(245, 158, 11, 0.85)',
                        borderRadius: 4,
                        order: 2,
                        datalabels: makeBarDataLabels('#b45309')
                    },
                    {
                        label: 'Batal',
                        data: mjknChartBatal,
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderRadius: 4,
                        order: 2,
                        datalabels: makeBarDataLabels('#b91c1c')
                    },
                    {
                        label: 'Daftar',
                        data: mjknChartDaftar,
                        type: 'line',
                        borderColor: '#e67e22',
                        backgroundColor: 'rgba(230, 126, 34, 0.12)',
                        borderWidth: 2.5,
                        tension: 0.3,
                        fill: false,
                        pointRadius: 4,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#e67e22',
                        pointBorderWidth: 2,
                        order: 1,
                        datalabels: {
                            display: true,
                            anchor: 'end',
                            align: 'top',
                            offset: 6,
                            clamp: true,
                            color: '#c2410c',
                            backgroundColor: '#fff7ed',
                            borderColor: '#e67e22',
                            borderWidth: 1,
                            borderRadius: 4,
                            padding: { top: 1, bottom: 1, left: 4, right: 4 },
                            font: {
                                weight: 'bold',
                                size: 10
                            },
                            formatter: function(val) {
                                return Number(val || 0).toLocaleString('id-ID');
                            }
                        }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            boxWidth: 12,
                            font: { size: 11, weight: 'bold' }
                        }
                    },
                    tooltip: {
                        mode: 'index',
                        intersect: false
                    }
                },
                scales: {
                    x: {
                        grid: { display: false }
                    },
                    y: {
                        beginAtZero: true,
                        grace: '18%',
                        ticks: { precision: 0 }
                    }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });

        $('#formFilterChartMjkn').on('submit', function(e) {
            e.preventDefault();
            var cTgl1 = $('#chartTgl1').val();
            var cTgl2 = $('#chartTgl2').val();
            if (!cTgl1 || !cTgl2) return;

            var $btn = $('#btnFilterChartMjkn');
            $btn.prop('disabled', true).text('Memuat...');

            var params = new URLSearchParams({
                ajax: 'chart_mjkn',
                chart_tgl1: cTgl1,
                chart_tgl2: cTgl2,
                kd_poli: <?= json_encode($kd_poli) ?>,
                kd_dokter: <?= json_encode($kd_dokter) ?>,
                jenis_kunjungan: <?= json_encode($jenis_kunjungan) ?>
            });

            fetch('?' + params.toString())
                .then(function(res) { return res.json(); })
                .then(function(res) {
                    if (!res || !res.ok) {
                        throw new Error((res && res.message) ? res.message : 'Gagal memuat data grafik');
                    }

                    $('#chartTgl1').val(res.chart_tgl1);
                    $('#chartTgl2').val(res.chart_tgl2);
                    $('#mjknChartPeriodeText').text(res.periode_label);
                    $('#badgeChartDaftar').text('Daftar: ' + Number(res.totals.daftar || 0).toLocaleString('id-ID'));
                    $('#badgeChartCheckin').text('Checkin: ' + Number(res.totals.checkin || 0).toLocaleString('id-ID'));
                    $('#badgeChartBelum').text('Belum: ' + Number(res.totals.belum || 0).toLocaleString('id-ID'));
                    $('#badgeChartBatal').text('Batal: ' + Number(res.totals.batal || 0).toLocaleString('id-ID'));

                    var hasData = Array.isArray(res.labels) && res.labels.length > 0;
                    $('#mjknChartWrap').toggleClass('d-none', !hasData);
                    $('#mjknChartEmpty').toggleClass('d-none', hasData);

                    showZeroBarLabel = (res.labels || []).length <= 16;
                    mjknTrendChart.data.labels = res.labels || [];
                    mjknTrendChart.data.datasets[0].data = res.checkin || [];
                    mjknTrendChart.data.datasets[1].data = res.belum || [];
                    mjknTrendChart.data.datasets[2].data = res.batal || [];
                    mjknTrendChart.data.datasets[3].data = res.daftar || [];
                    mjknTrendChart.update();

                    if (window.history && window.history.replaceState) {
                        var currentUrl = new URL(window.location.href);
                        currentUrl.searchParams.set('chart_tgl1', res.chart_tgl1);
                        currentUrl.searchParams.set('chart_tgl2', res.chart_tgl2);
                        window.history.replaceState({}, '', currentUrl.toString());
                    }
                })
                .catch(function() {
                    document.getElementById('formFilterChartMjkn').submit();
                })
                .finally(function() {
                    $btn.prop('disabled', false).text('Tampilkan');
                });
        });
    }
});
</script>
</body>
</html>
