<?php
require_once __DIR__ . '/auth.php';

// 1. KONEKSI DATABASE (Reuse PDO dari auth/database.php)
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

function formatDurasiMenit($menitFloat) {
    $menit = max(0, (int)round($menitFloat));
    $jam   = intdiv($menit, 60);
    $sisa  = $menit % 60;
    return $menit . ' mnt (' . sprintf('%02d:%02d', $jam, $sisa) . ')';
}

// 2. LOGIKA FILTER
$tgl1 = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-d');
$tgl2 = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp  = $tgl1;
    $tgl1 = $tgl2;
    $tgl2 = $tmp;
}

$kd_poli          = $_GET['kd_poli'] ?? 'semua';
$kd_dokter        = $_GET['kd_dokter'] ?? 'semua';
$kd_pj            = $_GET['kd_pj'] ?? 'semua';
$status_indikator = $_GET['status_indikator'] ?? 'semua';
if (!in_array($status_indikator, ['semua', 'tercapai', 'tidak'], true)) {
    $status_indikator = 'semua';
}
$isExport = (($_GET['action'] ?? '') === 'export');

$bpjs_codes = ['143', '208', '380', '489', '494', '495', '496', 'BPJ'];

// 3. QUERY DATA (OPTIMIZED: STRAIGHT_JOIN reg_periksa + batch lookup SOAP dokter di pemeriksaan_ralan)
$rows             = [];
$list_poli        = [];
$list_dokter      = [];
$list_pj          = [];
$rekap_poli       = [];
$rekap_dokter     = [];
$tren_harian      = [];
$total_pasien     = 0;
$total_tercapai   = 0;
$total_tidak      = 0;
$total_durasi_mnt = 0.0;
$rata_rata_menit  = 0.0;
$persen_capaian   = 0.0;

try {
    $sql = "SELECT STRAIGHT_JOIN
                rp.no_rawat,
                rp.no_rkm_medis,
                ps.nm_pasien,
                rp.tgl_registrasi,
                rp.jam_reg,
                rp.kd_poli,
                pol.nm_poli,
                rp.kd_pj,
                pj.png_jawab
            FROM reg_periksa rp
            INNER JOIN pasien ps ON ps.no_rkm_medis = rp.no_rkm_medis
            INNER JOIN poliklinik pol ON pol.kd_poli = rp.kd_poli
            INNER JOIN penjab pj ON pj.kd_pj = rp.kd_pj
            WHERE rp.tgl_registrasi BETWEEN :tgl1 AND :tgl2
              AND rp.status_lanjut = 'Ralan'
              AND rp.stts <> 'Batal'
              AND TRIM(pol.nm_poli) <> ''
              AND TRIM(pol.nm_poli) <> '-'
              AND rp.kd_poli NOT IN ('-', 'IGD', 'IGDK', 'UGD', 'U0050', 'U0054', 'U0055', 'U0060', 'U0061', 'U0062', 'U0063', 'U0064', 'U0066', 'U0072', 'U0073', 'U0074')
              AND LOWER(pol.nm_poli) NOT LIKE '%igd%'
              AND LOWER(pol.nm_poli) NOT LIKE '%ugd%'
              AND LOWER(pol.nm_poli) NOT LIKE '%darurat%'
              AND LOWER(pol.nm_poli) NOT LIKE '%alkes%'
              AND LOWER(pol.nm_poli) NOT LIKE '%radiologi%'
              AND LOWER(pol.nm_poli) NOT LIKE '%laboratorium%'
              AND LOWER(pol.nm_poli) NOT LIKE '%apotek%'
              AND LOWER(pol.nm_poli) NOT LIKE '%apotik%'
              AND LOWER(pol.nm_poli) NOT LIKE '%rawat inap%'
              AND LOWER(pol.nm_poli) NOT LIKE '%icu%'
              AND LOWER(pol.nm_poli) NOT LIKE '%tppri%'
              AND LOWER(pol.nm_poli) NOT LIKE '%ambulance%'
              AND LOWER(pol.nm_poli) NOT LIKE '%homecare%'
              AND LOWER(pol.nm_poli) NOT LIKE '%aps%'
            ORDER BY rp.tgl_registrasi ASC, rp.jam_reg ASC, rp.no_rawat ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(['tgl1' => $tgl1, 'tgl2' => $tgl2]);
    $reg_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Batch lookup SOAP dokter pertama per no_rawat (pemeriksaan_ralan.nip = dokter.kd_dokter)
    $soap_dokter_map = [];
    if (!empty($reg_rows)) {
        $all_rawats = array_values(array_unique(array_column($reg_rows, 'no_rawat')));
        foreach (array_chunk($all_rawats, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql_soap = "SELECT
                            pr.no_rawat,
                            pr.tgl_perawatan,
                            pr.jam_rawat,
                            pr.nip AS kd_dokter_soap,
                            d.nm_dokter AS nm_dokter_soap
                         FROM pemeriksaan_ralan pr
                         INNER JOIN dokter d ON d.kd_dokter = pr.nip
                         WHERE pr.no_rawat IN ($in)
                         ORDER BY pr.no_rawat ASC, pr.tgl_perawatan ASC, pr.jam_rawat ASC";
            $st_soap = $pdo->prepare($sql_soap);
            $st_soap->execute($chunk);
            while ($sr = $st_soap->fetch(PDO::FETCH_ASSOC)) {
                $nr = $sr['no_rawat'];
                // Ambil waktu simpan SOAP dokter paling awal untuk no_rawat tersebut
                if (!isset($soap_dokter_map[$nr])) {
                    $soap_dokter_map[$nr] = $sr;
                }
            }
        }
    }

    $poli_seen   = [];
    $dokter_seen = [];
    $pj_seen     = [];

    foreach ($reg_rows as $r) {
        $nr = $r['no_rawat'];
        // Hanya pasien yang memiliki SOAP Dokter di pemeriksaan_ralan
        if (!isset($soap_dokter_map[$nr])) {
            continue;
        }
        $soap = $soap_dokter_map[$nr];

        // Kumpulkan opsi filter dari seluruh data SOAP dokter pada periode
        $poli_seen[$r['kd_poli']]             = $r['nm_poli'];
        $dokter_seen[$soap['kd_dokter_soap']] = $soap['nm_dokter_soap'];
        $pj_seen[$r['kd_pj']]                 = $r['png_jawab'];

        // Terapkan filter Poli, Dokter SOAP, dan Cara Bayar
        if ($kd_poli !== 'semua' && $r['kd_poli'] !== $kd_poli) {
            continue;
        }
        if ($kd_dokter !== 'semua' && $soap['kd_dokter_soap'] !== $kd_dokter) {
            continue;
        }
        if ($kd_pj === 'BPJS_ALL') {
            if (!in_array($r['kd_pj'], $bpjs_codes, true)) {
                continue;
            }
        } elseif ($kd_pj !== 'semua' && $r['kd_pj'] !== $kd_pj) {
            continue;
        }

        $ts_reg  = strtotime($r['tgl_registrasi'] . ' ' . $r['jam_reg']);
        $ts_soap = strtotime($soap['tgl_perawatan'] . ' ' . $soap['jam_rawat']);
        if ($ts_reg === false || $ts_soap === false) {
            continue;
        }

        $selisih_detik = $ts_soap - $ts_reg;
        $is_clock_skew = ($selisih_detik < 0);
        $durasi_detik  = max(0, $selisih_detik);
        $durasi_menit  = $durasi_detik / 60.0;
        // Indikator Mutu Poli: < 60 menit (< 3600 detik)
        $is_tercapai   = ($durasi_detik < 3600);

        if ($status_indikator === 'tercapai' && !$is_tercapai) {
            continue;
        }
        if ($status_indikator === 'tidak' && $is_tercapai) {
            continue;
        }

        $row_item = [
            'no_rawat'       => $nr,
            'no_rkm_medis'   => $r['no_rkm_medis'],
            'nm_pasien'      => $r['nm_pasien'],
            'tgl_registrasi' => $r['tgl_registrasi'],
            'jam_reg'        => $r['jam_reg'],
            'tgl_perawatan'  => $soap['tgl_perawatan'],
            'jam_rawat'      => $soap['jam_rawat'],
            'kd_poli'        => $r['kd_poli'],
            'nm_poli'        => $r['nm_poli'],
            'kd_dokter'      => $soap['kd_dokter_soap'],
            'nm_dokter'      => $soap['nm_dokter_soap'],
            'png_jawab'      => $r['png_jawab'],
            'durasi_detik'   => $durasi_detik,
            'durasi_menit'   => $durasi_menit,
            'is_clock_skew'  => $is_clock_skew,
            'is_tercapai'    => $is_tercapai,
        ];
        $rows[] = $row_item;

        $total_pasien++;
        $total_durasi_mnt += $durasi_menit;
        if ($is_tercapai) {
            $total_tercapai++;
        } else {
            $total_tidak++;
        }

        // Rekap per Poliklinik
        $nm_poli = $r['nm_poli'] ?: '-';
        if (!isset($rekap_poli[$nm_poli])) {
            $rekap_poli[$nm_poli] = ['total' => 0, 'tercapai' => 0, 'tidak' => 0, 'sum_menit' => 0.0];
        }
        $rekap_poli[$nm_poli]['total']++;
        $rekap_poli[$nm_poli][$is_tercapai ? 'tercapai' : 'tidak']++;
        $rekap_poli[$nm_poli]['sum_menit'] += $durasi_menit;

        // Rekap per Dokter SOAP
        $nm_dok = $soap['nm_dokter_soap'] ?: '-';
        if (!isset($rekap_dokter[$nm_dok])) {
            $rekap_dokter[$nm_dok] = ['total' => 0, 'tercapai' => 0, 'tidak' => 0, 'sum_menit' => 0.0];
        }
        $rekap_dokter[$nm_dok]['total']++;
        $rekap_dokter[$nm_dok][$is_tercapai ? 'tercapai' : 'tidak']++;
        $rekap_dokter[$nm_dok]['sum_menit'] += $durasi_menit;

        // Tren harian
        $tgl_row = $r['tgl_registrasi'];
        if (!isset($tren_harian[$tgl_row])) {
            $tren_harian[$tgl_row] = ['total' => 0, 'tercapai' => 0, 'tidak' => 0];
        }
        $tren_harian[$tgl_row]['total']++;
        $tren_harian[$tgl_row][$is_tercapai ? 'tercapai' : 'tidak']++;
    }

    asort($poli_seen, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($poli_seen as $k => $v) $list_poli[] = ['kd_poli' => $k, 'nm_poli' => $v];
    asort($dokter_seen, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($dokter_seen as $k => $v) $list_dokter[] = ['kd_dokter' => $k, 'nm_dokter' => $v];
    asort($pj_seen, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($pj_seen as $k => $v) $list_pj[] = ['kd_pj' => $k, 'png_jawab' => $v];

    uasort($rekap_poli, function ($a, $b) { return $b['total'] <=> $a['total']; });
    uasort($rekap_dokter, function ($a, $b) { return $b['total'] <=> $a['total']; });
    ksort($tren_harian);

    if ($total_pasien > 0) {
        $rata_rata_menit = $total_durasi_mnt / $total_pasien;
        $persen_capaian  = ($total_tercapai / $total_pasien) * 100.0;
    }
} catch (Exception $e) {
    $error_msg = $e->getMessage();
}

// 4. EXPORT EXCEL (.xls)
if ($isExport) {
    $filename = 'Indikator_Mutu_Poli_' . $tgl1 . '_sd_' . $tgl2 . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    echo "\xEF\xBB\xBF";
    ?>
    <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
    <head><meta charset="UTF-8"><style>table{border-collapse:collapse}th,td{border:1px solid #555;padding:5px;font-family:Arial;font-size:11px}th{background:#0f6e3a;color:#fff}</style></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> - INDIKATOR MUTU WAKTU TUNGGU POLIKLINIK (&lt; 60 MENIT)</h3>
        <p>Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($tgl1)) . ' s/d ' . date('d-m-Y', strtotime($tgl2)), ENT_QUOTES, 'UTF-8') ?> | Total: <?= $total_pasien ?> | Tercapai (&lt; 60 mnt): <?= $total_tercapai ?> (<?= number_format($persen_capaian, 1, ',', '.') ?>%) | Tidak Tercapai (&gt;= 60 mnt): <?= $total_tidak ?> | Rata-rata: <?= number_format($rata_rata_menit, 1, ',', '.') ?> menit</p>
        <table>
            <thead>
                <tr>
                    <th>No</th>
                    <th>Tanggal</th>
                    <th>No. Rawat</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>Jenis Bayar</th>
                    <th>Poliklinik</th>
                    <th>Dokter (SOAP)</th>
                    <th>Jam Registrasi</th>
                    <th>Waktu Simpan SOAP Dokter</th>
                    <th>Lama Pelayanan (Menit)</th>
                    <th>Indikator (&lt; 60 Menit)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $idx => $r): ?>
                    <tr>
                        <td><?= $idx + 1 ?></td>
                        <td><?= htmlspecialchars(date('d-m-Y', strtotime($r['tgl_registrasi'])), ENT_QUOTES, 'UTF-8') ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($r['nm_pasien'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($r['png_jawab'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($r['nm_poli'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($r['nm_dokter'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars(substr((string)$r['jam_reg'], 0, 8), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars(date('d-m-Y', strtotime($r['tgl_perawatan'])) . ' ' . substr((string)$r['jam_rawat'], 0, 8), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= number_format($r['durasi_menit'], 1, ',', '.') ?></td>
                        <td><?= $r['is_tercapai'] ? 'Tercapai (< 60 Menit)' : 'Tidak Tercapai (>= 60 Menit)' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

$chart_labels   = [];
$chart_tercapai = [];
$chart_tidak    = [];
$chart_total    = [];
foreach ($tren_harian as $tgl_k => $tv) {
    $chart_labels[]   = date('d/m', strtotime($tgl_k));
    $chart_tercapai[] = $tv['tercapai'];
    $chart_tidak[]    = $tv['tidak'];
    $chart_total[]    = $tv['total'];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Indikator Mutu Poli - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f7f5; font-size: 0.78rem; padding-bottom: 50px; }
        .header-title { background: linear-gradient(125deg, #0b512b 0%, #0f6e3a 60%, #15803d 100%); color: white; padding: 16px; border-radius: 8px 8px 0 0; border-bottom: 4px solid #f58220; }
        .table thead { background-color: #0f6e3a; color: white; vertical-align: middle; }
        .rekap-box { background: #fff; border: 1px solid #dee2e6; padding: 14px; border-radius: 10px; height: 100%; border-top: 3.5px solid #0f6e3a; }
        .btn-kh-hijau { background-color: #0f6e3a; color: white; border: none; }
        .btn-kh-hijau:hover { background-color: #0a4f29; color: white; }
        .btn-kh-oranye { background-color: #f58220; color: white; border: none; }
        .btn-kh-oranye:hover { background-color: #d96b0c; color: white; }
        .text-kh-hijau { color: #0f6e3a !important; }
        .text-kh-oranye { color: #d96b0c !important; }
        .page-item.active .page-link { background-color: #0f6e3a !important; border-color: #0f6e3a !important; }
        .page-link { color: #0f6e3a; }
        .kpi-card { background: #fff; border: 1px solid #e2ebe5; border-left: 4px solid #0f6e3a; border-radius: 10px; padding: 12px 15px; box-shadow: 0 2px 6px rgba(15, 110, 58, 0.05); height: 100%; }
        .kpi-card.kpi-green { border-left-color: #16a34a; }
        .kpi-card.kpi-red { border-left-color: #dc2626; }
        .kpi-card.kpi-orange { border-left-color: #f58220; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.03em; }
        .kpi-val { font-size: 1.45rem; font-weight: 800; color: #0f172a; line-height: 1.2; margin: 4px 0 2px; }
        .kpi-sub { font-size: 0.7rem; color: #64748b; }
        .mutu-table th, .mutu-table td { white-space: nowrap; font-size: 0.75rem; vertical-align: middle; }
        .progress-slim { height: 7px; border-radius: 999px; background: #e9ecef; overflow: hidden; min-width: 70px; }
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
            <h5 class="mb-1 fw-bold">INDIKATOR MUTU POLIKLINIK &mdash; LAMA PELAYANAN DOKTER (&lt; 60 MENIT)</h5>
            <small class="fw-medium">
                Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($tgl1)), ENT_QUOTES, 'UTF-8') ?> s/d <?= htmlspecialchars(date('d-m-Y', strtotime($tgl2)), ENT_QUOTES, 'UTF-8') ?>
                &bull; Registrasi (reg_periksa) s/d Simpan SOAP Dokter (pemeriksaan_ralan)
            </small>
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
                            <option value="<?= htmlspecialchars($p['kd_poli'], ENT_QUOTES, 'UTF-8') ?>" <?= $kd_poli === $p['kd_poli'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['nm_poli'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Dokter (SOAP)</label>
                    <select name="kd_dokter" class="form-select form-select-sm">
                        <option value="semua">Semua Dokter</option>
                        <?php foreach ($list_dokter as $d): ?>
                            <option value="<?= htmlspecialchars($d['kd_dokter'], ENT_QUOTES, 'UTF-8') ?>" <?= $kd_dokter === $d['kd_dokter'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['nm_dokter'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Cara Bayar</label>
                    <select name="kd_pj" class="form-select form-select-sm">
                        <option value="semua">Semua Bayar</option>
                        <option value="BPJS_ALL" <?= $kd_pj === 'BPJS_ALL' ? 'selected' : '' ?>>Semua BPJS (Gabungan)</option>
                        <?php foreach ($list_pj as $pj): ?>
                            <option value="<?= htmlspecialchars($pj['kd_pj'], ENT_QUOTES, 'UTF-8') ?>" <?= $kd_pj === $pj['kd_pj'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pj['png_jawab'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small mb-1">Status Indikator</label>
                    <select name="status_indikator" class="form-select form-select-sm">
                        <option value="semua" <?= $status_indikator === 'semua' ? 'selected' : '' ?>>Semua</option>
                        <option value="tercapai" <?= $status_indikator === 'tercapai' ? 'selected' : '' ?>>Tercapai (&lt; 60 Menit)</option>
                        <option value="tidak" <?= $status_indikator === 'tidak' ? 'selected' : '' ?>>Tidak Tercapai (&gt;= 60 Menit)</option>
                    </select>
                </div>
                <div class="col-12 d-flex flex-wrap gap-2 justify-content-end pt-1">
                    <button type="submit" class="btn btn-kh-hijau btn-sm fw-bold px-3">Tampilkan</button>
                    <button type="submit" name="action" value="export" class="btn btn-kh-oranye btn-sm fw-bold px-3">Export Excel</button>
                    <a href="?" class="btn btn-outline-secondary btn-sm px-3">Reset</a>
                </div>
            </form>

            <!-- KPI Cards -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div class="kpi-label">Total Pasien (SOAP Dokter)</div>
                        <div class="kpi-val text-kh-hijau"><?= number_format($total_pasien, 0, ',', '.') ?></div>
                        <div class="kpi-sub">Denominator indikator</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="kpi-card kpi-green">
                        <div class="kpi-label">Tercapai (&lt; 60 Menit)</div>
                        <div class="kpi-val text-success"><?= number_format($total_tercapai, 0, ',', '.') ?></div>
                        <div class="kpi-sub">Memenuhi standar mutu</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="kpi-card kpi-red">
                        <div class="kpi-label">Tidak Tercapai (&gt;= 60 Menit)</div>
                        <div class="kpi-val text-danger"><?= number_format($total_tidak, 0, ',', '.') ?></div>
                        <div class="kpi-sub">Melebihi 60 menit</div>
                    </div>
                </div>
                <div class="col-6 col-lg">
                    <div class="kpi-card kpi-orange">
                        <div class="kpi-label">Capaian Indikator Mutu</div>
                        <div class="kpi-val text-kh-oranye"><?= number_format($persen_capaian, 1, ',', '.') ?>%</div>
                        <div class="kpi-sub"><?= number_format($total_tercapai, 0, ',', '.') ?> / <?= number_format($total_pasien, 0, ',', '.') ?> pasien</div>
                    </div>
                </div>
                <div class="col-12 col-lg">
                    <div class="kpi-card kpi-orange">
                        <div class="kpi-label">Rata-rata Lama Pelayanan</div>
                        <div class="kpi-val"><?= number_format($rata_rata_menit, 1, ',', '.') ?> <span class="fs-6 fw-semibold text-muted">mnt</span></div>
                        <div class="kpi-sub"><?= htmlspecialchars(formatDurasiMenit($rata_rata_menit), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            </div>

            <!-- Tabel Detail Pasien -->
            <div class="rekap-box shadow-sm bg-white mb-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <span class="fw-bold text-kh-hijau small">DETAIL WAKTU PELAYANAN POLIKLINIK (HANYA SOAP DOKTER)</span>
                    <small class="text-muted">Urutan berdasarkan tanggal &amp; jam registrasi paling awal</small>
                </div>
                <div class="table-responsive">
                    <table id="mutuPoliTable" class="table table-hover table-bordered table-sm w-100 mb-0 mutu-table">
                        <thead class="text-center">
                            <tr>
                                <th>No</th>
                                <th>Tanggal</th>
                                <th>No. Rawat</th>
                                <th>No. RM</th>
                                <th>Nama Pasien</th>
                                <th>Jenis Bayar</th>
                                <th>Poliklinik</th>
                                <th>Dokter (SOAP)</th>
                                <th>Jam Registrasi</th>
                                <th>Simpan SOAP Dokter</th>
                                <th>Lama Pelayanan</th>
                                <th>Indikator (&lt; 60 Mnt)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($rows as $r): ?>
                                <tr>
                                    <td class="text-center"><?= $no++ ?></td>
                                    <td class="text-center"><?= htmlspecialchars(date('d-m-Y', strtotime($r['tgl_registrasi'])), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($r['no_rawat'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="fw-bold text-kh-hijau"><?= htmlspecialchars($r['no_rkm_medis'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($r['nm_pasien'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($r['png_jawab'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($r['nm_poli'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($r['nm_dokter'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center fw-semibold"><?= htmlspecialchars(substr((string)$r['jam_reg'], 0, 8), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-center fw-semibold">
                                        <?= htmlspecialchars(substr((string)$r['jam_rawat'], 0, 8), ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ($r['tgl_perawatan'] !== $r['tgl_registrasi']): ?>
                                            <small class="text-muted">(<?= htmlspecialchars(date('d/m', strtotime($r['tgl_perawatan'])), ENT_QUOTES, 'UTF-8') ?>)</small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold <?= $r['is_tercapai'] ? 'text-success' : 'text-danger' ?>">
                                        <?= htmlspecialchars(formatDurasiMenit($r['durasi_menit']), ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ($r['is_clock_skew']): ?>
                                            <small class="text-muted fw-normal" title="Jam SOAP tercatat lebih awal dari jam registrasi">(SOAP &lt; Reg)</small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($r['is_tercapai']): ?>
                                            <span class="badge bg-success">Tercapai (&lt; 60 mnt)</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Tidak Tercapai (&gt;= 60 mnt)</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Rekap Per Poliklinik & Per Dokter -->
            <div class="row g-3 mb-4">
                <div class="col-lg-6">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-2">REKAPITULASI CAPAIAN PER POLIKLINIK</span>
                        <div class="table-responsive" style="max-height: 360px; overflow: auto;">
                            <table class="table table-sm table-striped table-bordered mb-0">
                                <thead class="text-center">
                                    <tr>
                                        <th class="text-start">Poliklinik</th>
                                        <th>Total</th>
                                        <th>&lt; 60 Mnt</th>
                                        <th>&gt;= 60 Mnt</th>
                                        <th>Rata-rata</th>
                                        <th>Capaian</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($rekap_poli)): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-3">Belum ada data SOAP dokter pada periode ini.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($rekap_poli as $nm => $rp):
                                            $avg_p = $rp['total'] > 0 ? ($rp['sum_menit'] / $rp['total']) : 0;
                                            $pct_p = $rp['total'] > 0 ? ($rp['tercapai'] / $rp['total']) * 100 : 0;
                                        ?>
                                            <tr>
                                                <td><?= htmlspecialchars($nm, ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="text-center fw-bold"><?= (int)$rp['total'] ?></td>
                                                <td class="text-center text-success fw-bold"><?= (int)$rp['tercapai'] ?></td>
                                                <td class="text-center text-danger fw-bold"><?= (int)$rp['tidak'] ?></td>
                                                <td class="text-center"><?= number_format($avg_p, 1, ',', '.') ?> mnt</td>
                                                <td class="text-center fw-bold <?= $pct_p >= 80 ? 'text-success' : 'text-kh-oranye' ?>">
                                                    <?= number_format($pct_p, 1, ',', '.') ?>%
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-2">REKAPITULASI CAPAIAN PER DOKTER (SOAP)</span>
                        <div class="table-responsive" style="max-height: 360px; overflow: auto;">
                            <table class="table table-sm table-striped table-bordered mb-0">
                                <thead class="text-center">
                                    <tr>
                                        <th class="text-start">Dokter</th>
                                        <th>Total</th>
                                        <th>&lt; 60 Mnt</th>
                                        <th>&gt;= 60 Mnt</th>
                                        <th>Rata-rata</th>
                                        <th>Capaian</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($rekap_dokter)): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-3">Belum ada data SOAP dokter pada periode ini.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($rekap_dokter as $nm => $rd):
                                            $avg_d = $rd['total'] > 0 ? ($rd['sum_menit'] / $rd['total']) : 0;
                                            $pct_d = $rd['total'] > 0 ? ($rd['tercapai'] / $rd['total']) * 100 : 0;
                                        ?>
                                            <tr>
                                                <td><?= htmlspecialchars($nm, ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="text-center fw-bold"><?= (int)$rd['total'] ?></td>
                                                <td class="text-center text-success fw-bold"><?= (int)$rd['tercapai'] ?></td>
                                                <td class="text-center text-danger fw-bold"><?= (int)$rd['tidak'] ?></td>
                                                <td class="text-center"><?= number_format($avg_d, 1, ',', '.') ?> mnt</td>
                                                <td class="text-center fw-bold <?= $pct_d >= 80 ? 'text-success' : 'text-kh-oranye' ?>">
                                                    <?= number_format($pct_d, 1, ',', '.') ?>%
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Grafik Trend Harian Indikator Mutu -->
            <div class="row g-3">
                <div class="col-12">
                    <div class="rekap-box shadow-sm bg-white">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <span class="fw-bold text-kh-hijau small d-block">GRAFIK TREND HARIAN INDIKATOR MUTU POLIKLINIK (&lt; 60 MENIT)</span>
                                <small class="text-muted">Perbandingan pasien dilayani dokter &lt; 60 menit vs &gt;= 60 menit</small>
                            </div>
                            <div class="d-flex flex-wrap gap-1">
                                <span class="badge" style="background-color: #f58220;">Total: <?= number_format($total_pasien, 0, ',', '.') ?></span>
                                <span class="badge bg-success">Tercapai (&lt; 60 mnt): <?= number_format($total_tercapai, 0, ',', '.') ?></span>
                                <span class="badge bg-danger">Tidak Tercapai (&gt;= 60 mnt): <?= number_format($total_tidak, 0, ',', '.') ?></span>
                            </div>
                        </div>
                        <?php if (!empty($chart_labels)): ?>
                            <div style="position: relative; height: 320px; width: 100%;">
                                <canvas id="chartMutuPoli"></canvas>
                            </div>
                        <?php else: ?>
                            <div class="text-center text-muted small py-4">Tidak ada data grafik pada periode ini.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div style="text-align:center; font-size:11px; color:#555; margin-top:28px; border-top:1px solid #ddd; padding-top:10px">
                © <?= date('Y') ?> <b>VIDI MEDIKA KONSULTAN IT</b>. SMART IT FOR HEALTH.
            </div>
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
    $('#mutuPoliTable').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        scrollX: true,
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ pasien',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data SOAP dokter pada filter ini',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    var canvas = document.getElementById('chartMutuPoli');
    if (canvas && typeof Chart !== 'undefined') {
        var labels   = <?= json_encode($chart_labels) ?>;
        var tercapai = <?= json_encode($chart_tercapai) ?>;
        var tidak    = <?= json_encode($chart_tidak) ?>;
        var total    = <?= json_encode($chart_total) ?>;
        var showZero = labels.length <= 16;

        function makeBarLabels(color) {
            return {
                display: function(ctx) {
                    var val = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                    return val > 0 || showZero;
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
                    return (val >= yMax * 0.14) ? '#ffffff' : color;
                },
                font: { weight: 'bold', size: 10 },
                formatter: function(v) { return Number(v || 0).toLocaleString('id-ID'); }
            };
        }

        new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: 'Tercapai (< 60 Menit)',
                        data: tercapai,
                        backgroundColor: 'rgba(22, 163, 74, 0.85)',
                        borderRadius: 4,
                        order: 2,
                        datalabels: makeBarLabels('#15803d')
                    },
                    {
                        label: 'Tidak Tercapai (>= 60 Menit)',
                        data: tidak,
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderRadius: 4,
                        order: 2,
                        datalabels: makeBarLabels('#b91c1c')
                    },
                    {
                        label: 'Total Pasien',
                        data: total,
                        type: 'line',
                        borderColor: '#f58220',
                        backgroundColor: 'rgba(245, 130, 32, 0.12)',
                        borderWidth: 2.5,
                        tension: 0.3,
                        fill: false,
                        pointRadius: 4,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#f58220',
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
                            borderColor: '#f58220',
                            borderWidth: 1,
                            borderRadius: 4,
                            padding: { top: 1, bottom: 1, left: 4, right: 4 },
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v) { return Number(v || 0).toLocaleString('id-ID'); }
                        }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top', labels: { boxWidth: 12, font: { size: 11, weight: 'bold' } } },
                    tooltip: { mode: 'index', intersect: false }
                },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grace: '18%', ticks: { precision: 0 } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }
});
</script>
</body>
</html>
