<?php
require_once __DIR__ . '/auth.php';

/* RS ASSALAM - Dashboard Monitoring RME Perawat Rawat Inap (Dynamic Compliance)
   Update: May 2026
   Developer: Vidi Medika Konsultan IT
*/

// 1. KONEKSI DATABASE
$host = "192.168.10.29";
$user = "root";
$pass = "1nternet";
$db   = "rskhj";

$conn = new mysqli($host, $user, $pass, $db);

if ($conn->connect_error) {
    die("Koneksi gagal: " . $conn->connect_error);
}

// 2. TANGKAP FILTER
$default_masuk_awal  = date('Y-m-01');
$default_masuk_akhir = date('Y-m-d');

$tgl_masuk_awal   = trim($_GET['tgl_masuk_awal']  ?? '');
$tgl_masuk_akhir  = trim($_GET['tgl_masuk_akhir'] ?? '');
$tgl_pulang_awal  = trim($_GET['tgl_pulang_awal']  ?? '');
$tgl_pulang_akhir = trim($_GET['tgl_pulang_akhir'] ?? '');
$kd_dokter        = $_GET['kd_dokter'] ?? '';
$kd_bangsal       = $_GET['kd_bangsal'] ?? '';
$kd_pj            = trim($_GET['kd_pj'] ?? '');
$status_rawat     = trim($_GET['status_rawat'] ?? '');
if (!in_array($status_rawat, ['', 'dirawat', 'pulang'], true)) {
    $status_rawat = '';
}
$keyword          = $_GET['keyword']   ?? '';
$action           = $_GET['action']    ?? '';
$tab              = $_GET['tab']       ?? 'rme';
if (!in_array($tab, ['rme', 'diet'], true)) {
    $tab = 'rme';
}
$limit            = 15;
$page             = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset           = ($page - 1) * $limit;

// Jika hanya salah satu tanggal pulang yang diisi, samakan agar filter tetap jalan
if ($tgl_pulang_awal !== '' && $tgl_pulang_akhir === '') {
    $tgl_pulang_akhir = $tgl_pulang_awal;
} elseif ($tgl_pulang_akhir !== '' && $tgl_pulang_awal === '') {
    $tgl_pulang_awal = $tgl_pulang_akhir;
}

// Jika hanya salah satu tanggal masuk yang diisi, samakan
if ($tgl_masuk_awal !== '' && $tgl_masuk_akhir === '') {
    $tgl_masuk_akhir = $tgl_masuk_awal;
} elseif ($tgl_masuk_akhir !== '' && $tgl_masuk_awal === '') {
    $tgl_masuk_awal = $tgl_masuk_akhir;
}

// Jika user mengisi Tanggal Pulang sementara Tanggal Masuk masih bernilai default bawaan,
// kosongkan Tanggal Masuk agar pencarian Tanggal Pulang tidak terhalang Tanggal Masuk bulan ini
if ($tgl_pulang_awal !== '' && $tgl_pulang_akhir !== '' &&
    $tgl_masuk_awal === $default_masuk_awal && $tgl_masuk_akhir === $default_masuk_akhir) {
    $tgl_masuk_awal  = '';
    $tgl_masuk_akhir = '';
}

// Jika kedua filter tanggal kosong semua (saat pertama kali buka halaman), gunakan default Tanggal Masuk bulan ini
if ($tgl_masuk_awal === '' && $tgl_masuk_akhir === '' && $tgl_pulang_awal === '' && $tgl_pulang_akhir === '') {
    $tgl_masuk_awal  = $default_masuk_awal;
    $tgl_masuk_akhir = $default_masuk_akhir;
}

/* ================= LOGIKA EXPORT EXCEL ================= */
$isExcel = ($action == 'excel' || $action == 'export');
if ($isExcel) {
    $excel_filename = ($tab === 'diet')
        ? "Formulir_Order_Diet_Pasien_" . date('YmdHis') . ".xls"
        : "Monitoring_RME_Perawat_Ranap_" . date('YmdHis') . ".xls";
    header("Content-type: application/vnd-ms-excel");
    header("Content-Disposition: attachment; filename=" . $excel_filename);
    header("Pragma: no-cache");
    header("Expires: 0");
}

// 3. LOGIKA FILTER WHERE
$where = ["r.status_lanjut='Ranap'"];
$params = [];
$types = "";

$sql_masih_dirawat = "EXISTS (
    SELECT 1
    FROM kamar_inap ki_terakhir
    WHERE ki_terakhir.no_rawat = r.no_rawat
      AND (ki_terakhir.tgl_masuk, ki_terakhir.jam_masuk) = (
          SELECT ki_max.tgl_masuk, ki_max.jam_masuk
          FROM kamar_inap ki_max
          WHERE ki_max.no_rawat = r.no_rawat
          ORDER BY ki_max.tgl_masuk DESC, ki_max.jam_masuk DESC
          LIMIT 1
      )
      AND (ki_terakhir.tgl_keluar IS NULL OR ki_terakhir.tgl_keluar = '0000-00-00')
)";

$sql_sudah_pulang = "EXISTS (
    SELECT 1
    FROM kamar_inap ki_terakhir
    WHERE ki_terakhir.no_rawat = r.no_rawat
      AND (ki_terakhir.tgl_masuk, ki_terakhir.jam_masuk) = (
          SELECT ki_max.tgl_masuk, ki_max.jam_masuk
          FROM kamar_inap ki_max
          WHERE ki_max.no_rawat = r.no_rawat
          ORDER BY ki_max.tgl_masuk DESC, ki_max.jam_masuk DESC
          LIMIT 1
      )
      AND ki_terakhir.tgl_keluar IS NOT NULL
      AND ki_terakhir.tgl_keluar != '0000-00-00'
)";

if ($status_rawat === 'dirawat') {
    $where[] = $sql_masih_dirawat;
}
if ($status_rawat === 'pulang') {
    $where[] = $sql_sudah_pulang;
}

if ($tgl_masuk_awal !== '' && $tgl_masuk_akhir !== '') {
    $where[] = "ki.tgl_masuk BETWEEN ? AND ?";
    $params[] = $tgl_masuk_awal;
    $params[] = $tgl_masuk_akhir;
    $types .= "ss";
}

if ($tgl_pulang_awal !== '' && $tgl_pulang_akhir !== '') {
    $where[] = "(ki.tgl_keluar BETWEEN ? AND ? AND ki.tgl_keluar != '0000-00-00' AND (ki.stts_pulang IS NULL OR ki.stts_pulang != 'Pindah Kamar'))";
    $params[] = $tgl_pulang_awal;
    $params[] = $tgl_pulang_akhir;
    $types .= "ss";
}

if ($kd_dokter) {
    $where[] = "r.no_rawat IN (SELECT no_rawat FROM dpjp_ranap WHERE kd_dokter = ?)";
    $params[] = $kd_dokter;
    $types .= "s";
}

$map_bangsal_sql = [
    'lt3'     => "(k.kd_kamar LIKE '%ANGGREK%' OR k.kd_kamar LIKE '%BOUGENVIL%' OR k.kd_kamar LIKE '%MAWAR%' OR k.kd_kamar LIKE '%JASMIN%')",
    'lt3_vip' => "(k.kd_kamar LIKE '%LILY%' OR k.kd_kamar LIKE '%MAGNO%')",
    'lt2'     => "(k.kd_kamar LIKE '%SAKURA%' OR k.kd_kamar LIKE '%212%' OR k.kd_kamar LIKE '%213%' OR k.kd_kamar LIKE '%214%' OR k.kd_kamar LIKE '%EDELWEIS%' OR k.kd_kamar LIKE '%TULIP%')",
    'icu'     => "(k.kd_kamar LIKE '%ICU%' OR k.kd_kamar LIKE '%NICU%' OR k.kd_kamar LIKE '%PICU%' OR k.kd_bangsal IN ('ICU', 'NICU', 'PICU'))",
    'perina'  => "(k.kd_kamar LIKE '%PERINA%' OR k.kd_bangsal = 'SAL')"
];

if ($kd_bangsal && isset($map_bangsal_sql[$kd_bangsal])) {
    $where[] = $map_bangsal_sql[$kd_bangsal];
}

$bpjs_codes     = ['143', '208', '380', '489', '494', '495', '496', 'BPJ'];
$bpjs_codes_sql = "'" . implode("','", $bpjs_codes) . "'";
if ($kd_pj === 'BPJS_ALL') {
    $where[] = "r.kd_pj IN ($bpjs_codes_sql)";
} elseif ($kd_pj !== '') {
    $where[] = "r.kd_pj = ?";
    $params[] = $kd_pj;
    $types .= "s";
}

if ($keyword) {
    $where[] = "(p.nm_pasien LIKE ? OR r.no_rkm_medis LIKE ? OR r.no_rawat LIKE ?)";
    $lk = "%$keyword%";
    $params[] = $lk; $params[] = $lk; $params[] = $lk;
    $types .= "sss";
}

$where_sql = implode(" AND ", $where);

// HELPER GRAFIK KUNJUNGAN PASIEN RANAP PER BULAN (PERBANDINGAN BULAN SEBELUMNYA)
function rskhj_get_monthly_ranap_chart($conn, $year, $kd_bangsal, $kd_pj, $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $focus_month = 0) {
    $year = (int)$year;
    if ($year < 2000 || $year > 2100) {
        $year = (int)date('Y');
    }
    $prev_year   = $year - 1;
    $scan_start  = ($prev_year - 1) . '-12-01';
    $range_start = $prev_year . '-01-01';
    $range_end   = $year . '-12-31';

    $c_where  = ["r.status_lanjut = 'Ranap'", "ki.tgl_masuk BETWEEN ? AND ?"];
    $c_params = [$scan_start, $range_end];
    $c_types  = "ss";

    if ($kd_bangsal && isset($map_bangsal_sql[$kd_bangsal])) {
        $c_where[] = $map_bangsal_sql[$kd_bangsal];
    }
    if ($kd_pj === 'BPJS_ALL') {
        $c_where[] = "r.kd_pj IN ($bpjs_codes_sql)";
    } elseif ($kd_pj === 'ASURANSI_ALL') {
        $c_where[] = "r.kd_pj NOT IN ($bpjs_codes_sql, '442', '155', '023', '026', '029', '030', '031', '373')";
    } elseif ($kd_pj !== '') {
        $c_where[]  = "r.kd_pj = ?";
        $c_params[] = $kd_pj;
        $c_types   .= "s";
    }
    if ($kd_dokter !== '') {
        $c_where[]  = "r.no_rawat IN (SELECT no_rawat FROM dpjp_ranap WHERE kd_dokter = ?)";
        $c_params[] = $kd_dokter;
        $c_types   .= "s";
    }

    $c_where_sql = implode(" AND ", $c_where);
    $sql_chart = "SELECT YEAR(first_in) AS thn, MONTH(first_in) AS bln, COUNT(*) AS jml
                  FROM (
                      SELECT ki.no_rawat, MIN(ki.tgl_masuk) AS first_in
                      FROM kamar_inap ki
                      INNER JOIN reg_periksa r ON ki.no_rawat = r.no_rawat
                      INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                      WHERE $c_where_sql
                      GROUP BY ki.no_rawat
                  ) t
                  WHERE first_in BETWEEN ? AND ?
                  GROUP BY YEAR(first_in), MONTH(first_in)";

    $c_params[] = $range_start;
    $c_params[] = $range_end;
    $c_types   .= "ss";

    $counts = [];
    $stmt_c = $conn->prepare($sql_chart);
    if ($stmt_c) {
        $stmt_c->bind_param($c_types, ...$c_params);
        $stmt_c->execute();
        $res_c = $stmt_c->get_result();
        while ($rc = $res_c->fetch_assoc()) {
            $ym = sprintf('%04d-%02d', (int)$rc['thn'], (int)$rc['bln']);
            $counts[$ym] = (int)$rc['jml'];
        }
        $stmt_c->close();
    }

    $nama_bln = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Agu',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];
    $labels   = [];
    $current  = [];
    $previous = [];
    $diff     = [];
    $pct      = [];
    $total_yr      = 0;
    $total_prev_yr = 0;
    $active_m      = 0;
    $last_nonzero_m = 0;

    for ($m = 1; $m <= 12; $m++) {
        $ym_curr = sprintf('%04d-%02d', $year, $m);
        $ym_prev_yr = sprintf('%04d-%02d', $prev_year, $m);
        $ym_prev = ($m === 1)
            ? sprintf('%04d-12', $prev_year)
            : sprintf('%04d-%02d', $year, $m - 1);

        $val_curr = $counts[$ym_curr] ?? 0;
        $val_prev = $counts[$ym_prev] ?? 0;
        $d        = $val_curr - $val_prev;
        $p        = ($val_prev > 0) ? round(($d / $val_prev) * 100, 1) : null;

        $labels[]   = $nama_bln[$m] . ' ' . $year;
        $current[]  = $val_curr;
        $previous[] = $val_prev;
        $diff[]     = $d;
        $pct[]      = $p;

        $total_yr      += $val_curr;
        $total_prev_yr += ($counts[$ym_prev_yr] ?? 0);
        if ($val_curr > 0) {
            $active_m++;
            $last_nonzero_m = $m;
        }
    }

    if ($focus_month < 1 || $focus_month > 12) {
        $focus_month = $last_nonzero_m > 0 ? $last_nonzero_m : (int)date('n');
    }
    $idx = $focus_month - 1;
    $prev_label = ($focus_month === 1)
        ? ('Des ' . $prev_year)
        : ($nama_bln[$focus_month - 1] . ' ' . $year);

    $yoy_diff = $total_yr - $total_prev_yr;
    $yoy_pct  = ($total_prev_yr > 0) ? round(($yoy_diff / $total_prev_yr) * 100, 1) : null;

    return [
        'year'            => $year,
        'prev_year'       => $prev_year,
        'labels'          => $labels,
        'current'         => $current,
        'previous'        => $previous,
        'diff'            => $diff,
        'pct'             => $pct,
        'total_year'      => $total_yr,
        'total_prev_year' => $total_prev_yr,
        'yoy_diff'        => $yoy_diff,
        'yoy_pct'         => $yoy_pct,
        'avg_month'       => $active_m > 0 ? round($total_yr / $active_m, 1) : 0,
        'active_m'        => $active_m,
        'summary'    => [
            'curr_label' => $nama_bln[$focus_month] . ' ' . $year,
            'prev_label' => $prev_label,
            'curr_val'   => $current[$idx],
            'prev_val'   => $previous[$idx],
            'diff_val'   => $diff[$idx],
            'pct_val'    => $pct[$idx],
        ],
    ];
}

// ENDPOINT AJAX GRAFIK KUNJUNGAN RANAP PER BULAN
if (($_GET['ajax'] ?? '') === 'chart_ranap') {
    header('Content-Type: application/json; charset=utf-8');
    $req_year  = isset($_GET['chart_year']) ? (int)$_GET['chart_year'] : (int)date('Y');
    $req_focus = isset($_GET['focus_month']) ? (int)$_GET['focus_month'] : 0;
    echo json_encode(rskhj_get_monthly_ranap_chart($conn, $req_year, $kd_bangsal, $kd_pj, $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $req_focus));
    exit;
}

// ENDPOINT AJAX GRAFIK PASIEN UMUM PER BULAN
if (($_GET['ajax'] ?? '') === 'chart_umum') {
    header('Content-Type: application/json; charset=utf-8');
    $req_year  = isset($_GET['chart_year']) ? (int)$_GET['chart_year'] : (int)date('Y');
    $req_focus = isset($_GET['focus_month']) ? (int)$_GET['focus_month'] : 0;
    echo json_encode(rskhj_get_monthly_ranap_chart($conn, $req_year, $kd_bangsal, '442', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $req_focus));
    exit;
}

// ENDPOINT AJAX GRAFIK PASIEN BPJS (GABUNGAN) PER BULAN
if (($_GET['ajax'] ?? '') === 'chart_bpjs') {
    header('Content-Type: application/json; charset=utf-8');
    $req_year  = isset($_GET['chart_year']) ? (int)$_GET['chart_year'] : (int)date('Y');
    $req_focus = isset($_GET['focus_month']) ? (int)$_GET['focus_month'] : 0;
    echo json_encode(rskhj_get_monthly_ranap_chart($conn, $req_year, $kd_bangsal, 'BPJS_ALL', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $req_focus));
    exit;
}

// ENDPOINT AJAX GRAFIK PASIEN ASURANSI / PERUSAHAAN / RSKH PER BULAN
if (($_GET['ajax'] ?? '') === 'chart_asuransi') {
    header('Content-Type: application/json; charset=utf-8');
    $req_year  = isset($_GET['chart_year']) ? (int)$_GET['chart_year'] : (int)date('Y');
    $req_focus = isset($_GET['focus_month']) ? (int)$_GET['focus_month'] : 0;
    echo json_encode(rskhj_get_monthly_ranap_chart($conn, $req_year, $kd_bangsal, 'ASURANSI_ALL', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $req_focus));
    exit;
}

// DATA GRAFIK BULANAN UNTUK RENDER AWAL (NON-EXCEL)
$chart_ranap_data    = null;
$chart_umum_data     = null;
$chart_asuransi_data = null;
$chart_bpjs_data     = null;
$chart_years      = [];
$chart_year       = (int)date('Y');
$chart_focus_m    = (int)date('n');
if (!$isExcel) {
    $ref_date = $tgl_masuk_akhir ?: ($tgl_pulang_akhir ?: date('Y-m-d'));
    if (preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $ref_date, $dm)) {
        $chart_year    = (int)$dm[1];
        $chart_focus_m = (int)$dm[2];
    }
    if (!empty($_GET['chart_year'])) {
        $chart_year = (int)$_GET['chart_year'];
        $chart_focus_m = 0;
    }
    $res_yrs = $conn->query("SELECT DISTINCT YEAR(tgl_masuk) AS thn FROM kamar_inap WHERE tgl_masuk > '2000-01-01' ORDER BY thn DESC");
    if ($res_yrs) {
        while ($ry = $res_yrs->fetch_assoc()) {
            $chart_years[] = (int)$ry['thn'];
        }
    }
    if (!in_array($chart_year, $chart_years, true)) {
        array_unshift($chart_years, $chart_year);
        rsort($chart_years);
    }
    $chart_ranap_data = rskhj_get_monthly_ranap_chart($conn, $chart_year, $kd_bangsal, $kd_pj, $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $chart_focus_m);
    $chart_umum_data  = ($kd_pj === '442')
        ? $chart_ranap_data
        : rskhj_get_monthly_ranap_chart($conn, $chart_year, $kd_bangsal, '442', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $chart_focus_m);
    $chart_asuransi_data = rskhj_get_monthly_ranap_chart($conn, $chart_year, $kd_bangsal, 'ASURANSI_ALL', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $chart_focus_m);
    $chart_bpjs_data  = ($kd_pj === 'BPJS_ALL')
        ? $chart_ranap_data
        : rskhj_get_monthly_ranap_chart($conn, $chart_year, $kd_bangsal, 'BPJS_ALL', $kd_dokter, $map_bangsal_sql, $bpjs_codes_sql, $chart_focus_m);
}

// HITUNG TOTAL PASIEN & PAGINASI
$total_pasien = 0;
$sql_count = "SELECT COUNT(DISTINCT r.no_rawat) AS total
              FROM reg_periksa r
              INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
              INNER JOIN kamar_inap ki ON r.no_rawat = ki.no_rawat
              INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
              WHERE $where_sql";
$stmt_count = $conn->prepare($sql_count);
if ($stmt_count) {
    if (!empty($types)) {
        $stmt_count->bind_param($types, ...$params);
    }
    $stmt_count->execute();
    if ($row_count = $stmt_count->get_result()->fetch_assoc()) {
        $total_pasien = (int)($row_count['total'] ?? 0);
    }
    $stmt_count->close();
}

$total_pages = max(1, (int)ceil($total_pasien / $limit));
if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}
$limit_sql = $isExcel ? "" : "LIMIT $limit OFFSET $offset";

// HITUNG REKAPITULASI PER DPJP & JENIS BAYAR
$rekap_dpjp           = [];
$rekap_bayar          = [];
$rekap_bayar_bpjs     = [];
$rekap_bayar_non_bpjs = [];
$total_bpjs           = 0;
$total_non_bpjs       = 0;
$sql_rekap = "SELECT 
                r.no_rawat,
                r.kd_pj,
                COALESCE(NULLIF(TRIM(pj.png_jawab), ''), '-') AS jenis_bayar,
                COALESCE(
                    (SELECT GROUP_CONCAT(DISTINCT d.nm_dokter ORDER BY d.nm_dokter SEPARATOR ' | ')
                     FROM dpjp_ranap dr
                     INNER JOIN dokter d ON dr.kd_dokter = d.kd_dokter
                     WHERE dr.no_rawat = r.no_rawat),
                    '- (Belum Ada DPJP)'
                ) AS nm_dpjp
              FROM reg_periksa r
              INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
              INNER JOIN penjab pj ON r.kd_pj = pj.kd_pj
              INNER JOIN kamar_inap ki ON r.no_rawat = ki.no_rawat
              INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
              WHERE $where_sql
              GROUP BY r.no_rawat";
$stmt_rekap = $conn->prepare($sql_rekap);
if ($stmt_rekap) {
    if (!empty($types)) {
        $stmt_rekap->bind_param($types, ...$params);
    }
    $stmt_rekap->execute();
    $res_rekap = $stmt_rekap->get_result();
    while ($rr = $res_rekap->fetch_assoc()) {
        $jb   = $rr['jenis_bayar'];
        $dpjp = $rr['nm_dpjp'];
        $is_bpjs_row = in_array(trim((string)($rr['kd_pj'] ?? '')), $bpjs_codes, true);

        $rekap_bayar[$jb] = ($rekap_bayar[$jb] ?? 0) + 1;
        if ($is_bpjs_row) {
            $rekap_bayar_bpjs[$jb] = ($rekap_bayar_bpjs[$jb] ?? 0) + 1;
            $total_bpjs++;
        } else {
            $rekap_bayar_non_bpjs[$jb] = ($rekap_bayar_non_bpjs[$jb] ?? 0) + 1;
            $total_non_bpjs++;
        }

        if (!isset($rekap_dpjp[$dpjp])) {
            $rekap_dpjp[$dpjp] = [
                'total' => 0,
                'bayar' => []
            ];
        }
        $rekap_dpjp[$dpjp]['total']++;
        $rekap_dpjp[$dpjp]['bayar'][$jb] = ($rekap_dpjp[$dpjp]['bayar'][$jb] ?? 0) + 1;
    }
    $stmt_rekap->close();
}
uasort($rekap_dpjp, function($a, $b) {
    return $b['total'] <=> $a['total'];
});
arsort($rekap_bayar);
arsort($rekap_bayar_bpjs);
arsort($rekap_bayar_non_bpjs);

// HITUNG STATISTIK KAMAR / BED AKTIF
$bed_total   = 0;
$bed_isi     = 0;
$bed_kosong  = 0;
$bed_booking = 0;
$where_bed = "k.statusdata = '1'";
if ($kd_bangsal && isset($map_bangsal_sql[$kd_bangsal])) {
    $where_bed .= " AND " . $map_bangsal_sql[$kd_bangsal];
}
$res_bed = $conn->query("SELECT 
                            COUNT(*) AS total,
                            SUM(CASE WHEN k.status = 'ISI' THEN 1 ELSE 0 END) AS isi,
                            SUM(CASE WHEN k.status = 'KOSONG' THEN 1 ELSE 0 END) AS kosong,
                            SUM(CASE WHEN k.status = 'DIBOOKING' THEN 1 ELSE 0 END) AS booking
                         FROM kamar k
                         WHERE $where_bed");
if ($res_bed && ($row_bed = $res_bed->fetch_assoc())) {
    $bed_total   = (int)($row_bed['total'] ?? 0);
    $bed_isi     = (int)($row_bed['isi'] ?? 0);
    $bed_kosong  = (int)($row_bed['kosong'] ?? 0);
    $bed_booking = (int)($row_bed['booking'] ?? 0);
}

$list_bed_kosong = [];
$res_bed_kosong = $conn->query("SELECT k.kd_kamar, COALESCE(b.nm_bangsal, '') AS nm_bangsal, COALESCE(k.kelas, '') AS kelas
                                FROM kamar k
                                LEFT JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                                WHERE $where_bed AND k.status = 'KOSONG'
                                ORDER BY k.kd_kamar ASC");
if ($res_bed_kosong) {
    while ($rk = $res_bed_kosong->fetch_assoc()) {
        $list_bed_kosong[] = $rk;
    }
}

// 4. OPTIMIZED QUERY
$sql_diet_col = "COALESCE(
    (SELECT NULLIF(TRIM(pr.instruksi), '')
     FROM pemeriksaan_ranap pr
     WHERE pr.no_rawat = r.no_rawat
       AND (pr.instruksi LIKE '%diet%' OR pr.instruksi LIKE '%diit%')
     ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
     LIMIT 1),
    '-'
) as diet_pasien,";

$sql = "SELECT 
            r.no_rawat, r.no_rkm_medis, p.nm_pasien, p.tgl_lahir,
            $sql_diet_col
            COALESCE(
                NULLIF(bs.klsrawat, ''),
                (SELECT k_last.kelas
                 FROM kamar_inap ki_last
                 JOIN kamar k_last ON ki_last.kd_kamar = k_last.kd_kamar
                 WHERE ki_last.no_rawat = r.no_rawat
                 ORDER BY ki_last.tgl_masuk DESC, ki_last.jam_masuk DESC
                 LIMIT 1),
                '-'
            ) as kelas, 
            (SELECT CONCAT(k_last.kd_kamar, ' ', b_last.nm_bangsal)
             FROM kamar_inap ki_last
             JOIN kamar k_last ON ki_last.kd_kamar = k_last.kd_kamar
             JOIN bangsal b_last ON k_last.kd_bangsal = b_last.kd_bangsal
             WHERE ki_last.no_rawat = r.no_rawat
             ORDER BY ki_last.tgl_masuk DESC, ki_last.jam_masuk DESC
             LIMIT 1) as nm_bangsal,
            pj.png_jawab,
            COALESCE((SELECT MIN(ki0.tgl_masuk) FROM kamar_inap ki0 WHERE ki0.no_rawat = r.no_rawat), MIN(ki.tgl_masuk)) as tgl_masuk,
            (SELECT ki_last.tgl_keluar
             FROM kamar_inap ki_last
             WHERE ki_last.no_rawat = r.no_rawat
             ORDER BY ki_last.tgl_masuk DESC, ki_last.jam_masuk DESC
             LIMIT 1) as tgl_keluar,
            COALESCE((SELECT NULLIF(TRIM(ki_last.stts_pulang), '')
                      FROM kamar_inap ki_last
                      WHERE ki_last.no_rawat = r.no_rawat
                      ORDER BY ki_last.tgl_masuk DESC, ki_last.jam_masuk DESC
                      LIMIT 1), '-') as status_pulang,
            COALESCE(
                NULLIF(TRIM(SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(TRIM(ki.diagnosa_awal), '') ORDER BY ki.tgl_masuk ASC, ki.jam_masuk ASC SEPARATOR '||'), '||', 1)), ''),
                '-'
            ) as diagnosa_awal,
            COALESCE(
                (SELECT NULLIF(TRIM(ki_last.diagnosa_akhir), '')
                 FROM kamar_inap ki_last
                 WHERE ki_last.no_rawat = r.no_rawat
                 ORDER BY ki_last.tgl_masuk DESC, ki_last.jam_masuk DESC
                 LIMIT 1),
                (SELECT NULLIF(TRIM(rpr.diagnosa_utama), '') FROM resume_pasien_ranap rpr WHERE rpr.no_rawat = r.no_rawat LIMIT 1),
                '-'
            ) as diagnosa_akhir,
            (SELECT GROUP_CONCAT(d.nm_dokter SEPARATOR ' | ') FROM dpjp_ranap dr JOIN dokter d ON dr.kd_dokter = d.kd_dokter WHERE dr.no_rawat = r.no_rawat) as daftar_dpjp,
            
            -- Indikator Tambahan: Awal Keperawatan IGD
            IF((SELECT COUNT(no_rawat) FROM penilaian_awal_keperawatan_igd WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_awal_keperawatan_igd,

            -- Indikator Tambahan: SOAP Rajal (Rawat Jalan)
            IF((SELECT COUNT(no_rawat) FROM pemeriksaan_ralan WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_soap_rajal,

            -- Indikator Wajib 1: Awal Keperawatan Ranap
            IF(
                (SELECT COUNT(no_rawat) FROM penilaian_awal_keperawatan_ranap WHERE no_rawat = r.no_rawat) > 0 OR
                (SELECT COUNT(no_rawat) FROM penilaian_awal_keperawatan_kebidanan_ranap WHERE no_rawat = r.no_rawat) > 0 OR
                (SELECT COUNT(no_rawat) FROM penilaian_awal_keperawatan_ranap_bayi WHERE no_rawat = r.no_rawat) > 0, 
                1, 0
            ) as f_awal_keperawatan,
            
            -- Indikator Wajib 2: SOAP Ranap Keperawatan
            IF((SELECT COUNT(no_rawat) FROM pemeriksaan_ranap WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_soap_ranap,
            
            -- Indikator Wajib 3: Lanjutan Resiko Jatuh
            IF(
                (SELECT COUNT(no_rawat) FROM penilaian_lanjutan_resiko_jatuh_dewasa WHERE no_rawat = r.no_rawat) > 0 OR
                (SELECT COUNT(no_rawat) FROM penilaian_lanjutan_resiko_jatuh_anak WHERE no_rawat = r.no_rawat) > 0, 
                1, 0
            ) as f_resiko_jatuh,

            -- Indikator Wajib 4: Pemantauan PEWS (Dewasa atau Anak)
            IF(
                (SELECT COUNT(no_rawat) FROM pemantauan_pews_dewasa WHERE no_rawat = r.no_rawat) > 0 OR
                (SELECT COUNT(no_rawat) FROM pemantauan_pews_anak WHERE no_rawat = r.no_rawat) > 0,
                1, 0
            ) as f_pews,

            -- Indikator Wajib 5: CPPT Keperawatan
            IF((SELECT COUNT(no_rawat) FROM catatan_keperawatan_ranap WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_cppt_perawat,

            -- Indikator Wajib 6: Perencanaan Pemulangan
            IF((SELECT COUNT(no_rawat) FROM perencanaan_pemulangan WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_discharge_planning,

            -- Indikator Opsional 7: Transfer Antar Ruangan
            IF((SELECT COUNT(no_rawat) FROM transfer_pasien_antar_ruang WHERE no_rawat = r.no_rawat) > 0, 1, 0) as f_transfer_ruang,

            -- Surat Kontrol BPJS (SKDP VClaim)
            IF((SELECT COUNT(sk.no_surat) FROM bridging_surat_kontrol_bpjs sk INNER JOIN bridging_sep sep ON sk.no_sep = sep.no_sep WHERE sep.no_rawat = r.no_rawat) > 0, 1, 0) as f_skdp_bpjs,

            -- Surat Kontrol (SKDP / Surat Kontrol RS)
            IF((SELECT COUNT(sb.no_antrian) FROM skdp_bpjs sb WHERE sb.no_rkm_medis = r.no_rkm_medis AND DATE(sb.tanggal_rujukan) BETWEEN MIN(ki.tgl_masuk) AND IF(MAX(ki.tgl_keluar) IS NULL OR MAX(ki.tgl_keluar) = '0000-00-00', CURDATE(), MAX(ki.tgl_keluar))) > 0, 1, 0) as f_surat_kontrol

        FROM reg_periksa r
        INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
        INNER JOIN penjab pj ON r.kd_pj = pj.kd_pj
        INNER JOIN kamar_inap ki ON r.no_rawat = ki.no_rawat
        INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
        INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
        LEFT JOIN bridging_sep bs ON r.no_rawat = bs.no_rawat
        WHERE $where_sql
        GROUP BY r.no_rawat
        ORDER BY MIN(ki.tgl_masuk) DESC
        $limit_sql";

$stmt = $conn->prepare($sql);

if ($stmt === false) {
    die("<div style='color:red; padding:20px; background:#f8d7da; font-family:sans-serif; border-radius:5px;'>
            <h3>Konfigurasi SQL Error!</h3>
            <p>Ada ketidaksesuaian nama kolom database. Silakan laporkan detail error di bawah ini:</p>
            <code><strong>Error:</strong> " . $conn->error . "</code>
         </div>");
}

if(!empty($types)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();
$data_rows = [];
if ($result) {
    while ($row_item = $result->fetch_assoc()) {
        $data_rows[] = $row_item;
    }
}

// 5. QUERY KHUSUS FORMULIR ORDER DIET (HANYA PASIEN YANG MASIH DIRAWAT)
$diet_rows = [];
$sql_diet_only = "SELECT 
            r.no_rawat, r.no_rkm_medis, p.nm_pasien, p.tgl_lahir,
            $sql_diet_col
            SUBSTRING_INDEX(GROUP_CONCAT(CONCAT(k.kd_kamar, ' ', b.nm_bangsal) ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) as nm_bangsal,
            pj.png_jawab,
            SUBSTRING_INDEX(GROUP_CONCAT(ki.tgl_keluar ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1) as tgl_keluar,
            COALESCE(
                NULLIF(TRIM(SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(TRIM(ki.diagnosa_awal), '') ORDER BY ki.tgl_masuk ASC, ki.jam_masuk ASC SEPARATOR '||'), '||', 1)), ''),
                '-'
            ) as diagnosa_awal,
            COALESCE(
                NULLIF(TRIM(SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(TRIM(ki.diagnosa_akhir), '') ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC SEPARATOR '||'), '||', 1)), ''),
                (SELECT NULLIF(TRIM(rpr.diagnosa_utama), '') FROM resume_pasien_ranap rpr WHERE rpr.no_rawat = r.no_rawat LIMIT 1),
                '-'
            ) as diagnosa_akhir,
            (SELECT GROUP_CONCAT(d.nm_dokter SEPARATOR ' | ') FROM dpjp_ranap dr JOIN dokter d ON dr.kd_dokter = d.kd_dokter WHERE dr.no_rawat = r.no_rawat) as daftar_dpjp
        FROM reg_periksa r
        INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
        INNER JOIN penjab pj ON r.kd_pj = pj.kd_pj
        INNER JOIN kamar_inap ki ON r.no_rawat = ki.no_rawat
        INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
        INNER JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
        WHERE $where_sql
          AND $sql_masih_dirawat
          AND (ki.tgl_keluar IS NULL OR ki.tgl_keluar = '0000-00-00')
          AND (ki.stts_pulang IS NULL OR ki.stts_pulang = '' OR ki.stts_pulang = '-')
        GROUP BY r.no_rawat
        ORDER BY k.kd_kamar ASC, MIN(ki.tgl_masuk) DESC";
$stmt_diet = $conn->prepare($sql_diet_only);
if ($stmt_diet) {
    if (!empty($types)) {
        $stmt_diet->bind_param($types, ...$params);
    }
    $stmt_diet->execute();
    $res_diet = $stmt_diet->get_result();
    if ($res_diet) {
        while ($rd = $res_diet->fetch_assoc()) {
            $diet_rows[] = $rd;
        }
    }
    $stmt_diet->close();
}

function status_cek($val, $isExcel = false) {
    if($isExcel) {
        return $val ? "<td bgcolor='#E8F5E9' style='color:#0f7541; text-align:center; font-weight:bold;'>Ada</td>" : "<td bgcolor='#FEF2F2' style='color:#c0392b; text-align:center;'>-</td>";
    }
    return $val ? "<td style='background:#e8f5e9; color:#0f7541; font-weight:bold'>Ada</td>" : "<td style='background:#fff3e0; color:#d35400; font-weight:bold'>-</td>";
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Monitoring RME Perawat - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <?php if (!$isExcel): ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --kh-hijau: #0f7541;
            --kh-hijau-dark: #0b5730;
            --kh-oranye: #e67e22;
            --kh-oranye-dark: #d35400;
        }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f7f5; margin: 0; padding: 20px; font-size: 11px; color: #333; }
        .container { background: white; padding: 0 20px 20px 20px; border-radius: 12px; box-shadow: 0 6px 20px rgba(15, 117, 65, 0.08); overflow: hidden; border: 1px solid #dce5df; }
        .header-banner { background: linear-gradient(135deg, var(--kh-hijau) 0%, var(--kh-hijau-dark) 100%); color: white; margin: 0 -20px 20px -20px; padding: 18px 20px; border-bottom: 4px solid var(--kh-oranye); text-align: center; }
        h2 { color: #ffffff; text-transform: uppercase; margin: 0; font-size: 18px; letter-spacing: 0.8px; }
        h3 { color: #ffe0b2; margin: 4px 0 0 0; font-size: 13px; font-weight: 600; letter-spacing: 0.5px; }
        .filter { background: #ffffff; padding: 15px; border-radius: 8px; margin-bottom: 16px; border: 1px solid #e0e6ed; border-top: 3px solid var(--kh-oranye); box-shadow: 0 2px 6px rgba(0,0,0,0.03); }
        .stat-cards-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 18px;
        }
        .stat-card {
            background: #ffffff;
            border: 1px solid #d4ede1;
            border-radius: 10px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.03);
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(15, 117, 65, 0.08);
        }
        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            background: #e2f7ec;
            color: var(--kh-hijau);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }
        .stat-label {
            font-size: 10px;
            font-weight: 700;
            color: #6b8577;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .stat-val {
            font-size: 20px;
            font-weight: 700;
            color: #094f2b;
            line-height: 1.25;
            margin-top: 2px;
        }
        .stat-sub {
            font-size: 11px;
            color: #6b8577;
            margin-top: 2px;
        }
        .bed-kosong-list {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            margin-top: 6px;
            max-height: 75px;
            overflow-y: auto;
            padding-right: 2px;
        }
        .bed-kosong-pill {
            display: inline-block;
            background: #e8f5e9;
            color: var(--kh-hijau);
            border: 1px solid #b7e1cd;
            border-radius: 4px;
            padding: 2px 6px;
            font-size: 9.5px;
            font-weight: 700;
            line-height: 1.3;
        }
        @media (max-width: 992px) {
            .stat-cards-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 576px) {
            .stat-cards-grid { grid-template-columns: 1fr; }
        }
        .filter-row { display: flex; justify-content: center; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
        .f-group { display: flex; flex-direction: column; gap: 4px; }
        .f-group label { font-weight: bold; font-size: 10px; color: var(--kh-hijau); text-transform: uppercase; }
        input, select, button { padding: 8px 10px; border-radius: 5px; border: 1px solid #cbd5e1; font-size: 11px; outline: none; transition: 0.2s; }
        input:focus, select:focus { border-color: var(--kh-oranye); box-shadow: 0 0 0 2px rgba(230, 126, 34, 0.15); }
        .btn-cari { background: var(--kh-hijau); color: white; border: none; font-weight: bold; cursor: pointer; padding: 8px 16px; border-radius: 5px; }
        .btn-cari:hover { background: var(--kh-hijau-dark); }
        .btn-excel { background: var(--kh-oranye); color: white; border: none; font-weight: bold; cursor: pointer; padding: 8px 16px; text-decoration: none; border-radius: 5px; display: inline-block; transition: 0.2s; }
        .btn-excel:hover { background: var(--kh-oranye-dark); color: white; }
        .badge-total { font-size: 13px; font-weight: bold; color: var(--kh-hijau); background: #e8f5e9; border: 1px solid var(--kh-hijau); border-left: 4px solid var(--kh-oranye); padding: 6px 12px; border-radius: 5px; }
        .btn-reset { text-decoration: none; font-size: 11px; color: var(--kh-oranye-dark); font-weight: bold; padding: 8px 6px; }
        .btn-reset:hover { text-decoration: underline; }
        .scroll-area { max-height: 600px; overflow: auto; border: 1px solid #dce5df; border-radius: 6px; margin-top: 10px; }
        table { border-collapse: collapse; width: 100%; }
        .scroll-area table { min-width: 2700px; }
        thead th { position: sticky; top: 0; background: var(--kh-hijau); color: white; padding: 12px 6px; z-index: 10; border: 1px solid var(--kh-hijau-dark); border-bottom: 3px solid var(--kh-oranye); text-align: center; }
        tbody tr:hover td { background-color: #f9fbf9; }
        td { padding: 10px 6px; border: 1px solid #e9ecef; text-align: center; vertical-align: middle; }
        .norm { font-weight: bold; font-family: monospace; color: var(--kh-hijau); }
        .badge { padding: 4px 8px; border-radius: 10px; color: white; font-weight: bold; font-size: 10px; }
        .pagination-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 15px; padding: 12px 15px; background: #fff; border: 1px solid #e0e6ed; border-left: 4px solid var(--kh-oranye); border-radius: 6px; flex-wrap: wrap; gap: 10px; }
        .pagination-info { font-size: 12px; color: var(--kh-hijau); font-weight: bold; }
        .pagination-links { display: flex; gap: 6px; align-items: center; }
        .page-btn { padding: 6px 12px; border: 1px solid var(--kh-hijau); border-radius: 5px; text-decoration: none; color: var(--kh-hijau); font-weight: bold; font-size: 11px; background: #fff; transition: 0.2s; }
        .page-btn:hover { background: #fff3e0; border-color: var(--kh-oranye); color: var(--kh-oranye-dark); }
        .page-btn.active { background: var(--kh-oranye); border-color: var(--kh-oranye); color: #fff; }
        .page-btn.disabled { border-color: #cbd5e1; color: #94a3b8; pointer-events: none; background: #f8fafc; }
        .rekap-section { margin-top: 25px; }
        .rekap-title { color: var(--kh-hijau); font-size: 13px; font-weight: bold; text-transform: uppercase; border-bottom: 2px solid var(--kh-oranye); padding-bottom: 6px; margin-bottom: 12px; }
        .rekap-grid { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 14px; align-items: stretch; }
        .rekap-dpjp-card { display: flex; flex-direction: column; height: 100%; box-sizing: border-box; }
        .rekap-dpjp-body { flex: 1; display: flex; flex-direction: column; }
        .rekap-right-col { display: flex; flex-direction: column; gap: 12px; min-width: 0; height: 100%; }
        .rekap-right-col > .rekap-card:last-child { flex: 1; display: flex; flex-direction: column; }
        .rekap-right-col .rekap-table td { padding: 5px 8px; }
        .rekap-right-col .rekap-table th { padding: 6px 8px; }
        .umum-chart-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 7px; padding-bottom: 6px; border-bottom: 1px solid #eef2f0; }
        .umum-chart-head h4 { margin: 0; font-size: 11.5px; color: var(--kh-hijau); text-transform: uppercase; display: flex; align-items: center; gap: 6px; }
        .umum-chart-head select { padding: 3px 7px; border: 1px solid #b7e1cd; border-radius: 5px; font-size: 11px; font-weight: 700; color: var(--kh-hijau); background: #f0faf4; cursor: pointer; }
        .umum-kpi-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; margin-bottom: 6px; }
        .umum-kpi-row-year { display: grid; grid-template-columns: repeat(2, 1fr); gap: 6px; margin-bottom: 6px; }
        .umum-kpi-box { background: #f8fbf9; border: 1px solid #dcebe2; border-left: 3px solid var(--kh-hijau); border-radius: 6px; padding: 5px 8px; }
        .umum-kpi-box.u-prev { border-left-color: #dc2626; }
        .umum-kpi-box.u-delta { border-left-color: var(--kh-oranye); background: #fffaf5; }
        .umum-kpi-box.u-year-curr { border-left-color: #0b5730; background: #f0faf4; }
        .umum-kpi-box.u-year-prev { border-left-color: #dc2626; background: #fef2f2; }
        .umum-kpi-lbl { font-size: 8.5px; font-weight: 700; color: #64748b; text-transform: uppercase; line-height: 1.2; }
        .umum-kpi-val { font-size: 14px; font-weight: 800; color: #1e293b; margin-top: 1px; line-height: 1.15; }
        .umum-kpi-sub { font-size: 9px; color: #64748b; margin-top: 1px; line-height: 1.2; }
        .umum-chart-wrap { position: relative; height: 168px; min-height: 168px; flex: 1; width: 100%; }
        .rekap-card { background: #fff; border: 1px solid #dce5df; border-top: 3px solid var(--kh-hijau); border-radius: 8px; padding: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); box-sizing: border-box; }
        @media (max-width: 1100px) {
            .rekap-grid { grid-template-columns: 1fr; }
        }
        .rekap-card-oranye { border-top-color: var(--kh-oranye); }
        .rekap-card h4 { margin: 0 0 10px 0; font-size: 12px; color: var(--kh-hijau); text-transform: uppercase; }
        .rekap-card-oranye h4 { color: var(--kh-oranye-dark); }
        .rekap-table th { position: static; padding: 8px; font-size: 11px; }
        .rekap-table td { padding: 7px 8px; font-size: 11px; }
        .jb-pill { display: inline-block; background: #fff3e0; color: var(--kh-oranye-dark); border: 1px solid #f5cba7; border-radius: 4px; padding: 2px 7px; margin: 2px 3px 2px 0; font-size: 10px; font-weight: 600; }
        .jb-pill strong { color: var(--kh-hijau); }
        .tab-nav {
            display: flex;
            gap: 8px;
            border-bottom: 3px solid var(--kh-hijau);
            margin-bottom: 14px;
            padding-top: 4px;
        }
        .tab-btn {
            background: #e8f5e9;
            color: var(--kh-hijau);
            border: 1px solid #b7e1cd;
            border-bottom: none;
            padding: 10px 20px;
            border-radius: 8px 8px 0 0;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: 0.2s;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .tab-btn:hover {
            background: #d4ede1;
        }
        .tab-btn.active {
            background: var(--kh-hijau);
            color: #ffffff;
            border-color: var(--kh-hijau);
            box-shadow: 0 -2px 8px rgba(15, 117, 65, 0.15);
        }
        .tab-pane {
            display: none;
        }
        .tab-pane.active {
            display: block;
        }
        .diet-header-box {
            background: linear-gradient(135deg, #f0faf4 0%, #fff8f0 100%);
            border: 1px solid #d4ede1;
            border-left: 5px solid var(--kh-oranye);
            border-radius: 8px;
            padding: 14px 18px;
            margin-bottom: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .diet-header-title {
            font-size: 16px;
            font-weight: 800;
            color: var(--kh-hijau);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin: 0;
        }
        .diet-header-sub {
            font-size: 11px;
            color: #555;
            margin-top: 3px;
            font-weight: 600;
        }
        .diet-table {
            width: 100%;
            border-collapse: collapse;
        }
        .diet-table thead th {
            position: sticky;
            top: 0;
            background: var(--kh-hijau);
            color: #fff;
            padding: 11px 8px;
            border: 1px solid var(--kh-hijau-dark);
            border-bottom: 3px solid var(--kh-oranye);
            font-size: 11px;
            text-transform: uppercase;
        }
        .diet-table tbody td {
            padding: 10px 8px;
            border: 1px solid #dce5df;
            font-size: 11px;
        }
        .diet-input-cell {
            min-width: 140px;
            background: #fffdf9;
            font-weight: 600;
            color: #094f2b;
        }
        .diet-input-cell:focus {
            background: #fff3e0;
            outline: 2px solid var(--kh-oranye);
        }
        .chart-ranap-section {
            margin-top: 24px;
            background: #ffffff;
            border: 1px solid #d4ede1;
            border-top: 4px solid var(--kh-hijau);
            border-radius: 10px;
            padding: 18px 20px;
            box-shadow: 0 3px 10px rgba(0, 0, 0, 0.04);
        }
        .chart-ranap-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid #e6f0ea;
        }
        .chart-ranap-title {
            margin: 0;
            font-size: 14px;
            font-weight: 800;
            color: var(--kh-hijau);
            text-transform: uppercase;
            letter-spacing: 0.4px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .chart-ranap-sub {
            font-size: 11px;
            color: #64748b;
            margin-top: 3px;
            font-weight: 600;
        }
        .chart-ranap-controls {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .chart-ranap-controls label {
            font-size: 11px;
            font-weight: 700;
            color: var(--kh-hijau);
        }
        .chart-ranap-controls select {
            padding: 6px 12px;
            border: 1px solid #b7e1cd;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            color: var(--kh-hijau);
            background: #f0faf4;
            cursor: pointer;
        }
        .chart-kpi-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .chart-kpi-box {
            background: #f8fbf9;
            border: 1px solid #dcebe2;
            border-left: 4px solid var(--kh-hijau);
            border-radius: 8px;
            padding: 10px 14px;
        }
        .chart-kpi-box.kpi-prev {
            border-left-color: #dc2626;
        }
        .chart-kpi-box.kpi-delta {
            border-left-color: var(--kh-oranye);
            background: #fffaf5;
        }
        .chart-kpi-box.kpi-year {
            border-left-color: #0b5730;
        }
        .chart-kpi-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.4px;
        }
        .chart-kpi-val {
            font-size: 20px;
            font-weight: 800;
            color: #1e293b;
            margin-top: 2px;
            line-height: 1.2;
        }
        .chart-kpi-sub {
            font-size: 10.5px;
            color: #64748b;
            margin-top: 2px;
        }
        .delta-up { color: #15803d !important; }
        .delta-down { color: #dc2626 !important; }
        .chart-canvas-wrap {
            position: relative;
            height: 360px;
            width: 100%;
        }
        @media print {
            .filter, .stat-cards-grid, .tab-nav, .pagination-bar, .rekap-section, .chart-ranap-section, .no-print {
                display: none !important;
            }
            .container {
                box-shadow: none;
                border: none;
                padding: 0;
            }
            .scroll-area {
                max-height: none !important;
                overflow: visible !important;
                border: none !important;
            }
        }
    </style>
    <?php else: ?>
    <style>
        .str { mso-number-format:"\@"; } /* Mengunci data string agar No. RM / No. Rawat tidak corrupt */
        thead th { background-color: #0F7541; color: #FFFFFF; font-weight: bold; text-align: center; border-bottom: 2px solid #E67E22; }
        td { vertical-align: middle; }
    </style>
    <?php endif; ?>
</head>
<body>

<div class="container">
    <?php
    if ($tgl_masuk_awal && $tgl_masuk_akhir && $tgl_pulang_awal && $tgl_pulang_akhir) {
        $label_periode = 'Masuk: ' . date('d/m/Y', strtotime($tgl_masuk_awal)) . ' - ' . date('d/m/Y', strtotime($tgl_masuk_akhir)) . ' | Pulang: ' . date('d/m/Y', strtotime($tgl_pulang_awal)) . ' - ' . date('d/m/Y', strtotime($tgl_pulang_akhir));
    } elseif ($tgl_pulang_awal && $tgl_pulang_akhir) {
        $label_periode = 'Periode Pulang: ' . date('d/m/Y', strtotime($tgl_pulang_awal)) . ' - ' . date('d/m/Y', strtotime($tgl_pulang_akhir));
    } else {
        $label_periode = 'Periode Masuk: ' . date('d/m/Y', strtotime($tgl_masuk_awal)) . ' - ' . date('d/m/Y', strtotime($tgl_masuk_akhir));
    }
    ?>
    <?php if (!$isExcel): ?>
    <?= rme_back_to_dashboard_bar() ?>
    <div class="header-banner">
        <h2><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h2>
        <h3>KUNJUNGAN & MONITORING RME PERAWAT RAWAT INAP</h3>
    </div>
    <div class="filter">
        <form method="GET">
            <div class="filter-row">
                <div class="f-group">
                    <label>TANGGAL MASUK</label>
                    <div>
                        <input type="date" id="tgl_masuk_awal" name="tgl_masuk_awal" value="<?=$tgl_masuk_awal?>" onchange="onMasukChange()"> s/d 
                        <input type="date" id="tgl_masuk_akhir" name="tgl_masuk_akhir" value="<?=$tgl_masuk_akhir?>" onchange="onMasukChange()">
                    </div>
                </div>
                
                <div class="f-group">
                    <label>TANGGAL PULANG </label>
                    <div>
                        <input type="date" id="tgl_pulang_awal" name="tgl_pulang_awal" value="<?=$tgl_pulang_awal?>" onchange="onPulangChange()"> s/d 
                        <input type="date" id="tgl_pulang_akhir" name="tgl_pulang_akhir" value="<?=$tgl_pulang_akhir?>" onchange="onPulangChange()">
                    </div>
                </div>

                <div class="f-group">
                    <label>DOKTER DPJP UTAMA</label>
                    <select name="kd_dokter">
                        <option value="">- Semua Dokter -</option>
                        <?php
                        $docs = $conn->query("SELECT DISTINCT d.kd_dokter, d.nm_dokter
                            FROM dokter d
                            INNER JOIN dpjp_ranap dr ON d.kd_dokter = dr.kd_dokter
                            INNER JOIN reg_periksa r ON dr.no_rawat = r.no_rawat
                            INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
                            INNER JOIN kamar_inap ki ON r.no_rawat = ki.no_rawat
                            INNER JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                            WHERE d.status = '1'
                              AND r.status_lanjut = 'Ranap'
                              " . (($tgl_masuk_awal && $tgl_masuk_akhir)
                                  ? "AND ki.tgl_masuk BETWEEN '" . $conn->real_escape_string($tgl_masuk_awal) . "' AND '" . $conn->real_escape_string($tgl_masuk_akhir) . "' "
                                  : "") . "
                              " . (($tgl_pulang_awal && $tgl_pulang_akhir)
                                  ? "AND (ki.tgl_keluar BETWEEN '" . $conn->real_escape_string($tgl_pulang_awal) . "' AND '" . $conn->real_escape_string($tgl_pulang_akhir) . "' AND ki.tgl_keluar != '0000-00-00' AND (ki.stts_pulang IS NULL OR ki.stts_pulang != 'Pindah Kamar')) "
                                  : "") . "
                              " . (($kd_bangsal && isset($map_bangsal_sql[$kd_bangsal]))
                                  ? "AND " . $map_bangsal_sql[$kd_bangsal] . " "
                                  : "") . "
                              " . ($kd_pj === 'BPJS_ALL'
                                  ? "AND r.kd_pj IN ($bpjs_codes_sql) "
                                  : ($kd_pj !== ''
                                      ? "AND r.kd_pj = '" . $conn->real_escape_string($kd_pj) . "' "
                                      : "")) . "
                              " . ($status_rawat === 'dirawat'
                                  ? "AND $sql_masih_dirawat "
                                  : ($status_rawat === 'pulang'
                                      ? "AND $sql_sudah_pulang "
                                      : "")) . "
                              " . ($keyword
                                  ? "AND (p.nm_pasien LIKE '%" . $conn->real_escape_string($keyword) . "%'
                                         OR r.no_rkm_medis LIKE '%" . $conn->real_escape_string($keyword) . "%'
                                         OR r.no_rawat LIKE '%" . $conn->real_escape_string($keyword) . "%') "
                                  : "") . "
                            ORDER BY d.nm_dokter");
                        while($d = $docs->fetch_assoc()) {
                            $s = ($kd_dokter == $d['kd_dokter']) ? 'selected' : '';
                            echo '<option value="' . htmlspecialchars($d['kd_dokter'], ENT_QUOTES, 'UTF-8') . '" ' . $s . '>' . htmlspecialchars($d['nm_dokter'], ENT_QUOTES, 'UTF-8') . '</option>';
                        }
                        ?>
                    </select>
                </div>

                <div class="f-group">
                    <label>NURSE STATION / LANTAI</label>
                    <select name="kd_bangsal">
                        <option value="">- Semua Lantai / Nurse Station -</option>
                        <option value="lt3" <?= $kd_bangsal === 'lt3' ? 'selected' : '' ?>>1. Lantai 3 (Anggrek 1-3, Bougenvil 1-2, Mawar, Jasmin)</option>
                        <option value="lt3_vip" <?= $kd_bangsal === 'lt3_vip' ? 'selected' : '' ?>>2. Lantai 3 VIP (Lily 1-7, Magnolia 1-6)</option>
                        <option value="lt2" <?= $kd_bangsal === 'lt2' ? 'selected' : '' ?>>3. Lantai 2 (Sakura 1-5, R.212-213, Edelweis 1-4, Tulip 1-4)</option>
                        <option value="icu" <?= $kd_bangsal === 'icu' ? 'selected' : '' ?>>4. ICU (ICU, NICU, PICU)</option>
                        <option value="perina" <?= $kd_bangsal === 'perina' ? 'selected' : '' ?>>5. Perina</option>
                    </select>
                </div>

                <div class="f-group">
                    <label>JENIS BAYAR</label>
                    <select name="kd_pj">
                        <option value="">- Semua Jenis Bayar -</option>
                        <option value="BPJS_ALL" <?= $kd_pj === 'BPJS_ALL' ? 'selected' : '' ?>>Semua BPJS (Gabungan)</option>
                        <?php
                        $penjabs = $conn->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC");
                        if ($penjabs) {
                            while ($pj = $penjabs->fetch_assoc()) {
                                $sel_pj = ($kd_pj === $pj['kd_pj']) ? 'selected' : '';
                                echo '<option value="' . htmlspecialchars($pj['kd_pj'], ENT_QUOTES, 'UTF-8') . '" ' . $sel_pj . '>' . htmlspecialchars($pj['png_jawab'], ENT_QUOTES, 'UTF-8') . '</option>';
                            }
                        }
                        ?>
                    </select>
                </div>

                <div class="f-group">
                    <label>STATUS RAWAT</label>
                    <select name="status_rawat">
                        <option value="">- Semua Status -</option>
                        <option value="dirawat" <?= $status_rawat === 'dirawat' ? 'selected' : '' ?>>Masih Dirawat</option>
                        <option value="pulang" <?= $status_rawat === 'pulang' ? 'selected' : '' ?>>Sudah Pulang</option>
                    </select>
                </div>

                <div class="f-group">
                    <label>CARI PASIEN</label>
                    <input type="text" name="keyword" value="<?=$keyword?>" placeholder="Nama / No. RM / No. Rawat" style="width:180px">
                </div>

                <input type="hidden" id="active_tab" name="tab" value="<?=htmlspecialchars($tab)?>">
                <button type="submit" class="btn-cari">FILTER DATA</button>
                <a id="btn_export_excel" href="?action=excel&tab=<?=urlencode($tab)?>&tgl_masuk_awal=<?=urlencode($tgl_masuk_awal)?>&tgl_masuk_akhir=<?=urlencode($tgl_masuk_akhir)?>&tgl_pulang_awal=<?=urlencode($tgl_pulang_awal)?>&tgl_pulang_akhir=<?=urlencode($tgl_pulang_akhir)?>&kd_dokter=<?=urlencode($kd_dokter)?>&kd_bangsal=<?=urlencode($kd_bangsal)?>&kd_pj=<?=urlencode($kd_pj)?>&status_rawat=<?=urlencode($status_rawat)?>&keyword=<?=urlencode($keyword)?>" class="btn-excel">EXPORT EXCEL</a>
                <div class="badge-total">
                    Jumlah Pasien: <?=number_format($total_pasien, 0, ',', '.') ?>
                </div>
                <a href="?" class="btn-reset">Reset</a>
            </div>
        </form>
        <script>
            function onPulangChange() {
                var pAwal  = document.getElementById('tgl_pulang_awal');
                var pAkhir = document.getElementById('tgl_pulang_akhir');
                if (pAwal.value || pAkhir.value) {
                    document.getElementById('tgl_masuk_awal').value  = '';
                    document.getElementById('tgl_masuk_akhir').value = '';
                }
            }
            function onMasukChange() {
                var mAwal  = document.getElementById('tgl_masuk_awal');
                var mAkhir = document.getElementById('tgl_masuk_akhir');
                if (mAwal.value || mAkhir.value) {
                    document.getElementById('tgl_pulang_awal').value  = '';
                    document.getElementById('tgl_pulang_akhir').value = '';
                }
            }
            function switchTab(tabName) {
                document.getElementById('active_tab').value = tabName;
                document.getElementById('btn-tab-rme').classList.toggle('active', tabName === 'rme');
                document.getElementById('btn-tab-diet').classList.toggle('active', tabName === 'diet');
                document.getElementById('pane-rme').classList.toggle('active', tabName === 'rme');
                document.getElementById('pane-diet').classList.toggle('active', tabName === 'diet');

                // Update link export excel & pagination agar menyertakan tab yang sedang aktif
                var excelBtn = document.getElementById('btn_export_excel');
                if (excelBtn) {
                    excelBtn.href = excelBtn.href.replace(/([?&])tab=[^&]*/, '$1tab=' + encodeURIComponent(tabName));
                }
                var pageLinks = document.querySelectorAll('.pagination-links a.page-btn');
                pageLinks.forEach(function(link) {
                    if (link.href) {
                        link.href = link.href.replace(/([?&])tab=[^&]*/, '$1tab=' + encodeURIComponent(tabName));
                    }
                });
            }
        </script>
    </div>

    <?php
    $pct_isi    = $bed_total > 0 ? round(($bed_isi / $bed_total) * 100, 1) : 0;
    $pct_kosong = $bed_total > 0 ? round(($bed_kosong / $bed_total) * 100, 1) : 0;
    $label_unit_bed = 'Semua lantai / nurse station';
    $map_nama_unit = [
        'lt3'     => '1. Lantai 3',
        'lt3_vip' => '2. Lantai 3 VIP',
        'lt2'     => '3. Lantai 2',
        'icu'     => '4. ICU (ICU, NICU, PICU)',
        'perina'  => '5. Perina',
    ];
    if ($kd_bangsal && isset($map_nama_unit[$kd_bangsal])) {
        $label_unit_bed = 'Unit: ' . $map_nama_unit[$kd_bangsal];
    }
    ?>
    <div class="stat-cards-grid">
        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-bed"></i>
            </div>
            <div>
                <div class="stat-label">Total Kamar / Bed</div>
                <div class="stat-val"><?= number_format($bed_total, 0, ',', '.') ?></div>
                <div class="stat-sub"><?= htmlspecialchars($label_unit_bed) ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-bed-pulse"></i>
            </div>
            <div>
                <div class="stat-label">Terisi</div>
                <div class="stat-val"><?= number_format($bed_isi, 0, ',', '.') ?></div>
                <div class="stat-sub"><?= $pct_isi ?>% dari total bed<?= $bed_booking > 0 ? ' (+' . $bed_booking . ' dibooking)' : '' ?></div>
            </div>
        </div>
        <div class="stat-card" style="align-items: flex-start;">
            <div class="stat-icon" style="margin-top: 2px;">
                <i class="fa-solid fa-door-open"></i>
            </div>
            <div style="flex: 1; min-width: 0;">
                <div class="stat-label">Kosong</div>
                <div class="stat-val"><?= number_format($bed_kosong, 0, ',', '.') ?></div>
                <div class="stat-sub"><?= $pct_kosong ?>% dari total bed tersedia</div>
                <?php if (!empty($list_bed_kosong)): ?>
                <div class="bed-kosong-list">
                    <?php foreach ($list_bed_kosong as $bk): ?>
                        <span class="bed-kosong-pill" title="<?= htmlspecialchars(trim($bk['kd_kamar']) . ($bk['nm_bangsal'] ? ' - ' . $bk['nm_bangsal'] : '') . ($bk['kelas'] ? ' (' . $bk['kelas'] . ')' : '')) ?>">
                            <?= htmlspecialchars(trim($bk['kd_kamar'])) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">
                <i class="fa-solid fa-hospital-user"></i>
            </div>
            <div>
                <div class="stat-label">Total Pasien (Periode)</div>
                <div class="stat-val"><?= number_format($total_pasien, 0, ',', '.') ?></div>
                <div class="stat-sub"><?= htmlspecialchars($label_periode) ?></div>
            </div>
        </div>
    </div>

    <div class="tab-nav">
        <button type="button" id="btn-tab-rme" class="tab-btn <?= $tab === 'rme' ? 'active' : '' ?>" onclick="switchTab('rme')">
            <i class="fa-solid fa-clipboard-check"></i> MONITORING RME PERAWAT
        </button>
        <button type="button" id="btn-tab-diet" class="tab-btn <?= $tab === 'diet' ? 'active' : '' ?>" onclick="switchTab('diet')">
            <i class="fa-solid fa-utensils"></i> FORMULIR ORDER DIET
        </button>
    </div>
    <?php else: ?>
    <table border="0">
        <tr>
            <td colspan="<?= $tab === 'diet' ? 8 : 24 ?>" style="font-size:16px; font-weight:bold; text-align:center;"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></td>
        </tr>
        <tr>
            <td colspan="<?= $tab === 'diet' ? 8 : 24 ?>" style="font-size:13px; font-weight:bold; text-align:center; color:#555;">
                <?= $tab === 'diet' ? 'FORMULIR ORDER DIET PASIEN' : 'DASHBOARD MONITORING RME PERAWAT RAWAT INAP' ?>
            </td>
        </tr>
        <tr>
            <td colspan="<?= $tab === 'diet' ? 8 : 24 ?>" style="font-size:11px; text-align:center;"><?= htmlspecialchars($label_periode) ?></td>
        </tr>
        <tr><td colspan="<?= $tab === 'diet' ? 8 : 24 ?>"></td></tr>
    </table>
    <?php endif; ?>

    <?php if (!$isExcel || $tab === 'rme'): ?>
    <div id="pane-rme" class="<?= (!$isExcel) ? ('tab-pane ' . ($tab === 'rme' ? 'active' : '')) : '' ?>">
        <div class="<?= (!$isExcel) ? 'scroll-area' : '' ?>">
            <table border="1" cellpadding="5" cellspacing="0">
                <thead>
                    <tr>
                        <th width="40">No</th>
                        <th width="140">No. Rawat</th>
                        <th width="90">No. RM</th>
                        <th width="220">Nama Pasien</th>
                        <th width="200">Bangsal / Kamar</th>
                        <th width="70">Kelas</th>
                        <th width="250">DPJP Utama</th>
                        <th width="130">Jenis Bayar</th>
                        <th width="100">Tgl Masuk</th>
                        <th width="100">Tgl Pulang</th>
                        <th width="160">Diagnosa Awal</th>
                        <th width="160">Diagnosa Akhir</th>
                        <th width="130">Status Pulang</th>
                        <th width="140">Awal Keperawatan IGD</th>
                        <th width="120">SOAP Rajal</th>
                        <th width="140">Awal Keperawatan Ranap</th>
                        <th width="120">SOAP Ranap</th>
                        <th width="120">Resiko Jatuh</th>
                        <th width="130">Pemantauan PEWS /EWS/MEOWS</th>
                        <th width="130">CPPT Perawat</th>
                        <th width="150">Perencanaan Pemulangan</th>
                        <th width="160">Transfer Ruangan (Opsional)</th> 
                        <th width="150">Surat Kontrol BPJS (SKDP)</th>
                        <th width="130">Surat Kontrol</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $no = $isExcel ? 1 : ($offset + 1);
                    foreach ($data_rows as $r):
                    ?>
                    <tr>
                        <td style="text-align:center;"><?=$no++?></td>
                        <td class="str" style="text-align:center; mso-number-format:'\@';"><?=$r['no_rawat']?></td>
                        <td class="str" style="text-align:center; mso-number-format:'\@';"><?=$r['no_rkm_medis']?></td>
                        <td style="text-align:left;"><?=$r['nm_pasien']?></td>
                        <td style="text-align:left;"><?=$r['nm_bangsal']?></td>
                        <td style="text-align:center;"><?=$r['kelas']?></td>
                        <td style="text-align:left; font-size:10px;"><?=$r['daftar_dpjp'] ?: '-'?></td>
                        <td style="text-align:center;"><?=$r['png_jawab'] ?: '-'?></td>
                        <td style="text-align:center;"><?=date('d/m/Y', strtotime($r['tgl_masuk']))?></td>
                        <td style="text-align:center;"><?=($r['tgl_keluar'] && $r['tgl_keluar'] != '0000-00-00') ? date('d/m/Y', strtotime($r['tgl_keluar'])) : "Masih di rawat"?></td>
                        <td style="text-align:left;"><?=htmlspecialchars($r['diagnosa_awal'])?></td>
                        <td style="text-align:left;"><?=htmlspecialchars($r['diagnosa_akhir'])?></td>
                        <td style="text-align:center;"><?=htmlspecialchars($r['status_pulang'] ?: '-')?></td>
                        
                        <?=status_cek($r['f_awal_keperawatan_igd'], $isExcel)?>
                        <?=status_cek($r['f_soap_rajal'], $isExcel)?>
                        <?=status_cek($r['f_awal_keperawatan'], $isExcel)?>
                        <?=status_cek($r['f_soap_ranap'], $isExcel)?>
                        <?=status_cek($r['f_resiko_jatuh'], $isExcel)?>
                        <?=status_cek($r['f_pews'], $isExcel)?>
                        <?=status_cek($r['f_cppt_perawat'], $isExcel)?>
                        <?=status_cek($r['f_discharge_planning'], $isExcel)?>

                        <?=status_cek($r['f_transfer_ruang'], $isExcel)?>
                        <?=status_cek($r['f_skdp_bpjs'], $isExcel)?>
                        <?=status_cek($r['f_surat_kontrol'], $isExcel)?>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (count($data_rows) == 0): ?>
                    <tr>
                        <td colspan="23" style="padding:20px; font-weight:bold; color:red; text-align:center;">Data tidak ditemukan berdasarkan filter pilihan.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$isExcel || $tab === 'diet'): ?>
    <div id="pane-diet" class="<?= (!$isExcel) ? ('tab-pane ' . ($tab === 'diet' ? 'active' : '')) : '' ?>">
        <?php if (!$isExcel): ?>
        <div class="diet-header-box">
            <div>
                <h3 class="diet-header-title"><i class="fa-solid fa-utensils"></i> Formulir Order Diet Pasien</h3>
                <div class="diet-header-sub">
                    <?= htmlspecialchars($label_unit_bed) ?> &bull; Status: <strong>Pasien Masih Dirawat (<?= count($diet_rows) ?> Pasien)</strong>
                </div>
            </div>
            <div class="no-print" style="display:flex; gap:8px;">
                <button type="button" onclick="window.print()" class="btn-cari" style="display:inline-flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-print"></i> CETAK FORMULIR
                </button>
                <a href="?action=excel&tab=diet&tgl_masuk_awal=<?=urlencode($tgl_masuk_awal)?>&tgl_masuk_akhir=<?=urlencode($tgl_masuk_akhir)?>&tgl_pulang_awal=<?=urlencode($tgl_pulang_awal)?>&tgl_pulang_akhir=<?=urlencode($tgl_pulang_akhir)?>&kd_dokter=<?=urlencode($kd_dokter)?>&kd_bangsal=<?=urlencode($kd_bangsal)?>&kd_pj=<?=urlencode($kd_pj)?>&status_rawat=<?=urlencode($status_rawat)?>&keyword=<?=urlencode($keyword)?>" class="btn-excel" style="display:inline-flex; align-items:center; gap:6px;">
                    <i class="fa-solid fa-file-excel"></i> EXPORT EXCEL DIET
                </a>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?= (!$isExcel) ? 'scroll-area' : '' ?>" style="<?= (!$isExcel) ? 'max-height:none;' : '' ?>">
            <table class="diet-table" border="1" cellpadding="6" cellspacing="0" style="min-width:100%;">
                <thead>
                    <tr>
                        <th width="45">No.</th>
                        <th width="200">Bangsal / Kamar</th>
                        <th width="220">Nama Pasien</th>
                        <th width="110">Tanggal Lahir</th>
                        <th width="130">Jenis Bayar</th>
                        <th width="230">DPJP</th>
                        <th width="200">Diagnosa</th>
                        <th width="180">DIET</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $no_diet = 1;
                    foreach ($diet_rows as $r):
                        $tgl_lahir_fmt = (!empty($r['tgl_lahir']) && $r['tgl_lahir'] !== '0000-00-00')
                            ? date('d/m/Y', strtotime($r['tgl_lahir']))
                            : '-';
                        $diagnosa_diet = (!empty($r['diagnosa_akhir']) && $r['diagnosa_akhir'] !== '-')
                            ? $r['diagnosa_akhir']
                            : ($r['diagnosa_awal'] ?: '-');

                        $raw_instruksi = ($r['diet_pasien'] && $r['diet_pasien'] !== '-') ? trim($r['diet_pasien']) : '';
                        $diet_tampil   = $raw_instruksi;
                        if ($raw_instruksi !== '') {
                            $lines = preg_split('/\r\n|\r|\n/', $raw_instruksi);
                            $matched_lines = [];
                            $count_lines = count($lines);
                            for ($i = 0; $i < $count_lines; $i++) {
                                $ln = trim($lines[$i]);
                                if ($ln !== '' && preg_match('/(diet|diit)/i', $ln)) {
                                    $matched_lines[] = $ln;
                                    // Jika baris hanya berisi "Diet:" atau "Diit:", sertakan baris berikutnya
                                    if (preg_match('/^(?:[-*•\d.]+\s*)?(?:diet|diit)\s*[:=-]?\s*$/i', $ln) && isset($lines[$i + 1]) && trim($lines[$i + 1]) !== '') {
                                        $matched_lines[] = trim($lines[$i + 1]);
                                        $i++;
                                    }
                                }
                            }
                            if (!empty($matched_lines)) {
                                $diet_tampil = implode('; ', $matched_lines);
                            }
                        }
                    ?>
                    <tr>
                        <td style="text-align:center;"><?=$no_diet++?></td>
                        <td style="text-align:left; font-weight:600;"><?=htmlspecialchars($r['nm_bangsal'] ?: '-')?></td>
                        <td style="text-align:left;">
                            <strong><?=htmlspecialchars($r['nm_pasien'])?></strong><br>
                            <span style="font-size:10px; color:#0f7541; font-family:monospace;">RM: <?=htmlspecialchars($r['no_rkm_medis'])?></span>
                        </td>
                        <td style="text-align:center;"><?=$tgl_lahir_fmt?></td>
                        <td style="text-align:center;"><?=htmlspecialchars($r['png_jawab'] ?: '-')?></td>
                        <td style="text-align:left; font-size:10.5px;"><?=htmlspecialchars($r['daftar_dpjp'] ?: '-')?></td>
                        <td style="text-align:left;"><?=htmlspecialchars($diagnosa_diet)?></td>
                        <td class="diet-input-cell" style="text-align:left;" <?= !$isExcel ? 'contenteditable="true" title="' . htmlspecialchars($raw_instruksi ?: 'Klik untuk mengisi/mengubah catatan diet') . '"' : '' ?>>
                            <?=htmlspecialchars($diet_tampil ?: '-')?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (count($diet_rows) == 0): ?>
                    <tr>
                        <td colspan="8" style="padding:20px; font-weight:bold; color:red; text-align:center;">Tidak ada data pasien yang masih dirawat pada filter pilihan.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$isExcel && $total_pasien > 0):
        $base_query = [
            'tab'              => $tab,
            'tgl_masuk_awal'   => $tgl_masuk_awal,
            'tgl_masuk_akhir'  => $tgl_masuk_akhir,
            'tgl_pulang_awal'  => $tgl_pulang_awal,
            'tgl_pulang_akhir' => $tgl_pulang_akhir,
            'kd_dokter'        => $kd_dokter,
            'kd_bangsal'       => $kd_bangsal,
            'kd_pj'            => $kd_pj,
            'status_rawat'     => $status_rawat,
            'keyword'          => $keyword
        ];
        $start_item = $offset + 1;
        $end_item   = min($offset + $limit, $total_pasien);
    ?>
    <div class="pagination-bar">
        <div class="pagination-info">
            Menampilkan <?= $start_item ?> - <?= $end_item ?> dari <?= number_format($total_pasien, 0, ',', '.') ?> pasien (Halaman <?= $page ?> dari <?= $total_pages ?>)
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

    <?php if ($total_pasien > 0 && (!$isExcel || $tab === 'rme')): ?>
    <div class="rekap-section">
        <?php if (!$isExcel): ?>
        <div class="rekap-title">REKAPITULASI PASIEN PER DPJP & JENIS BAYAR</div>
        <div class="rekap-grid">
            <div class="rekap-card rekap-dpjp-card">
                <h4>Rekapitulasi Per DPJP Utama</h4>
                <div class="rekap-dpjp-body">
                    <table class="rekap-table" border="1" cellpadding="5" cellspacing="0">
                        <thead>
                            <tr>
                                <th width="40">No</th>
                                <th>Dokter DPJP</th>
                                <th>Rincian Jenis Bayar</th>
                                <th width="110">Jumlah Pasien</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no_dpjp = 1; foreach ($rekap_dpjp as $dpjp_name => $info): ?>
                            <tr>
                                <td><?= $no_dpjp++ ?></td>
                                <td style="text-align:left; font-weight:bold; color:#0f7541;"><?= htmlspecialchars($dpjp_name) ?></td>
                                <td style="text-align:left;">
                                    <?php foreach ($info['bayar'] as $jb_name => $jb_cnt): ?>
                                        <span class="jb-pill"><?= htmlspecialchars($jb_name) ?>: <strong><?= $jb_cnt ?></strong></span>
                                    <?php endforeach; ?>
                                </td>
                                <td style="font-weight:bold; color:#d35400; background:#fff3e0;"><?= $info['total'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr style="background:#e8f5e9; font-weight:bold;">
                                <td colspan="3" style="text-align:right; color:#0f7541;">TOTAL KESELURUHAN PASIEN</td>
                                <td style="color:#0f7541; font-size:12px;"><?= number_format($total_pasien, 0, ',', '.') ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="rekap-right-col">
                <div class="rekap-card rekap-card-oranye">
                    <h4>Rekapitulasi Jenis Bayar</h4>
                    <table class="rekap-table" border="1" cellpadding="5" cellspacing="0">
                        <thead>
                            <tr>
                                <th width="40">No</th>
                                <th>Jenis Bayar</th>
                                <th width="110">Jumlah Pasien</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $no_jb = 1; ?>
                            <?php if (!empty($rekap_bayar_bpjs)): ?>
                                <?php foreach ($rekap_bayar_bpjs as $jb_name => $jb_cnt): ?>
                                <tr>
                                    <td><?= $no_jb++ ?></td>
                                    <td style="text-align:left; font-weight:bold;"><?= htmlspecialchars($jb_name) ?></td>
                                    <td style="font-weight:bold; color:#0f7541;"><?= number_format($jb_cnt, 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <tr style="background:#e8f5e9; font-weight:bold;">
                                    <td colspan="2" style="text-align:right; color:#0f7541;">TOTAL BPJS (GABUNGAN)</td>
                                    <td style="color:#0f7541; font-size:12px;"><?= number_format($total_bpjs, 0, ',', '.') ?></td>
                                </tr>
                            <?php endif; ?>

                            <?php if (!empty($rekap_bayar_non_bpjs)): ?>
                                <?php foreach ($rekap_bayar_non_bpjs as $jb_name => $jb_cnt): ?>
                                <tr>
                                    <td><?= $no_jb++ ?></td>
                                    <td style="text-align:left; font-weight:bold;"><?= htmlspecialchars($jb_name) ?></td>
                                    <td style="font-weight:bold; color:#0f7541;"><?= number_format($jb_cnt, 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (!empty($rekap_bayar_bpjs)): ?>
                                <tr style="background:#f8fafc; font-weight:bold;">
                                    <td colspan="2" style="text-align:right; color:#475569;">TOTAL NON-BPJS</td>
                                    <td style="color:#475569; font-size:12px;"><?= number_format($total_non_bpjs, 0, ',', '.') ?></td>
                                </tr>
                                <?php endif; ?>
                            <?php endif; ?>

                            <tr style="background:#fff3e0; font-weight:bold;">
                                <td colspan="2" style="text-align:right; color:#d35400;">TOTAL KESELURUHAN</td>
                                <td style="color:#d35400; font-size:12px;"><?= number_format($total_pasien, 0, ',', '.') ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <?php if ($chart_umum_data):
                    $usum = $chart_umum_data['summary'];
                    $u_diff = (int)$usum['diff_val'];
                    $u_pct  = $usum['pct_val'];
                    $u_sign = $u_diff > 0 ? '+' : '';
                    $u_delta_cls = $u_diff >= 0 ? 'delta-up' : 'delta-down';
                    $u_pct_txt = ($u_pct !== null)
                        ? (($u_pct > 0 ? '+' : '') . number_format($u_pct, 1, ',', '.') . '%')
                        : '-';
                ?>
                <div class="rekap-card">
                    <div class="umum-chart-head">
                        <div>
                            <h4><i class="fa-solid fa-user-group" style="color:var(--kh-oranye);"></i> Grafik Pasien Umum (Per Bulan)</h4>
                            <div style="font-size:10px; color:#64748b; margin-top:2px;">PRIBADI / UMUM &bull; Perbandingan Bulan Sebelumnya</div>
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <select id="chartUmumYearSelect" title="Pilih Tahun">
                                <?php foreach ($chart_years as $yr): ?>
                                    <option value="<?= $yr ?>" <?= ($yr === $chart_year) ? 'selected' : '' ?>><?= $yr ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span id="chartUmumLoading" style="display:none; font-size:10px; color:var(--kh-oranye);"><i class="fa-solid fa-spinner fa-spin"></i></span>
                        </div>
                    </div>

                    <div class="umum-kpi-row">
                        <div class="umum-kpi-box u-prev">
                            <div class="umum-kpi-lbl" id="uKpiPrevLbl"><?= htmlspecialchars($usum['prev_label']) ?></div>
                            <div class="umum-kpi-val" id="uKpiPrevVal" style="color:#dc2626;"><?= number_format($usum['prev_val'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Bulan lalu</div>
                        </div>
                        <div class="umum-kpi-box">
                            <div class="umum-kpi-lbl" id="uKpiCurrLbl"><?= htmlspecialchars($usum['curr_label']) ?></div>
                            <div class="umum-kpi-val" id="uKpiCurrVal" style="color:var(--kh-hijau);"><?= number_format($usum['curr_val'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Bulan ini</div>
                        </div>
                        <div class="umum-kpi-box u-delta">
                            <div class="umum-kpi-lbl">Selisih MoM</div>
                            <div class="umum-kpi-val <?= $u_delta_cls ?>" id="uKpiDeltaVal"><?= $u_sign . number_format($u_diff, 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub" id="uKpiDeltaSub"><?= htmlspecialchars($u_pct_txt) ?> vs bulan lalu</div>
                        </div>
                    </div>

                    <?php
                    $u_yoy_diff = (int)($chart_umum_data['yoy_diff'] ?? 0);
                    $u_yoy_pct  = $chart_umum_data['yoy_pct'] ?? null;
                    $u_yoy_sign = $u_yoy_diff > 0 ? '+' : '';
                    $u_yoy_txt  = ($u_yoy_pct !== null)
                        ? ($u_yoy_sign . number_format($u_yoy_diff, 0, ',', '.') . ' (' . ($u_yoy_pct > 0 ? '+' : '') . number_format($u_yoy_pct, 1, ',', '.') . '%) vs ' . $chart_umum_data['prev_year'])
                        : 'Tahun berjalan';
                    ?>
                    <div class="umum-kpi-row-year">
                        <div class="umum-kpi-box u-year-prev">
                            <div class="umum-kpi-lbl" id="uKpiYearPrevLbl">Total Pasien Umum <?= $chart_umum_data['prev_year'] ?></div>
                            <div class="umum-kpi-val" id="uKpiYearPrevVal" style="color:#dc2626;"><?= number_format($chart_umum_data['total_prev_year'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Total tahun sebelumnya</div>
                        </div>
                        <div class="umum-kpi-box u-year-curr">
                            <div class="umum-kpi-lbl" id="uKpiYearCurrLbl">Total Pasien Umum <?= $chart_umum_data['year'] ?></div>
                            <div class="umum-kpi-val" id="uKpiYearCurrVal" style="color:#0b5730;"><?= number_format($chart_umum_data['total_year'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub" id="uKpiYearCurrSub"><?= htmlspecialchars($u_yoy_txt) ?></div>
                        </div>
                    </div>

                    <div class="umum-chart-wrap">
                        <canvas id="chartPasienUmumBulanan"></canvas>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($chart_asuransi_data):
                    $asum = $chart_asuransi_data['summary'];
                    $a_diff = (int)$asum['diff_val'];
                    $a_pct  = $asum['pct_val'];
                    $a_sign = $a_diff > 0 ? '+' : '';
                    $a_delta_cls = $a_diff >= 0 ? 'delta-up' : 'delta-down';
                    $a_pct_txt = ($a_pct !== null)
                        ? (($a_pct > 0 ? '+' : '') . number_format($a_pct, 1, ',', '.') . '%')
                        : '-';

                    $a_yoy_diff = (int)($chart_asuransi_data['yoy_diff'] ?? 0);
                    $a_yoy_pct  = $chart_asuransi_data['yoy_pct'] ?? null;
                    $a_yoy_sign = $a_yoy_diff > 0 ? '+' : '';
                    $a_yoy_txt  = ($a_yoy_pct !== null)
                        ? ($a_yoy_sign . number_format($a_yoy_diff, 0, ',', '.') . ' (' . ($a_yoy_pct > 0 ? '+' : '') . number_format($a_yoy_pct, 1, ',', '.') . '%) vs ' . $chart_asuransi_data['prev_year'])
                        : 'Tahun berjalan';
                ?>
                <div class="rekap-card rekap-card-oranye">
                    <div class="umum-chart-head">
                        <div>
                            <h4 style="color:var(--kh-oranye-dark);"><i class="fa-solid fa-shield-heart" style="color:var(--kh-hijau);"></i> Grafik Pasien Asuransi (Per Bulan)</h4>
                            <div style="font-size:10px; color:#64748b; margin-top:2px;">Asuransi / Perusahaan &bull; Selain BPJS, Umum &amp; RSKH</div>
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <select id="chartAsuransiYearSelect" title="Pilih Tahun">
                                <?php foreach ($chart_years as $yr): ?>
                                    <option value="<?= $yr ?>" <?= ($yr === $chart_year) ? 'selected' : '' ?>><?= $yr ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span id="chartAsuransiLoading" style="display:none; font-size:10px; color:var(--kh-oranye);"><i class="fa-solid fa-spinner fa-spin"></i></span>
                        </div>
                    </div>

                    <div class="umum-kpi-row">
                        <div class="umum-kpi-box u-prev">
                            <div class="umum-kpi-lbl" id="aKpiPrevLbl"><?= htmlspecialchars($asum['prev_label']) ?></div>
                            <div class="umum-kpi-val" id="aKpiPrevVal" style="color:#dc2626;"><?= number_format($asum['prev_val'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Bulan lalu</div>
                        </div>
                        <div class="umum-kpi-box">
                            <div class="umum-kpi-lbl" id="aKpiCurrLbl"><?= htmlspecialchars($asum['curr_label']) ?></div>
                            <div class="umum-kpi-val" id="aKpiCurrVal" style="color:var(--kh-hijau);"><?= number_format($asum['curr_val'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Bulan ini</div>
                        </div>
                        <div class="umum-kpi-box u-delta">
                            <div class="umum-kpi-lbl">Selisih MoM</div>
                            <div class="umum-kpi-val <?= $a_delta_cls ?>" id="aKpiDeltaVal"><?= $a_sign . number_format($a_diff, 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub" id="aKpiDeltaSub"><?= htmlspecialchars($a_pct_txt) ?> vs bulan lalu</div>
                        </div>
                    </div>

                    <div class="umum-kpi-row-year">
                        <div class="umum-kpi-box u-year-prev">
                            <div class="umum-kpi-lbl" id="aKpiYearPrevLbl">Total Pasien Asuransi <?= $chart_asuransi_data['prev_year'] ?></div>
                            <div class="umum-kpi-val" id="aKpiYearPrevVal" style="color:#dc2626;"><?= number_format($chart_asuransi_data['total_prev_year'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub">Total tahun sebelumnya</div>
                        </div>
                        <div class="umum-kpi-box u-year-curr">
                            <div class="umum-kpi-lbl" id="aKpiYearCurrLbl">Total Pasien Asuransi <?= $chart_asuransi_data['year'] ?></div>
                            <div class="umum-kpi-val" id="aKpiYearCurrVal" style="color:#0b5730;"><?= number_format($chart_asuransi_data['total_year'], 0, ',', '.') ?></div>
                            <div class="umum-kpi-sub" id="aKpiYearCurrSub"><?= htmlspecialchars($a_yoy_txt) ?></div>
                        </div>
                    </div>

                    <div class="umum-chart-wrap">
                        <canvas id="chartPasienAsuransiBulanan"></canvas>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php else: ?>
        <br>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr>
                    <th colspan="4" style="background-color:#0F7541; color:#FFFFFF;">REKAPITULASI PASIEN PER DPJP & JENIS BAYAR</th>
                </tr>
                <tr>
                    <th style="background-color:#0F7541; color:#FFFFFF;">No</th>
                    <th style="background-color:#0F7541; color:#FFFFFF;">Dokter DPJP</th>
                    <th style="background-color:#0F7541; color:#FFFFFF;">Rincian Jenis Bayar</th>
                    <th style="background-color:#0F7541; color:#FFFFFF;">Jumlah Pasien</th>
                </tr>
            </thead>
            <tbody>
                <?php $no_dpjp = 1; foreach ($rekap_dpjp as $dpjp_name => $info): 
                    $parts = [];
                    foreach ($info['bayar'] as $jb_name => $jb_cnt) {
                        $parts[] = $jb_name . ': ' . $jb_cnt;
                    }
                ?>
                <tr>
                    <td style="text-align:center;"><?= $no_dpjp++ ?></td>
                    <td style="text-align:left; font-weight:bold;"><?= htmlspecialchars($dpjp_name) ?></td>
                    <td style="text-align:left;"><?= htmlspecialchars(implode(' | ', $parts)) ?></td>
                    <td style="text-align:center; font-weight:bold;"><?= $info['total'] ?></td>
                </tr>
                <?php endforeach; ?>
                <tr>
                    <td colspan="3" style="text-align:right; font-weight:bold;">TOTAL KESELURUHAN PASIEN</td>
                    <td style="text-align:center; font-weight:bold;"><?= $total_pasien ?></td>
                </tr>
            </tbody>
        </table>
        <br>
        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr>
                    <th colspan="3" style="background-color:#E67E22; color:#FFFFFF;">REKAPITULASI JENIS BAYAR</th>
                </tr>
                <tr>
                    <th style="background-color:#0F7541; color:#FFFFFF;">No</th>
                    <th style="background-color:#0F7541; color:#FFFFFF;">Jenis Bayar</th>
                    <th style="background-color:#0F7541; color:#FFFFFF;">Jumlah Pasien</th>
                </tr>
            </thead>
            <tbody>
                <?php $no_jb_ex = 1; ?>
                <?php if (!empty($rekap_bayar_bpjs)): ?>
                    <?php foreach ($rekap_bayar_bpjs as $jb_name => $jb_cnt): ?>
                    <tr>
                        <td style="text-align:center;"><?= $no_jb_ex++ ?></td>
                        <td style="text-align:left; font-weight:bold;"><?= htmlspecialchars($jb_name) ?></td>
                        <td style="text-align:center; font-weight:bold;"><?= $jb_cnt ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr>
                        <td colspan="2" style="text-align:right; font-weight:bold; background-color:#E8F5E9;">TOTAL BPJS (GABUNGAN)</td>
                        <td style="text-align:center; font-weight:bold; background-color:#E8F5E9;"><?= $total_bpjs ?></td>
                    </tr>
                <?php endif; ?>
                <?php if (!empty($rekap_bayar_non_bpjs)): ?>
                    <?php foreach ($rekap_bayar_non_bpjs as $jb_name => $jb_cnt): ?>
                    <tr>
                        <td style="text-align:center;"><?= $no_jb_ex++ ?></td>
                        <td style="text-align:left; font-weight:bold;"><?= htmlspecialchars($jb_name) ?></td>
                        <td style="text-align:center; font-weight:bold;"><?= $jb_cnt ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!empty($rekap_bayar_bpjs)): ?>
                    <tr>
                        <td colspan="2" style="text-align:right; font-weight:bold; background-color:#F8FAFC;">TOTAL NON-BPJS</td>
                        <td style="text-align:center; font-weight:bold; background-color:#F8FAFC;"><?= $total_non_bpjs ?></td>
                    </tr>
                    <?php endif; ?>
                <?php endif; ?>
                <tr>
                    <td colspan="2" style="text-align:right; font-weight:bold; background-color:#FFF3E0;">TOTAL KESELURUHAN</td>
                    <td style="text-align:center; font-weight:bold; background-color:#FFF3E0;"><?= $total_pasien ?></td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!$isExcel && $chart_ranap_data):
        $csum = $chart_ranap_data['summary'];
        $c_diff = (int)$csum['diff_val'];
        $c_pct  = $csum['pct_val'];
        $c_sign = $c_diff > 0 ? '+' : '';
        $c_delta_cls = $c_diff >= 0 ? 'delta-up' : 'delta-down';
        $c_pct_txt = ($c_pct !== null)
            ? (($c_pct > 0 ? '+' : '') . number_format($c_pct, 1, ',', '.') . '% dibanding ' . $csum['prev_label'])
            : 'Belum ada data pembanding';

        $scope_parts = [$label_unit_bed];
        if ($kd_pj === 'BPJS_ALL') {
            $scope_parts[] = 'Jenis Bayar: Semua BPJS (Gabungan)';
        } elseif ($kd_pj !== '') {
            $scope_parts[] = 'Jenis Bayar: ' . $kd_pj;
        } else {
            $scope_parts[] = 'Semua Jenis Bayar';
        }
        if ($kd_dokter !== '') {
            $scope_parts[] = 'DPJP: ' . $kd_dokter;
        }
        $chart_scope_text = implode(' • ', $scope_parts);
    ?>
    <div class="chart-ranap-section">
        <div class="chart-ranap-header">
            <div>
                <h4 class="chart-ranap-title">
                    <i class="fa-solid fa-chart-column" style="color:var(--kh-oranye);"></i>
                    Grafik Kunjungan Pasien Rawat Inap Per Bulan (Perbandingan Bulan Sebelumnya)
                </h4>
                <div class="chart-ranap-sub"><?= htmlspecialchars($chart_scope_text, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="chart-ranap-controls">
                <label for="chartYearSelect">Tahun:</label>
                <select id="chartYearSelect">
                    <?php foreach ($chart_years as $yr): ?>
                        <option value="<?= $yr ?>" <?= ($yr === $chart_year) ? 'selected' : '' ?>><?= $yr ?></option>
                    <?php endforeach; ?>
                </select>
                <span id="chartLoadingText" style="display:none; font-size:11px; color:var(--kh-oranye); font-weight:700;">
                    <i class="fa-solid fa-spinner fa-spin"></i> Memuat...
                </span>
            </div>
        </div>

        <?php
        $c_yoy_diff = (int)($chart_ranap_data['yoy_diff'] ?? 0);
        $c_yoy_pct  = $chart_ranap_data['yoy_pct'] ?? null;
        $c_yoy_sign = $c_yoy_diff > 0 ? '+' : '';
        $c_yoy_txt  = ($c_yoy_pct !== null)
            ? ($c_yoy_sign . number_format($c_yoy_diff, 0, ',', '.') . ' (' . ($c_yoy_pct > 0 ? '+' : '') . number_format($c_yoy_pct, 1, ',', '.') . '%) vs ' . $chart_ranap_data['prev_year'])
            : ('Rata-rata ' . number_format($chart_ranap_data['avg_month'], 1, ',', '.') . ' pasien / bulan');
        ?>
        <div class="chart-kpi-row">
            <div class="chart-kpi-box kpi-prev">
                <div class="chart-kpi-label" id="kpiPrevLabel">Bulan Sebelumnya (<?= htmlspecialchars($csum['prev_label']) ?>)</div>
                <div class="chart-kpi-val" id="kpiPrevVal" style="color:#dc2626;"><?= number_format($csum['prev_val'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Pembanding bulan sebelumnya</div>
            </div>
            <div class="chart-kpi-box">
                <div class="chart-kpi-label" id="kpiCurrLabel">Bulan Ini (<?= htmlspecialchars($csum['curr_label']) ?>)</div>
                <div class="chart-kpi-val" id="kpiCurrVal" style="color:var(--kh-hijau);"><?= number_format($csum['curr_val'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Kunjungan pasien rawat inap</div>
            </div>
            <div class="chart-kpi-box kpi-delta">
                <div class="chart-kpi-label">Perubahan (MoM)</div>
                <div class="chart-kpi-val <?= $c_delta_cls ?>" id="kpiDeltaVal"><?= $c_sign . number_format($c_diff, 0, ',', '.') ?> pasien</div>
                <div class="chart-kpi-sub" id="kpiDeltaSub"><?= htmlspecialchars($c_pct_txt) ?></div>
            </div>
            <div class="chart-kpi-box kpi-prev" style="background:#fef2f2;">
                <div class="chart-kpi-label" id="kpiYearPrevLabel">Total Tahun <?= $chart_ranap_data['prev_year'] ?></div>
                <div class="chart-kpi-val" id="kpiYearPrevVal" style="color:#dc2626;"><?= number_format($chart_ranap_data['total_prev_year'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Total tahun sebelumnya</div>
            </div>
            <div class="chart-kpi-box kpi-year" style="background:#f0faf4;">
                <div class="chart-kpi-label" id="kpiYearLabel">Total Tahun <?= $chart_ranap_data['year'] ?></div>
                <div class="chart-kpi-val" id="kpiYearVal" style="color:#0b5730;"><?= number_format($chart_ranap_data['total_year'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub" id="kpiYearSub"><?= htmlspecialchars($c_yoy_txt) ?></div>
            </div>
        </div>

        <div class="chart-canvas-wrap">
            <canvas id="chartKunjunganRanapBulanan"></canvas>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$isExcel && $chart_bpjs_data):
        $bsum = $chart_bpjs_data['summary'];
        $b_diff = (int)$bsum['diff_val'];
        $b_pct  = $bsum['pct_val'];
        $b_sign = $b_diff > 0 ? '+' : '';
        $b_delta_cls = $b_diff >= 0 ? 'delta-up' : 'delta-down';
        $b_pct_txt = ($b_pct !== null)
            ? (($b_pct > 0 ? '+' : '') . number_format($b_pct, 1, ',', '.') . '% dibanding ' . $bsum['prev_label'])
            : 'Belum ada data pembanding';

        $b_yoy_diff = (int)($chart_bpjs_data['yoy_diff'] ?? 0);
        $b_yoy_pct  = $chart_bpjs_data['yoy_pct'] ?? null;
        $b_yoy_sign = $b_yoy_diff > 0 ? '+' : '';
        $b_yoy_txt  = ($b_yoy_pct !== null)
            ? ($b_yoy_sign . number_format($b_yoy_diff, 0, ',', '.') . ' (' . ($b_yoy_pct > 0 ? '+' : '') . number_format($b_yoy_pct, 1, ',', '.') . '%) vs ' . $chart_bpjs_data['prev_year'])
            : ('Rata-rata ' . number_format($chart_bpjs_data['avg_month'], 1, ',', '.') . ' / bln');

        $bpjs_scope_parts = [$label_unit_bed, 'Semua BPJS (Gabungan)'];
        if ($kd_dokter !== '') {
            $bpjs_scope_parts[] = 'DPJP: ' . $kd_dokter;
        }
        $bpjs_scope_text = implode(' • ', $bpjs_scope_parts);
    ?>
    <div class="chart-ranap-section" style="border-top-color: var(--kh-oranye);">
        <div class="chart-ranap-header">
            <div>
                <h4 class="chart-ranap-title">
                    <i class="fa-solid fa-hospital-user" style="color:var(--kh-oranye);"></i>
                    Grafik Kunjungan Pasien BPJS (Gabungan) Per Bulan
                </h4>
                <div class="chart-ranap-sub"><?= htmlspecialchars($bpjs_scope_text, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="chart-ranap-controls">
                <label for="chartBpjsYearSelect">Tahun:</label>
                <select id="chartBpjsYearSelect">
                    <?php foreach ($chart_years as $yr): ?>
                        <option value="<?= $yr ?>" <?= ($yr === $chart_year) ? 'selected' : '' ?>><?= $yr ?></option>
                    <?php endforeach; ?>
                </select>
                <span id="chartBpjsLoading" style="display:none; font-size:11px; color:var(--kh-oranye); font-weight:700;">
                    <i class="fa-solid fa-spinner fa-spin"></i> Memuat...
                </span>
            </div>
        </div>

        <div class="chart-kpi-row">
            <div class="chart-kpi-box kpi-prev">
                <div class="chart-kpi-label" id="bKpiPrevLabel">Bulan Sebelumnya (<?= htmlspecialchars($bsum['prev_label']) ?>)</div>
                <div class="chart-kpi-val" id="bKpiPrevVal" style="color:#dc2626;"><?= number_format($bsum['prev_val'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Pembanding bulan sebelumnya</div>
            </div>
            <div class="chart-kpi-box">
                <div class="chart-kpi-label" id="bKpiCurrLabel">Bulan Ini (<?= htmlspecialchars($bsum['curr_label']) ?>)</div>
                <div class="chart-kpi-val" id="bKpiCurrVal" style="color:var(--kh-hijau);"><?= number_format($bsum['curr_val'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Kunjungan pasien BPJS gabungan</div>
            </div>
            <div class="chart-kpi-box kpi-delta">
                <div class="chart-kpi-label">Perubahan (MoM)</div>
                <div class="chart-kpi-val <?= $b_delta_cls ?>" id="bKpiDeltaVal"><?= $b_sign . number_format($b_diff, 0, ',', '.') ?> pasien</div>
                <div class="chart-kpi-sub" id="bKpiDeltaSub"><?= htmlspecialchars($b_pct_txt) ?></div>
            </div>
            <div class="chart-kpi-box kpi-prev" style="background:#fef2f2;">
                <div class="chart-kpi-label" id="bKpiYearPrevLabel">Total BPJS Tahun <?= $chart_bpjs_data['prev_year'] ?></div>
                <div class="chart-kpi-val" id="bKpiYearPrevVal" style="color:#dc2626;"><?= number_format($chart_bpjs_data['total_prev_year'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub">Total tahun sebelumnya</div>
            </div>
            <div class="chart-kpi-box kpi-year" style="background:#f0faf4;">
                <div class="chart-kpi-label" id="bKpiYearCurrLabel">Total BPJS Tahun <?= $chart_bpjs_data['year'] ?></div>
                <div class="chart-kpi-val" id="bKpiYearCurrVal" style="color:#0b5730;"><?= number_format($chart_bpjs_data['total_year'], 0, ',', '.') ?></div>
                <div class="chart-kpi-sub" id="bKpiYearCurrSub"><?= htmlspecialchars($b_yoy_txt) ?></div>
            </div>
        </div>

        <div class="chart-canvas-wrap">
            <canvas id="chartPasienBpjsBulanan"></canvas>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if (!$isExcel): ?>
<div style="text-align:center; font-size:12px; color:#555; margin-top:30px; border-top:1px solid #ddd; padding-top:10px">
    © 2026 <b>VIDI MEDIKA KONSULTAN IT</b>. All Rights Reserved.
</div>
<?php if ($chart_ranap_data): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>
<script>
(function() {
    var canvas = document.getElementById('chartKunjunganRanapBulanan');
    if (!canvas || typeof Chart === 'undefined') return;

    var initialData = <?= json_encode($chart_ranap_data, JSON_UNESCAPED_UNICODE) ?>;
    var ranapChart  = null;

    function fmtNum(n) {
        return Number(n || 0).toLocaleString('id-ID');
    }

    function updateKpi(d) {
        var s = d.summary || {};
        var diff = Number(s.diff_val || 0);
        var sign = diff > 0 ? '+' : '';
        document.getElementById('kpiCurrLabel').textContent = 'Bulan Ini (' + (s.curr_label || '-') + ')';
        document.getElementById('kpiCurrVal').textContent   = fmtNum(s.curr_val);
        document.getElementById('kpiPrevLabel').textContent = 'Bulan Sebelumnya (' + (s.prev_label || '-') + ')';
        document.getElementById('kpiPrevVal').textContent   = fmtNum(s.prev_val);

        var deltaEl = document.getElementById('kpiDeltaVal');
        deltaEl.textContent = sign + fmtNum(diff) + ' pasien';
        deltaEl.classList.remove('delta-up', 'delta-down');
        deltaEl.classList.add(diff >= 0 ? 'delta-up' : 'delta-down');

        var pctTxt = 'Belum ada data pembanding';
        if (s.pct_val !== null && s.pct_val !== undefined) {
            var p = Number(s.pct_val);
            pctTxt = (p > 0 ? '+' : '') + p.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '% dibanding ' + (s.prev_label || '');
        }
        document.getElementById('kpiDeltaSub').textContent = pctTxt;

        var yoyDiff = Number(d.yoy_diff || 0);
        var yoySign = yoyDiff > 0 ? '+' : '';
        var yoyTxt  = 'Rata-rata ' + Number(d.avg_month || 0).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' pasien / bulan';
        if (d.yoy_pct !== null && d.yoy_pct !== undefined) {
            var yp = Number(d.yoy_pct);
            yoyTxt = yoySign + fmtNum(yoyDiff) + ' (' + (yp > 0 ? '+' : '') + yp.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%) vs ' + d.prev_year;
        }
        document.getElementById('kpiYearPrevLabel').textContent = 'Total Tahun ' + d.prev_year;
        document.getElementById('kpiYearPrevVal').textContent   = fmtNum(d.total_prev_year);
        document.getElementById('kpiYearLabel').textContent     = 'Total Tahun ' + d.year;
        document.getElementById('kpiYearVal').textContent       = fmtNum(d.total_year);
        document.getElementById('kpiYearSub').textContent       = yoyTxt;
    }

    function renderChart(d) {
        if (ranapChart) {
            ranapChart.destroy();
        }
        updateKpi(d);

        var diffs = d.diff || [];
        var pcts  = d.pct || [];

        ranapChart = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: d.labels || [],
                datasets: [
                    {
                        label: 'Bulan Sebelumnya',
                        data: d.previous || [],
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderColor: '#b91c1c',
                        borderWidth: 1,
                        borderRadius: 5,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Bulan Ini',
                        data: d.current || [],
                        backgroundColor: 'rgba(22, 163, 74, 0.88)',
                        borderColor: '#0f7541',
                        borderWidth: 1,
                        borderRadius: 5,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Trend Kunjungan (Selisih MoM)',
                        data: d.current || [],
                        type: 'line',
                        borderColor: '#f58220',
                        backgroundColor: 'rgba(245, 130, 32, 0.12)',
                        borderWidth: 2.8,
                        tension: 0.35,
                        fill: false,
                        pointRadius: 4.5,
                        pointHoverRadius: 6.5,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#f58220',
                        pointBorderWidth: 2.5,
                        order: 1,
                        datalabels: {
                            display: function(ctx) {
                                var cur = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                                var prv = Number((d.previous || [])[ctx.dataIndex] || 0);
                                return cur > 0 || prv > 0;
                            },
                            anchor: 'end',
                            align: 'top',
                            offset: 8,
                            clamp: true,
                            backgroundColor: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#ecfdf5' : '#fef2f2';
                            },
                            borderColor: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#16a34a' : '#dc2626';
                            },
                            borderWidth: 1,
                            borderRadius: 4,
                            padding: { top: 2, bottom: 2, left: 5, right: 5 },
                            color: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#15803d' : '#b91c1c';
                            },
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v, ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return (df > 0 ? '+' : '') + fmtNum(df);
                            }
                        }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: { boxWidth: 14, padding: 14, font: { size: 11, weight: 'bold' } }
                    },
                    tooltip: {
                        callbacks: {
                            afterBody: function(items) {
                                if (!items || !items.length) return '';
                                var i  = items[0].dataIndex;
                                var df = Number(diffs[i] || 0);
                                var p  = pcts[i];
                                var line = 'Selisih MoM: ' + (df > 0 ? '+' : '') + fmtNum(df) + ' pasien';
                                if (p !== null && p !== undefined) {
                                    line += ' (' + (p > 0 ? '+' : '') + Number(p).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%)';
                                }
                                return line;
                            }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { font: { size: 11, weight: '600' } } },
                    y: { beginAtZero: true, grace: '20%', ticks: { precision: 0, font: { size: 11 } }, grid: { color: '#e8eef0' } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }

    renderChart(initialData);

    var yrSelect = document.getElementById('chartYearSelect');
    var loadingEl = document.getElementById('chartLoadingText');
    if (yrSelect) {
        yrSelect.addEventListener('change', function() {
            var yr = this.value;
            if (loadingEl) loadingEl.style.display = 'inline-block';
            var params = new URLSearchParams({
                ajax: 'chart_ranap',
                chart_year: yr,
                kd_bangsal: <?= json_encode($kd_bangsal) ?>,
                kd_pj: <?= json_encode($kd_pj) ?>,
                kd_dokter: <?= json_encode($kd_dokter) ?>
            });
            fetch('?' + params.toString(), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(json) { renderChart(json); })
                .catch(function(err) { console.error('Gagal memuat grafik ranap:', err); })
                .finally(function() { if (loadingEl) loadingEl.style.display = 'none'; });
        });
    }

    // GRAFIK PASIEN UMUM PER BULAN (DI BAWAH REKAPITULASI JENIS BAYAR)
    var canvasUmum = document.getElementById('chartPasienUmumBulanan');
    var initialUmumData = <?= json_encode($chart_umum_data, JSON_UNESCAPED_UNICODE) ?>;
    var umumChart = null;

    function updateUmumKpi(d) {
        var s = d.summary || {};
        var diff = Number(s.diff_val || 0);
        var sign = diff > 0 ? '+' : '';
        document.getElementById('uKpiCurrLbl').textContent = s.curr_label || '-';
        document.getElementById('uKpiCurrVal').textContent = fmtNum(s.curr_val);
        document.getElementById('uKpiPrevLbl').textContent = s.prev_label || '-';
        document.getElementById('uKpiPrevVal').textContent = fmtNum(s.prev_val);

        var deltaEl = document.getElementById('uKpiDeltaVal');
        deltaEl.textContent = sign + fmtNum(diff);
        deltaEl.classList.remove('delta-up', 'delta-down');
        deltaEl.classList.add(diff >= 0 ? 'delta-up' : 'delta-down');

        var pctTxt = '-';
        if (s.pct_val !== null && s.pct_val !== undefined) {
            var p = Number(s.pct_val);
            pctTxt = (p > 0 ? '+' : '') + p.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
        }
        document.getElementById('uKpiDeltaSub').textContent = pctTxt + ' vs bulan lalu';

        var yoyDiff = Number(d.yoy_diff || 0);
        var yoySign = yoyDiff > 0 ? '+' : '';
        var yoyTxt  = 'Tahun berjalan';
        if (d.yoy_pct !== null && d.yoy_pct !== undefined) {
            var yp = Number(d.yoy_pct);
            yoyTxt = yoySign + fmtNum(yoyDiff) + ' (' + (yp > 0 ? '+' : '') + yp.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%) vs ' + d.prev_year;
        }
        document.getElementById('uKpiYearCurrLbl').textContent = 'Total Pasien Umum ' + d.year;
        document.getElementById('uKpiYearCurrVal').textContent = fmtNum(d.total_year);
        document.getElementById('uKpiYearCurrSub').textContent = yoyTxt;
        document.getElementById('uKpiYearPrevLbl').textContent = 'Total Pasien Umum ' + d.prev_year;
        document.getElementById('uKpiYearPrevVal').textContent = fmtNum(d.total_prev_year);
    }

    function renderUmumChart(d) {
        if (!canvasUmum || !d) return;
        if (umumChart) {
            umumChart.destroy();
        }
        updateUmumKpi(d);

        var diffs = d.diff || [];
        var pcts  = d.pct || [];
        var shortLabels = (d.labels || []).map(function(lb) { return String(lb).split(' ')[0]; });

        umumChart = new Chart(canvasUmum.getContext('2d'), {
            type: 'bar',
            data: {
                labels: shortLabels,
                datasets: [
                    {
                        label: 'Bulan Sebelumnya',
                        data: d.previous || [],
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderColor: '#b91c1c',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'end',
                            align: 'top',
                            offset: 1,
                            color: '#b91c1c',
                            font: { weight: 'bold', size: 8.5 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Bulan Ini',
                        data: d.current || [],
                        backgroundColor: 'rgba(22, 163, 74, 0.88)',
                        borderColor: '#0f7541',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 8.5 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Trend',
                        data: d.current || [],
                        type: 'line',
                        borderColor: '#f58220',
                        borderWidth: 2.2,
                        tension: 0.35,
                        fill: false,
                        pointRadius: 3.5,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#f58220',
                        pointBorderWidth: 2,
                        order: 1,
                        datalabels: { display: false }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: { boxWidth: 11, padding: 10, font: { size: 10, weight: 'bold' } }
                    },
                    tooltip: {
                        callbacks: {
                            title: function(items) {
                                if (!items || !items.length) return '';
                                return (d.labels || [])[items[0].dataIndex] || '';
                            },
                            afterBody: function(items) {
                                if (!items || !items.length) return '';
                                var i  = items[0].dataIndex;
                                var df = Number(diffs[i] || 0);
                                var p  = pcts[i];
                                var line = 'Selisih MoM: ' + (df > 0 ? '+' : '') + fmtNum(df) + ' pasien';
                                if (p !== null && p !== undefined) {
                                    line += ' (' + (p > 0 ? '+' : '') + Number(p).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%)';
                                }
                                return line;
                            }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { font: { size: 9.5, weight: '600' } } },
                    y: { beginAtZero: true, grace: '22%', ticks: { precision: 0, font: { size: 9.5 } }, grid: { color: '#eef2f0' } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }

    if (canvasUmum && initialUmumData) {
        renderUmumChart(initialUmumData);
    }

    var yrUmumSelect  = document.getElementById('chartUmumYearSelect');
    var loadingUmumEl = document.getElementById('chartUmumLoading');
    if (yrUmumSelect) {
        yrUmumSelect.addEventListener('change', function() {
            var yr = this.value;
            if (loadingUmumEl) loadingUmumEl.style.display = 'inline-block';
            var params = new URLSearchParams({
                ajax: 'chart_umum',
                chart_year: yr,
                kd_bangsal: <?= json_encode($kd_bangsal) ?>,
                kd_dokter: <?= json_encode($kd_dokter) ?>
            });
            fetch('?' + params.toString(), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(json) { renderUmumChart(json); })
                .catch(function(err) { console.error('Gagal memuat grafik pasien umum:', err); })
                .finally(function() { if (loadingUmumEl) loadingUmumEl.style.display = 'none'; });
        });
    }

    // GRAFIK KUNJUNGAN PASIEN BPJS (GABUNGAN) PER BULAN (PALING BAWAH)
    var canvasBpjs = document.getElementById('chartPasienBpjsBulanan');
    var initialBpjsData = <?= json_encode($chart_bpjs_data, JSON_UNESCAPED_UNICODE) ?>;
    var bpjsChart = null;

    function updateBpjsKpi(d) {
        var s = d.summary || {};
        var diff = Number(s.diff_val || 0);
        var sign = diff > 0 ? '+' : '';
        document.getElementById('bKpiPrevLabel').textContent = 'Bulan Sebelumnya (' + (s.prev_label || '-') + ')';
        document.getElementById('bKpiPrevVal').textContent   = fmtNum(s.prev_val);
        document.getElementById('bKpiCurrLabel').textContent = 'Bulan Ini (' + (s.curr_label || '-') + ')';
        document.getElementById('bKpiCurrVal').textContent   = fmtNum(s.curr_val);

        var deltaEl = document.getElementById('bKpiDeltaVal');
        deltaEl.textContent = sign + fmtNum(diff) + ' pasien';
        deltaEl.classList.remove('delta-up', 'delta-down');
        deltaEl.classList.add(diff >= 0 ? 'delta-up' : 'delta-down');

        var pctTxt = 'Belum ada data pembanding';
        if (s.pct_val !== null && s.pct_val !== undefined) {
            var p = Number(s.pct_val);
            pctTxt = (p > 0 ? '+' : '') + p.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '% dibanding ' + (s.prev_label || '');
        }
        document.getElementById('bKpiDeltaSub').textContent = pctTxt;

        var yoyDiff = Number(d.yoy_diff || 0);
        var yoySign = yoyDiff > 0 ? '+' : '';
        var yoyTxt  = 'Rata-rata ' + Number(d.avg_month || 0).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' / bln';
        if (d.yoy_pct !== null && d.yoy_pct !== undefined) {
            var yp = Number(d.yoy_pct);
            yoyTxt = yoySign + fmtNum(yoyDiff) + ' (' + (yp > 0 ? '+' : '') + yp.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%) vs ' + d.prev_year;
        }
        document.getElementById('bKpiYearPrevLabel').textContent = 'Total BPJS Tahun ' + d.prev_year;
        document.getElementById('bKpiYearPrevVal').textContent   = fmtNum(d.total_prev_year);
        document.getElementById('bKpiYearCurrLabel').textContent = 'Total BPJS Tahun ' + d.year;
        document.getElementById('bKpiYearCurrVal').textContent   = fmtNum(d.total_year);
        document.getElementById('bKpiYearCurrSub').textContent   = yoyTxt;
    }

    function renderBpjsChart(d) {
        if (!canvasBpjs || !d) return;
        if (bpjsChart) {
            bpjsChart.destroy();
        }
        updateBpjsKpi(d);

        var diffs = d.diff || [];
        var pcts  = d.pct || [];

        bpjsChart = new Chart(canvasBpjs.getContext('2d'), {
            type: 'bar',
            data: {
                labels: d.labels || [],
                datasets: [
                    {
                        label: 'Bulan Sebelumnya',
                        data: d.previous || [],
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderColor: '#b91c1c',
                        borderWidth: 1,
                        borderRadius: 5,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Bulan Ini (BPJS Gabungan)',
                        data: d.current || [],
                        backgroundColor: 'rgba(22, 163, 74, 0.88)',
                        borderColor: '#0f7541',
                        borderWidth: 1,
                        borderRadius: 5,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Trend Kunjungan BPJS (Selisih MoM)',
                        data: d.current || [],
                        type: 'line',
                        borderColor: '#f58220',
                        backgroundColor: 'rgba(245, 130, 32, 0.12)',
                        borderWidth: 2.8,
                        tension: 0.35,
                        fill: false,
                        pointRadius: 4.5,
                        pointHoverRadius: 6.5,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#f58220',
                        pointBorderWidth: 2.5,
                        order: 1,
                        datalabels: {
                            display: function(ctx) {
                                var cur = Number(ctx.dataset.data[ctx.dataIndex] || 0);
                                var prv = Number((d.previous || [])[ctx.dataIndex] || 0);
                                return cur > 0 || prv > 0;
                            },
                            anchor: 'end',
                            align: 'top',
                            offset: 8,
                            clamp: true,
                            backgroundColor: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#ecfdf5' : '#fef2f2';
                            },
                            borderColor: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#16a34a' : '#dc2626';
                            },
                            borderWidth: 1,
                            borderRadius: 4,
                            padding: { top: 2, bottom: 2, left: 5, right: 5 },
                            color: function(ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return df >= 0 ? '#15803d' : '#b91c1c';
                            },
                            font: { weight: 'bold', size: 10 },
                            formatter: function(v, ctx) {
                                var df = Number(diffs[ctx.dataIndex] || 0);
                                return (df > 0 ? '+' : '') + fmtNum(df);
                            }
                        }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: { boxWidth: 14, padding: 14, font: { size: 11, weight: 'bold' } }
                    },
                    tooltip: {
                        callbacks: {
                            afterBody: function(items) {
                                if (!items || !items.length) return '';
                                var i  = items[0].dataIndex;
                                var df = Number(diffs[i] || 0);
                                var p  = pcts[i];
                                var line = 'Selisih MoM: ' + (df > 0 ? '+' : '') + fmtNum(df) + ' pasien';
                                if (p !== null && p !== undefined) {
                                    line += ' (' + (p > 0 ? '+' : '') + Number(p).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%)';
                                }
                                return line;
                            }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { font: { size: 11, weight: '600' } } },
                    y: { beginAtZero: true, grace: '20%', ticks: { precision: 0, font: { size: 11 } }, grid: { color: '#e8eef0' } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }

    if (canvasBpjs && initialBpjsData) {
        renderBpjsChart(initialBpjsData);
    }

    var yrBpjsSelect  = document.getElementById('chartBpjsYearSelect');
    var loadingBpjsEl = document.getElementById('chartBpjsLoading');
    if (yrBpjsSelect) {
        yrBpjsSelect.addEventListener('change', function() {
            var yr = this.value;
            if (loadingBpjsEl) loadingBpjsEl.style.display = 'inline-block';
            var params = new URLSearchParams({
                ajax: 'chart_bpjs',
                chart_year: yr,
                kd_bangsal: <?= json_encode($kd_bangsal) ?>,
                kd_dokter: <?= json_encode($kd_dokter) ?>
            });
            fetch('?' + params.toString(), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(json) { renderBpjsChart(json); })
                .catch(function(err) { console.error('Gagal memuat grafik pasien BPJS:', err); })
                .finally(function() { if (loadingBpjsEl) loadingBpjsEl.style.display = 'none'; });
        });
    }

    // GRAFIK PASIEN ASURANSI / PERUSAHAAN / RSKH PER BULAN (DI BAWAH GRAFIK PASIEN UMUM)
    var canvasAsuransi = document.getElementById('chartPasienAsuransiBulanan');
    var initialAsuransiData = <?= json_encode($chart_asuransi_data, JSON_UNESCAPED_UNICODE) ?>;
    var asuransiChart = null;

    function updateAsuransiKpi(d) {
        var s = d.summary || {};
        var diff = Number(s.diff_val || 0);
        var sign = diff > 0 ? '+' : '';
        document.getElementById('aKpiPrevLbl').textContent = s.prev_label || '-';
        document.getElementById('aKpiPrevVal').textContent = fmtNum(s.prev_val);
        document.getElementById('aKpiCurrLbl').textContent = s.curr_label || '-';
        document.getElementById('aKpiCurrVal').textContent = fmtNum(s.curr_val);

        var deltaEl = document.getElementById('aKpiDeltaVal');
        deltaEl.textContent = sign + fmtNum(diff);
        deltaEl.classList.remove('delta-up', 'delta-down');
        deltaEl.classList.add(diff >= 0 ? 'delta-up' : 'delta-down');

        var pctTxt = '-';
        if (s.pct_val !== null && s.pct_val !== undefined) {
            var p = Number(s.pct_val);
            pctTxt = (p > 0 ? '+' : '') + p.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
        }
        document.getElementById('aKpiDeltaSub').textContent = pctTxt + ' vs bulan lalu';

        var yoyDiff = Number(d.yoy_diff || 0);
        var yoySign = yoyDiff > 0 ? '+' : '';
        var yoyTxt  = 'Tahun berjalan';
        if (d.yoy_pct !== null && d.yoy_pct !== undefined) {
            var yp = Number(d.yoy_pct);
            yoyTxt = yoySign + fmtNum(yoyDiff) + ' (' + (yp > 0 ? '+' : '') + yp.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%) vs ' + d.prev_year;
        }
        document.getElementById('aKpiYearPrevLbl').textContent = 'Total Pasien Asuransi ' + d.prev_year;
        document.getElementById('aKpiYearPrevVal').textContent = fmtNum(d.total_prev_year);
        document.getElementById('aKpiYearCurrLbl').textContent = 'Total Pasien Asuransi ' + d.year;
        document.getElementById('aKpiYearCurrVal').textContent = fmtNum(d.total_year);
        document.getElementById('aKpiYearCurrSub').textContent = yoyTxt;
    }

    function renderAsuransiChart(d) {
        if (!canvasAsuransi || !d) return;
        if (asuransiChart) {
            asuransiChart.destroy();
        }
        updateAsuransiKpi(d);

        var diffs = d.diff || [];
        var pcts  = d.pct || [];
        var shortLabels = (d.labels || []).map(function(lb) { return String(lb).split(' ')[0]; });

        asuransiChart = new Chart(canvasAsuransi.getContext('2d'), {
            type: 'bar',
            data: {
                labels: shortLabels,
                datasets: [
                    {
                        label: 'Bulan Sebelumnya',
                        data: d.previous || [],
                        backgroundColor: 'rgba(220, 38, 38, 0.85)',
                        borderColor: '#b91c1c',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'end',
                            align: 'top',
                            offset: 1,
                            color: '#b91c1c',
                            font: { weight: 'bold', size: 8.5 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Bulan Ini',
                        data: d.current || [],
                        backgroundColor: 'rgba(22, 163, 74, 0.88)',
                        borderColor: '#0f7541',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2,
                        datalabels: {
                            display: function(ctx) { return Number(ctx.dataset.data[ctx.dataIndex] || 0) > 0; },
                            anchor: 'center',
                            align: 'center',
                            color: '#ffffff',
                            font: { weight: 'bold', size: 8.5 },
                            formatter: function(v) { return fmtNum(v); }
                        }
                    },
                    {
                        label: 'Trend',
                        data: d.current || [],
                        type: 'line',
                        borderColor: '#f58220',
                        borderWidth: 2.2,
                        tension: 0.35,
                        fill: false,
                        pointRadius: 3.5,
                        pointBackgroundColor: '#ffffff',
                        pointBorderColor: '#f58220',
                        pointBorderWidth: 2,
                        order: 1,
                        datalabels: { display: false }
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: { boxWidth: 11, padding: 10, font: { size: 10, weight: 'bold' } }
                    },
                    tooltip: {
                        callbacks: {
                            title: function(items) {
                                if (!items || !items.length) return '';
                                return (d.labels || [])[items[0].dataIndex] || '';
                            },
                            afterBody: function(items) {
                                if (!items || !items.length) return '';
                                var i  = items[0].dataIndex;
                                var df = Number(diffs[i] || 0);
                                var p  = pcts[i];
                                var line = 'Selisih MoM: ' + (df > 0 ? '+' : '') + fmtNum(df) + ' pasien';
                                if (p !== null && p !== undefined) {
                                    line += ' (' + (p > 0 ? '+' : '') + Number(p).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%)';
                                }
                                return line;
                            }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { font: { size: 9.5, weight: '600' } } },
                    y: { beginAtZero: true, grace: '22%', ticks: { precision: 0, font: { size: 9.5 } }, grid: { color: '#eef2f0' } }
                }
            },
            plugins: typeof ChartDataLabels !== 'undefined' ? [ChartDataLabels] : []
        });
    }

    if (canvasAsuransi && initialAsuransiData) {
        renderAsuransiChart(initialAsuransiData);
    }

    var yrAsuransiSelect  = document.getElementById('chartAsuransiYearSelect');
    var loadingAsuransiEl = document.getElementById('chartAsuransiLoading');
    if (yrAsuransiSelect) {
        yrAsuransiSelect.addEventListener('change', function() {
            var yr = this.value;
            if (loadingAsuransiEl) loadingAsuransiEl.style.display = 'inline-block';
            var params = new URLSearchParams({
                ajax: 'chart_asuransi',
                chart_year: yr,
                kd_bangsal: <?= json_encode($kd_bangsal) ?>,
                kd_dokter: <?= json_encode($kd_dokter) ?>
            });
            fetch('?' + params.toString(), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(json) { renderAsuransiChart(json); })
                .catch(function(err) { console.error('Gagal memuat grafik pasien asuransi:', err); })
                .finally(function() { if (loadingAsuransiEl) loadingAsuransiEl.style.display = 'none'; });
        });
    }
})();
</script>
<?php endif; ?>
<?php endif; ?>

</body>
</html>
