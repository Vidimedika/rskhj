<?php
require_once __DIR__ . '/auth.php';

// 1. KONFIGURASI KONEKSI (Reuse PDO dari auth/database.php)
try {
    $pdo = rme_database();
} catch (PDOException $e) {
    die("Koneksi Gagal: " . $e->getMessage());
}

// 2. LOGIKA FILTER
$tgl1          = $_GET['tgl1'] ?? date('Y-m-d');
$tgl2          = $_GET['tgl2'] ?? date('Y-m-d');
$status        = $_GET['status'] ?? 'non_batal';
$status_bayar  = $_GET['status_bayar'] ?? 'semua';
if (!in_array($status_bayar, ['semua', 'sudah', 'belum'], true)) {
    $status_bayar = 'semua';
}
$stts_priksa   = $_GET['stts_priksa'] ?? 'semua';
$status_lanjut = $_GET['status_lanjut'] ?? 'semua';
$kd_poli       = $_GET['kd_poli'] ?? 'semua';
$kd_dokter     = $_GET['kd_dokter'] ?? 'semua';
$kd_pj         = $_GET['kd_pj'] ?? 'semua';

function isValidDateYmd($dateStr) {
    if (!is_string($dateStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $dateStr);
    return $dt && $dt->format('Y-m-d') === $dateStr;
}

function fetchMjknChartData(PDO $pdo, $tgl1, $tgl2, $kd_poli = 'semua', $kd_dokter = 'semua') {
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
        $sql .= " AND mp.kd_poli_rs = :kd_poli";
        $params['kd_poli'] = $kd_poli;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $sql .= " AND md.kd_dokter = :kd_dokter";
        $params['kd_dokter'] = $kd_dokter;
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

if (($_GET['ajax'] ?? '') === 'chart_mjkn') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $chart_data = fetchMjknChartData($pdo, $chart_tgl1, $chart_tgl2, $kd_poli, $kd_dokter);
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

// Ambil list Penjab untuk filter; list Poli hanya query terpisah jika filter poli/dokter sedang aktif
$list_poli = [];
if ($kd_poli != 'semua' || $kd_dokter != 'semua') {
    $sql_poli = "SELECT DISTINCT p.kd_poli, p.nm_poli
                 FROM poliklinik p
                 INNER JOIN reg_periksa r ON p.kd_poli = r.kd_poli
                 LEFT JOIN nota_jalan nj ON r.status_lanjut = 'Ralan' AND nj.no_rawat = r.no_rawat
                 LEFT JOIN nota_inap ni ON r.status_lanjut = 'Ranap' AND ni.no_rawat = r.no_rawat
                 WHERE r.tgl_registrasi BETWEEN :tgl1 AND :tgl2";
    $params_poli = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
    if ($status == 'non_batal' && $stts_priksa !== 'Batal') {
        $sql_poli .= " AND r.stts <> 'Batal'";
    }
    if ($stts_priksa !== 'semua') {
        $sql_poli .= " AND r.stts = :stts_priksa";
        $params_poli['stts_priksa'] = $stts_priksa;
    }
    if ($status_lanjut != 'semua') {
        $sql_poli .= " AND r.status_lanjut = :status_lanjut";
        $params_poli['status_lanjut'] = $status_lanjut;
    }
    if ($kd_pj != 'semua') {
        $sql_poli .= " AND r.kd_pj = :kd_pj";
        $params_poli['kd_pj'] = $kd_pj;
    }
    if ($status_bayar !== 'semua') {
        $kondisi_sudah_bayar_poli = "((r.status_lanjut = 'Ralan' AND nj.no_nota IS NOT NULL) OR (r.status_lanjut = 'Ranap' AND ni.no_nota IS NOT NULL))";
        $sql_poli .= $status_bayar === 'sudah'
            ? " AND $kondisi_sudah_bayar_poli"
            : " AND NOT $kondisi_sudah_bayar_poli";
    }
    $sql_poli .= " ORDER BY p.nm_poli";
    $stmt_poli = $pdo->prepare($sql_poli);
    $stmt_poli->execute($params_poli);
    $list_poli = $stmt_poli->fetchAll(PDO::FETCH_ASSOC);

    if ($kd_poli != 'semua' && !in_array($kd_poli, array_column($list_poli, 'kd_poli'), true)) {
        $kd_poli = 'semua';
    }
}

$list_pj = $pdo->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab")->fetchAll();

// 3. QUERY SQL (OPTIMIZED)
$data = [];
$total_pasien = 0;
$rekap_lanjut = [];
$rekap_bayar = [];
$rekap_poli = [];
$rekap_dokter = [];
$rekap_bayar_dokter = [];
$rekap_resume_dokter = [];
$rekap_bpjs = [];
$total_bpjs = 0;
$total_non_bpjs = 0;
$bpjs_ada_sep = 0;
$bpjs_tanpa_sep = 0;
$rekap_mjkn = 0;
$rekap_onsite = 0;
$rekap_resume_ada = 0;
$rekap_resume_kosong = 0;
$data_mjkn = [];
$rekap_status_mjkn = [
    'Belum' => 0,
    'Checkin' => 0,
    'Batal' => 0,
    'Gagal' => 0,
];
$mjkn_chart_labels = [];
$mjkn_chart_daftar = [];
$mjkn_chart_checkin = [];
$mjkn_chart_belum = [];
$mjkn_chart_batal = [];
$mjkn_chart_totals = [
    'daftar' => 0,
    'checkin' => 0,
    'belum' => 0,
    'batal' => 0,
];
try {
    $params = ['tgl1' => $tgl1, 'tgl2' => $tgl2];
    
    // Query Utama (Optimized: STRAIGHT_JOIN dari reg_periksa + PK LEFT JOIN + batch lookup)
    $sql = "SELECT STRAIGHT_JOIN
                reg_periksa.no_rawat, 
                reg_periksa.no_rkm_medis, 
                pasien.nm_pasien, 
                pasien.no_ktp, 
                pasien.jk, 
                reg_periksa.tgl_registrasi, 
                reg_periksa.kd_poli,
                poliklinik.nm_poli, 
                dokter.nm_dokter, 
                reg_periksa.umurdaftar, 
                reg_periksa.sttsumur, 
                reg_periksa.kd_pj,
                penjab.png_jawab, 
                reg_periksa.stts_daftar, 
                reg_periksa.status_poli,
                reg_periksa.status_lanjut,
                reg_periksa.stts,
                CASE WHEN rp.no_rawat IS NOT NULL OR rpr.no_rawat IS NOT NULL THEN 'Ada' ELSE '-' END AS resume,
                CASE WHEN (reg_periksa.status_lanjut = 'Ralan' AND nj.no_nota IS NOT NULL)
                       OR (reg_periksa.status_lanjut = 'Ranap' AND ni.no_nota IS NOT NULL)
                     THEN 'Sudah Bayar' ELSE 'Belum Bayar' END AS status_bayar
            FROM reg_periksa 
            INNER JOIN pasien ON reg_periksa.no_rkm_medis = pasien.no_rkm_medis
            INNER JOIN poliklinik ON reg_periksa.kd_poli = poliklinik.kd_poli
            INNER JOIN dokter ON reg_periksa.kd_dokter = dokter.kd_dokter
            INNER JOIN penjab ON reg_periksa.kd_pj = penjab.kd_pj
            LEFT JOIN resume_pasien rp ON rp.no_rawat = reg_periksa.no_rawat
            LEFT JOIN resume_pasien_ranap rpr ON rpr.no_rawat = reg_periksa.no_rawat
            LEFT JOIN nota_jalan nj ON reg_periksa.status_lanjut = 'Ralan' AND nj.no_rawat = reg_periksa.no_rawat
            LEFT JOIN nota_inap ni ON reg_periksa.status_lanjut = 'Ranap' AND ni.no_rawat = reg_periksa.no_rawat
            WHERE reg_periksa.tgl_registrasi BETWEEN :tgl1 AND :tgl2";

    if ($status == 'non_batal' && $stts_priksa !== 'Batal') { 
        $sql .= " AND reg_periksa.stts <> 'Batal'"; 
    }
    if ($stts_priksa !== 'semua') {
        $sql .= " AND reg_periksa.stts = :stts_priksa";
        $params['stts_priksa'] = $stts_priksa;
    }
    if ($status_lanjut != 'semua') {
        $sql .= " AND reg_periksa.status_lanjut = :status_lanjut";
        $params['status_lanjut'] = $status_lanjut;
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
    if ($status_bayar !== 'semua') {
        $kondisi_sudah_bayar = "((reg_periksa.status_lanjut = 'Ralan' AND nj.no_nota IS NOT NULL) OR (reg_periksa.status_lanjut = 'Ranap' AND ni.no_nota IS NOT NULL))";
        $sql .= $status_bayar === 'sudah'
            ? " AND $kondisi_sudah_bayar"
            : " AND NOT $kondisi_sudah_bayar";
    }

    $sql .= " ORDER BY reg_periksa.tgl_registrasi ASC, reg_periksa.jam_reg ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $total_pasien = count($data);

    // Bangun dropdown poli langsung dari $data bila tidak difilter poli/dokter
    if (empty($list_poli) && !empty($data)) {
        $poli_seen = [];
        foreach ($data as $row_p) {
            $kp = $row_p['kd_poli'] ?? '';
            if ($kp !== '' && !isset($poli_seen[$kp])) {
                $poli_seen[$kp] = $row_p['nm_poli'] ?? '';
            }
        }
        asort($poli_seen, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($poli_seen as $kp => $np) {
            $list_poli[] = ['kd_poli' => $kp, 'nm_poli' => $np];
        }
    }

    // Batch lookup MJKN (range PRIMARY nobooking ±3 hari agar instan), SEP, dan SKDP
    $mjkn_rawat_set = [];
    $sep_map = [];
    $skdp_map = [];
    if (!empty($data)) {
        $nb_min = date('Ymd', strtotime($tgl1 . ' -3 days')) . '000000';
        $nb_max = date('Ymd', strtotime($tgl2 . ' +3 days')) . '999999';
        $stmt_mjkn_set = $pdo->prepare("SELECT DISTINCT no_rawat FROM referensi_mobilejkn_bpjs WHERE nobooking BETWEEN :nb1 AND :nb2 AND no_rawat IS NOT NULL AND no_rawat <> ''");
        $stmt_mjkn_set->execute(['nb1' => $nb_min, 'nb2' => $nb_max]);
        while ($nr_m = $stmt_mjkn_set->fetchColumn()) {
            $mjkn_rawat_set[$nr_m] = true;
        }

        $all_rawats = array_values(array_unique(array_column($data, 'no_rawat')));
        foreach (array_chunk($all_rawats, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st_sep = $pdo->prepare("SELECT sep.no_rawat,
                                            GROUP_CONCAT(DISTINCT sep.no_sep ORDER BY sep.no_sep SEPARATOR ', ') AS no_sep,
                                            GROUP_CONCAT(DISTINCT sk.no_surat SEPARATOR ', ') AS no_skdp
                                     FROM bridging_sep sep
                                     LEFT JOIN bridging_surat_kontrol_bpjs sk ON sk.no_sep = sep.no_sep
                                     WHERE sep.no_rawat IN ($in)
                                     GROUP BY sep.no_rawat");
            $st_sep->execute($chunk);
            while ($sr = $st_sep->fetch(PDO::FETCH_ASSOC)) {
                $sep_map[$sr['no_rawat']] = !empty($sr['no_sep']) ? $sr['no_sep'] : '-';
                $skdp_map[$sr['no_rawat']] = !empty($sr['no_skdp']) ? $sr['no_skdp'] : '-';
            }
        }

        foreach ($data as &$row_enrich) {
            $nr = $row_enrich['no_rawat'];
            $row_enrich['pendaftaran_pasien'] = isset($mjkn_rawat_set[$nr]) ? 'MJKN' : 'Onsite';
            $row_enrich['no_sep'] = $sep_map[$nr] ?? '-';
            $row_enrich['no_skdp'] = $skdp_map[$nr] ?? '-';
        }
        unset($row_enrich);
    }

    // Inisialisasi Grouping Rekapitulasi
    $rekap_lanjut   = [];
    $rekap_bayar    = [];
    $rekap_poli     = [];
    $rekap_dokter   = [];
    $rekap_bayar_dokter = [];
    $rekap_resume_dokter = [];
    $rekap_bpjs     = [];
    $total_bpjs     = 0;
    $total_non_bpjs = 0;
    $bpjs_ada_sep   = 0;
    $bpjs_tanpa_sep = 0;
    $rekap_mjkn = 0;
    $rekap_onsite = 0;
    $rekap_resume_ada = 0;
    $rekap_resume_kosong = 0;
    $kode_bpjs_kes  = ['025', '143', '208', '380', '494', '495', '496'];

    foreach($data as $r) {
        if (($r['pendaftaran_pasien'] ?? '') === 'MJKN') {
            $rekap_mjkn++;
        } else {
            $rekap_onsite++;
        }
        if (($r['resume'] ?? '') === 'Ada') {
            $rekap_resume_ada++;
        } else {
            $rekap_resume_kosong++;
        }

        // Rekap kunjungan berdasarkan poliklinik dan dokter
        $nama_poli = !empty($r['nm_poli']) ? $r['nm_poli'] : '-';
        $rekap_poli[$nama_poli] = ($rekap_poli[$nama_poli] ?? 0) + 1;
        $nama_dokter = !empty($r['nm_dokter']) ? $r['nm_dokter'] : '-';
        $rekap_dokter[$nama_dokter] = ($rekap_dokter[$nama_dokter] ?? 0) + 1;
        $status_resume_dokter = (($r['resume'] ?? '') === 'Ada') ? 'Sudah diisi' : 'Belum diisi';
        $rekap_resume_dokter[$nama_dokter][$status_resume_dokter] = ($rekap_resume_dokter[$nama_dokter][$status_resume_dokter] ?? 0) + 1;
        $jenis_bayar_dokter = !empty($r['png_jawab']) ? $r['png_jawab'] : '-';
        $rekap_bayar_dokter[$nama_dokter][$jenis_bayar_dokter] = ($rekap_bayar_dokter[$nama_dokter][$jenis_bayar_dokter] ?? 0) + 1;

        // Rekap Status Lanjut
        $stts_lanjut_row = !empty($r['status_lanjut']) ? $r['status_lanjut'] : '-';
        $rekap_lanjut[$stts_lanjut_row] = ($rekap_lanjut[$stts_lanjut_row] ?? 0) + 1;

        // Rekap Jenis Bayar
        $jenis_bayar = !empty($r['png_jawab']) ? $r['png_jawab'] : '-';
        $rekap_bayar[$jenis_bayar] = ($rekap_bayar[$jenis_bayar] ?? 0) + 1;

        // Rekap Kunjungan Pasien BPJS
        $kd_pj_row = trim((string)($r['kd_pj'] ?? ''));
        $is_bpjs = in_array($kd_pj_row, $kode_bpjs_kes, true)
                   || (stripos($jenis_bayar, 'BPJS') !== false
                       && stripos($jenis_bayar, 'KETENAGAKERJAAN') === false
                       && strtoupper(trim($jenis_bayar)) !== 'NON BPJS');
        if ($is_bpjs) {
            $total_bpjs++;
            $rekap_bpjs[$jenis_bayar] = ($rekap_bpjs[$jenis_bayar] ?? 0) + 1;

            $no_sep_val = trim((string)($r['no_sep'] ?? ''));
            if ($no_sep_val !== '' && $no_sep_val !== '-') {
                $bpjs_ada_sep++;
            } else {
                $bpjs_tanpa_sep++;
            }
        } else {
            $total_non_bpjs++;
        }
    }

    // Query Referensi Pendaftaran Mobile JKN (memanfaatkan PRIMARY KEY nobooking)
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

    if ($kd_poli != 'semua') {
        $sql_mjkn .= " AND mp.kd_poli_rs = :kd_poli";
        $params_mjkn['kd_poli'] = $kd_poli;
    }
    if ($kd_dokter != 'semua') {
        $sql_mjkn .= " AND md.kd_dokter = :kd_dokter";
        $params_mjkn['kd_dokter'] = $kd_dokter;
    }

    $sql_mjkn .= " ORDER BY r.tanggalperiksa ASC, r.no_rawat ASC";
    $stmt_mjkn = $pdo->prepare($sql_mjkn);
    $stmt_mjkn->execute($params_mjkn);
    $data_mjkn = $stmt_mjkn->fetchAll(PDO::FETCH_ASSOC);

    $daily_chart_map = [];
    $can_derive_chart = ($chart_tgl1 === $tgl1 && $chart_tgl2 === $tgl2);
    foreach ($data_mjkn as $row_mjkn) {
        $st_mjkn = $row_mjkn['status'] ?? '';
        if (isset($rekap_status_mjkn[$st_mjkn])) {
            $rekap_status_mjkn[$st_mjkn]++;
        }
        if ($can_derive_chart) {
            $tgl_row = $row_mjkn['tanggalperiksa'] ?? '';
            if ($tgl_row !== '') {
                if (!isset($daily_chart_map[$tgl_row])) {
                    $daily_chart_map[$tgl_row] = ['daftar' => 0, 'checkin' => 0, 'belum' => 0, 'batal' => 0];
                }
                $daily_chart_map[$tgl_row]['daftar']++;
                if ($st_mjkn === 'Checkin') $daily_chart_map[$tgl_row]['checkin']++;
                elseif ($st_mjkn === 'Belum') $daily_chart_map[$tgl_row]['belum']++;
                elseif ($st_mjkn === 'Batal') $daily_chart_map[$tgl_row]['batal']++;
            }
        }
    }

    // Query Grafik Trend Harian Pendaftaran Mobile JKN (reuse $data_mjkn bila periode sama)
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
        $chart_mjkn_data    = fetchMjknChartData($pdo, $chart_tgl1, $chart_tgl2, $kd_poli, $kd_dokter);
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
        .mjkn-table th, .mjkn-table td { white-space: nowrap; font-size: 0.72rem; vertical-align: middle; }
        #mjknTable_wrapper .dataTables_filter input { width: 130px; font-size: 0.72rem; }
        #mjknTable_wrapper .dataTables_info, #mjknTable_wrapper .page-link { font-size: 0.72rem; }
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
            <h5 class="mb-0 fw-bold">DATA KUNJUNGAN HARIAN PASIEN RAWAT JALAN</h5>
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
                    <label class="form-label fw-bold small">Cara Bayar</label>
                    <select name="kd_pj" class="form-select form-select-sm">
                        <option value="semua">Semua Bayar</option>
                        <?php foreach($list_pj as $pj): ?>
                            <option value="<?= $pj['kd_pj'] ?>" <?= $kd_pj == $pj['kd_pj'] ? 'selected' : '' ?>><?= htmlspecialchars($pj['png_jawab']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Status Rajal / Ranap</label>
                    <select name="status_lanjut" class="form-select form-select-sm">
                        <option value="semua" <?= $status_lanjut == 'semua' ? 'selected' : '' ?>>Semua (Rajal & Ranap)</option>
                        <option value="Ralan" <?= $status_lanjut == 'Ralan' ? 'selected' : '' ?>>Rajal (Ralan)</option>
                        <option value="Ranap" <?= $status_lanjut == 'Ranap' ? 'selected' : '' ?>>Lanjut Ranap</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Status Periksa</label>
                    <select name="stts_priksa" class="form-select form-select-sm">
                        <option value="semua" <?= $stts_priksa == 'semua' ? 'selected' : '' ?>>Semua Status</option>
                        <?php foreach (['Belum', 'Sudah', 'Batal', 'Berkas Diterima', 'Dirujuk', 'Meninggal', 'Dirawat', 'Pulang Paksa'] as $pilihan_stts): ?>
                            <option value="<?= htmlspecialchars($pilihan_stts) ?>" <?= $stts_priksa === $pilihan_stts ? 'selected' : '' ?>><?= htmlspecialchars($pilihan_stts) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold small">Status Bayar</label>
                    <select name="status_bayar" class="form-select form-select-sm">
                        <option value="semua" <?= $status_bayar === 'semua' ? 'selected' : '' ?>>Semua</option>
                        <option value="sudah" <?= $status_bayar === 'sudah' ? 'selected' : '' ?>>Sudah Bayar</option>
                        <option value="belum" <?= $status_bayar === 'belum' ? 'selected' : '' ?>>Belum Bayar</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <label class="form-label fw-bold small">Status Batal</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="non_batal" <?= $status == 'non_batal' ? 'selected' : '' ?>>Non-Batal</option>
                        <option value="semua" <?= $status == 'semua' ? 'selected' : '' ?>>Semua</option>
                    </select>
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <button type="submit" class="btn btn-kh-hijau btn-sm w-100 fw-bold">Tampilkan</button>
                </div>
                <div class="col-md-2 ms-auto d-flex align-items-end">
                    <div class="rekap-box shadow-sm w-100 text-center py-2">
                        <span class="fw-bold text-kh-hijau small d-block">Total Pasien</span>
                        <span class="fs-5 fw-bold"><?= number_format($total_pasien, 0, ',', '.') ?></span>
                    </div>
                </div>
            </form>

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
                            <th>POLIKLINIK</th>
                            <th>DOKTER</th>
                            <th>NO SEP</th>
                            <th>NO SKDP</th>
                            <th>Status lanjut Rajal/Ranap</th>
                            <th>Resume</th>
                            <th>Pendaftaran Pasien</th>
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
                                <td><?= htmlspecialchars($row['nm_poli']) ?></td>
                                <td><?= htmlspecialchars($row['nm_dokter']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['no_sep'] ?? '-') ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['no_skdp'] ?? '-') ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['status_lanjut']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['resume']) ?></td>
                                <td class="text-center"><?= htmlspecialchars($row['pendaftaran_pasien']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <h6 class="mt-4 fw-bold text-kh-hijau border-kh-hijau pb-2">REKAPITULASI KUNJUNGAN</h6>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-1">Berdasarkan Poliklinik</span>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped table-bordered mb-0">
                                <thead><tr><th>Poliklinik</th><th class="text-end">Jumlah Kunjungan</th></tr></thead>
                                <tbody>
                                    <?php foreach($rekap_poli as $key => $val): ?>
                                        <tr><td><?= htmlspecialchars($key) ?></td><td class="text-end fw-bold"><?= $val ?></td></tr>
                                    <?php endforeach; ?>
                                    <tr class="fw-bold"><td>Total Keseluruhan</td><td class="text-end"><?= count($data) ?></td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6" id="mjknCardCol">
                    <div class="rekap-box shadow-sm bg-white">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <span class="fw-bold text-kh-hijau small d-block">Referensi Pendaftaran Mobile JKN</span>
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
                            <div class="d-flex align-items-center gap-1">
                                <select id="filterStatusMjkn" class="form-select form-select-sm py-0" style="width: auto; font-size: 0.72rem;">
                                    <option value="">Semua Status</option>
                                    <option value="Belum">Belum</option>
                                    <option value="Checkin">Checkin</option>
                                    <option value="Batal">Batal</option>
                                    <option value="Gagal">Gagal</option>
                                </select>
                                <button type="button" id="toggleMjknWidth" class="btn btn-outline-success btn-sm py-0 px-2" style="font-size: 0.72rem;">Perlebar</button>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table id="mjknTable" class="table table-hover table-bordered table-sm w-100 mb-0 mjkn-table">
                                <thead class="text-center">
                                    <tr>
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
                                    <?php foreach ($data_mjkn as $mjkn): ?>
                                        <?php
                                            $status_mjkn = $mjkn['status'] ?? '-';
                                            $badge_status = 'bg-secondary';
                                            if ($status_mjkn === 'Belum') {
                                                $badge_status = 'bg-warning text-dark';
                                            } elseif ($status_mjkn === 'Checkin') {
                                                $badge_status = 'bg-success';
                                            } elseif ($status_mjkn === 'Batal') {
                                                $badge_status = 'bg-danger';
                                            } elseif ($status_mjkn === 'Gagal') {
                                                $badge_status = 'bg-dark';
                                            }
                                        ?>
                                        <tr>
                                            <td><?= htmlspecialchars($mjkn['no_rawat'] ?? '-') ?></td>
                                            <td class="fw-bold text-kh-hijau"><?= htmlspecialchars($mjkn['norm'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nm_pasien'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nohp'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nomorkartu'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nik'] ?? '-') ?></td>
                                            <td class="text-center"><?= htmlspecialchars($mjkn['tanggalperiksa'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nm_poli_bpjs'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nm_dokter_bpjs'] ?? '-') ?></td>
                                            <td class="text-center"><?= htmlspecialchars($mjkn['jampraktek'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['jeniskunjungan'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($mjkn['nomorreferensi'] ?? '-') ?></td>
                                            <td class="text-center"><span class="badge <?= $badge_status ?>"><?= htmlspecialchars($status_mjkn) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-1">Pendaftaran Pasien</span>
                        <table class="table table-sm table-borderless mb-0">
                            <tr><td>MJKN</td><td class="text-end fw-bold"><?= $rekap_mjkn ?></td></tr>
                            <tr><td>Onsite</td><td class="text-end fw-bold"><?= $rekap_onsite ?></td></tr>
                            <tr class="border-top fw-bold"><td>Total</td><td class="text-end"><?= $rekap_mjkn + $rekap_onsite ?></td></tr>
                        </table>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-1">Kelengkapan Resume</span>
                        <table class="table table-sm table-borderless mb-0">
                            <tr><td>Sudah diisi</td><td class="text-end fw-bold"><?= $rekap_resume_ada ?></td></tr>
                            <tr><td>Belum diisi</td><td class="text-end fw-bold"><?= $rekap_resume_kosong ?></td></tr>
                            <tr class="border-top fw-bold"><td>Total</td><td class="text-end"><?= $rekap_resume_ada + $rekap_resume_kosong ?></td></tr>
                        </table>
                    </div>
                </div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-12">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-2">Rincian Jenis Bayar Setiap Dokter</span>
                        <div class="accordion" id="accordionBayarDokter">
                            <?php $dokter_index = 0; foreach($rekap_dokter as $nama_dokter => $jumlah_dokter): $dokter_index++; ?>
                                <div class="accordion-item">
                                    <h2 class="accordion-header" id="headingDokter<?= $dokter_index ?>">
                                        <button class="accordion-button collapsed py-2 small" type="button" data-bs-toggle="collapse" data-bs-target="#collapseDokter<?= $dokter_index ?>" aria-expanded="false" aria-controls="collapseDokter<?= $dokter_index ?>">
                                            <span class="flex-grow-1"><?= htmlspecialchars($nama_dokter) ?></span>
                                            <span class="badge bg-success me-3"><?= (int)$jumlah_dokter ?> kunjungan</span>
                                        </button>
                                    </h2>
                                    <div id="collapseDokter<?= $dokter_index ?>" class="accordion-collapse collapse" aria-labelledby="headingDokter<?= $dokter_index ?>" data-bs-parent="#accordionBayarDokter">
                                        <div class="accordion-body p-2">
                                            <table class="table table-sm table-striped table-bordered mb-0">
                                                <thead><tr><th>Jenis Bayar</th><th class="text-end">Jumlah Kunjungan</th></tr></thead>
                                                <tbody>
                                                    <?php foreach(($rekap_bayar_dokter[$nama_dokter] ?? []) as $jenis_bayar => $jumlah_bayar): ?>
                                                        <tr><td><?= htmlspecialchars($jenis_bayar) ?></td><td class="text-end fw-bold"><?= (int)$jumlah_bayar ?></td></tr>
                                                    <?php endforeach; ?>
                                                    <tr class="table-light"><th colspan="2">Status Resume</th></tr>
                                                    <?php foreach(['Sudah diisi', 'Belum diisi'] as $status_resume): ?>
                                                        <tr><td><?= htmlspecialchars($status_resume) ?></td><td class="text-end fw-bold"><?= (int)($rekap_resume_dokter[$nama_dokter][$status_resume] ?? 0) ?></td></tr>
                                                    <?php endforeach; ?>
                                                    <tr class="fw-bold"><td>Total Kunjungan <?= htmlspecialchars($nama_dokter) ?></td><td class="text-end"><?= (int)$jumlah_dokter ?></td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if (empty($rekap_dokter)): ?>
                                <div class="text-center text-muted small py-2">Tidak ada kunjungan pada filter ini.</div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex justify-content-between align-items-center border-top mt-2 pt-2 fw-bold text-kh-hijau">
                            <span>Total Kunjungan Keseluruhan</span>
                            <span class="badge bg-success"><?= count($data) ?> kunjungan</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-hijau small d-block mb-1">Status Lanjut</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_lanjut as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="rekap-box shadow-sm bg-white">
                        <span class="fw-bold text-kh-oranye small d-block mb-1">Jenis Bayar</span>
                        <table class="table table-sm table-borderless mb-0">
                            <?php foreach($rekap_bayar as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                            <tr class="border-top">
                                <td class="fw-bold text-kh-hijau">Total Keseluruhan</td>
                                <td>: <strong class="text-kh-hijau"><?= count($data) ?></strong></td>
                            </tr>
                        </table>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="rekap-box rekap-total-box shadow-sm">
                        <span class="fw-bold text-light small d-block mb-1">Rekap Kunjungan Pasien BPJS</span>
                        <table class="table table-sm table-borderless text-white mb-0">
                            <?php foreach($rekap_bpjs as $key => $val): ?>
                                <tr><td><?= htmlspecialchars($key) ?></td><td>: <strong><?= $val ?></strong></td></tr>
                            <?php endforeach; ?>
                            <tr class="border-top">
                                <td class="fw-bold text-kh-oranye">Total Pasien BPJS</td>
                                <td>: <strong class="text-kh-oranye"><?= $total_bpjs ?></strong></td>
                            </tr>
                            <tr>
                                <td>Total Non-BPJS</td>
                                <td>: <strong><?= $total_non_bpjs ?></strong></td>
                            </tr>
                            <tr class="border-top">
                                <td class="fw-bold text-kh-oranye">Total Keseluruhan</td>
                                <td>: <strong class="text-kh-oranye"><?= count($data) ?></strong></td>
                            </tr>
                            <tr class="border-top">
                                <td colspan="2" class="fw-bold text-kh-oranye pt-2">Rekapitulasi SEP Pasien BPJS</td>
                            </tr>
                            <tr>
                                <td>Wajib Ada SEP (Pasien BPJS)</td>
                                <td>: <strong><?= $total_bpjs ?></strong></td>
                            </tr>
                            <tr>
                                <td>Ada SEP</td>
                                <td>: <strong class="text-kh-hijau"><?= $bpjs_ada_sep ?></strong></td>
                            </tr>
                            <tr>
                                <td class="fw-bold text-danger">Tidak Ada SEP</td>
                                <td>: <strong class="text-danger"><?= $bpjs_tanpa_sep ?></strong></td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>

            <div class="row g-3 mt-3" id="grafikTrendMjkn">
                <div class="col-12">
                    <div class="rekap-box shadow-sm bg-white">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <span class="fw-bold text-kh-hijau small d-block">GRAFIK TREND PENDAFTARAN MOBILE JKN</span>
                                <small class="text-muted" id="mjknChartPeriodeText">
                                    Periode: <?= htmlspecialchars(date('d-m-Y', strtotime($chart_tgl1))) ?> s/d <?= htmlspecialchars(date('d-m-Y', strtotime($chart_tgl2))) ?>
                                    <?= (!$is_custom_chart_period && $tgl1 === $tgl2) ? '(Bulan Berjalan)' : '' ?>
                                </small>
                            </div>
                            <form method="GET" action="#grafikTrendMjkn" id="formFilterChartMjkn" class="d-flex flex-wrap align-items-center gap-1">
                                <input type="hidden" name="tgl1" value="<?= htmlspecialchars($tgl1) ?>">
                                <input type="hidden" name="tgl2" value="<?= htmlspecialchars($tgl2) ?>">
                                <input type="hidden" name="kd_poli" value="<?= htmlspecialchars($kd_poli) ?>">
                                <input type="hidden" name="kd_dokter" value="<?= htmlspecialchars($kd_dokter) ?>">
                                <input type="hidden" name="kd_pj" value="<?= htmlspecialchars($kd_pj) ?>">
                                <input type="hidden" name="status_lanjut" value="<?= htmlspecialchars($status_lanjut) ?>">
                                <input type="hidden" name="stts_priksa" value="<?= htmlspecialchars($stts_priksa) ?>">
                                <input type="hidden" name="status_bayar" value="<?= htmlspecialchars($status_bayar) ?>">
                                <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
                                <span class="small fw-bold text-muted">Periode:</span>
                                <input type="date" id="chartTgl1" name="chart_tgl1" class="form-control form-control-sm py-0" style="width: auto; font-size: 0.75rem;" value="<?= htmlspecialchars($chart_tgl1) ?>" required>
                                <span class="small text-muted">s/d</span>
                                <input type="date" id="chartTgl2" name="chart_tgl2" class="form-control form-control-sm py-0" style="width: auto; font-size: 0.75rem;" value="<?= htmlspecialchars($chart_tgl2) ?>" required>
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

                    var rekapLanjut  = <?= json_encode($rekap_lanjut) ?>;
                    var rekapBayar   = <?= json_encode($rekap_bayar) ?>;
                    var rekapPoli    = <?= json_encode($rekap_poli) ?>;
                    var rekapBayarDokter = <?= json_encode($rekap_bayar_dokter) ?>;
                    var rekapBpjs    = <?= json_encode($rekap_bpjs) ?>;
                    var totalBpjs    = <?= (int)$total_bpjs ?>;
                    var totalNonBpjs = <?= (int)$total_non_bpjs ?>;
                    var bpjsAdaSep   = <?= (int)$bpjs_ada_sep ?>;
                    var bpjsTanpaSep = <?= (int)$bpjs_tanpa_sep ?>;
                    var totalAll     = <?= count($data) ?>;

                    setCell(startRow, 'A', '[ Status Lanjut ]', true);
                    setCell(startRow, 'D', '[ Jenis Bayar ]', true);
                    setCell(startRow, 'G', '[ Rekap Kunjungan Pasien BPJS ]', true);

                    setCell(startRow, 'J', '[ Berdasarkan Poliklinik ]', true);
                    setCell(startRow, 'P', '[ Jenis Bayar Semua Dokter ]', true);
                    
                    var pointerLanjut = startRow + 1;
                    var pointerBayar  = startRow + 1;
                    var pointerBpjs   = startRow + 1;
                    var pointerPoli   = startRow + 1;
                    var pointerBayarDokter = startRow + 1;
                    Object.keys(rekapBayarDokter).forEach(function(namaDokter) {
                        setCell(pointerBayarDokter, 'P', namaDokter, true);
                        pointerBayarDokter++;
                        Object.keys(rekapBayarDokter[namaDokter]).forEach(function(jenisBayar) {
                            setCell(pointerBayarDokter, 'P', jenisBayar);
                            setCell(pointerBayarDokter, 'Q', ': ' + rekapBayarDokter[namaDokter][jenisBayar]);
                            pointerBayarDokter++;
                        });
                        setCell(pointerBayarDokter, 'P', 'Total Kunjungan ' + namaDokter, true);
                        setCell(pointerBayarDokter, 'Q', ': ' + Object.values(rekapBayarDokter[namaDokter]).reduce(function(total, jumlah) { return total + jumlah; }, 0), true);
                        pointerBayarDokter++;
                    });

                    Object.keys(rekapPoli).forEach(function(key) {
                        setCell(pointerPoli, 'J', key);
                        setCell(pointerPoli, 'K', ': ' + rekapPoli[key]);
                        pointerPoli++;
                    });
                    setCell(pointerPoli, 'J', 'Total Keseluruhan', true);
                    setCell(pointerPoli, 'K', ': ' + totalAll, true);

                    Object.keys(rekapLanjut).forEach(function(key) {
                        setCell(pointerLanjut, 'A', key);
                        setCell(pointerLanjut, 'B', ': ' + rekapLanjut[key]);
                        pointerLanjut++;
                    });

                    Object.keys(rekapBayar).forEach(function(key) {
                        setCell(pointerBayar, 'D', key);
                        setCell(pointerBayar, 'E', ': ' + rekapBayar[key]);
                        pointerBayar++;
                    });

                    setCell(pointerBayar, 'D', 'Total Keseluruhan', true);
                    setCell(pointerBayar, 'E', ': ' + totalAll, true);
                    pointerBayar++;

                    Object.keys(rekapBpjs).forEach(function(key) {
                        setCell(pointerBpjs, 'G', key);
                        setCell(pointerBpjs, 'H', ': ' + rekapBpjs[key]);
                        pointerBpjs++;
                    });

                    setCell(pointerBpjs, 'G', 'Total Pasien BPJS', true);
                    setCell(pointerBpjs, 'H', ': ' + totalBpjs, true);
                    pointerBpjs++;

                    setCell(pointerBpjs, 'G', 'Total Non-BPJS');
                    setCell(pointerBpjs, 'H', ': ' + totalNonBpjs);
                    pointerBpjs++;

                    setCell(pointerBpjs, 'G', 'Total Keseluruhan', true);
                    setCell(pointerBpjs, 'H', ': ' + totalAll, true);
                    pointerBpjs += 2;

                    setCell(pointerBpjs, 'G', '[ Rekapitulasi SEP Pasien BPJS ]', true);
                    pointerBpjs++;

                    setCell(pointerBpjs, 'G', 'Wajib Ada SEP (Pasien BPJS)');
                    setCell(pointerBpjs, 'H', ': ' + totalBpjs);
                    pointerBpjs++;

                    setCell(pointerBpjs, 'G', 'Ada SEP');
                    setCell(pointerBpjs, 'H', ': ' + bpjsAdaSep);
                    pointerBpjs++;

                    setCell(pointerBpjs, 'G', 'Tidak Ada SEP', true);
                    setCell(pointerBpjs, 'H', ': ' + bpjsTanpaSep, true);
                }
            }
        ]
    });

    var mjknTable = $('#mjknTable').DataTable({
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        scrollX: true,
        scrollY: '320px',
        scrollCollapse: true,
        order: [[0, 'asc']],
        dom: '<"d-flex flex-wrap justify-content-between align-items-center gap-1 mb-2"Bf>rt<"d-flex flex-wrap justify-content-between align-items-center mt-2"ip>',
        buttons: [
            {
                extend: 'excelHtml5',
                text: 'Export Excel',
                className: 'btn btn-kh-oranye btn-sm fw-bold py-0 px-2',
                title: 'REFERENSI PENDAFTARAN MOBILE JKN',
                messageTop: <?= json_encode($nama_instansi . "\nPeriode: " . date("d-m-Y", strtotime($tgl1)) . " s/d " . date("d-m-Y", strtotime($tgl2)) . "\n") ?>,
                filename: 'Referensi_MJKN_<?= htmlspecialchars($tgl1) ?>_sd_<?= htmlspecialchars($tgl2) ?>',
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
            info: '_START_-_END_ dari _TOTAL_',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data Referensi Mobile JKN',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });

    $('#filterStatusMjkn').on('change', function() {
        var val = $(this).val();
        mjknTable.column(12).search(val ? '^' + val + '$' : '', true, false).draw();
    });

    $('#toggleMjknWidth').on('click', function() {
        var $col = $('#mjknCardCol');
        if ($col.hasClass('col-md-6')) {
            $col.removeClass('col-md-6').addClass('col-12');
            $(this).text('Perkecil');
        } else {
            $col.removeClass('col-12').addClass('col-md-6');
            $(this).text('Perlebar');
        }
        mjknTable.columns.adjust().draw(false);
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
                kd_dokter: <?= json_encode($kd_dokter) ?>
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
