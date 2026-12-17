<?php
require_once __DIR__ . '/auth.php';

// 1. KONFIGURASI KONEKSI (Reuse PDO dari auth/database.php)
try {
    $pdo = rme_database();
} catch (PDOException $e) {
    die("Koneksi Gagal: " . $e->getMessage());
}

// 2. LOGIKA FILTER
$tgl1       = $_GET['tgl1'] ?? date('Y-m-d');
$tgl2       = $_GET['tgl2'] ?? date('Y-m-d');
$status     = $_GET['status'] ?? 'non_batal';
$kd_poli    = $_GET['kd_poli'] ?? 'semua';
$kd_dokter  = $_GET['kd_dokter'] ?? 'semua';
$kd_pj      = $_GET['kd_pj'] ?? 'semua';

$sql_filter_status = '';
if ($status === 'non_batal') {
    $sql_filter_status = " AND rp.stts <> 'Batal'";
} elseif ($status === 'batal') {
    $sql_filter_status = " AND rp.stts = 'Batal'";
}

$need_separate_filters = ($kd_poli !== 'semua' || $kd_dokter !== 'semua' || $kd_pj !== 'semua');
$list_poli   = [];
$list_dokter = [];
$list_pj     = [];

if ($need_separate_filters) {
    $filter_params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
    $stmt_opts = $pdo->prepare("SELECT STRAIGHT_JOIN DISTINCT
            rp.kd_poli, p.nm_poli,
            rp.kd_dokter, d.nm_dokter,
            rp.kd_pj, pj.png_jawab
        FROM reg_periksa rp
        INNER JOIN poliklinik p ON rp.kd_poli = p.kd_poli
        INNER JOIN dokter d ON rp.kd_dokter = d.kd_dokter
        INNER JOIN penjab pj ON rp.kd_pj = pj.kd_pj
        WHERE rp.tgl_registrasi BETWEEN :tgl1 AND :tgl2{$sql_filter_status}");
    $stmt_opts->execute($filter_params);
    $poli_m = []; $dok_m = []; $pj_m = [];
    while ($or = $stmt_opts->fetch(PDO::FETCH_ASSOC)) {
        $poli_m[$or['kd_poli']] = $or['nm_poli'];
        $dok_m[$or['kd_dokter']] = $or['nm_dokter'];
        $pj_m[$or['kd_pj']] = $or['png_jawab'];
    }
    asort($poli_m, SORT_NATURAL | SORT_FLAG_CASE);
    asort($dok_m, SORT_NATURAL | SORT_FLAG_CASE);
    asort($pj_m, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($poli_m as $k => $v) $list_poli[] = ['kd_poli' => $k, 'nm_poli' => $v];
    foreach ($dok_m as $k => $v) $list_dokter[] = ['kd_dokter' => $k, 'nm_dokter' => $v];
    foreach ($pj_m as $k => $v) $list_pj[] = ['kd_pj' => $k, 'png_jawab' => $v];
}

// 3. QUERY SQL (OPTIMIZED: STRAIGHT_JOIN + batch lookup diagnosa tambahan & tindakan)
$data = [];
$rekap_daftar = [];
$rekap_poli   = [];
$rekap_lanjut = [];
$rekap_kasus  = [];
$rekap_jk     = ['L' => 0, 'P' => 0];
$total_ralan  = 0;
$total_ranap  = 0;
try {
    $params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];

    $sql = "SELECT STRAIGHT_JOIN
                reg_periksa.no_rawat, 
                reg_periksa.no_rkm_medis, 
                pasien.nm_pasien, 
                pasien.no_ktp, 
                pasien.jk, 
                pasien.alamat, 
                reg_periksa.tgl_registrasi, 
                reg_periksa.kd_poli,
                poliklinik.nm_poli, 
                reg_periksa.kd_dokter,
                dokter.nm_dokter, 
                reg_periksa.umurdaftar, 
                reg_periksa.sttsumur, 
                reg_periksa.kd_pj,
                penjab.png_jawab, 
                bridging_sep.nmppkrujukan AS perujuk,
                reg_periksa.stts_daftar, 
                reg_periksa.status_poli,
                reg_periksa.status_lanjut,
                reg_periksa.stts,
                dp_utama.kd_penyakit AS kd_utama,
                p_utama.nm_penyakit AS nm_utama,
                dp_utama.status_penyakit AS jenis_kasus,
                NULL AS diagnosa_tambahan,
                NULL AS list_tindakan
            FROM reg_periksa 
            INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis
            INNER JOIN poliklinik ON reg_periksa.kd_poli = poliklinik.kd_poli
            INNER JOIN dokter ON reg_periksa.kd_dokter = dokter.kd_dokter
            INNER JOIN penjab ON reg_periksa.kd_pj = penjab.kd_pj
            LEFT JOIN bridging_sep ON reg_periksa.no_rawat = bridging_sep.no_rawat
            LEFT JOIN diagnosa_pasien dp_utama ON reg_periksa.no_rawat = dp_utama.no_rawat AND dp_utama.prioritas = 1
            LEFT JOIN penyakit p_utama ON dp_utama.kd_penyakit = p_utama.kd_penyakit
            WHERE reg_periksa.tgl_registrasi BETWEEN :tgl1 AND :tgl2";

    if ($status == 'non_batal') { 
        $sql .= " AND reg_periksa.stts <> 'Batal'"; 
    } elseif ($status == 'batal') {
        $sql .= " AND reg_periksa.stts = 'Batal'";
    }
    if ($kd_poli != 'semua') { 
        $sql .= " AND reg_periksa.kd_poli = :kd_poli"; 
        $params['kd_poli'] = $kd_poli; 
    }
    if ($kd_dokter != 'semua') { 
        $sql .= " AND reg_periksa.kd_dokter = :kd_dokter"; 
        $params['kd_dokter'] = $kd_dokter; 
    }
    if ($kd_pj != 'semua') { 
        $sql .= " AND reg_periksa.kd_pj = :kd_pj"; 
        $params['kd_pj'] = $kd_pj; 
    }

    $sql .= " ORDER BY reg_periksa.tgl_registrasi ASC, reg_periksa.jam_reg ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Batch lookup Diagnosa Tambahan (prioritas > 1) dan Tindakan Medis (dr, pr, drpr)
    if (!empty($data)) {
        $all_rawats = array_values(array_unique(array_column($data, 'no_rawat')));
        $diag_tamb_map = [];
        $tindakan_map  = [];
        foreach (array_chunk($all_rawats, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));

            $st_dt = $pdo->prepare("SELECT dp2.no_rawat, GROUP_CONCAT(CONCAT(dp2.kd_penyakit, ' - ', p2.nm_penyakit) SEPARATOR ' | ') AS diagnosa_tambahan
                                    FROM diagnosa_pasien dp2
                                    INNER JOIN penyakit p2 ON dp2.kd_penyakit = p2.kd_penyakit
                                    WHERE dp2.no_rawat IN ($in) AND dp2.prioritas > 1
                                    GROUP BY dp2.no_rawat");
            $st_dt->execute($chunk);
            while ($dr = $st_dt->fetch(PDO::FETCH_ASSOC)) {
                $diag_tamb_map[$dr['no_rawat']] = $dr['diagnosa_tambahan'];
            }

            $st_td = $pdo->prepare("SELECT tdn.no_rawat, GROUP_CONCAT(DISTINCT jp.nm_perawatan SEPARATOR ' | ') AS list_tindakan
                                    FROM (
                                        SELECT no_rawat, kd_jenis_prw FROM rawat_jl_dr WHERE no_rawat IN ($in)
                                        UNION ALL
                                        SELECT no_rawat, kd_jenis_prw FROM rawat_jl_pr WHERE no_rawat IN ($in)
                                        UNION ALL
                                        SELECT no_rawat, kd_jenis_prw FROM rawat_jl_drpr WHERE no_rawat IN ($in)
                                    ) tdn
                                    INNER JOIN jns_perawatan jp ON tdn.kd_jenis_prw = jp.kd_jenis_prw
                                    GROUP BY tdn.no_rawat");
            $st_td->execute(array_merge($chunk, $chunk, $chunk));
            while ($tr = $st_td->fetch(PDO::FETCH_ASSOC)) {
                $tindakan_map[$tr['no_rawat']] = $tr['list_tindakan'];
            }
        }

        $poli_m = []; $dok_m = []; $pj_m = [];
        foreach ($data as &$r_ref) {
            $nr = $r_ref['no_rawat'];
            $r_ref['diagnosa_tambahan'] = $diag_tamb_map[$nr] ?? null;
            $r_ref['list_tindakan']     = $tindakan_map[$nr] ?? null;
            if (!$need_separate_filters) {
                $poli_m[$r_ref['kd_poli']]  = $r_ref['nm_poli'];
                $dok_m[$r_ref['kd_dokter']] = $r_ref['nm_dokter'];
                $pj_m[$r_ref['kd_pj']]      = $r_ref['png_jawab'];
            }
        }
        unset($r_ref);

        if (!$need_separate_filters) {
            asort($poli_m, SORT_NATURAL | SORT_FLAG_CASE);
            asort($dok_m, SORT_NATURAL | SORT_FLAG_CASE);
            asort($pj_m, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($poli_m as $k => $v) $list_poli[] = ['kd_poli' => $k, 'nm_poli' => $v];
            foreach ($dok_m as $k => $v) $list_dokter[] = ['kd_dokter' => $k, 'nm_dokter' => $v];
            foreach ($pj_m as $k => $v) $list_pj[] = ['kd_pj' => $k, 'png_jawab' => $v];
        }
    }

    // Inisialisasi Grouping Rekapitulasi
    $rekap_daftar = [];
    $rekap_poli   = [];
    $rekap_lanjut = [];
    $rekap_kasus  = [];
    $rekap_jk     = ['L' => 0, 'P' => 0];
    $total_ralan  = 0;
    $total_ranap  = 0;

    foreach($data as $r) {
        // Demografi JK
        if(($r['jk'] ?? '') == 'L') { 
            $rekap_jk['L']++; 
        } else { 
            $rekap_jk['P']++; 
        }
        if (strcasecmp((string)($r['status_lanjut'] ?? ''), 'Ralan') === 0) $total_ralan++;
        if (strcasecmp((string)($r['status_lanjut'] ?? ''), 'Ranap') === 0) $total_ranap++;

        // Rekap Status Daftar
        $stts_daftar = !empty($r['stts_daftar']) ? $r['stts_daftar'] : '-';
        $rekap_daftar[$stts_daftar] = ($rekap_daftar[$stts_daftar] ?? 0) + 1;

        // Rekap Status Poli
        $status_poli = !empty($r['status_poli']) ? $r['status_poli'] : '-';
        $rekap_poli[$status_poli] = ($rekap_poli[$status_poli] ?? 0) + 1;

        // Rekap Status Lanjut
        $status_lanjut = !empty($r['status_lanjut']) ? $r['status_lanjut'] : '-';
        $rekap_lanjut[$status_lanjut] = ($rekap_lanjut[$status_lanjut] ?? 0) + 1;

        // Rekap Jenis Kasus Diagnosa
        $jenis_kasus = !empty($r['jenis_kasus']) ? $r['jenis_kasus'] : '-';
        $rekap_kasus[$jenis_kasus] = ($rekap_kasus[$jenis_kasus] ?? 0) + 1;
    }
} catch (Exception $e) {
    $error_msg = $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Sensus Harian Ralan - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css" rel="stylesheet">
    
    <style>
        body { background-color: #f4f7f5; font-size: 0.75rem; padding-bottom: 60px; }
        .header-title { background: #0f7541; color: white; padding: 15px; border-radius: 8px 8px 0 0; border-bottom: 4px solid #e67e22; }
        .table thead { background-color: #0f7541; color: white; vertical-align: middle; }
        .rekap-box { background: #fff; border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; height: 100%; border-top: 3px solid #0f7541; }
        .rekap-total-box { background: #0f7541 !important; color: white; border-top: 3px solid #e67e22 !important; }
        .dt-buttons { margin-bottom: 10px; }
        .btn-kh-hijau { background-color: #0f7541; color: white; border: none; }
        .btn-kh-hijau:hover { background-color: #0b5730; color: white; }
        .btn-kh-oranye { background-color: #e67e22; color: white; border: none; }
        .btn-kh-oranye:hover { background-color: #d35400; color: white; }
        .diag-tambahan { color: #e67e22; font-style: italic; }
        .text-kh-hijau { color: #0f7541 !important; }
        .text-kh-oranye { color: #e67e22 !important; }
        .border-kh-hijau { border-bottom: 2px solid #0f7541 !important; }
        .page-item.active .page-link { background-color: #0f7541 !important; border-color: #0f7541 !important; }
        .page-link { color: #0f7541; }
        .sensus-dashboard { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; margin: 0 0 20px; }
        .sensus-kpi { position: relative; overflow: hidden; background: #fff; border: 1px solid #dee2e6; border-radius: 10px; padding: 14px 16px 13px 18px; box-shadow: 0 2px 5px rgba(15, 117, 65, .06); }
        .sensus-kpi::before { content: ''; position: absolute; inset: 0 auto 0 0; width: 4px; background: #0f7541; }
        .sensus-kpi.orange::before { background: #e67e22; }
        .sensus-kpi.red::before { background: #dc3545; }
        .sensus-kpi-label { color: #64748b; font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .35px; }
        .sensus-kpi-value { color: #0f7541; font-size: 1.6rem; font-weight: 800; line-height: 1.2; margin: 7px 0 2px; }
        .sensus-kpi.orange .sensus-kpi-value { color: #e67e22; }
        .sensus-kpi.red .sensus-kpi-value { color: #dc3545; }
        .sensus-kpi-note { color: #64748b; font-size: .68rem; }
        @media (max-width: 991.98px) { .sensus-dashboard { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (max-width: 575.98px) { .sensus-dashboard { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 380px) { .sensus-dashboard { grid-template-columns: 1fr; } }
    </style>
</head>
<body>

<div class="container-fluid py-4">
    <?= rme_back_to_dashboard_bar() ?>
    <?php if (isset($error_msg)): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error_msg) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm mb-4">
        <div class="header-title text-center">
            <h5 class="mb-0 fw-bold"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h5>
            <h5 class="mb-0 fw-bold">DATA SENSUS HARIAN PASIEN RAWAT JALAN</h5>
            <small class="fw-medium">Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($tgl1))) ?> s/d <?= htmlspecialchars(date('d-m-Y', strtotime($tgl2))) ?></small>
        </div>

        <div class="card-body">
            <form method="GET" class="row g-2 mb-4 p-3 bg-white rounded border">
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Dari Tanggal</label>
                    <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Sampai Tanggal</label>
                    <input type="date" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Poliklinik</label>
                    <select name="kd_poli" class="form-select form-select-sm">
                        <option value="semua">Semua Poli</option>
                        <?php foreach($list_poli as $p): ?>
                            <option value="<?= $p['kd_poli'] ?>" <?= $kd_poli == $p['kd_poli'] ? 'selected' : '' ?>><?= htmlspecialchars($p['nm_poli']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Dokter</label>
                    <select name="kd_dokter" class="form-select form-select-sm">
                        <option value="semua">Semua Dokter</option>
                        <?php foreach ($list_dokter as $d): ?>
                            <option value="<?= htmlspecialchars($d['kd_dokter']) ?>" <?= $kd_dokter === $d['kd_dokter'] ? 'selected' : '' ?>><?= htmlspecialchars($d['nm_dokter']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Cara Bayar</label>
                    <select name="kd_pj" class="form-select form-select-sm">
                        <option value="semua">Semua Bayar</option>
                        <?php foreach($list_pj as $pj): ?>
                            <option value="<?= $pj['kd_pj'] ?>" <?= $kd_pj == $pj['kd_pj'] ? 'selected' : '' ?>><?= htmlspecialchars($pj['png_jawab']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Status Pasien</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="non_batal" <?= $status == 'non_batal' ? 'selected' : '' ?>>Kecualikan Batal</option>
                        <option value="semua" <?= $status == 'semua' ? 'selected' : '' ?>>Semua Status</option>
                    </select>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-kh-hijau btn-sm w-100 fw-bold">Tampilkan</button>
                </div>
            </form>

            <section class="sensus-dashboard" aria-label="Ringkasan sensus pasien">
                <article class="sensus-kpi orange"><div class="sensus-kpi-label">Total Kunjungan</div><div class="sensus-kpi-value"><?= number_format(count($data), 0, ',', '.') ?></div><div class="sensus-kpi-note">Sesuai filter periode dan pilihan</div></article>
                <article class="sensus-kpi"><div class="sensus-kpi-label">Pasien Laki-laki</div><div class="sensus-kpi-value"><?= number_format($rekap_jk['L'], 0, ',', '.') ?></div><div class="sensus-kpi-note">Jumlah kunjungan</div></article>
                <article class="sensus-kpi orange"><div class="sensus-kpi-label">Pasien Perempuan</div><div class="sensus-kpi-value"><?= number_format($rekap_jk['P'], 0, ',', '.') ?></div><div class="sensus-kpi-note">Jumlah kunjungan</div></article>
                <article class="sensus-kpi"><div class="sensus-kpi-label">Rawat Jalan</div><div class="sensus-kpi-value"><?= number_format($total_ralan, 0, ',', '.') ?></div><div class="sensus-kpi-note">Status lanjut Ralan</div></article>
                <article class="sensus-kpi orange"><div class="sensus-kpi-label">Lanjut Rawat Inap</div><div class="sensus-kpi-value"><?= number_format($total_ranap, 0, ',', '.') ?></div><div class="sensus-kpi-note">Status lanjut Ranap</div></article>
            </section>

            <div class="table-responsive">
                <table id="sensusTable" class="table table-hover table-bordered table-sm w-100">
                    <thead class="text-center">
                        <tr>
                            <th>NO</th>
                            <th>TANGGAL Kunjungan</th>
                            <th>NO RAWAT</th>
                            <th>NO RM</th>
                            <th>NIK</th>
                            <th>NAMA</th>
                            <th>JENIS BAYAR</th>
                            <th>NAMA PERUJUK</th>
                            <th>ALAMAT</th>
                            <th>DOKTER</th>
                            <th>POLIKLINIK</th>
                            <th>Diagnosa /ICD 10</th>
                            <th>Status Daftar</th>
                            <th>Status Poli</th>
                            <th>Status lanjut Rajal/Ranap</th>
                            <th>JENIS KASUS Diagnosa</th>
                            <th>TINDAKAN MEDIS / PERAWATAN</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($data)): ?>
                            <?php $no = 1; foreach ($data as $row): ?>
                            <tr>
                                <td class="text-center"><?= $no++ ?></td>
                                <td class="text-center"><?= date('d-m-Y', strtotime($row['tgl_registrasi'])) ?></td>
                                <td><?= htmlspecialchars($row['no_rawat']) ?></td>
                                <td class="fw-bold text-kh-hijau"><?= htmlspecialchars($row['no_rkm_medis']) ?></td>
                                <td><?= htmlspecialchars($row['no_ktp'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($row['nm_pasien']) ?></td>
                                <td><?= htmlspecialchars($row['png_jawab']) ?></td>
                                <td><?= htmlspecialchars($row['perujuk'] ?? '-') ?></td>
                                <td style="font-size: 0.65rem;"><?= htmlspecialchars($row['alamat']) ?></td>
                                <td><?= htmlspecialchars($row['nm_dokter']) ?></td>
                                <td><?= htmlspecialchars($row['nm_poli']) ?></td>
                                <td>
                                    <?php if(!empty($row['kd_utama'])): ?>
                                        <strong class="text-kh-hijau"><?= htmlspecialchars($row['kd_utama']) ?></strong> - <?= htmlspecialchars($row['nm_utama']) ?>
                                        <?php if(!empty($row['diagnosa_tambahan'])): ?>
                                            <br><span class="diag-tambahan">Sekunder: <?= htmlspecialchars($row['diagnosa_tambahan']) ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><?= htmlspecialchars($row['stts_daftar']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['status_poli']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['status_lanjut']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['jenis_kasus'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($row['list_tindakan'] ?? '-') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <h6 class="mt-4 fw-bold text-kh-hijau border-kh-hijau pb-2">REKAPITULASI SENSUS</h6>
            <div class="row g-3">
                <div class="col-md-2">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-1">Status Daftar</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_daftar as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-1">Status Poli</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_poli as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-1">Status Lanjut</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_lanjut as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-1">Jenis Kasus Diagnosa</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_kasus as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="rekap-box rekap-total-box shadow-sm">
                        <span class="fw-bold text-light small d-block mb-1">Total Ringkasan</span>
                        <table class="table table-sm table-borderless text-white mb-0">
                            <tr><td>Laki-laki</td><td>: <?= $rekap_jk['L'] ?></td></tr>
                            <tr><td>Perempuan</td><td>: <?= $rekap_jk['P'] ?></td></tr>
                            <tr class="border-top">
                                <td class="fw-bold text-kh-oranye">Total Pasien</td>
                                <td>: <strong class="text-kh-oranye"><?= count($data ?? []) ?></strong></td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
            
            <div style="text-align:center; font-size:11px; color:#555; margin-top:30px; border-top:1px solid #ddd; padding-top:10px">
                © <?= date('Y') ?> <b>VIDI MEDIKA KONSULTAN IT</b>. SMART IT FOR HEALTH.
            </div>

        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>

<script>
$(document).ready(function() {
    $('#sensusTable').DataTable({
        pageLength: 50,
        scrollX: true,
        dom: '<"d-flex justify-content-between mb-2"Bf>rtip',
        buttons: [
            {
                extend: 'excelHtml5',
                text: 'Export ke Excel',
                className: 'btn btn-kh-oranye btn-sm fw-bold',
                title: 'DATA SENSUS HARIAN PASIEN RAWAT JALAN',
                messageTop: <?= json_encode($nama_instansi . "\nPeriode: " . date("d-m-Y", strtotime($tgl1)) . " s/d " . date("d-m-Y", strtotime($tgl2)) . "\n") ?>,
                messageBottom: '\n by: PT Vidi Medika Konsultan IT (Smart IT for Health)',
                filename: 'Sensus_Harian_Ralan_<?= htmlspecialchars($tgl1) ?>_sd_<?= htmlspecialchars($tgl2) ?>',
                exportOptions: { 
                    columns: ':visible',
                    format: {
                        body: function ( data, row, column, node ) {
                            return node.innerText || node.textContent;
                        }
                    }
                },
                customize: function (xlsx) {
                    var sheet = xlsx.xl.worksheets['sheet1.xml'];
                    var sheetData = sheet.getElementsByTagName('sheetData')[0];
                    var rows = sheetData.getElementsByTagName('row');
                    
                    var startRow = rows.length + 3; 

                    function getOrCreateRow(rowIndex) {
                        var rowNode = sheet.querySelector('row[r="' + rowIndex + '"]');
                        if (!rowNode) {
                            rowNode = sheet.createElement('row');
                            rowNode.setAttribute('r', rowIndex);
                            sheetData.appendChild(rowNode);
                        }
                        return rowNode;
                    }

                    function setCell(rowIndex, colLetter, value, isHeader) {
                        isHeader = isHeader || false;
                        var rowNode = getOrCreateRow(rowIndex);
                        var cellNode = sheet.createElement('c');
                        cellNode.setAttribute('r', colLetter + rowIndex);
                        cellNode.setAttribute('t', 'inlineStr');
                        
                        if (isHeader) {
                            cellNode.setAttribute('s', '2'); 
                        }

                        var isNode = sheet.createElement('is');
                        var tNode = sheet.createElement('t');
                        tNode.textContent = value;
                        
                        isNode.appendChild(tNode);
                        cellNode.appendChild(isNode);
                        rowNode.appendChild(cellNode);
                    }

                    // --- DATA REKAPITULASI GRID KE EXCEL ---
                    setCell(startRow, 'A', 'REKAPITULASI SENSUS HARIAN', true);
                    startRow += 2; 

                    var rekapDaftar = <?= json_encode($rekap_daftar) ?>;
                    var rekapPoli   = <?= json_encode($rekap_poli) ?>;
                    var rekapLanjut = <?= json_encode($rekap_lanjut) ?>;
                    var rekapKasus  = <?= json_encode($rekap_kasus) ?>;
                    var rekapJk     = <?= json_encode($rekap_jk) ?>;
                    var totalPasien = <?= count($data ?? []) ?>;

                    setCell(startRow, 'A', '[ Status Daftar ]', true);
                    setCell(startRow, 'D', '[ Status Poli ]', true);
                    setCell(startRow, 'G', '[ Status Lanjut ]', true);
                    setCell(startRow, 'J', '[ Jenis Kasus ]', true);
                    setCell(startRow, 'M', '[ Total Ringkasan ]', true);
                    
                    var pointerDaftar = startRow + 1;
                    var pointerPoli   = startRow + 1;
                    var pointerLanjut = startRow + 1;
                    var pointerKasus  = startRow + 1;
                    var pointerJk     = startRow + 1;

                    Object.keys(rekapDaftar).forEach(function(key) {
                        setCell(pointerDaftar, 'A', key);
                        setCell(pointerDaftar, 'B', ': ' + rekapDaftar[key]);
                        pointerDaftar++;
                    });

                    Object.keys(rekapPoli).forEach(function(key) {
                        setCell(pointerPoli, 'D', key);
                        setCell(pointerPoli, 'E', ': ' + rekapPoli[key]);
                        pointerPoli++;
                    });

                    Object.keys(rekapLanjut).forEach(function(key) {
                        setCell(pointerLanjut, 'G', key);
                        setCell(pointerLanjut, 'H', ': ' + rekapLanjut[key]);
                        pointerLanjut++;
                    });

                    Object.keys(rekapKasus).forEach(function(key) {
                        setCell(pointerKasus, 'J', key);
                        setCell(pointerKasus, 'K', ': ' + rekapKasus[key]);
                        pointerKasus++;
                    });

                    // Penulisan Rekap Jenis Kelamin & Total Pasien ke Excel
                    setCell(pointerJk, 'M', 'Laki-laki');
                    setCell(pointerJk, 'N', ': ' + rekapJk['L']);
                    pointerJk++;

                    setCell(pointerJk, 'M', 'Perempuan');
                    setCell(pointerJk, 'N', ': ' + rekapJk['P']);
                    pointerJk++;

                    setCell(pointerJk, 'M', 'Total Pasien', true);
                    setCell(pointerJk, 'N', ': ' + totalPasien, true);
                }
            }
        ]
    });
});
</script>

</body>
</html>
