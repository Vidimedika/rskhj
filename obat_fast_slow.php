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
$kategori    = trim($_GET['kategori'] ?? 'fast');
$valid_kat   = ['semua', 'fast', 'slow', 'slow_1b', 'slow_3b', 'slow_6b', 'slow_1t', 'slow_only', 'dead'];
if (!in_array($kategori, $valid_kat, true)) {
    $kategori = 'fast';
}
$slow_period_map = [
    'slow_1b' => '-1 month',
    'slow_3b' => '-3 months',
    'slow_6b' => '-6 months',
    'slow_1t' => '-1 year',
];

$tgl2 = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if (isset($slow_period_map[$kategori])) {
    $dt_calc = new DateTime($tgl2);
    $dt_calc->modify($slow_period_map[$kategori]);
    $tgl1 = $dt_calc->format('Y-m-d');
} else {
    $tgl1 = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : date('Y-m-01');
}
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}
$status_lyn  = trim($_GET['status_lyn'] ?? 'semua');
if (!in_array($status_lyn, ['semua', 'Ralan', 'Ranap'], true)) {
    $status_lyn = 'semua';
}
$kd_bangsal  = trim($_GET['kd_bangsal'] ?? 'semua');
$kdjns       = trim($_GET['kdjns'] ?? 'semua');
$filter_stok = trim($_GET['filter_stok'] ?? 'semua');
if (!in_array($filter_stok, ['semua', 'ada', 'kosong'], true)) {
    $filter_stok = 'semua';
}
$min_fast    = isset($_GET['min_fast']) ? max(1, (int)$_GET['min_fast']) : 10;
$keyword     = trim($_GET['keyword'] ?? '');
$isExport    = (($_GET['action'] ?? '') === 'export');

$dt1 = new DateTime($tgl1);
$dt2 = new DateTime($tgl2);
$jumlah_hari = max(1, (int)$dt1->diff($dt2)->days + 1);

// 2. MASTER LOOKUP MAPS
$map_jenis   = [];
$map_satuan  = [];
$map_bangsal = [];

foreach ($pdo->query("SELECT kdjns, nama FROM jenis ORDER BY nama ASC") as $r) {
    $map_jenis[$r['kdjns']] = $r['nama'];
}
foreach ($pdo->query("SELECT kode_sat, satuan FROM kodesatuan") as $r) {
    $map_satuan[$r['kode_sat']] = $r['satuan'];
}
foreach ($pdo->query("SELECT DISTINCT g.kd_bangsal, COALESCE(b.nm_bangsal, g.kd_bangsal) AS nm_bangsal
                      FROM gudangbarang g
                      LEFT JOIN bangsal b ON g.kd_bangsal = b.kd_bangsal
                      WHERE g.kd_bangsal IS NOT NULL AND g.kd_bangsal <> '' AND g.kd_bangsal <> '-'
                      ORDER BY nm_bangsal ASC") as $r) {
    $map_bangsal[$r['kd_bangsal']] = $r['nm_bangsal'];
}

// 3. AMBIL MASTER OBAT AKTIF (databarang)
$sql_brg = "SELECT kode_brng, nama_brng, kode_sat, kdjns, h_beli
            FROM databarang
            WHERE status = '1'";
$params_brg = [];
if ($kdjns !== 'semua' && $kdjns !== '') {
    $sql_brg .= " AND kdjns = :kdjns";
    $params_brg['kdjns'] = $kdjns;
}
$sql_brg .= " ORDER BY nama_brng ASC";
$st_brg = $pdo->prepare($sql_brg);
$st_brg->execute($params_brg);
$all_barang = $st_brg->fetchAll(PDO::FETCH_ASSOC);

// 4. AMBIL STOK SAAT INI DARI gudangbarang
$stok_map = [];
$sql_stok = "SELECT kode_brng, SUM(stok) AS total_stok FROM gudangbarang";
$params_stok = [];
if ($kd_bangsal !== 'semua' && $kd_bangsal !== '') {
    $sql_stok .= " WHERE kd_bangsal = :kd_bangsal";
    $params_stok['kd_bangsal'] = $kd_bangsal;
}
$sql_stok .= " GROUP BY kode_brng";
$st_stok = $pdo->prepare($sql_stok);
$st_stok->execute($params_stok);
while ($rs = $st_stok->fetch(PDO::FETCH_ASSOC)) {
    $stok_map[$rs['kode_brng']] = (float)$rs['total_stok'];
}

// 5. AMBIL PENGELUARAN OBAT PADA PERIODE (detail_pemberian_obat + penjualan)
$out_map = [];
$dpo_where  = ["tgl_perawatan BETWEEN :tgl1 AND :tgl2"];
$dpo_params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
if ($status_lyn !== 'semua') {
    $dpo_where[] = "status = :status_lyn";
    $dpo_params['status_lyn'] = $status_lyn;
}
if ($kd_bangsal !== 'semua' && $kd_bangsal !== '') {
    $dpo_where[] = "kd_bangsal = :kd_bangsal";
    $dpo_params['kd_bangsal'] = $kd_bangsal;
}
$sql_dpo = "SELECT kode_brng,
                   COUNT(*) AS frek,
                   COUNT(DISTINCT no_rawat) AS jml_pasien,
                   SUM(jml) AS total_qty,
                   SUM(total) AS total_nilai,
                   MAX(tgl_perawatan) AS last_out
            FROM detail_pemberian_obat
            WHERE " . implode(" AND ", $dpo_where) . "
            GROUP BY kode_brng";
$st_dpo = $pdo->prepare($sql_dpo);
$st_dpo->execute($dpo_params);
while ($rd = $st_dpo->fetch(PDO::FETCH_ASSOC)) {
    $out_map[$rd['kode_brng']] = [
        'frek'       => (int)$rd['frek'],
        'pasien'     => (int)$rd['jml_pasien'],
        'qty'        => (float)$rd['total_qty'],
        'nilai'      => (float)$rd['total_nilai'],
        'last_out'   => $rd['last_out'],
    ];
}

// Tambahkan penjualan bebas jika status_lyn = 'semua'
if ($status_lyn === 'semua') {
    $pj_where  = ["p.tgl_jual BETWEEN :tgl1 AND :tgl2", "p.status = 'Sudah Dibayar'"];
    $pj_params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
    if ($kd_bangsal !== 'semua' && $kd_bangsal !== '') {
        $pj_where[] = "p.kd_bangsal = :kd_bangsal";
        $pj_params['kd_bangsal'] = $kd_bangsal;
    }
    $sql_pj = "SELECT dj.kode_brng, COUNT(*) AS frek, SUM(dj.jumlah) AS qty, SUM(dj.total) AS nilai, MAX(p.tgl_jual) AS last_out
               FROM penjualan p
               INNER JOIN detailjual dj ON p.nota_jual = dj.nota_jual
               WHERE " . implode(" AND ", $pj_where) . "
               GROUP BY dj.kode_brng";
    $st_pj = $pdo->prepare($sql_pj);
    $st_pj->execute($pj_params);
    while ($rpj = $st_pj->fetch(PDO::FETCH_ASSOC)) {
        $kb = $rpj['kode_brng'];
        if (!isset($out_map[$kb])) {
            $out_map[$kb] = ['frek' => 0, 'pasien' => 0, 'qty' => 0.0, 'nilai' => 0.0, 'last_out' => null];
        }
        $out_map[$kb]['frek']   += (int)$rpj['frek'];
        $out_map[$kb]['qty']    += (float)$rpj['qty'];
        $out_map[$kb]['nilai']  += (float)$rpj['nilai'];
        if ($rpj['last_out'] && (!$out_map[$kb]['last_out'] || $rpj['last_out'] > $out_map[$kb]['last_out'])) {
            $out_map[$kb]['last_out'] = $rpj['last_out'];
        }
    }
}

// 6. KLASIFIKASI FAST MOVING / SLOW MOVING / DEAD STOCK
$kw_lower = mb_strtolower($keyword, 'UTF-8');

$cnt_fast       = 0;
$qty_fast       = 0.0;
$cnt_slow_only  = 0;
$qty_slow_only  = 0.0;
$cnt_dead       = 0;
$cnt_dead_stok  = 0;
$tot_nilai_all  = 0.0;

$rows       = [];
$fast_pool  = [];
$slow_pool  = [];

foreach ($all_barang as $b) {
    $kb     = $b['kode_brng'];
    $nm     = $b['nama_brng'];
    $satuan = $map_satuan[$b['kode_sat']] ?? ($b['kode_sat'] ?: '');
    $jenis  = $map_jenis[$b['kdjns']] ?? ($b['kdjns'] ?: '-');
    $stok   = $stok_map[$kb] ?? 0.0;
    $out    = $out_map[$kb] ?? ['frek' => 0, 'pasien' => 0, 'qty' => 0.0, 'nilai' => 0.0, 'last_out' => null];

    if ($filter_stok === 'ada' && $stok <= 0) {
        continue;
    }
    if ($filter_stok === 'kosong' && $stok > 0) {
        continue;
    }

    if ($kw_lower !== '') {
        $hay = mb_strtolower($kb . ' ' . $nm . ' ' . $jenis, 'UTF-8');
        if (mb_strpos($hay, $kw_lower) === false) {
            continue;
        }
    }

    $frek  = (int)$out['frek'];
    $qty   = (float)$out['qty'];
    $nilai = (float)$out['nilai'];

    if ($frek >= $min_fast) {
        $kelas = 'fast';
        $label = 'Fast Moving';
        $cnt_fast++;
        $qty_fast += $qty;
    } elseif ($frek > 0) {
        $kelas = 'slow_only';
        $label = 'Slow Moving';
        $cnt_slow_only++;
        $qty_slow_only += $qty;
    } else {
        $kelas = 'dead';
        $label = 'Tidak Bergerak';
        $cnt_dead++;
        if ($stok > 0) {
            $cnt_dead_stok++;
        }
    }
    $tot_nilai_all += $nilai;

    $item = [
        'kode_brng'  => $kb,
        'nama_brng'  => $nm,
        'jenis'      => $jenis,
        'satuan'     => $satuan,
        'kelas'      => $kelas,
        'label'      => $label,
        'frek'       => $frek,
        'pasien'     => (int)$out['pasien'],
        'qty'        => $qty,
        'avg_hari'   => round($qty / $jumlah_hari, 2),
        'nilai'      => $nilai,
        'stok'       => $stok,
        'nilai_stok' => max(0, $stok) * (float)$b['h_beli'],
        'last_out'   => $out['last_out'],
    ];

    if ($kelas === 'fast') {
        $fast_pool[] = $item;
    } else {
        $slow_pool[] = $item;
    }

    $is_slow_kat = in_array($kategori, ['slow', 'slow_1b', 'slow_3b', 'slow_6b', 'slow_1t'], true);
    $include = false;
    if ($kategori === 'semua') {
        $include = true;
    } elseif ($kategori === 'fast' && $kelas === 'fast') {
        $include = true;
    } elseif ($is_slow_kat && ($kelas === 'slow_only' || $kelas === 'dead')) {
        $include = true;
    } elseif ($kategori === 'slow_only' && $kelas === 'slow_only') {
        $include = true;
    } elseif ($kategori === 'dead' && $kelas === 'dead') {
        $include = true;
    }

    if ($include) {
        $rows[] = $item;
    }
}

// Pengurutan: Fast Moving urut qty & frek tertinggi; Slow/Dead urut frek terendah lalu stok tertinggi (paling berisiko menumpuk!)
if ($kategori === 'fast' || $kategori === 'semua') {
    usort($rows, function ($a, $b) {
        return ($b['qty'] <=> $a['qty']) ?: ($b['frek'] <=> $a['frek']);
    });
} else {
    usort($rows, function ($a, $b) {
        return ($a['frek'] <=> $b['frek']) ?: ($b['stok'] <=> $a['stok']);
    });
}

// Data grafik Top 15
$chart_title  = '';
$chart_labels = [];
$chart_values = [];
$chart_color  = 'rgba(22, 163, 74, 0.88)';
$chart_unit   = 'Qty Keluar';

if ($kategori === 'fast' || $kategori === 'semua') {
    $chart_title = 'Top 15 Obat Fast Moving (Qty Keluar Terbanyak)';
    usort($fast_pool, function ($a, $b) { return ($b['qty'] <=> $a['qty']) ?: ($b['frek'] <=> $a['frek']); });
    foreach (array_slice($fast_pool, 0, 15) as $fp) {
        $short = mb_strlen($fp['nama_brng'], 'UTF-8') > 32 ? (mb_substr($fp['nama_brng'], 0, 32, 'UTF-8') . '...') : $fp['nama_brng'];
        $chart_labels[] = $short;
        $chart_values[] = round($fp['qty'], 2);
    }
} else {
    $chart_title = 'Top 15 Obat Slow Moving / Tidak Bergerak dengan Stok Terbesar';
    $chart_color = 'rgba(220, 38, 38, 0.82)';
    $chart_unit  = 'Sisa Stok';
    $src_pool = array_filter($rows, function ($x) { return $x['stok'] > 0; });
    usort($src_pool, function ($a, $b) { return $b['stok'] <=> $a['stok']; });
    foreach (array_slice($src_pool, 0, 15) as $sp) {
        $short = mb_strlen($sp['nama_brng'], 'UTF-8') > 32 ? (mb_substr($sp['nama_brng'], 0, 32, 'UTF-8') . '...') : $sp['nama_brng'];
        $chart_labels[] = $short;
        $chart_values[] = round($sp['stok'], 2);
    }
}

function fmtNum($n) {
    $n = (float)$n;
    return (floor($n) == $n) ? number_format($n, 0, ',', '.') : number_format($n, 2, ',', '.');
}

$judul_halaman = [
    'semua'     => 'Analisis Obat Fast Moving & Slow Moving',
    'fast'      => 'Obat Sering Keluar (Fast Moving)',
    'slow'      => 'Obat Jarang / Tidak Bergerak (Slow Moving)',
    'slow_1b'   => 'Obat Slow Moving 1 Bulan',
    'slow_3b'   => 'Obat Slow Moving 3 Bulan',
    'slow_6b'   => 'Obat Slow Moving 6 Bulan',
    'slow_1t'   => 'Obat Slow Moving 1 Tahun',
    'slow_only' => 'Obat Jarang Keluar (Slow Moving)',
    'dead'      => 'Obat Tidak Bergerak (Dead Stock)',
][$kategori];

// 7. EXPORT EXCEL
if ($isExport) {
    $fname = "Obat_" . strtoupper($kategori) . "_{$tgl1}_sd_{$tgl2}.xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=" . $fname);
    header("Pragma: no-cache");
    header("Expires: 0");
    ?>
    <html>
    <head><meta charset="UTF-8"></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h3>
        <h4><?= htmlspecialchars(strtoupper($judul_halaman), ENT_QUOTES, 'UTF-8') ?></h4>
        <p>Periode: <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?> (<?= $jumlah_hari ?> hari) | Ambang Fast Moving: &ge; <?= $min_fast ?>x keluar | Total Item Ditampilkan: <?= count($rows) ?></p>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <th>No</th>
                    <th>Kode Obat</th>
                    <th>Nama Obat</th>
                    <th>Jenis</th>
                    <th>Satuan</th>
                    <th>Kategori</th>
                    <th>Frekuensi Keluar</th>
                    <th>Jml Pasien</th>
                    <th>Total Qty Keluar</th>
                    <th>Rata-rata / Hari</th>
                    <th>Total Nilai Keluar (Rp)</th>
                    <th>Stok Saat Ini</th>
                    <th>Terakhir Keluar</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($rows as $r): ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['kode_brng']) ?></td>
                    <td><?= htmlspecialchars($r['nama_brng']) ?></td>
                    <td><?= htmlspecialchars($r['jenis']) ?></td>
                    <td><?= htmlspecialchars($r['satuan']) ?></td>
                    <td><?= htmlspecialchars($r['label']) ?></td>
                    <td><?= $r['frek'] ?></td>
                    <td><?= $r['pasien'] ?></td>
                    <td><?= $r['qty'] ?></td>
                    <td><?= $r['avg_hari'] ?></td>
                    <td><?= $r['nilai'] ?></td>
                    <td><?= $r['stok'] ?></td>
                    <td><?= $r['last_out'] ? htmlspecialchars($r['last_out']) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </body>
    </html>
    <?php
    exit;
}

$export_url = '?' . http_build_query([
    'action'      => 'export',
    'tgl1'        => $tgl1,
    'tgl2'        => $tgl2,
    'kategori'    => $kategori,
    'status_lyn'  => $status_lyn,
    'kd_bangsal'  => $kd_bangsal,
    'kdjns'       => $kdjns,
    'filter_stok' => $filter_stok,
    'min_fast'    => $min_fast,
    'keyword'     => $keyword,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($judul_halaman) ?> - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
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
            transition: transform 0.15s ease;
        }
        .kpi-card:hover { transform: translateY(-2px); }
        .kpi-card.kpi-slow { border-left-color: #f58220; }
        .kpi-card.kpi-dead { border-left-color: #dc2626; }
        .kpi-card.kpi-nilai { border-left-color: #0284c7; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.4px; }
        .kpi-val { font-size: 1.5rem; font-weight: 800; line-height: 1.2; margin: 2px 0; color: #0f6e3a; }
        .kpi-slow .kpi-val { color: #d96b0b; }
        .kpi-dead .kpi-val { color: #dc2626; }
        .kpi-nilai .kpi-val { color: #0369a1; }
        .kpi-sub { font-size: 0.72rem; color: #64748b; }
        .panel-box {
            background: #fff; border: 1px solid #dce5df; border-top: 3.5px solid #0f6e3a;
            border-radius: 10px; padding: 14px 16px; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .panel-box.panel-oranye { border-top-color: #f58220; }
        .panel-title { font-size: 0.85rem; font-weight: 800; color: #0f6e3a; text-transform: uppercase; margin-bottom: 10px; }
        .panel-oranye .panel-title { color: #c25906; }
        .table thead th { background-color: #0f6e3a; color: #fff; vertical-align: middle; font-size: 0.73rem; white-space: nowrap; }
        .btn-kh-hijau { background-color: #0f6e3a; color: #fff; border: none; font-weight: 600; }
        .btn-kh-hijau:hover { background-color: #0b512b; color: #fff; }
        .btn-kh-oranye { background-color: #f58220; color: #fff; border: none; font-weight: 600; }
        .btn-kh-oranye:hover { background-color: #d96b0b; color: #fff; }
        .badge-fast { background: #dcfce7; color: #15803d; border: 1px solid #86efac; font-weight: 700; padding: 3px 8px; border-radius: 12px; }
        .badge-slow { background: #fff3e0; color: #c25906; border: 1px solid #fcd39d; font-weight: 700; padding: 3px 8px; border-radius: 12px; }
        .badge-dead { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; font-weight: 700; padding: 3px 8px; border-radius: 12px; }
        .mode-pills .btn { font-weight: 700; font-size: 0.76rem; }
        .chart-wrap { position: relative; height: 340px; width: 100%; }
    </style>
</head>
<body>
<?= rme_back_to_dashboard_bar() ?>

<div class="container-fluid px-3 px-md-4 mt-2">
    <div class="header-title d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h5 class="mb-0 fw-bold">
                <i class="bi <?= $kategori === 'fast' ? 'bi-graph-up-arrow' : 'bi-hourglass-split' ?> me-2"></i><?= htmlspecialchars($judul_halaman) ?>
            </h5>
            <small class="opacity-75"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Farmasi (Periode <?= $jumlah_hari ?> Hari)</small>
        </div>
        <div class="mode-pills d-flex flex-wrap gap-1">
            <?php
            $switch_base = [
                'tgl2' => $tgl2, 'status_lyn' => $status_lyn,
                'kd_bangsal' => $kd_bangsal, 'kdjns' => $kdjns, 'filter_stok' => $filter_stok,
                'min_fast' => $min_fast, 'keyword' => $keyword,
            ];
            ?>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['tgl1' => $tgl1, 'kategori' => 'fast']))) ?>"
               class="btn btn-sm <?= $kategori === 'fast' ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                <i class="bi bi-graph-up-arrow me-1"></i>Fast Moving
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['kategori' => 'slow_1b']))) ?>"
               class="btn btn-sm <?= $kategori === 'slow_1b' ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                Slow 1 Bln
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['kategori' => 'slow_3b']))) ?>"
               class="btn btn-sm <?= $kategori === 'slow_3b' ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                Slow 3 Bln
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['kategori' => 'slow_6b']))) ?>"
               class="btn btn-sm <?= $kategori === 'slow_6b' ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                Slow 6 Bln
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['kategori' => 'slow_1t']))) ?>"
               class="btn btn-sm <?= $kategori === 'slow_1t' ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                Slow 1 Thn
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['tgl1' => $tgl1, 'kategori' => 'dead']))) ?>"
               class="btn btn-sm <?= $kategori === 'dead' ? 'btn-danger' : 'btn-outline-light' ?>">
                0x (Dead)
            </a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($switch_base, ['tgl1' => $tgl1, 'kategori' => 'semua']))) ?>"
               class="btn btn-sm <?= $kategori === 'semua' ? 'btn-light text-success' : 'btn-outline-light' ?>">
                Semua
            </a>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dari Tanggal</label>
                <input type="date" id="inputTgl1" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Sampai Tanggal</label>
                <input type="date" id="inputTgl2" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Kategori Gerak</label>
                <select id="selectKategori" name="kategori" class="form-select form-select-sm">
                    <option value="fast" <?= $kategori === 'fast' ? 'selected' : '' ?>>Fast Moving (Sering Keluar)</option>
                    <option value="slow" <?= $kategori === 'slow' ? 'selected' : '' ?>>Slow Moving (Sesuai Tanggal)</option>
                    <option value="slow_1b" <?= $kategori === 'slow_1b' ? 'selected' : '' ?>>Slow Moving 1 Bulan</option>
                    <option value="slow_3b" <?= $kategori === 'slow_3b' ? 'selected' : '' ?>>Slow Moving 3 Bulan</option>
                    <option value="slow_6b" <?= $kategori === 'slow_6b' ? 'selected' : '' ?>>Slow Moving 6 Bulan</option>
                    <option value="slow_1t" <?= $kategori === 'slow_1t' ? 'selected' : '' ?>>Slow Moving 1 Tahun</option>
                    <option value="slow_only" <?= $kategori === 'slow_only' ? 'selected' : '' ?>>Hanya Jarang Keluar (1 - <?= max(1, $min_fast - 1) ?>x)</option>
                    <option value="dead" <?= $kategori === 'dead' ? 'selected' : '' ?>>Hanya Tidak Bergerak (0x)</option>
                    <option value="semua" <?= $kategori === 'semua' ? 'selected' : '' ?>>Semua Obat Aktif</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Layanan</label>
                <select name="status_lyn" class="form-select form-select-sm">
                    <option value="semua" <?= $status_lyn === 'semua' ? 'selected' : '' ?>>Semua (Rajal &amp; Ranap)</option>
                    <option value="Ralan" <?= $status_lyn === 'Ralan' ? 'selected' : '' ?>>Rawat Jalan</option>
                    <option value="Ranap" <?= $status_lyn === 'Ranap' ? 'selected' : '' ?>>Rawat Inap</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Depo / Gudang</label>
                <select name="kd_bangsal" class="form-select form-select-sm">
                    <option value="semua">- Semua Depo/Gudang -</option>
                    <?php foreach ($map_bangsal as $kb => $nb): ?>
                        <option value="<?= htmlspecialchars($kb) ?>" <?= $kd_bangsal === $kb ? 'selected' : '' ?>><?= htmlspecialchars($nb) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Jenis Obat</label>
                <select name="kdjns" class="form-select form-select-sm">
                    <option value="semua">- Semua Jenis -</option>
                    <?php foreach ($map_jenis as $kj => $nj): ?>
                        <option value="<?= htmlspecialchars($kj) ?>" <?= $kdjns === $kj ? 'selected' : '' ?>><?= htmlspecialchars($nj) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Filter Stok</label>
                <select name="filter_stok" class="form-select form-select-sm">
                    <option value="semua" <?= $filter_stok === 'semua' ? 'selected' : '' ?>>Semua Stok</option>
                    <option value="ada" <?= $filter_stok === 'ada' ? 'selected' : '' ?>>Hanya Stok &gt; 0</option>
                    <option value="kosong" <?= $filter_stok === 'kosong' ? 'selected' : '' ?>>Hanya Stok &le; 0</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Min. Frek Fast Moving</label>
                <input type="number" name="min_fast" min="1" max="9999" class="form-control form-control-sm" value="<?= $min_fast ?>">
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label fw-bold text-success mb-1 small">Cari Obat</label>
                <input type="text" name="keyword" class="form-control form-control-sm" value="<?= htmlspecialchars($keyword) ?>" placeholder="Kode / Nama Obat / Jenis">
            </div>
            <div class="col-12 col-md-5 d-flex flex-wrap gap-2 justify-content-md-end mt-2 mt-md-0">
                <button type="submit" class="btn btn-sm btn-kh-hijau px-3"><i class="bi bi-funnel-fill me-1"></i>Tampilkan</button>
                <a href="<?= htmlspecialchars($export_url) ?>" class="btn btn-sm btn-kh-oranye px-3"><i class="bi bi-file-earmark-excel-fill me-1"></i>Export Excel</a>
                <a href="obat_fast_slow.php?kategori=<?= urlencode($kategori) ?>" class="btn btn-sm btn-outline-secondary px-3">Reset</a>
            </div>
        </form>
    </div>

    <!-- KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="kpi-label"><i class="bi bi-graph-up-arrow me-1"></i>Fast Moving (&ge; <?= $min_fast ?>x)</div>
                <div class="kpi-val"><?= number_format($cnt_fast, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">item</small></div>
                <div class="kpi-sub">Total keluar: <strong><?= fmtNum($qty_fast) ?></strong> satuan</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-slow">
                <div class="kpi-label"><i class="bi bi-hourglass-split me-1"></i>Slow Moving (1 - <?= max(1, $min_fast - 1) ?>x)</div>
                <div class="kpi-val"><?= number_format($cnt_slow_only, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">item</small></div>
                <div class="kpi-sub">Total keluar: <strong><?= fmtNum($qty_slow_only) ?></strong> satuan</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-dead">
                <div class="kpi-label"><i class="bi bi-slash-circle me-1"></i>Tidak Bergerak (0x)</div>
                <div class="kpi-val"><?= number_format($cnt_dead, 0, ',', '.') ?> <small class="fs-6 fw-normal text-muted">item</small></div>
                <div class="kpi-sub">Masih ada stok &gt; 0: <strong><?= number_format($cnt_dead_stok, 0, ',', '.') ?></strong> item</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card kpi-nilai">
                <div class="kpi-label"><i class="bi bi-cash-stack me-1"></i>Total Nilai Keluar</div>
                <div class="kpi-val">Rp <?= number_format($tot_nilai_all, 0, ',', '.') ?></div>
                <div class="kpi-sub">Periode <?= date('d/m/Y', strtotime($tgl1)) ?> s/d <?= date('d/m/Y', strtotime($tgl2)) ?></div>
            </div>
        </div>
    </div>

    <!-- GRAFIK TOP 15 -->
    <?php if (!empty($chart_labels)): ?>
    <div class="panel-box mb-3">
        <div class="panel-title"><i class="bi bi-bar-chart-fill me-1" style="color:#f58220;"></i><?= htmlspecialchars($chart_title) ?></div>
        <div class="chart-wrap">
            <canvas id="chartFastSlow"></canvas>
        </div>
    </div>
    <?php endif; ?>

    <!-- TABEL DATA OBAT -->
    <div class="panel-box panel-oranye">
        <div class="panel-title d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-table me-1"></i>Daftar <?= htmlspecialchars($judul_halaman) ?> (<?= number_format(count($rows), 0, ',', '.') ?> Item)</span>
            <small class="text-muted fw-normal text-none">Klasifikasi: Fast Moving &ge; <?= $min_fast ?>x keluar &bull; Slow Moving 1–<?= max(1, $min_fast - 1) ?>x &bull; Tidak Bergerak 0x</small>
        </div>
        <div class="table-responsive">
            <table id="tblFastSlow" class="table table-sm table-bordered table-striped table-hover w-100">
                <thead>
                    <tr>
                        <th class="text-center">No</th>
                        <th>Kode Obat</th>
                        <th>Nama Obat</th>
                        <th>Jenis</th>
                        <th class="text-center">Satuan</th>
                        <th class="text-center">Kategori</th>
                        <th class="text-center">Frek. Keluar</th>
                        <th class="text-center">Jml Pasien</th>
                        <th class="text-end">Total Qty Keluar</th>
                        <th class="text-end">Rata2 / Hari</th>
                        <th class="text-end">Total Nilai (Rp)</th>
                        <th class="text-end">Stok Saat Ini</th>
                        <th class="text-center">Terakhir Keluar</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $no = 1; foreach ($rows as $r):
                        $badgeCls = $r['kelas'] === 'fast' ? 'badge-fast' : ($r['kelas'] === 'slow_only' ? 'badge-slow' : 'badge-dead');
                    ?>
                    <tr>
                        <td class="text-center"><?= $no++ ?></td>
                        <td class="font-monospace fw-bold text-success text-nowrap"><?= htmlspecialchars($r['kode_brng']) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($r['nama_brng']) ?></td>
                        <td><small><?= htmlspecialchars($r['jenis']) ?></small></td>
                        <td class="text-center"><?= htmlspecialchars($r['satuan'] ?: '-') ?></td>
                        <td class="text-center text-nowrap"><span class="<?= $badgeCls ?>"><?= htmlspecialchars($r['label']) ?></span></td>
                        <td class="text-center fw-bold"><?= number_format($r['frek'], 0, ',', '.') ?>x</td>
                        <td class="text-center"><?= number_format($r['pasien'], 0, ',', '.') ?></td>
                        <td class="text-end fw-bold text-success"><?= fmtNum($r['qty']) ?></td>
                        <td class="text-end"><?= fmtNum($r['avg_hari']) ?></td>
                        <td class="text-end text-nowrap">Rp <?= number_format($r['nilai'], 0, ',', '.') ?></td>
                        <td class="text-end fw-bold <?= $r['stok'] > 0 ? 'text-primary' : 'text-danger' ?>"><?= fmtNum($r['stok']) ?></td>
                        <td class="text-center text-nowrap"><?= $r['last_out'] ? date('d/m/Y', strtotime($r['last_out'])) : '<span class="text-muted">-</span>' ?></td>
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
    function syncSlowPresetDate() {
        var kat = $('#selectKategori').val();
        var t2  = $('#inputTgl2').val();
        if (!t2) return;
        var monthsMap = { slow_1b: 1, slow_3b: 3, slow_6b: 6, slow_1t: 12 };
        if (!monthsMap[kat]) return;
        var parts = t2.split('-');
        if (parts.length !== 3) return;
        var d = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        d.setMonth(d.getMonth() - monthsMap[kat]);
        var y = d.getFullYear();
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        $('#inputTgl1').val(y + '-' + m + '-' + day);
    }
    $('#selectKategori').on('change', syncSlowPresetDate);
    $('#inputTgl2').on('change', syncSlowPresetDate);

    $('#tblFastSlow').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ obat',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data obat pada filter ini',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    var canvas = document.getElementById('chartFastSlow');
    if (canvas && typeof Chart !== 'undefined') {
        new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: <?= json_encode($chart_labels, JSON_UNESCAPED_UNICODE) ?>,
                datasets: [{
                    label: <?= json_encode($chart_unit) ?>,
                    data: <?= json_encode($chart_values) ?>,
                    backgroundColor: <?= json_encode($chart_color) ?>,
                    borderRadius: 5,
                    datalabels: {
                        anchor: 'end',
                        align: 'right',
                        offset: 4,
                        color: '#1e293b',
                        font: { weight: 'bold', size: 10 },
                        formatter: function(v) { return Number(v || 0).toLocaleString('id-ID'); }
                    }
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function(ctx) {
                                return ctx.dataset.label + ': ' + Number(ctx.raw || 0).toLocaleString('id-ID');
                            }
                        }
                    }
                },
                scales: {
                    x: { beginAtZero: true, grace: '15%', ticks: { precision: 0 } },
                    y: { grid: { display: false }, ticks: { font: { size: 10.5, weight: '600' } } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }
});
</script>
</body>
</html>
