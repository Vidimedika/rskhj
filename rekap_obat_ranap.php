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

// 1. TANGKAP FILTER (Default hari ini)
$tgl1       = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-d');
$tgl2       = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}
$kd_poli    = trim($_GET['kd_poli'] ?? 'semua');
$kd_bangsal = trim($_GET['kd_bangsal'] ?? 'semua');
$kd_dokter  = trim($_GET['kd_dokter'] ?? 'semua');
$kd_pj      = trim($_GET['kd_pj'] ?? 'semua');
$keyword    = trim($_GET['keyword'] ?? '');
$tab        = trim($_GET['tab'] ?? 'pasien');
if (!in_array($tab, ['pasien', 'detail'], true)) {
    $tab = 'pasien';
}
$isExport   = (($_GET['action'] ?? '') === 'export');

$bpjs_codes = ['143', '208', '380', '489', '494', '495', '496', 'BPJ'];

$map_bangsal_match = [
    'lt3'     => ['ANGGREK', 'BOUGENVIL', 'MAWAR', 'JASMIN'],
    'lt3_vip' => ['LILY', 'MAGNO'],
    'lt2'     => ['SAKURA', '212', '213', '214', 'EDELWEIS', 'TULIP'],
    'icu'     => ['ICU', 'NICU', 'PICU'],
    'perina'  => ['PERINA'],
];

// 2. MASTER LOOKUP MAPS
$map_poli   = [];
$map_dokter = [];
$map_pj     = [];
$map_satuan = [];

foreach ($pdo->query("SELECT kd_poli, nm_poli FROM poliklinik ORDER BY nm_poli ASC") as $r) {
    $map_poli[$r['kd_poli']] = $r['nm_poli'];
}
foreach ($pdo->query("SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC") as $r) {
    $map_dokter[$r['kd_dokter']] = $r['nm_dokter'];
}
foreach ($pdo->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC") as $r) {
    $map_pj[$r['kd_pj']] = $r['png_jawab'];
}
foreach ($pdo->query("SELECT kode_sat, satuan FROM kodesatuan") as $r) {
    $map_satuan[$r['kode_sat']] = $r['satuan'];
}

// 3. QUERY UTAMA PEMBERIAN OBAT RANAP (INDEXED BY detail_pemberian_obat.tgl_perawatan)
$where  = [
    "dpo.tgl_perawatan BETWEEN :tgl1 AND :tgl2",
    "dpo.status = 'Ranap'",
];
$params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];

if ($kd_poli !== 'semua' && $kd_poli !== '') {
    $where[]           = "r.kd_poli = :kd_poli";
    $params['kd_poli'] = $kd_poli;
}
if ($kd_pj === 'BPJS_ALL') {
    $where[] = "r.kd_pj IN ('143','208','380','489','494','495','496','BPJ')";
} elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
    $where[]         = "r.kd_pj = :kd_pj";
    $params['kd_pj'] = $kd_pj;
}

$sql = "SELECT
            dpo.tgl_perawatan,
            dpo.jam,
            dpo.no_rawat,
            dpo.kode_brng,
            dpo.biaya_obat,
            SUM(dpo.jml) AS jml,
            SUM(dpo.embalase) AS embalase,
            SUM(dpo.tuslah) AS tuslah,
            SUM(dpo.total) AS total,
            r.no_rkm_medis,
            r.kd_poli,
            r.kd_dokter AS kd_dokter_reg,
            r.kd_pj,
            p.nm_pasien,
            db.nama_brng,
            db.kode_sat
        FROM detail_pemberian_obat dpo
        INNER JOIN reg_periksa r ON dpo.no_rawat = r.no_rawat
        INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
        INNER JOIN databarang db ON dpo.kode_brng = db.kode_brng
        WHERE " . implode(" AND ", $where) . "
        GROUP BY dpo.tgl_perawatan, dpo.jam, dpo.no_rawat, dpo.kode_brng, dpo.biaya_obat
        ORDER BY dpo.tgl_perawatan ASC, dpo.jam ASC, dpo.no_rawat ASC, db.nama_brng ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$raw_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 4. BATCH LOOKUP DOKTER PERESEP (resep_obat), DPJP FALLBACK, & KAMAR/BANGSAL RANAP
$resep_dok_exact = [];
$resep_dok_nr    = [];
$dpjp_fallback   = [];
$map_kamar_nr    = [];
$nr_set          = [];
foreach ($raw_items as $it) {
    $nr_set[$it['no_rawat']] = true;
}

if (!empty($nr_set)) {
    $nr_list = array_keys($nr_set);
    foreach (array_chunk($nr_list, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));

        // a) Dokter peresep dari resep_obat (ranap)
        $st_ro = $pdo->prepare("SELECT no_rawat, tgl_perawatan, jam, kd_dokter
                                FROM resep_obat
                                WHERE no_rawat IN ($ph) AND status = 'ranap'
                                ORDER BY tgl_perawatan ASC, jam ASC");
        $st_ro->execute($chunk);
        while ($ro = $st_ro->fetch(PDO::FETCH_ASSOC)) {
            $k = $ro['no_rawat'] . '|' . $ro['tgl_perawatan'] . '|' . $ro['jam'];
            if (!empty($ro['kd_dokter'])) {
                $resep_dok_exact[$k] = $ro['kd_dokter'];
                if (!isset($resep_dok_nr[$ro['no_rawat']])) {
                    $resep_dok_nr[$ro['no_rawat']] = $ro['kd_dokter'];
                }
            }
        }

        // b) Fallback DPJP Ranap
        $st_dp = $pdo->prepare("SELECT no_rawat, kd_dokter FROM dpjp_ranap WHERE no_rawat IN ($ph)");
        $st_dp->execute($chunk);
        while ($dp = $st_dp->fetch(PDO::FETCH_ASSOC)) {
            if (!isset($dpjp_fallback[$dp['no_rawat']]) && !empty($dp['kd_dokter'])) {
                $dpjp_fallback[$dp['no_rawat']] = $dp['kd_dokter'];
            }
        }

        // c) Kamar & Bangsal terakhir di kamar_inap
        $st_ki = $pdo->prepare("SELECT ki.no_rawat,
                                       SUBSTRING_INDEX(GROUP_CONCAT(k.kd_kamar ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS kd_kamar,
                                       SUBSTRING_INDEX(GROUP_CONCAT(k.kd_bangsal ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS kd_bangsal,
                                       SUBSTRING_INDEX(GROUP_CONCAT(b.nm_bangsal ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) AS nm_bangsal
                                FROM kamar_inap ki
                                INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                                INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                                WHERE ki.no_rawat IN ($ph)
                                GROUP BY ki.no_rawat");
        $st_ki->execute($chunk);
        while ($ki = $st_ki->fetch(PDO::FETCH_ASSOC)) {
            $map_kamar_nr[$ki['no_rawat']] = $ki;
        }
    }
}

// Pastikan nama dokter non-aktif yang meresepkan tetap terbaca
$missing_dok = [];
foreach ($raw_items as $it) {
    $k = $it['no_rawat'] . '|' . $it['tgl_perawatan'] . '|' . $it['jam'];
    $kd_d = $resep_dok_exact[$k]
        ?? ($resep_dok_nr[$it['no_rawat']]
        ?? ($dpjp_fallback[$it['no_rawat']] ?? $it['kd_dokter_reg']));
    if ($kd_d !== '' && !isset($map_dokter[$kd_d])) {
        $missing_dok[$kd_d] = true;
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
}

function matchUnitRanap($kd_bangsal_filter, $kamar_info, $map_bangsal_match) {
    if ($kd_bangsal_filter === 'semua' || !isset($map_bangsal_match[$kd_bangsal_filter])) {
        return true;
    }
    $kd_k = strtoupper((string)($kamar_info['kd_kamar'] ?? ''));
    $kd_b = strtoupper((string)($kamar_info['kd_bangsal'] ?? ''));
    if ($kd_bangsal_filter === 'icu' && in_array($kd_b, ['ICU', 'NICU', 'PICU'], true)) {
        return true;
    }
    if ($kd_bangsal_filter === 'perina' && $kd_b === 'SAL') {
        return true;
    }
    foreach ($map_bangsal_match[$kd_bangsal_filter] as $needle) {
        if (strpos($kd_k, $needle) !== false) {
            return true;
        }
    }
    return false;
}

// 5. FILTER DOKTER / UNIT / KEYWORD & AGREGASI PER PASIEN, PER DOKTER, PER ASAL POLI
$detail_rows   = [];
$rekap_pasien  = [];
$rekap_dokter  = [];
$rekap_poli    = [];
$total_item    = 0;
$total_qty     = 0.0;
$total_biaya   = 0.0;
$kw_lower      = mb_strtolower($keyword, 'UTF-8');

foreach ($raw_items as $it) {
    $k      = $it['no_rawat'] . '|' . $it['tgl_perawatan'] . '|' . $it['jam'];
    $kd_dok = $resep_dok_exact[$k]
        ?? ($resep_dok_nr[$it['no_rawat']]
        ?? ($dpjp_fallback[$it['no_rawat']] ?? $it['kd_dokter_reg']));

    if ($kd_dokter !== 'semua' && $kd_dokter !== '' && $kd_dok !== $kd_dokter) {
        continue;
    }

    $kamar_info = $map_kamar_nr[$it['no_rawat']] ?? ['kd_kamar' => '-', 'kd_bangsal' => '', 'nm_bangsal' => '-'];
    if (!matchUnitRanap($kd_bangsal, $kamar_info, $map_bangsal_match)) {
        continue;
    }

    $nm_dok    = $map_dokter[$kd_dok] ?? ($kd_dok ?: '-');
    $nm_poli   = $map_poli[$it['kd_poli']] ?? ($it['kd_poli'] ?: '-');
    $nm_pj     = $map_pj[$it['kd_pj']] ?? ($it['kd_pj'] ?: '-');
    $satuan    = $map_satuan[$it['kode_sat']] ?? ($it['kode_sat'] ?: '');
    $ruang_str = ($kamar_info['kd_kamar'] !== '-')
        ? ($kamar_info['kd_kamar'] . ' - ' . $kamar_info['nm_bangsal'])
        : '-';

    if ($kw_lower !== '') {
        $hay = mb_strtolower(
            $it['no_rawat'] . ' ' . $it['no_rkm_medis'] . ' ' . $it['nm_pasien'] . ' ' . $it['nama_brng'] . ' ' . $nm_dok . ' ' . $nm_poli . ' ' . $ruang_str,
            'UTF-8'
        );
        if (mb_strpos($hay, $kw_lower) === false) {
            continue;
        }
    }

    $jml = (float)$it['jml'];
    $tot = (float)$it['total'];

    $it['kd_dokter_resep'] = $kd_dok;
    $it['nm_dokter_resep'] = $nm_dok;
    $it['nm_poli']         = $nm_poli;
    $it['ruang_ranap']     = $ruang_str;
    $it['png_jawab']       = $nm_pj;
    $it['satuan']          = $satuan;
    $detail_rows[]         = $it;

    $total_item++;
    $total_qty   += $jml;
    $total_biaya += $tot;

    // Agregasi per pasien (per no_rawat)
    $nr = $it['no_rawat'];
    if (!isset($rekap_pasien[$nr])) {
        $rekap_pasien[$nr] = [
            'tgl_awal'     => $it['tgl_perawatan'],
            'tgl_akhir'    => $it['tgl_perawatan'],
            'no_rawat'     => $nr,
            'no_rkm_medis' => $it['no_rkm_medis'],
            'nm_pasien'    => $it['nm_pasien'],
            'png_jawab'    => $nm_pj,
            'nm_poli'      => $nm_poli,
            'ruang_ranap'  => $ruang_str,
            'dokters'      => [],
            'obat_map'     => [],
            'jml_item'     => 0,
            'total_qty'    => 0.0,
            'total_biaya'  => 0.0,
        ];
    }
    if ($it['tgl_perawatan'] < $rekap_pasien[$nr]['tgl_awal']) $rekap_pasien[$nr]['tgl_awal'] = $it['tgl_perawatan'];
    if ($it['tgl_perawatan'] > $rekap_pasien[$nr]['tgl_akhir']) $rekap_pasien[$nr]['tgl_akhir'] = $it['tgl_perawatan'];
    $rekap_pasien[$nr]['dokters'][$nm_dok] = true;

    $ob_key = $it['kode_brng'];
    if (!isset($rekap_pasien[$nr]['obat_map'][$ob_key])) {
        $rekap_pasien[$nr]['obat_map'][$ob_key] = [
            'nama'   => $it['nama_brng'],
            'satuan' => $satuan,
            'jml'    => 0.0,
            'total'  => 0.0,
        ];
    }
    $rekap_pasien[$nr]['obat_map'][$ob_key]['jml']   += $jml;
    $rekap_pasien[$nr]['obat_map'][$ob_key]['total'] += $tot;
    $rekap_pasien[$nr]['jml_item']    = count($rekap_pasien[$nr]['obat_map']);
    $rekap_pasien[$nr]['total_qty']  += $jml;
    $rekap_pasien[$nr]['total_biaya']+= $tot;

    // Rekap per Dokter Peresep
    if (!isset($rekap_dokter[$nm_dok])) {
        $rekap_dokter[$nm_dok] = ['pasien_set' => [], 'item' => 0, 'qty' => 0.0, 'total' => 0.0];
    }
    $rekap_dokter[$nm_dok]['pasien_set'][$nr] = true;
    $rekap_dokter[$nm_dok]['item']++;
    $rekap_dokter[$nm_dok]['qty']   += $jml;
    $rekap_dokter[$nm_dok]['total'] += $tot;

    // Rekap per Asal Poli
    if (!isset($rekap_poli[$nm_poli])) {
        $rekap_poli[$nm_poli] = ['pasien_set' => [], 'item' => 0, 'qty' => 0.0, 'total' => 0.0];
    }
    $rekap_poli[$nm_poli]['pasien_set'][$nr] = true;
    $rekap_poli[$nm_poli]['item']++;
    $rekap_poli[$nm_poli]['qty']   += $jml;
    $rekap_poli[$nm_poli]['total'] += $tot;
}

uasort($rekap_dokter, function ($a, $b) { return $b['total'] <=> $a['total']; });
uasort($rekap_poli, function ($a, $b) { return $b['total'] <=> $a['total']; });

$total_pasien = count($rekap_pasien);
$avg_biaya    = $total_pasien > 0 ? ($total_biaya / $total_pasien) : 0.0;

function fmtQty($q) {
    $q = (float)$q;
    return (floor($q) == $q) ? number_format($q, 0, ',', '.') : number_format($q, 2, ',', '.');
}

// 6. EXPORT EXCEL
if ($isExport) {
    $fname = ($tab === 'detail')
        ? "Detail_Obat_Pasien_Ranap_{$tgl1}_sd_{$tgl2}.xls"
        : "Rekap_Obat_Per_Pasien_Ranap_{$tgl1}_sd_{$tgl2}.xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=" . $fname);
    header("Pragma: no-cache");
    header("Expires: 0");
    ?>
    <html>
    <head><meta charset="UTF-8"></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h3>
        <h4><?= $tab === 'detail' ? 'DETAIL PEMBERIAN OBAT PASIEN RAWAT INAP' : 'REKAP OBAT PER PASIEN RAWAT INAP' ?></h4>
        <p>Periode: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?> | Total Pasien: <?= $total_pasien ?> | Total Biaya: Rp <?= number_format($total_biaya, 0, ',', '.') ?></p>

        <?php if ($tab === 'detail'): ?>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th>No</th>
                    <th>Tgl</th>
                    <th>Jam</th>
                    <th>No. Rawat</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>Jenis Bayar</th>
                    <th>Asal Poli</th>
                    <th>Kamar / Bangsal</th>
                    <th>Dokter Peresep</th>
                    <th>Nama Obat</th>
                    <th>Satuan</th>
                    <th>Jml</th>
                    <th>Harga</th>
                    <th>Embalase+Tuslah</th>
                    <th>Total (Rp)</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($detail_rows as $r): ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td><?= htmlspecialchars($r['tgl_perawatan']) ?></td>
                    <td><?= htmlspecialchars($r['jam']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                    <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                    <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                    <td><?= htmlspecialchars($r['nm_poli']) ?></td>
                    <td><?= htmlspecialchars($r['ruang_ranap']) ?></td>
                    <td><?= htmlspecialchars($r['nm_dokter_resep']) ?></td>
                    <td><?= htmlspecialchars($r['nama_brng']) ?></td>
                    <td><?= htmlspecialchars($r['satuan']) ?></td>
                    <td><?= $r['jml'] ?></td>
                    <td><?= $r['biaya_obat'] ?></td>
                    <td><?= $r['embalase'] + $r['tuslah'] ?></td>
                    <td><?= $r['total'] ?></td>
                </tr>
                <?php endforeach; ?>
                <tr style="background:#fff3e0; font-weight:bold;">
                    <td colspan="12" align="right">TOTAL KESELURUHAN</td>
                    <td><?= $total_qty ?></td>
                    <td colspan="2"></td>
                    <td><?= $total_biaya ?></td>
                </tr>
            </tbody>
        </table>
        <?php else: ?>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th>No</th>
                    <th>Tgl</th>
                    <th>No. Rawat</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>Jenis Bayar</th>
                    <th>Asal Poli</th>
                    <th>Kamar / Bangsal</th>
                    <th>Dokter Peresep</th>
                    <th>Rincian Obat &amp; Jumlah</th>
                    <th>Jml Jenis Obat</th>
                    <th>Total Qty</th>
                    <th>Total Biaya (Rp)</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($rekap_pasien as $rp):
                    $dok_str = implode(' | ', array_keys($rp['dokters']));
                    $ob_parts = [];
                    foreach ($rp['obat_map'] as $ob) {
                        $ob_parts[] = $ob['nama'] . ' (' . fmtQty($ob['jml']) . ($ob['satuan'] ? ' ' . $ob['satuan'] : '') . ')';
                    }
                    $tgl_str = ($rp['tgl_awal'] === $rp['tgl_akhir']) ? $rp['tgl_awal'] : ($rp['tgl_awal'] . ' s/d ' . $rp['tgl_akhir']);
                ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td><?= htmlspecialchars($tgl_str) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($rp['no_rawat']) ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($rp['no_rkm_medis']) ?></td>
                    <td><?= htmlspecialchars($rp['nm_pasien']) ?></td>
                    <td><?= htmlspecialchars($rp['png_jawab']) ?></td>
                    <td><?= htmlspecialchars($rp['nm_poli']) ?></td>
                    <td><?= htmlspecialchars($rp['ruang_ranap']) ?></td>
                    <td><?= htmlspecialchars($dok_str) ?></td>
                    <td><?= htmlspecialchars(implode('; ', $ob_parts)) ?></td>
                    <td><?= $rp['jml_item'] ?></td>
                    <td><?= $rp['total_qty'] ?></td>
                    <td><?= $rp['total_biaya'] ?></td>
                </tr>
                <?php endforeach; ?>
                <tr style="background:#fff3e0; font-weight:bold;">
                    <td colspan="10" align="right">TOTAL KESELURUHAN</td>
                    <td><?= $total_pasien ?> Pasien</td>
                    <td><?= $total_qty ?></td>
                    <td><?= $total_biaya ?></td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

$base_params = [
    'tgl1'       => $tgl1,
    'tgl2'       => $tgl2,
    'kd_poli'    => $kd_poli,
    'kd_bangsal' => $kd_bangsal,
    'kd_dokter'  => $kd_dokter,
    'kd_pj'      => $kd_pj,
    'keyword'    => $keyword,
];
$export_pasien_url = '?' . http_build_query(array_merge($base_params, ['action' => 'export', 'tab' => 'pasien']));
$export_detail_url = '?' . http_build_query(array_merge($base_params, ['action' => 'export', 'tab' => 'detail']));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap Obat Per Pasien Ranap - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f7f5; font-size: 0.79rem; padding-bottom: 50px; }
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
        .kpi-card.kpi-oranye { border-left-color: #f58220; }
        .kpi-card.kpi-hijau2 { border-left-color: #15803d; }
        .kpi-card.kpi-biru { border-left-color: #0284c7; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.4px; }
        .kpi-val { font-size: 1.5rem; font-weight: 800; line-height: 1.2; margin: 2px 0; color: #0f6e3a; }
        .kpi-oranye .kpi-val { color: #d96b0b; }
        .kpi-biru .kpi-val { color: #0369a1; }
        .kpi-sub { font-size: 0.72rem; color: #64748b; }
        .panel-box {
            background: #fff; border: 1px solid #dce5df; border-top: 3.5px solid #0f6e3a;
            border-radius: 10px; padding: 14px 16px; height: 100%; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .panel-box.panel-oranye { border-top-color: #f58220; }
        .panel-title { font-size: 0.85rem; font-weight: 800; color: #0f6e3a; text-transform: uppercase; margin-bottom: 10px; }
        .panel-oranye .panel-title { color: #c25906; }
        .table thead th { background-color: #0f6e3a; color: #fff; vertical-align: middle; font-size: 0.73rem; white-space: nowrap; }
        .btn-kh-hijau { background-color: #0f6e3a; color: #fff; border: none; font-weight: 600; }
        .btn-kh-hijau:hover { background-color: #0b512b; color: #fff; }
        .btn-kh-oranye { background-color: #f58220; color: #fff; border: none; font-weight: 600; }
        .btn-kh-oranye:hover { background-color: #d96b0b; color: #fff; }
        .obat-pill {
            display: inline-block; background: #f0faf4; color: #0b512b; border: 1px solid #c3e6d1;
            border-radius: 4px; padding: 2px 6px; margin: 2px 3px 2px 0; font-size: 0.72rem; line-height: 1.3;
        }
        .obat-pill strong { color: #c25906; }
        .poli-badge {
            display: inline-block; background: #fff3e0; color: #b45309; border: 1px solid #fcd39d;
            border-radius: 6px; padding: 2px 7px; font-size: 0.72rem; font-weight: 700;
        }
        .ruang-badge {
            display: inline-block; background: #e8f5e9; color: #0f6e3a; border: 1px solid #b7e1cd;
            border-radius: 6px; padding: 2px 7px; font-size: 0.71rem; font-weight: 600;
        }
        .rekap-scroll { max-height: 320px; overflow-y: auto; }
        .nav-tabs .nav-link { font-weight: 700; color: #0f6e3a; }
        .nav-tabs .nav-link.active { background: #0f6e3a; color: #fff; border-color: #0f6e3a; }
    </style>
</head>
<body>
<?= rme_back_to_dashboard_bar() ?>

<div class="container-fluid px-3 px-md-4 mt-2">
    <div class="header-title d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-capsule-pill me-2"></i>Rekap Obat Per Pasien Rawat Inap</h5>
            <small class="opacity-75"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Farmasi (Dokter Peresep, Asal Poli &amp; Ruang Ranap)</small>
        </div>
        <div>
            <span class="badge bg-light text-success fs-6 px-3 py-2">
                Periode: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?>
            </span>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="tab" id="activeTabInput" value="<?= htmlspecialchars($tab) ?>">
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dari Tanggal</label>
                <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Sampai Tanggal</label>
                <input type="date" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Asal Poli</label>
                <select name="kd_poli" class="form-select form-select-sm">
                    <option value="semua">- Semua Asal Poli -</option>
                    <?php foreach ($map_poli as $kp => $np): ?>
                        <option value="<?= htmlspecialchars($kp) ?>" <?= $kd_poli === $kp ? 'selected' : '' ?>><?= htmlspecialchars($np) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Unit / Lantai Ranap</label>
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
                <label class="form-label fw-bold text-success mb-1 small">Dokter Peresep</label>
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
            <div class="col-12 col-md-4">
                <label class="form-label fw-bold text-success mb-1 small">Cari Pasien / Obat / Kamar</label>
                <input type="text" name="keyword" class="form-control form-control-sm" value="<?= htmlspecialchars($keyword) ?>" placeholder="Nama / RM / No. Rawat / Nama Obat / Kamar">
            </div>
            <div class="col-12 col-md-8 d-flex flex-wrap gap-2 justify-content-md-end mt-2 mt-md-0">
                <button type="submit" class="btn btn-sm btn-kh-hijau px-3"><i class="bi bi-funnel-fill me-1"></i>Tampilkan</button>
                <a href="<?= htmlspecialchars($export_pasien_url) ?>" class="btn btn-sm btn-kh-oranye px-3"><i class="bi bi-file-earmark-excel-fill me-1"></i>Excel Rekap Pasien</a>
                <a href="<?= htmlspecialchars($export_detail_url) ?>" class="btn btn-sm btn-outline-success px-3"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel Detail Obat</a>
                <a href="rekap_obat_ranap.php" class="btn btn-sm btn-outline-secondary px-3">Reset</a>
            </div>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="kpi-label"><i class="bi bi-hospital-fill me-1"></i>Total Pasien Ranap</div>
                <div class="kpi-val"><?= number_format($total_pasien, 0, ',', '.') ?></div>
                <div class="kpi-sub">Pasien menerima obat pada periode</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-oranye">
                <div class="kpi-label"><i class="bi bi-capsule-pill me-1"></i>Total Item &amp; Qty Obat</div>
                <div class="kpi-val"><?= number_format($total_item, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">item</small></div>
                <div class="kpi-sub">Total Qty: <strong><?= fmtQty($total_qty) ?></strong> satuan</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-hijau2">
                <div class="kpi-label"><i class="bi bi-cash-stack me-1"></i>Total Biaya Obat</div>
                <div class="kpi-val">Rp <?= number_format($total_biaya, 0, ',', '.') ?></div>
                <div class="kpi-sub">Termasuk embalase &amp; tuslah</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-biru">
                <div class="kpi-label"><i class="bi bi-calculator me-1"></i>Rata-rata / Pasien</div>
                <div class="kpi-val">Rp <?= number_format($avg_biaya, 0, ',', '.') ?></div>
                <div class="kpi-sub">Rata-rata biaya obat per pasien</div>
            </div>
        </div>
    </div>

    <!-- REKAP DOKTER PERESEP & ASAL POLI -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-6">
            <div class="panel-box">
                <div class="panel-title"><i class="bi bi-person-vcard me-1"></i>Rekap Per Dokter Peresep</div>
                <div class="rekap-scroll">
                    <table class="table table-sm table-bordered table-hover mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" width="38">No</th>
                                <th>Dokter Peresep</th>
                                <th class="text-center" width="75">Pasien</th>
                                <th class="text-center" width="75">Item</th>
                                <th class="text-end" width="120">Total (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $nd = 1; foreach ($rekap_dokter as $nm_d => $vd): ?>
                            <tr>
                                <td class="text-center"><?= $nd++ ?></td>
                                <td class="fw-semibold text-success"><?= htmlspecialchars($nm_d) ?></td>
                                <td class="text-center fw-bold"><?= number_format(count($vd['pasien_set']), 0, ',', '.') ?></td>
                                <td class="text-center"><?= number_format($vd['item'], 0, ',', '.') ?></td>
                                <td class="text-end fw-bold">Rp <?= number_format($vd['total'], 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rekap_dokter)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">Tidak ada data</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="panel-box panel-oranye">
                <div class="panel-title"><i class="bi bi-building me-1"></i>Rekap Per Asal Poli</div>
                <div class="rekap-scroll">
                    <table class="table table-sm table-bordered table-hover mb-0">
                        <thead>
                            <tr>
                                <th class="text-center" width="38">No</th>
                                <th>Asal Poli</th>
                                <th class="text-center" width="75">Pasien</th>
                                <th class="text-center" width="75">Item</th>
                                <th class="text-end" width="120">Total (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $np = 1; foreach ($rekap_poli as $nm_p => $vp): ?>
                            <tr>
                                <td class="text-center"><?= $np++ ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($nm_p) ?></td>
                                <td class="text-center fw-bold"><?= number_format(count($vp['pasien_set']), 0, ',', '.') ?></td>
                                <td class="text-center"><?= number_format($vp['item'], 0, ',', '.') ?></td>
                                <td class="text-end fw-bold">Rp <?= number_format($vp['total'], 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rekap_poli)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">Tidak ada data</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- TABS REKAP PER PASIEN & DETAIL OBAT -->
    <div class="panel-box">
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item">
                <button class="nav-link <?= $tab === 'pasien' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#panePasien" type="button" onclick="document.getElementById('activeTabInput').value='pasien'">
                    <i class="bi bi-person-lines-fill me-1"></i>Rekap Per Pasien (<?= number_format($total_pasien, 0, ',', '.') ?>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link <?= $tab === 'detail' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#paneDetail" type="button" onclick="document.getElementById('activeTabInput').value='detail'">
                    <i class="bi bi-list-ul me-1"></i>Detail Item Obat (<?= number_format($total_item, 0, ',', '.') ?>)
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- TAB 1: REKAP PER PASIEN -->
            <div class="tab-pane fade <?= $tab === 'pasien' ? 'show active' : '' ?>" id="panePasien">
                <div class="table-responsive">
                    <table id="tblPasien" class="table table-sm table-bordered table-striped table-hover w-100">
                        <thead>
                            <tr>
                                <th class="text-center">No</th>
                                <th>Tanggal</th>
                                <th>No. Rawat</th>
                                <th>No. RM</th>
                                <th>Nama Pasien</th>
                                <th>Jenis Bayar</th>
                                <th>Asal Poli</th>
                                <th>Kamar / Bangsal</th>
                                <th>Dokter Peresep</th>
                                <th style="min-width:280px;">Daftar Obat &amp; Jumlah</th>
                                <th class="text-center">Item</th>
                                <th class="text-end">Total Biaya (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no = 1; foreach ($rekap_pasien as $rp):
                                $dok_str = implode(' | ', array_keys($rp['dokters']));
                                $tgl_disp = ($rp['tgl_awal'] === $rp['tgl_akhir'])
                                    ? date('d/m/Y', strtotime($rp['tgl_awal']))
                                    : (date('d/m/Y', strtotime($rp['tgl_awal'])) . ' - ' . date('d/m/Y', strtotime($rp['tgl_akhir'])));
                            ?>
                            <tr>
                                <td class="text-center"><?= $no++ ?></td>
                                <td class="text-nowrap"><?= $tgl_disp ?></td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($rp['no_rawat']) ?></td>
                                <td class="font-monospace fw-bold text-success"><?= htmlspecialchars($rp['no_rkm_medis']) ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($rp['nm_pasien']) ?></td>
                                <td><?= htmlspecialchars($rp['png_jawab']) ?></td>
                                <td><span class="poli-badge"><?= htmlspecialchars($rp['nm_poli']) ?></span></td>
                                <td><span class="ruang-badge"><?= htmlspecialchars($rp['ruang_ranap']) ?></span></td>
                                <td class="fw-semibold text-success"><?= htmlspecialchars($dok_str) ?></td>
                                <td>
                                    <?php foreach ($rp['obat_map'] as $ob): ?>
                                        <span class="obat-pill">
                                            <?= htmlspecialchars($ob['nama']) ?>
                                            <strong>(<?= fmtQty($ob['jml']) ?><?= $ob['satuan'] ? ' ' . htmlspecialchars($ob['satuan']) : '' ?>)</strong>
                                        </span>
                                    <?php endforeach; ?>
                                </td>
                                <td class="text-center fw-bold"><?= $rp['jml_item'] ?></td>
                                <td class="text-end fw-bold text-nowrap">Rp <?= number_format($rp['total_biaya'], 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- TAB 2: DETAIL ITEM OBAT -->
            <div class="tab-pane fade <?= $tab === 'detail' ? 'show active' : '' ?>" id="paneDetail">
                <div class="table-responsive">
                    <table id="tblDetail" class="table table-sm table-bordered table-striped table-hover w-100">
                        <thead>
                            <tr>
                                <th class="text-center">No</th>
                                <th>Tgl &amp; Jam</th>
                                <th>No. Rawat</th>
                                <th>No. RM</th>
                                <th>Nama Pasien</th>
                                <th>Jenis Bayar</th>
                                <th>Asal Poli</th>
                                <th>Kamar / Bangsal</th>
                                <th>Dokter Peresep</th>
                                <th>Nama Obat</th>
                                <th class="text-center">Jml</th>
                                <th class="text-end">Harga</th>
                                <th class="text-end">Emb+Tus</th>
                                <th class="text-end">Total (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no2 = 1; foreach ($detail_rows as $r): ?>
                            <tr>
                                <td class="text-center"><?= $no2++ ?></td>
                                <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tgl_perawatan'])) ?> <small class="text-muted"><?= substr($r['jam'], 0, 5) ?></small></td>
                                <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                                <td class="font-monospace fw-bold text-success"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                                <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                                <td><span class="poli-badge"><?= htmlspecialchars($r['nm_poli']) ?></span></td>
                                <td><span class="ruang-badge"><?= htmlspecialchars($r['ruang_ranap']) ?></span></td>
                                <td class="fw-semibold text-success"><?= htmlspecialchars($r['nm_dokter_resep']) ?></td>
                                <td class="fw-semibold"><?= htmlspecialchars($r['nama_brng']) ?></td>
                                <td class="text-center fw-bold text-nowrap"><?= fmtQty($r['jml']) ?> <small class="text-muted"><?= htmlspecialchars($r['satuan']) ?></small></td>
                                <td class="text-end text-nowrap">Rp <?= number_format($r['biaya_obat'], 0, ',', '.') ?></td>
                                <td class="text-end text-nowrap">Rp <?= number_format($r['embalase'] + $r['tuslah'], 0, ',', '.') ?></td>
                                <td class="text-end fw-bold text-nowrap">Rp <?= number_format($r['total'], 0, ',', '.') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function() {
    var dtOpts = {
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ data',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data obat pada filter ini',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    };
    $('#tblPasien').DataTable(dtOpts);
    $('#tblDetail').DataTable(dtOpts);
});
</script>
</body>
</html>
