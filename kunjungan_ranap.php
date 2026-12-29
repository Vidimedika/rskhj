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
$tgl1         = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-d');
$tgl2         = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}
$stts_daftar  = trim($_GET['stts_daftar'] ?? 'semua');
if (!in_array($stts_daftar, ['semua', 'Baru', 'Lama'], true)) {
    $stts_daftar = 'semua';
}
$kd_bangsal   = trim($_GET['kd_bangsal'] ?? 'semua');
$kd_dokter    = trim($_GET['kd_dokter'] ?? 'semua');
$kd_pj        = trim($_GET['kd_pj'] ?? 'semua');
$status_rawat = trim($_GET['status_rawat'] ?? 'semua');
if (!in_array($status_rawat, ['semua', 'dirawat', 'pulang'], true)) {
    $status_rawat = 'semua';
}
$isExport     = (($_GET['action'] ?? '') === 'export');

$bpjs_codes = ['143', '208', '380', '489', '494', '495', '496', 'BPJ'];

$map_bangsal_sql = [
    'lt3'     => "(k.kd_kamar LIKE '%ANGGREK%' OR k.kd_kamar LIKE '%BOUGENVIL%' OR k.kd_kamar LIKE '%MAWAR%' OR k.kd_kamar LIKE '%JASMIN%')",
    'lt3_vip' => "(k.kd_kamar LIKE '%LILY%' OR k.kd_kamar LIKE '%MAGNO%')",
    'lt2'     => "(k.kd_kamar LIKE '%SAKURA%' OR k.kd_kamar LIKE '%212%' OR k.kd_kamar LIKE '%213%' OR k.kd_kamar LIKE '%214%' OR k.kd_kamar LIKE '%EDELWEIS%' OR k.kd_kamar LIKE '%TULIP%')",
    'icu'     => "(k.kd_kamar LIKE '%ICU%' OR k.kd_kamar LIKE '%NICU%' OR k.kd_kamar LIKE '%PICU%' OR k.kd_bangsal IN ('ICU', 'NICU', 'PICU'))",
    'perina'  => "(k.kd_kamar LIKE '%PERINA%' OR k.kd_bangsal = 'SAL')",
];

// 2. MASTER LOOKUP DROPDOWN
$map_dokter = [];
$map_pj     = [];
foreach ($pdo->query("SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC") as $r) {
    $map_dokter[$r['kd_dokter']] = $r['nm_dokter'];
}
foreach ($pdo->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC") as $r) {
    $map_pj[$r['kd_pj']] = $r['png_jawab'];
}

// 3. QUERY UTAMA KUNJUNGAN RANAP (INDEXED BY kamar_inap.tgl_masuk)
$where  = [
    "r.status_lanjut = 'Ranap'",
    "r.stts <> 'Batal'",
    "ki.tgl_masuk BETWEEN :tgl1 AND :tgl2",
];
$params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];

if ($kd_bangsal !== 'semua' && isset($map_bangsal_sql[$kd_bangsal])) {
    $where[] = $map_bangsal_sql[$kd_bangsal];
}
if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
    $where[]             = "EXISTS (SELECT 1 FROM dpjp_ranap dr WHERE dr.no_rawat = r.no_rawat AND dr.kd_dokter = :kd_dokter)";
    $params['kd_dokter'] = $kd_dokter;
}
if ($kd_pj === 'BPJS_ALL') {
    $where[] = "r.kd_pj IN ('143','208','380','489','494','495','496','BPJ')";
} elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
    $where[]         = "r.kd_pj = :kd_pj";
    $params['kd_pj'] = $kd_pj;
}

$sql = "SELECT STRAIGHT_JOIN
            r.no_rawat,
            r.no_rkm_medis,
            r.stts_daftar,
            r.umurdaftar,
            r.sttsumur,
            r.kd_pj,
            p.nm_pasien,
            p.jk,
            pj.png_jawab,
            MIN(ki.tgl_masuk) AS tgl_masuk,
            SUBSTRING_INDEX(GROUP_CONCAT(ki.jam_masuk ORDER BY ki.tgl_masuk ASC, ki.jam_masuk ASC SEPARATOR '||'), '||', 1) AS jam_masuk,
            SUBSTRING_INDEX(GROUP_CONCAT(ki.tgl_keluar ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS tgl_keluar,
            SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(NULLIF(TRIM(ki.stts_pulang), ''), '-') ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS stts_pulang,
            SUBSTRING_INDEX(GROUP_CONCAT(k.kd_kamar ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS kd_kamar,
            SUBSTRING_INDEX(GROUP_CONCAT(b.nm_bangsal ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS nm_bangsal,
            SUBSTRING_INDEX(GROUP_CONCAT(k.kelas ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS kelas
        FROM kamar_inap ki
        INNER JOIN reg_periksa r ON ki.no_rawat = r.no_rawat
        INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
        INNER JOIN penjab pj ON r.kd_pj = pj.kd_pj
        INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
        INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
        WHERE " . implode(" AND ", $where) . "
        GROUP BY r.no_rawat
        ORDER BY MIN(ki.tgl_masuk) ASC, jam_masuk ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$raw_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$rows            = [];
$nr_list         = [];
$total_kunjungan = 0;
$total_baru      = 0;
$total_lama      = 0;
$total_dirawat   = 0;
$total_pulang    = 0;
$rekap_bangsal   = [];
$rekap_pj_bpjs   = [];
$rekap_pj_non    = [];
$bpjs_baru       = 0;
$bpjs_lama       = 0;
$non_baru        = 0;
$non_lama        = 0;
$tren_harian     = [];

foreach ($raw_rows as $r) {
    $sd = (strcasecmp(trim((string)$r['stts_daftar']), 'Baru') === 0) ? 'Baru' : 'Lama';
    if ($stts_daftar !== 'semua' && $sd !== $stts_daftar) {
        continue;
    }

    $is_pulang = (!empty($r['tgl_keluar']) && $r['tgl_keluar'] !== '0000-00-00');
    if ($status_rawat === 'dirawat' && $is_pulang) {
        continue;
    }
    if ($status_rawat === 'pulang' && !$is_pulang) {
        continue;
    }

    $r['stts_daftar_norm'] = $sd;
    $r['is_pulang']        = $is_pulang;
    $rows[]                = $r;
    $nr_list[]             = $r['no_rawat'];

    $total_kunjungan++;
    if ($sd === 'Baru') $total_baru++; else $total_lama++;
    if ($is_pulang) $total_pulang++; else $total_dirawat++;

    // Rekap Bangsal
    $bk = trim((string)($r['nm_bangsal'] ?? '')) ?: '-';
    if (!isset($rekap_bangsal[$bk])) {
        $rekap_bangsal[$bk] = ['baru' => 0, 'lama' => 0, 'total' => 0];
    }
    $rekap_bangsal[$bk]['total']++;
    if ($sd === 'Baru') $rekap_bangsal[$bk]['baru']++; else $rekap_bangsal[$bk]['lama']++;

    // Rekap Jenis Bayar (BPJS vs Non-BPJS)
    $pjk    = trim((string)($r['png_jawab'] ?? '')) ?: '-';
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
    $tgl_k = $r['tgl_masuk'];
    if (!isset($tren_harian[$tgl_k])) {
        $tren_harian[$tgl_k] = ['baru' => 0, 'lama' => 0, 'total' => 0];
    }
    $tren_harian[$tgl_k]['total']++;
    if ($sd === 'Baru') $tren_harian[$tgl_k]['baru']++; else $tren_harian[$tgl_k]['lama']++;
}

// Batch lookup DPJP Ranap
$map_dpjp = [];
if (!empty($nr_list)) {
    foreach (array_chunk($nr_list, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st_dp = $pdo->prepare("SELECT dr.no_rawat, GROUP_CONCAT(DISTINCT d.nm_dokter ORDER BY d.nm_dokter SEPARATOR ' | ') AS dpjp
                                FROM dpjp_ranap dr
                                INNER JOIN dokter d ON dr.kd_dokter = d.kd_dokter
                                WHERE dr.no_rawat IN ($ph)
                                GROUP BY dr.no_rawat");
        $st_dp->execute($chunk);
        while ($rd = $st_dp->fetch(PDO::FETCH_ASSOC)) {
            $map_dpjp[$rd['no_rawat']] = $rd['dpjp'];
        }
    }
}

uasort($rekap_bangsal, function ($a, $b) { return $b['total'] <=> $a['total']; });
uasort($rekap_pj_bpjs, function ($a, $b) { return $b['total'] <=> $a['total']; });
uasort($rekap_pj_non, function ($a, $b) { return $b['total'] <=> $a['total']; });
ksort($tren_harian);

$pct_baru = $total_kunjungan > 0 ? round(($total_baru / $total_kunjungan) * 100, 1) : 0;
$pct_lama = $total_kunjungan > 0 ? round(($total_lama / $total_kunjungan) * 100, 1) : 0;

// 4. EXPORT EXCEL
if ($isExport) {
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=Kunjungan_Pasien_Ranap_" . $tgl1 . "_sd_" . $tgl2 . ".xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    ?>
    <html>
    <head><meta charset="UTF-8"></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h3>
        <h4>LAPORAN KUNJUNGAN PASIEN RAWAT INAP (PASIEN BARU &amp; LAMA)</h4>
        <p>Periode Masuk: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?> | Total: <?= $total_kunjungan ?> | Pasien Baru: <?= $total_baru ?> (<?= $pct_baru ?>%) | Pasien Lama: <?= $total_lama ?> (<?= $pct_lama ?>%) | Masih Dirawat: <?= $total_dirawat ?> | Sudah Pulang: <?= $total_pulang ?></p>

        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th>No</th>
                    <th>Tgl Masuk</th>
                    <th>Tgl Pulang</th>
                    <th>No. Rawat</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>JK</th>
                    <th>Umur</th>
                    <th>Status Pasien</th>
                    <th>Kamar / Bangsal</th>
                    <th>Kelas</th>
                    <th>DPJP Utama</th>
                    <th>Jenis Bayar</th>
                    <th>Status Pulang</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($rows as $r):
                    $umur = trim(($r['umurdaftar'] ?? '') . ' ' . ($r['sttsumur'] ?? ''));
                    $dpjp = $map_dpjp[$r['no_rawat']] ?? '-';
                ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td><?= htmlspecialchars($r['tgl_masuk']) ?></td>
                    <td><?= $r['is_pulang'] ? htmlspecialchars($r['tgl_keluar']) : 'Masih Dirawat' ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                    <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                    <td><?= htmlspecialchars($r['jk']) ?></td>
                    <td><?= htmlspecialchars($umur ?: '-') ?></td>
                    <td><?= htmlspecialchars($r['stts_daftar_norm']) ?></td>
                    <td><?= htmlspecialchars($r['kd_kamar'] . ' - ' . $r['nm_bangsal']) ?></td>
                    <td><?= htmlspecialchars($r['kelas']) ?></td>
                    <td><?= htmlspecialchars($dpjp) ?></td>
                    <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                    <td><?= htmlspecialchars($r['stts_pulang']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <br>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th colspan="5">REKAPITULASI PER BANGSAL / RUANG</th>
                </tr>
                <tr style="background:#e8f5e9;">
                    <th>No</th>
                    <th>Bangsal / Ruang</th>
                    <th>Pasien Baru</th>
                    <th>Pasien Lama</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <?php $nb = 1; foreach ($rekap_bangsal as $nm => $v): ?>
                <tr>
                    <td><?= $nb++ ?></td>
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
    'action'       => 'export',
    'tgl1'         => $tgl1,
    'tgl2'         => $tgl2,
    'stts_daftar'  => $stts_daftar,
    'kd_bangsal'   => $kd_bangsal,
    'kd_dokter'    => $kd_dokter,
    'kd_pj'        => $kd_pj,
    'status_rawat' => $status_rawat,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kunjungan Pasien Ranap - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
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
        .kpi-card.kpi-rawat { border-left-color: #0284c7; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.4px; }
        .kpi-val { font-size: 1.65rem; font-weight: 800; line-height: 1.2; margin: 2px 0; color: #0f6e3a; }
        .kpi-baru .kpi-val { color: #d96b0b; }
        .kpi-lama .kpi-val { color: #15803d; }
        .kpi-rawat .kpi-val { color: #0369a1; }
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
            <h5 class="mb-0 fw-bold"><i class="bi bi-hospital-fill me-2"></i>Kunjungan Pasien Rawat Inap (Baru &amp; Lama)</h5>
            <small class="opacity-75"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Front Office</small>
        </div>
        <div class="text-end">
            <span class="badge bg-light text-success fs-6 px-3 py-2">
                Periode Masuk: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?>
            </span>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Tgl Masuk Dari</label>
                <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Tgl Masuk Sampai</label>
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
                <label class="form-label fw-bold text-success mb-1 small">Unit / Lantai</label>
                <select name="kd_bangsal" class="form-select form-select-sm">
                    <option value="semua">- Semua Lantai / Unit -</option>
                    <option value="lt3" <?= $kd_bangsal === 'lt3' ? 'selected' : '' ?>>1. Lantai 3</option>
                    <option value="lt3_vip" <?= $kd_bangsal === 'lt3_vip' ? 'selected' : '' ?>>2. Lantai 3 VIP</option>
                    <option value="lt2" <?= $kd_bangsal === 'lt2' ? 'selected' : '' ?>>3. Lantai 2</option>
                    <option value="icu" <?= $kd_bangsal === 'icu' ? 'selected' : '' ?>>4. ICU (ICU/NICU/PICU)</option>
                    <option value="perina" <?= $kd_bangsal === 'perina' ? 'selected' : '' ?>>5. Perina</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dokter DPJP</label>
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
                <label class="form-label fw-bold text-success mb-1 small">Status Rawat</label>
                <select name="status_rawat" class="form-select form-select-sm">
                    <option value="semua" <?= $status_rawat === 'semua' ? 'selected' : '' ?>>- Semua Status -</option>
                    <option value="dirawat" <?= $status_rawat === 'dirawat' ? 'selected' : '' ?>>Masih Dirawat</option>
                    <option value="pulang" <?= $status_rawat === 'pulang' ? 'selected' : '' ?>>Sudah Pulang</option>
                </select>
            </div>
            <div class="col-12 col-md-10 d-flex gap-2 justify-content-md-end mt-2 mt-md-0">
                <button type="submit" class="btn btn-sm btn-kh-hijau px-3"><i class="bi bi-funnel-fill me-1"></i>Tampilkan</button>
                <a href="?<?= htmlspecialchars($export_query) ?>" class="btn btn-sm btn-kh-oranye px-3"><i class="bi bi-file-earmark-excel-fill me-1"></i>Export Excel</a>
                <a href="kunjungan_ranap.php" class="btn btn-sm btn-outline-secondary px-3">Reset</a>
            </div>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="kpi-label"><i class="bi bi-hospital me-1"></i>Total Kunjungan Ranap</div>
                <div class="kpi-val"><?= number_format($total_kunjungan, 0, ',', '.') ?></div>
                <div class="kpi-sub">Pasien Rawat Inap sesuai filter</div>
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
            <div class="kpi-card kpi-rawat">
                <div class="kpi-label"><i class="bi bi-clipboard2-pulse me-1"></i>Status Perawatan</div>
                <div class="kpi-val"><?= number_format($total_dirawat, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">Dirawat</small></div>
                <div class="kpi-sub">Sudah Pulang: <strong><?= number_format($total_pulang, 0, ',', '.') ?></strong> pasien</div>
            </div>
        </div>
    </div>

    <!-- REKAP BANGSAL & JENIS BAYAR -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-6">
            <div class="panel-box">
                <div class="panel-title"><i class="bi bi-door-open me-1"></i>Rekapitulasi Per Bangsal / Ruang (Baru &amp; Lama)</div>
                <div class="rekap-scroll">
                    <table class="table table-sm table-bordered table-hover mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" width="40">No</th>
                                <th>Bangsal / Ruang</th>
                                <th class="text-center" width="85">Pasien Baru</th>
                                <th class="text-center" width="85">Pasien Lama</th>
                                <th class="text-center" width="80">Total</th>
                                <th class="text-center" width="70">% Baru</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no_b = 1; foreach ($rekap_bangsal as $nm_b => $vb):
                                $pb = $vb['total'] > 0 ? round(($vb['baru'] / $vb['total']) * 100, 1) : 0;
                            ?>
                            <tr>
                                <td class="text-center"><?= $no_b++ ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($nm_b) ?></td>
                                <td class="text-center fw-bold" style="color:#c25906;"><?= number_format($vb['baru'], 0, ',', '.') ?></td>
                                <td class="text-center fw-bold text-success"><?= number_format($vb['lama'], 0, ',', '.') ?></td>
                                <td class="text-center fw-bold"><?= number_format($vb['total'], 0, ',', '.') ?></td>
                                <td class="text-center text-muted"><?= number_format($pb, 1, ',', '.') ?>%</td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rekap_bangsal)): ?>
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
        <div class="panel-title"><i class="bi bi-bar-chart-line-fill me-1" style="color:#f58220;"></i>Grafik Kunjungan Harian Rawat Inap (Pasien Baru vs Pasien Lama)</div>
        <div class="chart-wrap">
            <canvas id="chartKunjunganRanap"></canvas>
        </div>
    </div>

    <!-- TABEL DETAIL PASIEN -->
    <div class="panel-box panel-oranye">
        <div class="panel-title"><i class="bi bi-table me-1"></i>Daftar Detail Kunjungan Pasien Rawat Inap (<?= number_format($total_kunjungan, 0, ',', '.') ?> Pasien)</div>
        <div class="table-responsive">
            <table id="ranapTable" class="table table-sm table-bordered table-striped table-hover w-100">
                <thead>
                    <tr>
                        <th class="text-center">No</th>
                        <th>Tgl Masuk</th>
                        <th>Tgl Pulang</th>
                        <th>No. Rawat</th>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th class="text-center">JK</th>
                        <th class="text-center">Umur</th>
                        <th class="text-center">Status Pasien</th>
                        <th>Bangsal / Kamar</th>
                        <th class="text-center">Kelas</th>
                        <th>DPJP Utama</th>
                        <th>Jenis Bayar</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $no = 1; foreach ($rows as $r):
                        $umur   = trim(($r['umurdaftar'] ?? '') . ' ' . ($r['sttsumur'] ?? ''));
                        $dpjp   = $map_dpjp[$r['no_rawat']] ?? '-';
                        $isBaru = ($r['stts_daftar_norm'] === 'Baru');
                    ?>
                    <tr>
                        <td class="text-center"><?= $no++ ?></td>
                        <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tgl_masuk'])) ?> <small class="text-muted"><?= substr($r['jam_masuk'], 0, 5) ?></small></td>
                        <td class="text-nowrap">
                            <?php if ($r['is_pulang']): ?>
                                <?= date('d/m/Y', strtotime($r['tgl_keluar'])) ?>
                            <?php else: ?>
                                <span class="badge bg-info text-dark">Masih Dirawat</span>
                            <?php endif; ?>
                        </td>
                        <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                        <td class="font-monospace fw-bold text-success"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                        <td class="text-center"><?= htmlspecialchars($r['jk']) ?></td>
                        <td class="text-center text-nowrap"><?= htmlspecialchars($umur ?: '-') ?></td>
                        <td class="text-center">
                            <span class="<?= $isBaru ? 'badge-baru' : 'badge-lama' ?>"><?= $isBaru ? 'Pasien Baru' : 'Pasien Lama' ?></span>
                        </td>
                        <td><strong><?= htmlspecialchars($r['kd_kamar']) ?></strong> <small class="text-muted"><?= htmlspecialchars($r['nm_bangsal']) ?></small></td>
                        <td class="text-center text-nowrap"><?= htmlspecialchars($r['kelas']) ?></td>
                        <td><small><?= htmlspecialchars($dpjp) ?></small></td>
                        <td><?= htmlspecialchars($r['png_jawab']) ?></td>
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
    $('#ranapTable').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ pasien',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data kunjungan rawat inap pada filter ini',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    var canvas = document.getElementById('chartKunjunganRanap');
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
