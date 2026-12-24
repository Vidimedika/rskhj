<?php
/* RS KARTIKA HUSADA JATIASIH - Dashboard Monitoring Kunjungan IGD
   Update: Jan 2026
   Developer: Vidi Medika Konsultan IT
*/
require_once __DIR__ . '/auth.php';

/* ================= KONEKSI DATABASE ================= */
$host = "192.168.10.29";
$user = "root";
$pass = "1nternet";
$db   = "rskhj";

$conn = new mysqli($host, $user, $pass, $db);

if ($conn->connect_error) {
    die("Koneksi gagal: " . $conn->connect_error);
}

/* ================= LOGIKA EXPORT EXCEL ================= */
$isExport = isset($_GET['action']) && $_GET['action'] == 'export';
if ($isExport) {
    header("Content-type: application/vnd-ms-excel");
    header("Content-Disposition: attachment; filename=Monitoring_IGD_".date('YmdHis').".xls");
}

/* ================= AMBIL DATA MASTER ================= */
$list_dokter = $conn->query("SELECT kd_dokter, nm_dokter FROM dokter WHERE status='1' ORDER BY nm_dokter ASC");
$list_penjab = $conn->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC");

/* ================= FILTER DATA ================= */
$tgl_awal      = $_GET['tgl_awal'] ?? date('Y-m-d'); 
$tgl_akhir     = $_GET['tgl_akhir'] ?? date('Y-m-d');
$dokter        = $_GET['dokter'] ?? "";
$cara_bayar    = $_GET['cara_bayar'] ?? "";
$status_pasien = $_GET['status_pasien'] ?? ""; 
$limit         = 15;
$page          = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset        = ($page - 1) * $limit;

/* ================= QUERY UTAMA (OPTIMIZED) ================= */
$where = " AND (po.nm_poli LIKE '%IGD%' OR po.kd_poli IN ('IGDK','IGD'))"; 
$params = [$tgl_awal, $tgl_akhir];
$types  = "ss";

if ($dokter != "") { $where .= " AND d.kd_dokter=?"; $params[] = $dokter; $types .= "s"; }
if ($cara_bayar === "BPJS_ALL") {
    $where .= " AND pj.kd_pj IN ('143','208','380','489','494','495','496','BPJ')";
} elseif ($cara_bayar != "") {
    $where .= " AND pj.kd_pj=?";
    $params[] = $cara_bayar;
    $types .= "s";
}
if ($status_pasien != "") { $where .= " AND r.status_lanjut=?"; $params[] = $status_pasien; $types .= "s"; }

$sql = "
SELECT 
    r.no_rawat, r.no_rkm_medis, p.nm_pasien, d.kd_dokter, d.nm_dokter, po.nm_poli, pj.png_jawab,
    r.status_lanjut, r.jam_reg, r.tgl_registrasi,
    (SELECT MAX(s.no_sep) FROM bridging_sep s WHERE s.no_rawat = r.no_rawat) AS no_sep,
    pmi.diagnosis AS diagnosa,
    IF(pmi.no_rawat IS NOT NULL, 1, 0) AS ada_igd,
    IF(dti.no_rawat IS NOT NULL, 1, 0) AS ada_triase,
    IF(rp.no_rawat IS NOT NULL, 1, 0) AS ada_resume,
    EXISTS(SELECT 1 FROM periksa_lab pl WHERE pl.no_rawat = r.no_rawat) AS ada_lab,
    EXISTS(SELECT 1 FROM periksa_radiologi prad WHERE prad.no_rawat = r.no_rawat) AS ada_rad,
    EXISTS(SELECT 1 FROM berkas_digital_perawatan bdp WHERE bdp.no_rawat = r.no_rawat) AS ada_berkas,
    EXISTS(SELECT 1 FROM permintaan_ranap pran WHERE pran.no_rawat = r.no_rawat) AS ada_spr
FROM reg_periksa r
JOIN pasien p ON r.no_rkm_medis=p.no_rkm_medis
JOIN dokter d ON r.kd_dokter=d.kd_dokter
JOIN poliklinik po ON r.kd_poli=po.kd_poli
JOIN penjab pj ON r.kd_pj=pj.kd_pj
LEFT JOIN penilaian_medis_igd pmi ON r.no_rawat=pmi.no_rawat
LEFT JOIN data_triase_igd dti ON r.no_rawat=dti.no_rawat
LEFT JOIN resume_pasien rp ON r.no_rawat=rp.no_rawat
WHERE r.tgl_registrasi BETWEEN ? AND ?
    AND r.stts <> 'Batal' 
    $where 
ORDER BY r.tgl_registrasi ASC, r.jam_reg ASC"; 

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Error SQL Prepare: " . $conn->error);
}

$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$komponen = [
    "SEP" => "no_sep", "Medis IGD" => "ada_igd", "Triase" => "ada_triase",
    "Resume" => "ada_resume", "SPR/Ranap" => "ada_spr", "Lab" => "ada_lab",
    "Rad" => "ada_rad", "Berkas Digital" => "ada_berkas"
];

$all_rows    = [];
$grand_siap  = 0;
$grand_belum = 0;
$hit         = array_fill_keys(array_values($komponen), 0);
$rekap_dokter = [];
$tren_harian = [];

while ($row = $res->fetch_assoc()) {
    $is_bpjs = (stripos($row['png_jawab'], 'BPJS') !== false);
    $sep_ada = !empty($row['no_sep']) ? 1 : 0;
    
    $pembagi = $is_bpjs ? 4 : 3;
    $poin = ($is_bpjs ? $sep_ada : 0) + $row['ada_igd'] + $row['ada_triase'] + ($row['status_lanjut'] == "Ranap" ? $row['ada_spr'] : $row['ada_resume']);
    
    $persen = round(($poin / $pembagi) * 100);
    $siap = ($persen >= 100);
    if ($siap) $grand_siap++; else $grand_belum++;

    $kd_dokter = $row['kd_dokter'] ?? $row['nm_dokter'];
    if (!isset($rekap_dokter[$kd_dokter])) {
        $rekap_dokter[$kd_dokter] = [
            'nama' => $row['nm_dokter'],
            'total' => 0,
            'triase_sudah' => 0, 'triase_belum' => 0,
            'medis_sudah' => 0, 'medis_belum' => 0,
            'spr_sudah' => 0, 'spr_belum' => 0
        ];
    }
    $rekap_dokter[$kd_dokter]['total']++;
    $rekap_dokter[$kd_dokter][$row['ada_triase'] ? 'triase_sudah' : 'triase_belum']++;
    $rekap_dokter[$kd_dokter][$row['ada_igd'] ? 'medis_sudah' : 'medis_belum']++;
    $rekap_dokter[$kd_dokter][$row['ada_spr'] ? 'spr_sudah' : 'spr_belum']++;
    $rekap_dokter[$kd_dokter]['lengkap_tiga'] =
        ($rekap_dokter[$kd_dokter]['lengkap_tiga'] ?? 0)
        + (!empty($row['ada_triase']) && !empty($row['ada_igd']) && !empty($row['ada_spr']) ? 1 : 0);

    $tgl_tren = $row['tgl_registrasi'];
    if (!isset($tren_harian[$tgl_tren])) {
        $tren_harian[$tgl_tren] = ['total' => 0, 'triase' => 0, 'medis' => 0, 'spr' => 0, 'lengkap' => 0];
    }
    $tren_harian[$tgl_tren]['total']++;
    $tren_harian[$tgl_tren]['triase'] += !empty($row['ada_triase']) ? 1 : 0;
    $tren_harian[$tgl_tren]['medis'] += !empty($row['ada_igd']) ? 1 : 0;
    $tren_harian[$tgl_tren]['spr'] += !empty($row['ada_spr']) ? 1 : 0;
    $tren_harian[$tgl_tren]['lengkap'] += (!empty($row['ada_triase']) && !empty($row['ada_igd']) && !empty($row['ada_spr'])) ? 1 : 0;

    if ($is_bpjs && $sep_ada) $hit['no_sep']++;
    foreach (['ada_igd','ada_triase','ada_resume','ada_lab','ada_rad','ada_berkas','ada_spr'] as $k) {
        if ($row[$k]) $hit[$k]++;
    }

    $row['_is_bpjs'] = $is_bpjs;
    $row['_sep_ada'] = $sep_ada;
    $row['_persen']  = $persen;
    $row['_siap']    = $siap;
    $all_rows[]      = $row;
}

$total = count($all_rows);
$total_pages = max(1, (int)ceil($total / $limit));
if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}
$display_rows = $isExport ? $all_rows : array_slice($all_rows, $offset, $limit);

// Batch fetch Tindakan dari rawat_jl_dr hanya untuk baris yang ditampilkan
$tindakan_map = [];
if (!empty($display_rows)) {
    $display_rawats = array_values(array_unique(array_column($display_rows, 'no_rawat')));
    foreach (array_chunk($display_rawats, 500) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $chunk_types  = str_repeat('s', count($chunk));
        $sql_tind = "SELECT rjd.no_rawat,
                            GROUP_CONCAT(DISTINCT jp.nm_perawatan ORDER BY jp.nm_perawatan SEPARATOR ', ') AS tindakan
                     FROM rawat_jl_dr rjd
                     INNER JOIN jns_perawatan jp ON jp.kd_jenis_prw = rjd.kd_jenis_prw
                     WHERE rjd.no_rawat IN ($placeholders)
                     GROUP BY rjd.no_rawat";
        $stmt_tind = $conn->prepare($sql_tind);
        if ($stmt_tind) {
            $stmt_tind->bind_param($chunk_types, ...$chunk);
            $stmt_tind->execute();
            $res_tind = $stmt_tind->get_result();
            while ($tr = $res_tind->fetch_assoc()) {
                $tindakan_map[$tr['no_rawat']] = $tr['tindakan'];
            }
            $stmt_tind->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <?php if (!$isExport): ?>
    <meta http-equiv="refresh" content="60"> 
    <?php endif; ?>
    <title>Monitoring IGD - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        :root {
            --hijau-rs: #0a7c3b;
            --hijau-muda: #e8f5e9;
            --merah-rs: #d32f2f;
            --merah-muda: #ffebee;
            --oranye-rs: #e67e22;
        }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 11px; background: #f4f6f8; padding: 15px; margin: 0; }
        h2 { text-align: center; color: var(--hijau-rs); margin: 2px; text-transform: uppercase; }
        .filter-box { background: white; padding: 15px; border-radius: 8px; border: 1px solid #ddd; margin-bottom: 15px; display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; align-items: center; box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
        .btn-filter { background: var(--hijau-rs); color: white; border: none; padding: 6px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; }
        .btn-excel { background: #1d6f42; color: white; border: none; padding: 6px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; text-decoration: none; display: inline-block; }
        .btn-reset { background: #666; color: white; border: none; padding: 6px 15px; border-radius: 4px; cursor: pointer; text-decoration: none; }
        .scroll { overflow: auto; background: white; border: 1px solid #ccc; max-height: 650px; border-radius: 8px; }
        table { border-collapse: collapse; width: 100%; white-space: nowrap; }
        th { background: var(--hijau-rs); color: white; padding: 10px; border: 1px solid #08632f; }
        <?php if (!$isExport): ?>
        th { position: sticky; top: 0; z-index: 10; }
        <?php endif; ?>
        td { border: 1px solid #eee; padding: 8px 6px; text-align: center; }
        td.txt-left { text-align: left !important; }
        .lengkap { background-color: var(--hijau-muda) !important; color: #1b5e20 !important; font-weight: bold; }
        .kurang { background-color: var(--merah-muda) !important; color: #b71c1c !important; font-weight: bold; }
        .na-kolom { background-color: #f5f5f5; color: #aaa; }
        .stts-ranap { background: #673ab7; color: white; padding: 2px 5px; border-radius: 3px; font-weight: bold; }
        .stts-ralan { background: #0288d1; color: white; padding: 2px 5px; border-radius: 3px; font-weight: bold; }
        .footer-row { background: #eee; font-weight: bold; color: #333; }
        .pagination-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 12px; padding: 10px 15px; background: #fff; border: 1px solid #ddd; border-left: 4px solid var(--oranye-rs); border-radius: 6px; flex-wrap: wrap; gap: 10px; }
        .pagination-info { font-size: 12px; color: var(--hijau-rs); font-weight: bold; }
        .pagination-links { display: flex; gap: 6px; align-items: center; }
        .page-btn { padding: 6px 12px; border: 1px solid var(--hijau-rs); border-radius: 5px; text-decoration: none; color: var(--hijau-rs); font-weight: bold; font-size: 11px; background: #fff; transition: 0.2s; }
        .page-btn:hover { background: #fff3e0; border-color: var(--oranye-rs); color: #d35400; }
        .page-btn.active { background: var(--oranye-rs); border-color: var(--oranye-rs); color: #fff; }
        .page-btn.disabled { border-color: #cbd5e1; color: #94a3b8; pointer-events: none; background: #f8fafc; }
        .dashboard-kepatuhan { margin-top: 18px; }
        .dashboard-kepatuhan h3 { text-align: left; margin: 0 0 10px; }
        .dashboard-doctor-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 12px; margin-top: 12px; align-items: start; }
        .dashboard-card { background: #fff; border: 1px solid #d9e2ec; border-radius: 8px; padding: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.04); }
        .dashboard-card h4 { margin: 0 0 8px; color: var(--hijau-rs); font-size: 12px; }
        .dashboard-card .scroll { max-height: 360px; }
        .dashboard-note { color: #64748b; margin: 4px 0 10px; }
        .trend-bar { display: inline-block; vertical-align: middle; width: 90px; height: 10px; margin-right: 6px; background: #edf1f5; border-radius: 5px; overflow: hidden; }
        .trend-fill { display: block; height: 100%; border-radius: 5px; }
        .triase-fill { background: #159447; }
        .medis-fill { background: #1683c4; }
        .spr-fill { background: #e67e22; }
        .kepatuhan-chart-wrap { width: 100%; overflow-x: auto; margin: 8px 0 14px; }
        .kepatuhan-chart { display: block; width: 100%; min-width: 650px; height: auto; }
        .chart-axis-label { fill: #555; font: 10px Arial, sans-serif; }
        .chart-legend { fill: #555; font: 10px Arial, sans-serif; }
        .chart-bar-label { fill: #fff; font: bold 10px Arial, sans-serif; paint-order: stroke; stroke: rgba(0,0,0,.35); stroke-width: 2px; stroke-linejoin: round; }
        .chart-total-label { fill: #c65300; font: bold 10px Arial, sans-serif; paint-order: stroke; stroke: #fff; stroke-width: 3px; stroke-linejoin: round; }
        .document-chart-grid { display: grid; grid-template-columns: 1fr; gap: 10px; }
        .document-chart-card { border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px 2px; }
        .document-chart-card h4 { margin-bottom: 2px; }
        .doctor-chart-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
        .doctor-chart-card { border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px; }
        .doctor-chart-card h4 { margin-bottom: 4px; }
        .doctor-chart { display: block; width: 100%; min-width: 760px; height: auto; }
    </style>
</head>
<body>

<?php if (!$isExport): ?>
<?= rme_back_to_dashboard_bar() ?>
<h2><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h2>
<h2 style="font-size:14px; margin-bottom:15px;">Monitoring Kunjungan IGD</h2>

<form method="get" class="filter-box">
    Periode: <input type="date" name="tgl_awal" value="<?=$tgl_awal?>"> s/d 
    <input type="date" name="tgl_akhir" value="<?=$tgl_akhir?>">
    
    Dokter: 
    <select name="dokter">
        <option value=""> Semua Dokter </option>
        <?php while($d = $list_dokter->fetch_assoc()) echo "<option value='{$d['kd_dokter']}' ".($dokter==$d['kd_dokter']?'selected':'').">{$d['nm_dokter']}</option>"; ?>
    </select>

    Cara Bayar:
    <select name="cara_bayar">
        <option value=""> Semua Cara Bayar </option>
        <option value="BPJS_ALL" <?= $cara_bayar === 'BPJS_ALL' ? 'selected' : '' ?>>Semua BPJS (Gabungan)</option>
        <?php while($pj = $list_penjab->fetch_assoc()) echo "<option value='{$pj['kd_pj']}' ".($cara_bayar==$pj['kd_pj']?'selected':'').">{$pj['png_jawab']}</option>"; ?>
    </select>

    Status:
    <select name="status_pasien">
        <option value=""> Semua Status </option>
        <option value="Ralan" <?=$status_pasien=='Ralan'?'selected':''?>>Ralan (Pulang)</option>
        <option value="Ranap" <?=$status_pasien=='Ranap'?'selected':''?>>Ranap (Rawat Inap)</option>
    </select>

    <button type="submit" class="btn-filter">Filter Data</button>
    <a href="?action=export&tgl_awal=<?=$tgl_awal?>&tgl_akhir=<?=$tgl_akhir?>&dokter=<?=$dokter?>&cara_bayar=<?=$cara_bayar?>&status_pasien=<?=$status_pasien?>" class="btn-excel">Export Excel</a>
    <a href="?" class="btn-reset">Reset</a>
</form>
<?php else: ?>
    <center><h3>LAPORAN MONITORING IGD <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?><br>Periode: <?=$tgl_awal?> s/d <?=$tgl_akhir?></h3></center>
<?php endif; ?>

<div class="scroll">
    <table border="<?=$isExport ? '1' : '0'?>">
        <thead>
            <tr>
                <th>No</th><th>Tanggal</th><th>Jam</th><th>No. Rawat</th><th>No. RM</th>
                <th>Nama Pasien</th><th>Jenis Bayar</th><th>Status</th><th>Dokter</th>
                <th>Diagnosa</th><th>Tindakan</th>
                <?php foreach($komponen as $k=>$v) echo "<th>$k</th>"; ?>
                <th>%</th><th>Hasil</th>
            </tr>
        </thead>
        <tbody>
        <?php
        $no = $isExport ? 1 : ($offset + 1);
        foreach ($display_rows as $row) {
            $is_bpjs = $row['_is_bpjs'];
            $sep_ada = $row['_sep_ada'];
            $persen  = $row['_persen'];
            $siap    = $row['_siap'];

            $stts_class = ($row['status_lanjut'] == "Ranap") ? "stts-ranap" : "stts-ralan";
            $text_diagnosa = !empty(trim($row['diagnosa'] ?? '')) ? htmlspecialchars($row['diagnosa'], ENT_QUOTES, 'UTF-8') : '-';
            $raw_tindakan  = trim((string)($tindakan_map[$row['no_rawat']] ?? ''));
            $text_tindakan = $raw_tindakan !== '' ? htmlspecialchars($raw_tindakan, ENT_QUOTES, 'UTF-8') : '-';

            echo "<tr>
                <td>$no</td>
                <td>{$row['tgl_registrasi']}</td>
                <td>".substr($row['jam_reg'],0,8)."</td>
                <td style='mso-number-format:\"\@\";'>{$row['no_rawat']}</td>
                <td style='mso-number-format:\"\@\";'>{$row['no_rkm_medis']}</td>
                <td align='left'>{$row['nm_pasien']}</td>
                <td align='left'>{$row['png_jawab']}</td>
                <td><span class='".(!$isExport ? $stts_class : "")."'>".strtoupper($row['status_lanjut'])."</span></td>
                <td align='left'>{$row['nm_dokter']}</td>
                <td align='left' class='txt-left'>{$text_diagnosa}</td>
                <td align='left' class='txt-left'>{$text_tindakan}</td>";
            
            foreach($komponen as $lbl => $key){
                if($key == "no_sep" && !$is_bpjs) {
                    echo "<td class='na-kolom'>-</td>";
                } else {
                    $val = ($key == "no_sep") ? $sep_ada : $row[$key];
                    $c = $val ? 'lengkap' : 'kurang';
                    echo "<td class='".(!$isExport ? $c : "")."'>".($val ? 'Ada' : '-')."</td>";
                }
            }
            echo "<td>$persen%</td>
                  <td class='".(!$isExport ? ($siap ? 'lengkap' : 'kurang') : "")."'>".($siap ? 'SIAP' : 'BELUM')."</td>
            </tr>";
            $no++;
        }
        ?>
        </tbody>
        <tfoot>
            <tr class="footer-row">
                <td colspan="11" align="right">TOTAL BERKAS ADA (LENGKAP):</td>
                <?php foreach($komponen as $k=>$v) echo "<td>".$hit[$v]."</td>"; ?>
                <td colspan="2"><?=$grand_siap?> PASIEN SIAP</td>
            </tr>
            <tr class="footer-row">
                <td colspan="11" align="right">TOTAL BERKAS TIDAK ADA (KURANG):</td>
                <?php foreach($komponen as $k=>$v) echo "<td>".($total - $hit[$v])."</td>"; ?>
                <td colspan="2"><?=$grand_belum?> PASIEN KURANG</td>
            </tr>
        </tfoot>
    </table>
</div>

<?php if (!$isExport && $total > 0):
    $base_query = [
        'tgl_awal'      => $tgl_awal,
        'tgl_akhir'     => $tgl_akhir,
        'dokter'        => $dokter,
        'cara_bayar'    => $cara_bayar,
        'status_pasien' => $status_pasien
    ];
    $start_item = $offset + 1;
    $end_item   = min($offset + $limit, $total);
?>
<div class="pagination-bar">
    <div class="pagination-info">
        Menampilkan <?= $start_item ?> - <?= $end_item ?> dari <?= number_format($total, 0, ',', '.') ?> pasien IGD (Halaman <?= $page ?> dari <?= $total_pages ?>)
    </div>
    <div class="pagination-links">
        <a class="page-btn <?= ($page <= 1) ? 'disabled' : '' ?>" href="?<?= http_build_query(array_merge($base_query, ['page' => $page - 1])) ?>">&laquo; Prev</a>
        <?php
        $start_p = max(1, $page - 2);
        $end_p   = min($total_pages, $page + 2);
        for ($p = $start_p; $p <= $end_p; $p++):
        ?>
            <a class="page-btn <?= ($p == $page) ? 'active' : '' ?>" href="?<?= http_build_query(array_merge($base_query, ['page' => $p])) ?>"><?= $p ?></a>
        <?php endfor; ?>
        <a class="page-btn <?= ($page >= $total_pages) ? 'disabled' : '' ?>" href="?<?= http_build_query(array_merge($base_query, ['page' => $page + 1])) ?>">Next &raquo;</a>
    </div>
</div>
<?php endif; ?>

<h3>Rekapitulasi Kelengkapan per Dokter</h3>
<div class="scroll" style="max-height:300px; margin-bottom:15px;">
    <table border="<?=$isExport ? '1' : '0'?>">
        <thead>
            <tr>
                <th rowspan="2">Dokter</th><th rowspan="2">Total Pasien</th>
                <th colspan="2">Triase</th><th colspan="2">Awal Medis (Medis IGD)</th><th colspan="2">SPR</th>
            </tr>
            <tr><th>Sudah Diisi</th><th>Belum Diisi</th><th>Sudah Diisi</th><th>Belum Diisi</th><th>Sudah Diisi</th><th>Belum Diisi</th></tr>
        </thead>
        <tbody>
        <?php foreach ($rekap_dokter as $rekap): ?>
            <tr>
                <td class="txt-left"><?=htmlspecialchars($rekap['nama'])?></td>
                <td><?=$rekap['total']?></td>
                <td class="lengkap"><?=$rekap['triase_sudah']?></td><td class="kurang"><?=$rekap['triase_belum']?></td>
                <td class="lengkap"><?=$rekap['medis_sudah']?></td><td class="kurang"><?=$rekap['medis_belum']?></td>
                <td class="lengkap"><?=$rekap['spr_sudah']?></td><td class="kurang"><?=$rekap['spr_belum']?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rekap_dokter): ?><tr><td colspan="8">Tidak ada data</td></tr><?php endif; ?>
        </tbody>
        <?php if ($rekap_dokter): ?>
        <tfoot>
            <tr class="footer-row">
                <td class="txt-left">TOTAL</td>
                <td><?=$total?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'triase_sudah'))?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'triase_belum'))?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'medis_sudah'))?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'medis_belum'))?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'spr_sudah'))?></td>
                <td><?=array_sum(array_column($rekap_dokter, 'spr_belum'))?></td>
            </tr>
        </tfoot>
        <?php endif; ?>
    </table>
</div>

<section class="dashboard-kepatuhan">
    <h3>Dashboard Tren Kepatuhan Pengisian</h3>
    <div class="dashboard-card">
        <h4>Tren Harian Kepatuhan</h4>
        <p class="dashboard-note">Kunjungan lengkap berarti Triase, Awal Medis IGD, dan SPR seluruhnya terisi.</p>
        <?php
        $jumlah_hari = count($tren_harian);
        $maks_total = 0;
        foreach ($tren_harian as $item_tren) $maks_total = max($maks_total, $item_tren['total']);
        $skala_maks = max(5, (int)(ceil($maks_total / 5) * 5));
        $grafik_kiri = 52; $grafik_atas = 22; $grafik_tinggi = 205; $grafik_lebar = 820;
        $jarak_x = $jumlah_hari ? $grafik_lebar / $jumlah_hari : $grafik_lebar;
        ?>
        <div class="document-chart-grid">
        <?php
        $dokumen_grafik = [
            'Triase' => 'triase',
            'Awal Medis IGD' => 'medis',
            'SPR' => 'spr'
        ];
        foreach ($dokumen_grafik as $nama_dokumen => $field_dokumen):
        ?>
        <div class="document-chart-card">
            <h4>Tren Pengisian <?=htmlspecialchars($nama_dokumen)?></h4>
            <div class="kepatuhan-chart-wrap">
                <svg class="kepatuhan-chart" viewBox="0 0 900 285" role="img" aria-label="Tren <?=htmlspecialchars($nama_dokumen)?> terisi, belum diisi, dan total pasien per tanggal">
                    <?php for ($tick = 0; $tick <= 5; $tick++):
                        $nilai_tick = $skala_maks * $tick / 5;
                        $y_tick = $grafik_atas + $grafik_tinggi - ($grafik_tinggi * $tick / 5);
                    ?>
                        <line x1="<?=$grafik_kiri?>" y1="<?=$y_tick?>" x2="<?=$grafik_kiri + $grafik_lebar?>" y2="<?=$y_tick?>" stroke="#e5e7eb" stroke-width="1" />
                        <text x="<?=$grafik_kiri - 8?>" y="<?=$y_tick + 4?>" text-anchor="end" class="chart-axis-label"><?=round($nilai_tick)?></text>
                    <?php endfor; ?>
                    <?php
                    $titik_total = [];
                    $idx_hari = 0;
                    foreach ($tren_harian as $tgl => $item_tren):
                        $x_tengah = $grafik_kiri + ($idx_hari + 0.5) * $jarak_x;
                        $lebar_batang = min(42, $jarak_x * 0.68);
                        $y_dasar = $grafik_atas + $grafik_tinggi;
                        $sudah = $item_tren[$field_dokumen];
                        $belum = $item_tren['total'] - $sudah;
                        $tinggi_sudah = $grafik_tinggi * $sudah / $skala_maks;
                        $tinggi_belum = $grafik_tinggi * $belum / $skala_maks;
                        $y_sudah = $y_dasar - $tinggi_sudah;
                        $y_total = $y_dasar - ($grafik_tinggi * $item_tren['total'] / $skala_maks);
                        $label_sudah_y = $tinggi_sudah >= 14 ? $y_sudah + $tinggi_sudah / 2 + 3 : max($grafik_atas + 11, $y_sudah - 3);
                        $label_belum_y = $tinggi_belum >= 14 ? $y_total + $tinggi_belum / 2 + 3 : max($grafik_atas + 11, $y_total - 3);
                        $titik_total[] = round($x_tengah, 2).','.round($y_total, 2);
                        $label_tanggal = date('d/m', strtotime($tgl));
                    ?>
                        <rect x="<?=round($x_tengah - $lebar_batang / 2, 2)?>" y="<?=round($y_sudah, 2)?>" width="<?=round($lebar_batang, 2)?>" height="<?=round($tinggi_sudah, 2)?>" rx="3" fill="#28a745" />
                        <rect x="<?=round($x_tengah - $lebar_batang / 2, 2)?>" y="<?=round($y_total, 2)?>" width="<?=round($lebar_batang, 2)?>" height="<?=round($tinggi_belum, 2)?>" rx="3" fill="#e53935" />
                        <text x="<?=$x_tengah?>" y="<?=$label_sudah_y?>" text-anchor="middle" class="chart-bar-label"><?=$sudah?></text>
                        <text x="<?=$x_tengah?>" y="<?=$label_belum_y?>" text-anchor="middle" class="chart-bar-label"><?=$belum?></text>
                        <text x="<?=$x_tengah?>" y="<?=$y_dasar + 20?>" text-anchor="middle" class="chart-axis-label"><?=htmlspecialchars($label_tanggal)?></text>
                    <?php $idx_hari++; endforeach; ?>
                    <?php if ($titik_total): ?>
                        <polyline points="<?=implode(' ', $titik_total)?>" fill="none" stroke="#ff8617" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
                        <?php $idx_hari = 0; foreach ($tren_harian as $item_tren):
                            $x_tengah = $grafik_kiri + ($idx_hari + 0.5) * $jarak_x;
                            $y_total = $grafik_atas + $grafik_tinggi - ($grafik_tinggi * $item_tren['total'] / $skala_maks);
                        ?>
                            <circle cx="<?=$x_tengah?>" cy="<?=$y_total?>" r="3" fill="#fff" stroke="#ff8617" stroke-width="2" />
                            <text x="<?=$x_tengah?>" y="<?=$y_total - 7?>" text-anchor="middle" class="chart-total-label"><?=$item_tren['total']?></text>
                        <?php $idx_hari++; endforeach; ?>
                    <?php endif; ?>
                    <g class="chart-legend">
                        <rect x="300" y="5" width="12" height="12" fill="#28a745"/><text x="317" y="15">Sudah Diisi</text>
                        <rect x="410" y="5" width="12" height="12" fill="#e53935"/><text x="427" y="15">Belum Diisi</text>
                        <line x1="545" y1="11" x2="563" y2="11" stroke="#ff8617" stroke-width="2.5"/><text x="569" y="15">Total Pasien</text>
                    </g>
                </svg>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>

    <div class="dashboard-card" style="margin-top:12px;">
        <h4>Dokter dengan Kunjungan Belum Terisi Terbanyak</h4>
        <p class="dashboard-note">Grafik menampilkan 10 dokter dengan jumlah kunjungan belum terisi terbanyak untuk tiap dokumen. Tabel menampilkan angka lengkap.</p>
        <div class="doctor-chart-grid">
        <?php
        $grafik_dokter = [
            'Triase' => ['belum' => 'triase_belum', 'sudah' => 'triase_sudah'],
            'Awal Medis IGD' => ['belum' => 'medis_belum', 'sudah' => 'medis_sudah'],
            'SPR' => ['belum' => 'spr_belum', 'sudah' => 'spr_sudah']
        ];
        foreach ($grafik_dokter as $nama_dokumen => $field):
            $peringkat_dokter = array_values(array_filter($rekap_dokter, function ($dokter) use ($field) { return $dokter[$field['belum']] > 0; }));
            usort($peringkat_dokter, function ($a, $b) use ($field) { return $b[$field['belum']] <=> $a[$field['belum']]; });
            $peringkat_dokter = array_slice($peringkat_dokter, 0, 10);
            $maks_dokter = 0;
            foreach ($peringkat_dokter as $dokter) $maks_dokter = max($maks_dokter, $dokter['total']);
            $skala_dokter = max(5, (int)(ceil($maks_dokter / 5) * 5));
            $n_dokter = count($peringkat_dokter);
            $lebar_plot = 820;
            $spasi_dokter = $n_dokter ? $lebar_plot / $n_dokter : $lebar_plot;
        ?>
            <div class="doctor-chart-card">
                <h4>Belum Mengisi <?=htmlspecialchars($nama_dokumen)?></h4>
                <div class="kepatuhan-chart-wrap">
                    <svg class="doctor-chart" viewBox="0 0 920 390" role="img" aria-label="10 dokter dengan jumlah kunjungan <?=htmlspecialchars($nama_dokumen)?> belum diisi terbanyak">
                        <?php for ($tick = 0; $tick <= 5; $tick++): $y_tick = 35 + 235 - (235 * $tick / 5); ?>
                            <line x1="58" y1="<?=$y_tick?>" x2="888" y2="<?=$y_tick?>" stroke="#e5e7eb" />
                            <text x="50" y="<?=$y_tick + 4?>" text-anchor="end" class="chart-axis-label"><?=round($skala_dokter * $tick / 5)?></text>
                        <?php endfor; ?>
                        <?php
                        $titik_dokter = [];
                        foreach ($peringkat_dokter as $i => $dokter):
                            $x = 58 + ($i + 0.5) * $spasi_dokter;
                            $bw = min(44, $spasi_dokter * 0.62);
                            $base = 270;
                            $h_sudah = 235 * $dokter[$field['sudah']] / $skala_dokter;
                            $h_belum = 235 * $dokter[$field['belum']] / $skala_dokter;
                            $y_total = $base - 235 * $dokter['total'] / $skala_dokter;
                            $y_sudah = $base - $h_sudah;
                            $label_sudah_y = $h_sudah >= 14 ? $y_sudah + $h_sudah / 2 + 3 : max(46, $y_sudah - 3);
                            $label_belum_y = $h_belum >= 14 ? $y_total + $h_belum / 2 + 3 : max(46, $y_total - 3);
                            $titik_dokter[] = round($x, 2).','.round($y_total, 2);
                        ?>
                            <rect x="<?=round($x - $bw / 2, 2)?>" y="<?=round($y_sudah, 2)?>" width="<?=round($bw, 2)?>" height="<?=round($h_sudah, 2)?>" rx="3" fill="#28a745" />
                            <rect x="<?=round($x - $bw / 2, 2)?>" y="<?=round($y_total, 2)?>" width="<?=round($bw, 2)?>" height="<?=round($h_belum, 2)?>" rx="3" fill="#e53935" />
                            <text x="<?=$x?>" y="<?=$label_sudah_y?>" text-anchor="middle" class="chart-bar-label"><?=$dokter[$field['sudah']]?></text>
                            <text x="<?=$x?>" y="<?=$label_belum_y?>" text-anchor="middle" class="chart-bar-label"><?=$dokter[$field['belum']]?></text>
                            <text x="<?=$x?>" y="290" text-anchor="end" transform="rotate(-40 <?=$x?> 290)" class="chart-axis-label"><?=htmlspecialchars($dokter['nama'])?></text>
                        <?php endforeach; ?>
                        <?php if ($titik_dokter): ?>
                            <polyline points="<?=implode(' ', $titik_dokter)?>" fill="none" stroke="#ff8617" stroke-width="2.5" stroke-linejoin="round" />
                            <?php foreach ($peringkat_dokter as $i => $dokter): $x = 58 + ($i + 0.5) * $spasi_dokter; $y = 270 - 235 * $dokter['total'] / $skala_dokter; ?>
                                <circle cx="<?=$x?>" cy="<?=$y?>" r="3" fill="#fff" stroke="#ff8617" stroke-width="2" />
                                <text x="<?=$x?>" y="<?=$y - 7?>" text-anchor="middle" class="chart-total-label"><?=$dokter['total']?></text>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <g class="chart-legend">
                            <rect x="300" y="5" width="12" height="12" fill="#28a745"/><text x="317" y="15">Sudah Diisi</text>
                            <rect x="410" y="5" width="12" height="12" fill="#e53935"/><text x="427" y="15">Belum Diisi</text>
                            <line x1="545" y1="11" x2="563" y2="11" stroke="#ff8617" stroke-width="2.5"/><text x="569" y="15">Total Pasien</text>
                        </g>
                    </svg>
                </div>
                <table>
                    <thead><tr><th>Dokter</th><th>Total Pasien</th><th>Sudah Diisi</th><th>Belum Diisi</th></tr></thead>
                    <tbody>
                    <?php foreach ($peringkat_dokter as $dokter): ?>
                        <tr><td class="txt-left"><?=htmlspecialchars($dokter['nama'])?></td><td><?=$dokter['total']?></td><td class="lengkap"><?=$dokter[$field['sudah']]?></td><td class="kurang"><?=$dokter[$field['belum']]?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$peringkat_dokter): ?><tr><td colspan="4">Tidak ada kunjungan yang belum diisi</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if (!$isExport): ?>
<div style="text-align:center; font-size:10px; color:#888; margin-top:20px;">
    © 2026 <b>VIDI MEDIKA KONSULTAN IT</b> - Smart IT For Health 
</div>
<?php endif; ?>

</body>
</html>
