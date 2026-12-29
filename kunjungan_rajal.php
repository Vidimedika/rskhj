<?php
require_once __DIR__ . '/auth.php';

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

// 1. TANGKAP FILTER
$tgl1        = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-d');
$tgl2        = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}
$stts_daftar = trim($_GET['stts_daftar'] ?? 'semua');
if (!in_array($stts_daftar, ['semua', 'Baru', 'Lama'], true)) {
    $stts_daftar = 'semua';
}
$kd_poli     = trim($_GET['kd_poli'] ?? 'semua');
$kd_dokter   = trim($_GET['kd_dokter'] ?? 'semua');
$kd_pj       = trim($_GET['kd_pj'] ?? 'semua');
$status      = trim($_GET['status'] ?? 'non_batal');
if (!in_array($status, ['non_batal', 'semua', 'batal'], true)) {
    $status = 'non_batal';
}
$isExport    = (($_GET['action'] ?? '') === 'export');

$bpjs_codes  = ['143', '208', '380', '489', '494', '495', '496', 'BPJ'];

// 2. MASTER LOOKUP MAPS (CEPAT & RINGAN)
$map_poli   = [];
$map_dokter = [];
$map_pj     = [];

foreach ($pdo->query("SELECT kd_poli, nm_poli FROM poliklinik ORDER BY nm_poli ASC") as $r) {
    $map_poli[$r['kd_poli']] = $r['nm_poli'];
}
foreach ($pdo->query("SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC") as $r) {
    $map_dokter[$r['kd_dokter']] = $r['nm_dokter'];
}
foreach ($pdo->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC") as $r) {
    $map_pj[$r['kd_pj']] = $r['png_jawab'];
}

// 3. QUERY UTAMA KUNJUNGAN RAJAL (SINGLE SCAN reg_periksa + BATCH LOOKUP pasien)
$where  = ["r.tgl_registrasi BETWEEN :tgl1 AND :tgl2", "r.status_lanjut = 'Ralan'"];
$params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];

if ($kd_poli !== 'semua' && $kd_poli !== '') {
    $where[]           = "r.kd_poli = :kd_poli";
    $params['kd_poli'] = $kd_poli;
}
if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
    $where[]             = "r.kd_dokter = :kd_dokter";
    $params['kd_dokter'] = $kd_dokter;
}
if ($kd_pj === 'BPJS_ALL') {
    $where[] = "r.kd_pj IN ('143','208','380','489','494','495','496','BPJ')";
} elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
    $where[]         = "r.kd_pj = :kd_pj";
    $params['kd_pj'] = $kd_pj;
}

$sql = "SELECT r.no_rawat, r.tgl_registrasi, r.jam_reg, r.no_rkm_medis,
               r.stts_daftar, r.stts, r.umurdaftar, r.sttsumur,
               r.kd_poli, r.kd_dokter, r.kd_pj
        FROM reg_periksa r
        WHERE " . implode(" AND ", $where) . "
        ORDER BY r.tgl_registrasi ASC, r.jam_reg ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$raw_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$total_batal_periode = 0;
$rows                = [];
$rm_set              = [];
$total_kunjungan     = 0;
$total_baru          = 0;
$total_lama          = 0;
$rekap_poli          = [];
$rekap_pj_bpjs       = [];
$rekap_pj_non        = [];
$bpjs_baru           = 0;
$bpjs_lama           = 0;
$non_baru            = 0;
$non_lama            = 0;
$tren_harian         = [];

foreach ($raw_rows as $r) {
    $is_batal = (strcasecmp(trim((string)$r['stts']), 'Batal') === 0);
    if ($is_batal) {
        $total_batal_periode++;
    }

    if ($status === 'non_batal' && $is_batal) {
        continue;
    }
    if ($status === 'batal' && !$is_batal) {
        continue;
    }

    $sd = (strcasecmp(trim((string)$r['stts_daftar']), 'Baru') === 0) ? 'Baru' : 'Lama';
    if ($stts_daftar !== 'semua' && $sd !== $stts_daftar) {
        continue;
    }

    $r['stts_daftar_norm'] = $sd;
    $r['nm_poli']   = $map_poli[$r['kd_poli']] ?? $r['kd_poli'];
    $r['nm_dokter'] = $map_dokter[$r['kd_dokter']] ?? $r['kd_dokter'];
    $r['png_jawab'] = $map_pj[$r['kd_pj']] ?? $r['kd_pj'];

    $rows[] = $r;
    $rm_set[$r['no_rkm_medis']] = true;

    $total_kunjungan++;
    if ($sd === 'Baru') {
        $total_baru++;
    } else {
        $total_lama++;
    }

    // Rekap Poliklinik
    $pk = $r['nm_poli'] ?: '-';
    if (!isset($rekap_poli[$pk])) {
        $rekap_poli[$pk] = ['baru' => 0, 'lama' => 0, 'total' => 0];
    }
    $rekap_poli[$pk]['total']++;
    if ($sd === 'Baru') $rekap_poli[$pk]['baru']++; else $rekap_poli[$pk]['lama']++;

    // Rekap Jenis Bayar (BPJS vs Non-BPJS)
    $pjk    = $r['png_jawab'] ?: '-';
    $isBpjs = in_array(trim((string)$r['kd_pj']), $bpjs_codes, true);
    if ($isBpjs) {
        if (!isset($rekap_pj_bpjs[$pjk])) {
            $rekap_pj_bpjs[$pjk] = ['baru' => 0, 'lama' => 0, 'total' => 0];
        }
        $rekap_pj_bpjs[$pjk]['total']++;
        if ($sd === 'Baru') {
            $rekap_pj_bpjs[$pjk]['baru']++;
            $bpjs_baru++;
        } else {
            $rekap_pj_bpjs[$pjk]['lama']++;
            $bpjs_lama++;
        }
    } else {
        if (!isset($rekap_pj_non[$pjk])) {
            $rekap_pj_non[$pjk] = ['baru' => 0, 'lama' => 0, 'total' => 0];
        }
        $rekap_pj_non[$pjk]['total']++;
        if ($sd === 'Baru') {
            $rekap_pj_non[$pjk]['baru']++;
            $non_baru++;
        } else {
            $rekap_pj_non[$pjk]['lama']++;
            $non_lama++;
        }
    }

    // Trend Harian
    $tgl_k = $r['tgl_registrasi'];
    if (!isset($tren_harian[$tgl_k])) {
        $tren_harian[$tgl_k] = ['baru' => 0, 'lama' => 0, 'total' => 0];
    }
    $tren_harian[$tgl_k]['total']++;
    if ($sd === 'Baru') $tren_harian[$tgl_k]['baru']++; else $tren_harian[$tgl_k]['lama']++;
}

// Batch lookup nama & jenis kelamin pasien
$map_pasien = [];
if (!empty($rm_set)) {
    $rm_list = array_keys($rm_set);
    foreach (array_chunk($rm_list, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st_p = $pdo->prepare("SELECT no_rkm_medis, nm_pasien, jk FROM pasien WHERE no_rkm_medis IN ($ph)");
        $st_p->execute($chunk);
        while ($rp = $st_p->fetch(PDO::FETCH_ASSOC)) {
            $map_pasien[$rp['no_rkm_medis']] = $rp;
        }
    }
}

// Pastikan dokter non-aktif yang muncul di data tetap punya nama
$missing_dok = [];
foreach ($rows as $r) {
    if (!isset($map_dokter[$r['kd_dokter']]) && $r['kd_dokter'] !== '') {
        $missing_dok[$r['kd_dokter']] = true;
    }
}
if (!empty($missing_dok)) {
    $dk_list = array_keys($missing_dok);
    $ph = implode(',', array_fill(0, count($dk_list), '?'));
    $st_d = $pdo->prepare("SELECT kd_dokter, nm_dokter FROM dokter WHERE kd_dokter IN ($ph)");
    $st_d->execute($dk_list);
    while ($rd = $st_d->fetch(PDO::FETCH_ASSOC)) {
        $map_dokter[$rd['kd_dokter']] = $rd['nm_dokter'];
    }
    foreach ($rows as &$r) {
        $r['nm_dokter'] = $map_dokter[$r['kd_dokter']] ?? $r['kd_dokter'];
    }
    unset($r);
}

uasort($rekap_poli, function ($a, $b) { return $b['total'] <=> $a['total']; });
uasort($rekap_pj_bpjs, function ($a, $b) { return $b['total'] <=> $a['total']; });
uasort($rekap_pj_non, function ($a, $b) { return $b['total'] <=> $a['total']; });
ksort($tren_harian);

$pct_baru = $total_kunjungan > 0 ? round(($total_baru / $total_kunjungan) * 100, 1) : 0;
$pct_lama = $total_kunjungan > 0 ? round(($total_lama / $total_kunjungan) * 100, 1) : 0;

// 4. EXPORT EXCEL
if ($isExport) {
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=Kunjungan_Pasien_Rajal_" . $tgl1 . "_sd_" . $tgl2 . ".xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    ?>
    <html>
    <head><meta charset="UTF-8"></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h3>
        <h4>LAPORAN KUNJUNGAN PASIEN RAWAT JALAN (PASIEN BARU &amp; LAMA)</h4>
        <p>Periode: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?> | Total: <?= $total_kunjungan ?> | Pasien Baru: <?= $total_baru ?> (<?= $pct_baru ?>%) | Pasien Lama: <?= $total_lama ?> (<?= $pct_lama ?>%)</p>

        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th>No</th>
                    <th>Tgl Registrasi</th>
                    <th>Jam</th>
                    <th>No. Rawat</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>JK</th>
                    <th>Umur</th>
                    <th>Status Pasien</th>
                    <th>Poliklinik</th>
                    <th>Dokter</th>
                    <th>Jenis Bayar</th>
                    <th>Status Periksa</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($rows as $r):
                    $ps = $map_pasien[$r['no_rkm_medis']] ?? ['nm_pasien' => '-', 'jk' => '-'];
                    $umur = trim(($r['umurdaftar'] ?? '') . ' ' . ($r['sttsumur'] ?? ''));
                ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td><?= htmlspecialchars($r['tgl_registrasi']) ?></td>
                    <td><?= htmlspecialchars($r['jam_reg']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                    <td><?= htmlspecialchars($ps['nm_pasien']) ?></td>
                    <td><?= htmlspecialchars($ps['jk']) ?></td>
                    <td><?= htmlspecialchars($umur ?: '-') ?></td>
                    <td><?= htmlspecialchars($r['stts_daftar_norm']) ?></td>
                    <td><?= htmlspecialchars($r['nm_poli']) ?></td>
                    <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                    <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                    <td><?= htmlspecialchars($r['stts']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <br>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th colspan="5">REKAPITULASI PER POLIKLINIK</th>
                </tr>
                <tr style="background:#e8f5e9;">
                    <th>No</th>
                    <th>Poliklinik</th>
                    <th>Pasien Baru</th>
                    <th>Pasien Lama</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <?php $np = 1; foreach ($rekap_poli as $nm => $v): ?>
                <tr>
                    <td><?= $np++ ?></td>
                    <td><?= htmlspecialchars($nm) ?></td>
                    <td><?= $v['baru'] ?></td>
                    <td><?= $v['lama'] ?></td>
                    <td><b><?= $v['total'] ?></b></td>
                </tr>
                <?php endforeach; ?>
                <tr style="background:#fff3e0; font-weight:bold;">
                    <td colspan="2">TOTAL KESELURUHAN</td>
                    <td><?= $total_baru ?></td>
                    <td><?= $total_lama ?></td>
                    <td><?= $total_kunjungan ?></td>
                </tr>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

$chart_labels = [];
$chart_baru   = [];
$chart_lama   = [];
$chart_total  = [];
foreach ($tren_harian as $tk => $tv) {
    $chart_labels[] = date('d/m', strtotime($tk));
    $chart_baru[]   = $tv['baru'];
    $chart_lama[]   = $tv['lama'];
    $chart_total[]  = $tv['total'];
}

$export_query = http_build_query([
    'action'      => 'export',
    'tgl1'        => $tgl1,
    'tgl2'        => $tgl2,
    'stts_daftar' => $stts_daftar,
    'kd_poli'     => $kd_poli,
    'kd_dokter'   => $kd_dokter,
    'kd_pj'       => $kd_pj,
    'status'      => $status,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kunjungan Pasien Rajal - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f7f5; font-size: 0.8rem; padding-bottom: 50px; }
        .header-title {
            background: linear-gradient(125deg, #0b512b 0%, #0f6e3a 60%, #15803d 100%);
            color: #fff; padding: 16px 20px; border-radius: 10px 10px 0 0;
            border-bottom: 4px solid #f58220;
        }
        .filter-card { background: #fff; border: 1px solid #d4e4da; border-radius: 0 0 10px 10px; padding: 14px 18px; margin-bottom: 16px; }
        .kpi-card {
            background: #fff; border: 1px solid #dce5df; border-radius: 10px; padding: 14px 16px;
            border-left: 5px solid #0f6e3a; height: 100%; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .kpi-card.kpi-baru { border-left-color: #f58220; }
        .kpi-card.kpi-lama { border-left-color: #15803d; }
        .kpi-card.kpi-batal { border-left-color: #dc2626; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.4px; }
        .kpi-val { font-size: 1.65rem; font-weight: 800; line-height: 1.2; margin: 2px 0; color: #0f6e3a; }
        .kpi-baru .kpi-val { color: #d96b0b; }
        .kpi-lama .kpi-val { color: #15803d; }
        .kpi-batal .kpi-val { color: #dc2626; }
        .kpi-sub { font-size: 0.72rem; color: #64748b; }
        .panel-box {
            background: #fff; border: 1px solid #dce5df; border-top: 3.5px solid #0f6e3a;
            border-radius: 10px; padding: 14px 16px; height: 100%; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .panel-box.panel-oranye { border-top-color: #f58220; }
        .panel-title { font-size: 0.85rem; font-weight: 800; color: #0f6e3a; text-transform: uppercase; margin-bottom: 10px; }
        .panel-oranye .panel-title { color: #c25906; }
        .table thead th { background-color: #0f6e3a; color: #fff; vertical-align: middle; font-size: 0.74rem; white-space: nowrap; }
        .btn-kh-hijau { background-color: #0f6e3a; color: #fff; border: none; font-weight: 600; }
        .btn-kh-hijau:hover { background-color: #0b512b; color: #fff; }
        .btn-kh-oranye { background-color: #f58220; color: #fff; border: none; font-weight: 600; }
        .btn-kh-oranye:hover { background-color: #d96b0b; color: #fff; }
        .badge-baru { background: #fff3e0; color: #c25906; border: 1px solid #f5cba7; font-weight: 700; padding: 3px 8px; border-radius: 12px; }
        .badge-lama { background: #e8f5e9; color: #0f6e3a; border: 1px solid #b7e1cd; font-weight: 700; padding: 3px 8px; border-radius: 12px; }
        .rekap-scroll { max-height: 360px; overflow-y: auto; }
        .chart-wrap { position: relative; height: 320px; width: 100%; }
    </style>
</head>
<body>
<?= rme_back_to_dashboard_bar() ?>

<div class="container-fluid px-3 px-md-4 mt-2">
    <div class="header-title d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-people-fill me-2"></i>Kunjungan Pasien Rawat Jalan (Baru &amp; Lama)</h5>
            <small class="opacity-75"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Front Office</small>
        </div>
        <div class="text-end">
            <span class="badge bg-light text-success fs-6 px-3 py-2">
                Periode: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?>
            </span>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dari Tanggal</label>
                <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Sampai Tanggal</label>
                <input type="date" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Status Pasien</label>
                <select name="stts_daftar" class="form-select form-select-sm">
                    <option value="semua" <?= $stts_daftar === 'semua' ? 'selected' : '' ?>>- Semua (Baru &amp; Lama) -</option>
                    <option value="Baru" <?= $stts_daftar === 'Baru' ? 'selected' : '' ?>>Pasien Baru</option>
                    <option value="Lama" <?= $stts_daftar === 'Lama' ? 'selected' : '' ?>>Pasien Lama</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Poliklinik</label>
                <select name="kd_poli" class="form-select form-select-sm">
                    <option value="semua">- Semua Poliklinik -</option>
                    <?php foreach ($map_poli as $kp => $np): ?>
                        <option value="<?= htmlspecialchars($kp) ?>" <?= $kd_poli === $kp ? 'selected' : '' ?>><?= htmlspecialchars($np) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dokter</label>
                <select name="kd_dokter" class="form-select form-select-sm">
                    <option value="semua">- Semua Dokter -</option>
                    <?php foreach ($map_dokter as $kd => $nd): ?>
                        <option value="<?= htmlspecialchars($kd) ?>" <?= $kd_dokter === $kd ? 'selected' : '' ?>><?= htmlspecialchars($nd) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Jenis Bayar</label>
                <select name="kd_pj" class="form-select form-select-sm">
                    <option value="semua">- Semua Jenis Bayar -</option>
                    <option value="BPJS_ALL" <?= $kd_pj === 'BPJS_ALL' ? 'selected' : '' ?>>Semua BPJS (Gabungan)</option>
                    <?php foreach ($map_pj as $kj => $nj): ?>
                        <option value="<?= htmlspecialchars($kj) ?>" <?= $kd_pj === $kj ? 'selected' : '' ?>><?= htmlspecialchars($nj) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Status Registrasi</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="non_batal" <?= $status === 'non_batal' ? 'selected' : '' ?>>Tanpa Batal (Aktif)</option>
                    <option value="semua" <?= $status === 'semua' ? 'selected' : '' ?>>Semua (Termasuk Batal)</option>
                    <option value="batal" <?= $status === 'batal' ? 'selected' : '' ?>>Hanya Batal</option>
                </select>
            </div>
            <div class="col-12 col-md-10 d-flex gap-2 justify-content-md-end mt-2 mt-md-0">
                <button type="submit" class="btn btn-sm btn-kh-hijau px-3"><i class="bi bi-funnel-fill me-1"></i>Tampilkan</button>
                <a href="?<?= htmlspecialchars($export_query) ?>" class="btn btn-sm btn-kh-oranye px-3"><i class="bi bi-file-earmark-excel-fill me-1"></i>Export Excel</a>
                <a href="kunjungan_rajal.php" class="btn btn-sm btn-outline-secondary px-3">Reset</a>
            </div>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="kpi-label"><i class="bi bi-people me-1"></i>Total Kunjungan Rajal</div>
                <div class="kpi-val"><?= number_format($total_kunjungan, 0, ',', '.') ?></div>
                <div class="kpi-sub">Pasien Rawat Jalan sesuai filter</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-baru">
                <div class="kpi-label"><i class="bi bi-person-plus-fill me-1"></i>Pasien Baru</div>
                <div class="kpi-val"><?= number_format($total_baru, 0, ',', '.') ?></div>
                <div class="kpi-sub"><strong><?= number_format($pct_baru, 1, ',', '.') ?>%</strong> dari total kunjungan</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-lama">
                <div class="kpi-label"><i class="bi bi-person-check-fill me-1"></i>Pasien Lama</div>
                <div class="kpi-val"><?= number_format($total_lama, 0, ',', '.') ?></div>
                <div class="kpi-sub"><strong><?= number_format($pct_lama, 1, ',', '.') ?>%</strong> dari total kunjungan</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-batal">
                <div class="kpi-label"><i class="bi bi-x-circle-fill me-1"></i>Registrasi Batal</div>
                <div class="kpi-val"><?= number_format($total_batal_periode, 0, ',', '.') ?></div>
                <div class="kpi-sub">Total batal pada periode &amp; unit terpilih</div>
            </div>
        </div>
    </div>

    <!-- REKAP POLIKLINIK & JENIS BAYAR -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-6">
            <div class="panel-box">
                <div class="panel-title"><i class="bi bi-building me-1"></i>Rekapitulasi Per Poliklinik (Baru &amp; Lama)</div>
                <div class="rekap-scroll">
                    <table class="table table-sm table-bordered table-hover mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" width="40">No</th>
                                <th>Poliklinik</th>
                                <th class="text-center" width="85">Pasien Baru</th>
                                <th class="text-center" width="85">Pasien Lama</th>
                                <th class="text-center" width="80">Total</th>
                                <th class="text-center" width="70">% Baru</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no_p = 1; foreach ($rekap_poli as $nm_p => $vp):
                                $pb = $vp['total'] > 0 ? round(($vp['baru'] / $vp['total']) * 100, 1) : 0;
                            ?>
                            <tr>
                                <td class="text-center"><?= $no_p++ ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($nm_p) ?></td>
                                <td class="text-center fw-bold" style="color:#c25906;"><?= number_format($vp['baru'], 0, ',', '.') ?></td>
                                <td class="text-center fw-bold text-success"><?= number_format($vp['lama'], 0, ',', '.') ?></td>
                                <td class="text-center fw-bold"><?= number_format($vp['total'], 0, ',', '.') ?></td>
                                <td class="text-center text-muted"><?= number_format($pb, 1, ',', '.') ?>%</td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rekap_poli)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-3">Tidak ada data</td></tr>
                            <?php else: ?>
                            <tr class="table-success fw-bold">
                                <td colspan="2" class="text-end">TOTAL KESELURUHAN</td>
                                <td class="text-center" style="color:#c25906;"><?= number_format($total_baru, 0, ',', '.') ?></td>
                                <td class="text-center text-success"><?= number_format($total_lama, 0, ',', '.') ?></td>
                                <td class="text-center"><?= number_format($total_kunjungan, 0, ',', '.') ?></td>
                                <td class="text-center"><?= number_format($pct_baru, 1, ',', '.') ?>%</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="panel-box panel-oranye">
                <div class="panel-title"><i class="bi bi-wallet2 me-1"></i>Rekapitulasi Per Jenis Bayar (Baru &amp; Lama)</div>
                <div class="rekap-scroll">
                    <table class="table table-sm table-bordered table-hover mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" width="40">No</th>
                                <th>Jenis Bayar</th>
                                <th class="text-center" width="85">Pasien Baru</th>
                                <th class="text-center" width="85">Pasien Lama</th>
                                <th class="text-center" width="80">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no_j = 1; ?>
                            <?php if (!empty($rekap_pj_bpjs)): ?>
                                <?php foreach ($rekap_pj_bpjs as $nm_j => $vj): ?>
                                <tr>
                                    <td class="text-center"><?= $no_j++ ?></td>
                                    <td class="fw-semibold"><?= htmlspecialchars($nm_j) ?></td>
                                    <td class="text-center fw-bold" style="color:#c25906;"><?= number_format($vj['baru'], 0, ',', '.') ?></td>
                                    <td class="text-center fw-bold text-success"><?= number_format($vj['lama'], 0, ',', '.') ?></td>
                                    <td class="text-center fw-bold"><?= number_format($vj['total'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <tr class="table-success fw-bold">
                                    <td colspan="2" class="text-end">TOTAL BPJS (GABUNGAN)</td>
                                    <td class="text-center"><?= number_format($bpjs_baru, 0, ',', '.') ?></td>
                                    <td class="text-center"><?= number_format($bpjs_lama, 0, ',', '.') ?></td>
                                    <td class="text-center"><?= number_format($bpjs_baru + $bpjs_lama, 0, ',', '.') ?></td>
                                </tr>
                            <?php endif; ?>

                            <?php if (!empty($rekap_pj_non)): ?>
                                <?php foreach ($rekap_pj_non as $nm_j => $vj): ?>
                                <tr>
                                    <td class="text-center"><?= $no_j++ ?></td>
                                    <td class="fw-semibold"><?= htmlspecialchars($nm_j) ?></td>
                                    <td class="text-center fw-bold" style="color:#c25906;"><?= number_format($vj['baru'], 0, ',', '.') ?></td>
                                    <td class="text-center fw-bold text-success"><?= number_format($vj['lama'], 0, ',', '.') ?></td>
                                    <td class="text-center fw-bold"><?= number_format($vj['total'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (!empty($rekap_pj_bpjs)): ?>
                                <tr class="table-light fw-bold">
                                    <td colspan="2" class="text-end">TOTAL NON-BPJS</td>
                                    <td class="text-center"><?= number_format($non_baru, 0, ',', '.') ?></td>
                                    <td class="text-center"><?= number_format($non_lama, 0, ',', '.') ?></td>
                                    <td class="text-center"><?= number_format($non_baru + $non_lama, 0, ',', '.') ?></td>
                                </tr>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (empty($rekap_pj_bpjs) && empty($rekap_pj_non)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-3">Tidak ada data</td></tr>
                            <?php else: ?>
                                <tr style="background:#fff3e0;" class="fw-bold">
                                    <td colspan="2" class="text-end" style="color:#c25906;">TOTAL KESELURUHAN</td>
                                    <td class="text-center" style="color:#c25906;"><?= number_format($total_baru, 0, ',', '.') ?></td>
                                    <td class="text-center text-success"><?= number_format($total_lama, 0, ',', '.') ?></td>
                                    <td class="text-center" style="color:#c25906;"><?= number_format($total_kunjungan, 0, ',', '.') ?></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- GRAFIK TREND HARIAN -->
    <div class="panel-box mb-3">
        <div class="panel-title"><i class="bi bi-bar-chart-line-fill me-1" style="color:#f58220;"></i>Grafik Kunjungan Harian Rawat Jalan (Pasien Baru vs Pasien Lama)</div>
        <div class="chart-wrap">
            <canvas id="chartKunjunganRajal"></canvas>
        </div>
    </div>

    <!-- TABEL DETAIL PASIEN -->
    <div class="panel-box panel-oranye">
        <div class="panel-title"><i class="bi bi-table me-1"></i>Daftar Detail Kunjungan Pasien Rawat Jalan (<?= number_format($total_kunjungan, 0, ',', '.') ?> Pasien)</div>
        <div class="table-responsive">
            <table id="rajalTable" class="table table-sm table-bordered table-striped table-hover w-100">
                <thead>
                    <tr>
                        <th class="text-center">No</th>
                        <th>Tanggal &amp; Jam</th>
                        <th>No. Rawat</th>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th class="text-center">JK</th>
                        <th class="text-center">Umur</th>
                        <th class="text-center">Status Pasien</th>
                        <th>Poliklinik</th>
                        <th>Dokter</th>
                        <th>Jenis Bayar</th>
                        <th class="text-center">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $no = 1; foreach ($rows as $r):
                        $ps = $map_pasien[$r['no_rkm_medis']] ?? ['nm_pasien' => '-', 'jk' => '-'];
                        $umur = trim(($r['umurdaftar'] ?? '') . ' ' . ($r['sttsumur'] ?? ''));
                        $isBaru = ($r['stts_daftar_norm'] === 'Baru');
                    ?>
                    <tr>
                        <td class="text-center"><?= $no++ ?></td>
                        <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tgl_registrasi'])) ?> <small class="text-muted"><?= substr($r['jam_reg'], 0, 5) ?></small></td>
                        <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                        <td class="font-monospace fw-bold text-success"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($ps['nm_pasien']) ?></td>
                        <td class="text-center"><?= htmlspecialchars($ps['jk']) ?></td>
                        <td class="text-center text-nowrap"><?= htmlspecialchars($umur ?: '-') ?></td>
                        <td class="text-center">
                            <span class="<?= $isBaru ? 'badge-baru' : 'badge-lama' ?>"><?= $isBaru ? 'Pasien Baru' : 'Pasien Lama' ?></span>
                        </td>
                        <td><?= htmlspecialchars($r['nm_poli']) ?></td>
                        <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                        <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                        <td class="text-center">
                            <span class="badge <?= $r['stts'] === 'Batal' ? 'bg-danger' : ($r['stts'] === 'Sudah' ? 'bg-success' : 'bg-secondary') ?>">
                                <?= htmlspecialchars($r['stts']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>
<script>
$(document).ready(function() {
    $('#rajalTable').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ pasien',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data kunjungan rawat jalan pada filter ini',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    var canvas = document.getElementById('chartKunjunganRajal');
    if (canvas && typeof Chart !== 'undefined') {
        var labels = <?= json_encode($chart_labels) ?>;
        var baru   = <?= json_encode($chart_baru) ?>;
        var lama   = <?= json_encode($chart_lama) ?>;
        var total  = <?= json_encode($chart_total) ?>;

        new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: 'Pasien Baru',
                        data: baru,
                        backgroundColor: 'rgba(245, 130, 32, 0.88)',
                        borderColor: '#d96b0b',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'end',
                            align: 'top',
                            offset: 1,
                            color: '#c25906',
                            font: { weight: 'bold', size: 9.5 },
                            formatter: function(v) { return Number(v).toLocaleString('id-ID'); }
                        }
                    },
                    {
                        label: 'Pasien Lama',
                        data: lama,
                        backgroundColor: 'rgba(22, 163, 74, 0.85)',
                        borderColor: '#0f6e3a',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 9.5 },
                            formatter: function(v) { return Number(v).toLocaleString('id-ID'); }
                        }
                    },
                    {
                        label: 'Total Kunjungan',
                        data: total,
                        type: 'line',
                        borderColor: '#0b512b',
                        borderWidth: 2.4,
                        tension: 0.3,
                        fill: false,
                        pointRadius: 3.5,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#0b512b',
                        pointBorderWidth: 2,
                        order: 1,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'end',
                            align: 'top',
                            offset: 6,
                            clamp: true,
                            backgroundColor: '#ecfdf5',
                            borderColor: '#0f6e3a',
                            borderWidth: 1,
                            borderRadius: 4,
                            padding: { top: 1, bottom: 1, left: 4, right: 4 },
                            color: '#0b512b',
                            font: { weight: 'bold', size: 9.5 },
                            formatter: function(v) { return Number(v).toLocaleString('id-ID'); }
                        }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'top', labels: { boxWidth: 13, font: { size: 11, weight: 'bold' } } },
                    tooltip: { mode: 'index', intersect: false }
                },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grace: '20%', ticks: { precision: 0 } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }
});
</script>
</body>
</html>
