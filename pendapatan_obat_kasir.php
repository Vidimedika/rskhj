<?php
require_once __DIR__ . '/auth.php';

try {
    $pdo = rme_database();
} catch (PDOException $e) {
    die("Koneksi Gagal: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

$hospital = rme_hospital_info();
$nama_instansi = $hospital['nama_instansi'] ?? 'RS. KARTIKA HUSADA JATIASIH';

function isValidDateYmd($dateStr) {
    if (!is_string($dateStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $dateStr);
    return $dt && $dt->format('Y-m-d') === $dateStr;
}

function fmtTglIndoUpper($dateStr) {
    if (empty($dateStr) || $dateStr === '0000-00-00') return '-';
    $bln = [
        1 => 'JANUARI', 2 => 'FEBRUARI', 3 => 'MARET', 4 => 'APRIL',
        5 => 'MEI', 6 => 'JUNI', 7 => 'JULI', 8 => 'AGUSTUS',
        9 => 'SEPTEMBER', 10 => 'OKTOBER', 11 => 'NOVEMBER', 12 => 'DESEMBER'
    ];
    $ts = strtotime($dateStr);
    if (!$ts) return htmlspecialchars($dateStr, ENT_QUOTES, 'UTF-8');
    return date('d', $ts) . ' ' . $bln[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function fmtRp($val) {
    $v = (float)$val;
    if (abs($v) < 0.5) return '-';
    return number_format(round($v), 0, ',', '.');
}

function getShiftFromJam($jamStr) {
    $jam = trim((string)$jamStr);
    if ($jam === '' || strlen($jam) < 5) return 1;
    // Shift 1: 07:00:00 - 14:00:00
    // Shift 2: 14:00:01 - 21:00:00
    // Shift 3: 21:00:01 - 06:59:59
    if ($jam >= '07:00:00' && $jam <= '14:00:00') {
        return 1;
    }
    if ($jam > '14:00:00' && $jam <= '21:00:00') {
        return 2;
    }
    return 3;
}

function formatPoliSingkat($nmPoli, $statusLanjut, $nmBangsal = '') {
    if (strtoupper($statusLanjut) === 'RANAP') {
        return [
            'label' => 'RANAP',
            'detail' => $nmBangsal !== '' ? $nmBangsal : 'Rawat Inap',
        ];
    }
    $upper = strtoupper(trim((string)$nmPoli));
    if (strpos($upper, 'APS') !== false) {
        return ['label' => 'APOTIK APS', 'detail' => $nmPoli];
    }
    if ($upper === 'IGD' || strpos($upper, 'IGD') !== false) {
        return ['label' => 'IGD', 'detail' => $nmPoli];
    }
    if ($upper === 'POLIKLINIK UMUM' || $upper === 'POLI UMUM') {
        return ['label' => 'POLI UMUM', 'detail' => $nmPoli];
    }
    if ($upper === '' || $upper === '-') {
        return ['label' => 'APOTIK APS', 'detail' => 'Farmasi / APS'];
    }
    return ['label' => 'RAJAL', 'detail' => $nmPoli];
}

// =========================================================================
// 1. FILTER INPUT (Default = Hari Ini)
// =========================================================================
$today   = date('Y-m-d');
$tgl1    = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : $today;
$tgl2    = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : $today;
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}

$layanan = trim($_GET['layanan'] ?? 'Ralan');
if (!in_array($layanan, ['Ralan', 'Ranap', 'semua'], true)) {
    $layanan = 'Ralan';
}

$shiftFilter = trim($_GET['shift'] ?? 'semua');
if (!in_array($shiftFilter, ['semua', '1', '2', '3'], true)) {
    $shiftFilter = 'semua';
}

$persen = isset($_GET['persen']) && is_numeric($_GET['persen']) ? (float)$_GET['persen'] : 70.0;
if ($persen <= 0 || $persen > 100) {
    $persen = 70.0;
}
$persenLabel = (fmod($persen, 1.0) === 0.0) ? (string)(int)$persen : rtrim(rtrim(number_format($persen, 2, '.', ''), '0'), '.');

$keyword = trim($_GET['keyword'] ?? '');
$action  = trim($_GET['action'] ?? '');

$bpjsCodesSql      = "'143','208','380','489','494','495','496','BPJ'";
$umumInternalCodes = ['442', '155', '023', '026', '029', '030', '031', '373'];
$rskhInternalCodes = ['023', '026', '029', '030', '031', '373'];

// =========================================================================
// 2. AMBIL DATA NOTA KASIR (RALAN &/ATAU RANAP)
// =========================================================================
$tStart = microtime(true);
$rawVisits = [];

if ($layanan === 'Ralan' || $layanan === 'semua') {
    $sqlRalan = "SELECT nj.no_rawat, nj.no_nota, nj.tanggal AS tgl_nota, nj.jam AS jam_nota,
                        r.no_rkm_medis, r.tgl_registrasi, r.kd_pj, 'Ralan' AS status_lanjut,
                        p.nm_pasien, pl.nm_poli, pj.png_jawab, '' AS nm_bangsal
                 FROM nota_jalan nj
                 INNER JOIN reg_periksa r ON r.no_rawat = nj.no_rawat
                 INNER JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                 LEFT JOIN poliklinik pl ON pl.kd_poli = r.kd_poli
                 LEFT JOIN penjab pj ON pj.kd_pj = r.kd_pj
                 WHERE nj.tanggal BETWEEN :tgl1 AND :tgl2
                   AND r.kd_pj NOT IN ($bpjsCodesSql)";
    $st = $pdo->prepare($sqlRalan);
    $st->execute(['tgl1' => $tgl1, 'tgl2' => $tgl2]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rawVisits[$row['no_rawat']] = $row;
    }
}

if ($layanan === 'Ranap' || $layanan === 'semua') {
    $sqlRanap = "SELECT ni.no_rawat, ni.no_nota, ni.tanggal AS tgl_nota, ni.jam AS jam_nota,
                        r.no_rkm_medis, r.tgl_registrasi, r.kd_pj, 'Ranap' AS status_lanjut,
                        p.nm_pasien, pl.nm_poli, pj.png_jawab,
                        COALESCE(
                            (SELECT b.nm_bangsal
                             FROM kamar_inap ki
                             INNER JOIN kamar k ON k.kd_kamar = ki.kd_kamar
                             INNER JOIN bangsal b ON b.kd_bangsal = k.kd_bangsal
                             WHERE ki.no_rawat = ni.no_rawat
                             ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC
                             LIMIT 1),
                            'Rawat Inap'
                        ) AS nm_bangsal
                 FROM nota_inap ni
                 INNER JOIN reg_periksa r ON r.no_rawat = ni.no_rawat
                 INNER JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                 LEFT JOIN poliklinik pl ON pl.kd_poli = r.kd_poli
                 LEFT JOIN penjab pj ON pj.kd_pj = r.kd_pj
                 WHERE ni.tanggal BETWEEN :tgl1 AND :tgl2
                   AND r.kd_pj NOT IN ($bpjsCodesSql)";
    $st = $pdo->prepare($sqlRanap);
    $st->execute(['tgl1' => $tgl1, 'tgl2' => $tgl2]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rawVisits[$row['no_rawat']] = $row;
    }
}

// =========================================================================
// 3. BATCH LOOKUP BILLING OBAT, METODE BAYAR, & PIUTANG (ANTI N+1)
// =========================================================================
$billingMap = [];
$bayarMap   = [];
$piutangMap = [];

if (!empty($rawVisits)) {
    $noRawatList = array_keys($rawVisits);
    foreach (array_chunk($noRawatList, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));

        // Billing totals per no_rawat
        $stBill = $pdo->prepare("SELECT no_rawat,
                                        SUM(CASE WHEN status = 'Obat' THEN totalbiaya ELSE 0 END) AS bill_obat,
                                        SUM(CASE WHEN status = 'Retur Obat' THEN totalbiaya ELSE 0 END) AS bill_retur,
                                        SUM(CASE WHEN status = 'Potongan' THEN totalbiaya ELSE 0 END) AS bill_potongan,
                                        SUM(CASE WHEN status NOT IN ('Obat','Retur Obat','Potongan','TtlObat','Tagihan','','-') THEN totalbiaya ELSE 0 END) AS bill_non_obat
                                 FROM billing
                                 WHERE no_rawat IN ($ph)
                                 GROUP BY no_rawat");
        $stBill->execute($chunk);
        foreach ($stBill->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $billingMap[$b['no_rawat']] = $b;
        }

        // Metode bayar Ralan
        $stDnj = $pdo->prepare("SELECT no_rawat, nama_bayar, besar_bayar
                                FROM detail_nota_jalan
                                WHERE no_rawat IN ($ph)
                                ORDER BY besar_bayar DESC");
        $stDnj->execute($chunk);
        foreach ($stDnj->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $bayarMap[$d['no_rawat']][] = $d;
        }

        // Metode bayar Ranap
        $stDni = $pdo->prepare("SELECT no_rawat, nama_bayar, besar_bayar
                                FROM detail_nota_inap
                                WHERE no_rawat IN ($ph)
                                ORDER BY besar_bayar DESC");
        $stDni->execute($chunk);
        foreach ($stDni->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $bayarMap[$d['no_rawat']][] = $d;
        }

        // Piutang Pasien (Asuransi / Perusahaan)
        $stPiu = $pdo->prepare("SELECT no_rawat, totalpiutang, tgl_piutang
                                FROM piutang_pasien
                                WHERE no_rawat IN ($ph)");
        $stPiu->execute($chunk);
        foreach ($stPiu->fetchAll(PDO::FETCH_ASSOC) as $pi) {
            $piutangMap[$pi['no_rawat']] = $pi;
        }
    }
}

// =========================================================================
// 4. KLASIFIKASI KE TABEL: UMUM TUNAI, UMUM BANK BNI, BANK LAIN, ASURANSI
// =========================================================================
$sections = [
    'umum_tunai' => [
        'title' => 'PASIEN UMUM / TUNAI',
        'subtitle' => 'Pembayaran Tunai / Kas Kasir',
        'badge_color' => '#0f6e3a',
        'rows' => [],
        'total_tagihan' => 0.0,
        'total_pendapatan' => 0.0,
        'always_show' => true,
    ],
    'umum_bni' => [
        'title' => 'PASIEN UMUM / BANK BNI',
        'subtitle' => 'Pembayaran Non-Tunai Bank BNI',
        'badge_color' => '#d96b0c',
        'rows' => [],
        'total_tagihan' => 0.0,
        'total_pendapatan' => 0.0,
        'always_show' => true,
    ],
    'umum_lain' => [
        'title' => 'PASIEN UMUM / BANK LAINNYA & QRIS',
        'subtitle' => 'Bank Mandiri, BSI, BCA, QRIS',
        'badge_color' => '#0d6efd',
        'rows' => [],
        'total_tagihan' => 0.0,
        'total_pendapatan' => 0.0,
        'always_show' => false,
    ],
    'asuransi' => [
        'title' => 'PASIEN ASURANSI',
        'subtitle' => 'Jaminan Asuransi / Perusahaan (Non-BPJS)',
        'badge_color' => '#6f42c1',
        'rows' => [],
        'total_tagihan' => 0.0,
        'total_pendapatan' => 0.0,
        'always_show' => true,
    ],
];

foreach ($rawVisits as $nr => $v) {
    $b = $billingMap[$nr] ?? null;
    if (!$b) continue;

    $billObat     = (float)$b['bill_obat'];
    $billRetur    = (float)$b['bill_retur'];
    $billPotongan = (float)$b['bill_potongan'];
    $billNonObat  = (float)$b['bill_non_obat'];

    // Tagihan Obat Netto (untuk transaksi obat-only/APS dengan potongan diskon, kurangi potongan)
    $tagihanObat = $billObat + $billRetur;
    if ($billNonObat <= 0 && $billPotongan < 0) {
        $tagihanObat += $billPotongan;
    }
    $tagihanObat = round($tagihanObat);
    if ($tagihanObat <= 0) continue;

    $shift = getShiftFromJam($v['jam_nota']);
    if ($shiftFilter !== 'semua' && (string)$shift !== $shiftFilter) {
        continue;
    }

    $kdPj         = (string)$v['kd_pj'];
    $payments     = $bayarMap[$nr] ?? [];
    $primaryBayar = !empty($payments) ? strtoupper(trim((string)$payments[0]['nama_bayar'])) : '';
    $allBayarStr  = !empty($payments) ? implode(', ', array_unique(array_column($payments, 'nama_bayar'))) : '';
    $hasPiutang   = isset($piutangMap[$nr]);

    $isUmumOrInternal = in_array($kdPj, $umumInternalCodes, true);
    $isRskhInternal   = in_array($kdPj, $rskhInternalCodes, true);

    // Tentukan kelompok section
    $secKey = null;
    if ($primaryBayar !== '') {
        if (strpos($primaryBayar, 'ASURANSI') !== false && !$isUmumOrInternal) {
            $secKey = 'asuransi';
        } elseif (strpos($primaryBayar, 'CASH') !== false || strpos($primaryBayar, 'KAS KASIR') !== false || strpos($primaryBayar, 'TUNAI') !== false) {
            $secKey = 'umum_tunai';
        } elseif (strpos($primaryBayar, 'BNI') !== false) {
            $secKey = 'umum_bni';
        } else {
            $secKey = 'umum_lain';
        }
    } elseif (!$isUmumOrInternal) {
        // Pasien Asuransi (tanpa bayar tunai/bank langsung -> masuk piutang asuransi)
        $secKey = 'asuransi';
    } elseif ($isRskhInternal && $hasPiutang) {
        // Piutang internal karyawan/RSKH APS yang tidak dibayar tunai: kecualikan dari pendapatan umum & asuransi
        continue;
    } else {
        // Fallback jika pasien umum tanpa record detail_nota_jalan (jarang terjadi)
        continue;
    }

    $poliInfo = formatPoliSingkat($v['nm_poli'], $v['status_lanjut'], $v['nm_bangsal']);

    // Filter pencarian keyword
    if ($keyword !== '') {
        $haystack = strtolower(
            $v['nm_pasien'] . ' ' . $v['no_rawat'] . ' ' . $v['no_rkm_medis'] . ' ' .
            $v['nm_poli'] . ' ' . $poliInfo['label'] . ' ' . $v['png_jawab'] . ' ' . $allBayarStr
        );
        if (strpos($haystack, strtolower($keyword)) === false) {
            continue;
        }
    }

    $pendapatan70 = round($tagihanObat * ($persen / 100.0));

    $sections[$secKey]['rows'][] = [
        'shift'         => $shift,
        'no_rawat'      => $nr,
        'no_nota'       => $v['no_nota'],
        'tgl_nota'      => $v['tgl_nota'],
        'jam_nota'      => $v['jam_nota'],
        'no_rkm_medis'  => $v['no_rkm_medis'],
        'nm_pasien'     => trim((string)$v['nm_pasien']),
        'poli_label'    => $poliInfo['label'],
        'poli_detail'   => $poliInfo['detail'],
        'status_lanjut' => $v['status_lanjut'],
        'png_jawab'     => $v['png_jawab'],
        'nama_bayar'    => $allBayarStr !== '' ? $allBayarStr : 'Piutang Asuransi',
        'tagihan_obat'  => $tagihanObat,
        'pendapatan'    => $pendapatan70,
        'potongan'      => $billNonObat <= 0 && $billPotongan < 0 ? $billPotongan : 0.0,
    ];
    $sections[$secKey]['total_tagihan']    += $tagihanObat;
    $sections[$secKey]['total_pendapatan'] += $pendapatan70;
}

// Urutkan setiap section berdasarkan Shift ASC, Tanggal Nota ASC, Jam Nota ASC
foreach ($sections as $k => &$sec) {
    usort($sec['rows'], static function ($a, $b) {
        if ($a['shift'] !== $b['shift']) return $a['shift'] <=> $b['shift'];
        $dtA = $a['tgl_nota'] . ' ' . $a['jam_nota'];
        $dtB = $b['tgl_nota'] . ' ' . $b['jam_nota'];
        return strcmp($dtA, $dtB);
    });
}
unset($sec);

$grandTotalTagihan    = 0.0;
$grandTotalPendapatan = 0.0;
$grandTotalPasien     = 0;
foreach ($sections as $sec) {
    $grandTotalTagihan    += $sec['total_tagihan'];
    $grandTotalPendapatan += $sec['total_pendapatan'];
    $grandTotalPasien     += count($sec['rows']);
}

$periodeHeading = ($tgl1 === $tgl2)
    ? 'TANGGAL ' . fmtTglIndoUpper($tgl1)
    : 'PERIODE ' . fmtTglIndoUpper($tgl1) . ' S/D ' . fmtTglIndoUpper($tgl2);

$queryMs = round((microtime(true) - $tStart) * 1000, 1);

// =========================================================================
// 5. EXPORT EXCEL (FORMAT IDENTIK DENGAN CONTOH REKAPAN EXCEL)
// =========================================================================
if ($action === 'export') {
    $fname = 'Rekapan_Pendapatan_Obat_Umum_Asuransi_' . $tgl1 . ($tgl1 !== $tgl2 ? '_sd_' . $tgl2 : '') . '.xls';
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$fname\"");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
    ?>
    <html>
    <head>
        <meta charset="utf-8">
        <style>
            body { font-family: Calibri, Arial, sans-serif; font-size: 11pt; color: #000; }
            .title { font-weight: bold; font-size: 12pt; }
            .subtitle { font-weight: bold; font-size: 11pt; }
            .sec-title { font-weight: bold; font-size: 11pt; padding-top: 12px; }
            table.rekap { border-collapse: collapse; width: 100%; margin-bottom: 14px; }
            table.rekap th {
                border: 1.5pt solid #000;
                font-weight: bold;
                text-align: center;
                vertical-align: middle;
                padding: 6px 8px;
                background-color: #f3f6f4;
            }
            table.rekap td {
                border: 0.75pt solid #000;
                padding: 4px 8px;
                vertical-align: middle;
            }
            table.rekap tr.total-row td {
                border-top: 1.5pt solid #000;
                border-bottom: none;
                border-left: none;
                border-right: none;
                font-weight: bold;
                padding: 6px 8px;
            }
            .num { text-align: right; mso-number-format:"\"Rp \"#,##0;\"Rp \"-#,##0;\"Rp \"-\"\""; }
            .center { text-align: center; }
        </style>
    </head>
    <body>
        <table>
            <tr><td colspan="5" class="title"><?= htmlspecialchars(strtoupper($nama_instansi), ENT_QUOTES, 'UTF-8') ?></td></tr>
            <tr><td colspan="5" class="title">REKAPAN PENDAPATAN OBAT</td></tr>
            <tr><td colspan="5" class="subtitle">PASIEN UMUM DAN ASURANSI<?= $layanan !== 'Ralan' ? ' (' . strtoupper($layanan) . ')' : '' ?></td></tr>
            <tr><td colspan="5">&nbsp;</td></tr>
            <tr><td colspan="5"><?= htmlspecialchars($periodeHeading, ENT_QUOTES, 'UTF-8') ?></td></tr>
        </table>
        <br>
        <?php foreach ($sections as $secKey => $sec): ?>
            <?php if (!$sec['always_show'] && empty($sec['rows'])) continue; ?>
            <table>
                <tr><td colspan="5" class="sec-title"><?= htmlspecialchars($sec['title'], ENT_QUOTES, 'UTF-8') ?></td></tr>
            </table>
            <table class="rekap">
                <thead>
                    <tr>
                        <th style="width:70px;">SHIFT</th>
                        <th style="width:260px;">NAMA PASIEN</th>
                        <th style="width:140px;">POLIKLINIK</th>
                        <th style="width:150px;">TOTAL TAGIHAN</th>
                        <th style="width:170px;"><?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>% DARI TOTAL TAGIHAN</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sec['rows'])): ?>
                        <tr>
                            <td class="center">-</td>
                            <td>Tidak ada transaksi</td>
                            <td>-</td>
                            <td class="num">0</td>
                            <td class="num">0</td>
                        </tr>
                    <?php else: ?>
                        <?php $prevShift = null; ?>
                        <?php foreach ($sec['rows'] as $r): ?>
                            <?php
                            $showShift = ($prevShift !== $r['shift']) ? (string)$r['shift'] : '';
                            $prevShift = $r['shift'];
                            ?>
                            <tr>
                                <td class="center"><?= $showShift ?></td>
                                <td><?= htmlspecialchars($r['nm_pasien'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($r['poli_label'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="num"><?= (int)round($r['tagihan_obat']) ?></td>
                                <td class="num"><?= (int)round($r['pendapatan']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <tr class="total-row">
                        <td colspan="3" class="center">TOTAL PENDAPATAN</td>
                        <td class="num"><?= (int)round($sec['total_tagihan']) ?></td>
                        <td class="num"><?= (int)round($sec['total_pendapatan']) ?></td>
                    </tr>
                </tbody>
            </table>
            <br>
        <?php endforeach; ?>
        <table class="rekap">
            <tr class="total-row">
                <td colspan="3" class="center" style="border:1.5pt solid #000;background:#e9f5ee;">GRAND TOTAL PENDAPATAN OBAT (UMUM &amp; ASURANSI)</td>
                <td class="num" style="border:1.5pt solid #000;background:#e9f5ee;"><?= (int)round($grandTotalTagihan) ?></td>
                <td class="num" style="border:1.5pt solid #000;background:#e9f5ee;"><?= (int)round($grandTotalPendapatan) ?></td>
            </tr>
        </table>
    </body>
    </html>
    <?php
    exit;
}

$exportUrl = 'pendapatan_obat_kasir.php?' . http_build_query([
    'tgl1'    => $tgl1,
    'tgl2'    => $tgl2,
    'layanan' => $layanan,
    'shift'   => $shiftFilter,
    'persen'  => $persenLabel,
    'keyword' => $keyword,
    'action'  => 'export',
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekapan Pendapatan Obat Pasien Umum &amp; Asuransi - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --rskh-green: #0f6e3a;
            --rskh-green-dark: #0a522a;
            --rskh-green-soft: #eaf5ef;
            --rskh-orange: #f58220;
            --rskh-orange-dark: #d96b0c;
            --rskh-orange-soft: #fff4ea;
            --border: #d9e4dd;
            --text: #1c2b22;
            --muted: #5c7065;
            --bg: #f3f7f4;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 18px 20px 36px;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: var(--bg);
            color: var(--text);
            font-size: 13px;
        }
        .container {
            max-width: 1260px;
            margin: 0 auto;
        }
        /* Header Banner */
        .header-card {
            background: linear-gradient(135deg, var(--rskh-green) 0%, #148547 72%, var(--rskh-orange) 140%);
            color: #fff;
            border-radius: 14px;
            padding: 18px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            box-shadow: 0 8px 24px rgba(15, 110, 58, 0.16);
            border-bottom: 4px solid var(--rskh-orange);
            margin-bottom: 16px;
        }
        .header-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .header-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            background: rgba(255,255,255,0.16);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            color: #fff;
            flex-shrink: 0;
        }
        .header-title {
            margin: 0;
            font-size: 19px;
            font-weight: 800;
            letter-spacing: 0.2px;
        }
        .header-sub {
            margin: 3px 0 0;
            font-size: 12.5px;
            opacity: 0.92;
        }
        .header-meta {
            text-align: right;
            font-size: 11.5px;
            opacity: 0.92;
        }
        .header-meta .badge-period {
            display: inline-block;
            background: rgba(255,255,255,0.18);
            border: 1px solid rgba(255,255,255,0.3);
            padding: 4px 10px;
            border-radius: 999px;
            font-weight: 700;
            margin-bottom: 4px;
        }

        /* Filter Card */
        .filter-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 16px;
            box-shadow: 0 3px 12px rgba(15, 110, 58, 0.05);
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 10px 12px;
            align-items: end;
        }
        .form-group label {
            display: block;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--rskh-green-dark);
            margin-bottom: 4px;
        }
        .form-control {
            width: 100%;
            padding: 7px 10px;
            border: 1px solid #c9d8cf;
            border-radius: 8px;
            font-size: 12.5px;
            font-family: inherit;
            color: var(--text);
            background: #fff;
            transition: border-color .15s, box-shadow .15s;
        }
        .form-control:focus {
            outline: none;
            border-color: var(--rskh-green);
            box-shadow: 0 0 0 3px rgba(15, 110, 58, 0.12);
        }
        .filter-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px dashed var(--border);
            align-items: center;
            justify-content: space-between;
        }
        .btn-group {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 700;
            border: none;
            cursor: pointer;
            text-decoration: none;
            transition: all .15s;
        }
        .btn-primary { background: var(--rskh-green); color: #fff; }
        .btn-primary:hover { background: var(--rskh-green-dark); }
        .btn-orange { background: var(--rskh-orange); color: #fff; }
        .btn-orange:hover { background: var(--rskh-orange-dark); }
        .btn-excel { background: #1d6f42; color: #fff; }
        .btn-excel:hover { background: #155532; }
        .btn-outline { background: #fff; color: var(--rskh-green-dark); border: 1px solid #bfd2c6; }
        .btn-outline:hover { background: var(--rskh-green-soft); }
        .shift-hint {
            font-size: 11.5px;
            color: var(--muted);
        }

        /* KPI Grid */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }
        .kpi-card {
            background: #fff;
            border: 1px solid var(--border);
            border-left: 4px solid var(--rskh-green);
            border-radius: 11px;
            padding: 13px 15px;
            box-shadow: 0 3px 10px rgba(15, 110, 58, 0.05);
        }
        .kpi-card.orange { border-left-color: var(--rskh-orange); }
        .kpi-card.purple { border-left-color: #6f42c1; }
        .kpi-card.grand  {
            border-left-color: var(--rskh-orange);
            background: linear-gradient(135deg, #0f6e3a 0%, #147d43 100%);
            color: #fff;
            border-color: #0f6e3a;
        }
        .kpi-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--muted);
            margin-bottom: 4px;
        }
        .kpi-card.grand .kpi-label { color: rgba(255,255,255,0.85); }
        .kpi-value {
            font-size: 20px;
            font-weight: 800;
            color: var(--text);
            line-height: 1.2;
        }
        .kpi-card.grand .kpi-value { color: #fff; }
        .kpi-sub {
            margin-top: 4px;
            font-size: 11.5px;
            color: var(--muted);
        }
        .kpi-card.grand .kpi-sub { color: rgba(255,255,255,0.88); }

        /* Sheet Paper Container (Matches Reference Excel Sheet) */
        .sheet-paper {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 22px 24px 26px;
            box-shadow: 0 5px 18px rgba(15, 110, 58, 0.06);
        }
        .sheet-header {
            border-bottom: 2px solid var(--rskh-green);
            padding-bottom: 12px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 10px;
        }
        .sheet-header h2 {
            margin: 0;
            font-size: 16px;
            font-weight: 800;
            color: var(--rskh-green-dark);
            letter-spacing: 0.3px;
        }
        .sheet-header p {
            margin: 2px 0 0;
            font-size: 13px;
            font-weight: 700;
            color: var(--text);
        }
        .sheet-header .tgl-line {
            margin-top: 6px;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--rskh-orange-dark);
        }

        /* Section Table */
        .rekap-section {
            margin-bottom: 26px;
        }
        .rekap-section:last-child {
            margin-bottom: 0;
        }
        .rekap-sec-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 7px;
            flex-wrap: wrap;
            gap: 6px;
        }
        .rekap-sec-title {
            font-size: 13.5px;
            font-weight: 800;
            color: #111;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .sec-dot {
            width: 10px;
            height: 10px;
            border-radius: 3px;
            display: inline-block;
        }
        .rekap-sec-count {
            font-size: 11.5px;
            font-weight: 600;
            color: var(--muted);
            background: var(--bg);
            padding: 2px 9px;
            border-radius: 999px;
            border: 1px solid var(--border);
        }

        .table-wrap {
            overflow-x: auto;
        }
        table.rekap-tbl {
            width: 100%;
            border-collapse: collapse;
            border: 2px solid #233329;
            font-size: 12.5px;
        }
        table.rekap-tbl thead th {
            background: var(--rskh-green-soft);
            color: var(--rskh-green-dark);
            border: 1.5px solid #233329;
            padding: 9px 10px;
            text-align: center;
            font-weight: 800;
            font-size: 12px;
            letter-spacing: 0.2px;
        }
        table.rekap-tbl tbody td {
            border: 1px solid #8fa396;
            padding: 7px 10px;
            vertical-align: middle;
        }
        table.rekap-tbl tbody tr:hover {
            background: #f8fbf9;
        }
        table.rekap-tbl tbody td.col-shift {
            text-align: center;
            font-weight: 800;
            width: 68px;
            color: var(--rskh-green-dark);
        }
        table.rekap-tbl tbody td.col-pasien {
            font-weight: 600;
        }
        .sub-meta {
            display: block;
            font-size: 10.5px;
            font-weight: 400;
            color: var(--muted);
            margin-top: 1px;
        }
        table.rekap-tbl tbody td.col-poli {
            width: 175px;
            font-weight: 700;
        }
        table.rekap-tbl tbody td.col-rp {
            width: 165px;
            white-space: nowrap;
        }
        .rp-flex {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            font-variant-numeric: tabular-nums;
        }
        .rp-prefix {
            color: var(--muted);
            font-weight: 600;
        }
        .rp-num {
            font-weight: 700;
            color: var(--text);
        }
        table.rekap-tbl tfoot td {
            border-top: 2px solid #233329;
            border-left: 1px solid #8fa396;
            border-right: 1px solid #8fa396;
            border-bottom: 2px solid #233329;
            background: #fff9f2;
            padding: 9px 10px;
            font-weight: 800;
        }
        table.rekap-tbl tfoot td.tot-label {
            text-align: center;
            letter-spacing: 0.4px;
            color: #111;
        }
        table.rekap-tbl tfoot .rp-num {
            font-size: 13.5px;
            color: var(--rskh-green-dark);
        }
        table.rekap-tbl tfoot td.tot-70 .rp-num {
            color: #111;
        }
        .empty-row td {
            text-align: center;
            color: var(--muted);
            font-style: italic;
            padding: 14px !important;
        }

        .grand-bar {
            margin-top: 22px;
            background: linear-gradient(90deg, var(--rskh-green-soft) 0%, var(--rskh-orange-soft) 100%);
            border: 2px solid var(--rskh-green);
            border-radius: 10px;
            padding: 13px 16px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .grand-bar-title {
            font-size: 13.5px;
            font-weight: 800;
            color: var(--rskh-green-dark);
        }
        .grand-bar-vals {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            align-items: center;
        }
        .grand-pill {
            text-align: right;
        }
        .grand-pill small {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: var(--muted);
        }
        .grand-pill strong {
            font-size: 16px;
            font-weight: 800;
            color: var(--rskh-green-dark);
        }
        .grand-pill.highlight strong {
            color: var(--rskh-orange-dark);
            font-size: 18px;
        }

        /* Print Layout */
        @media print {
            @page { size: A4 portrait; margin: 12mm; }
            body { background: #fff; padding: 0; font-size: 10.5pt; }
            .rme-back-dashboard, .header-card, .filter-card, .kpi-grid, .no-print, .sub-meta, .rekap-sec-count, .sec-dot {
                display: none !important;
            }
            .container { max-width: 100%; }
            .sheet-paper {
                border: none;
                box-shadow: none;
                padding: 0;
            }
            .sheet-header {
                border-bottom: 1.5pt solid #000;
                margin-bottom: 14px;
            }
            .sheet-header h2, .sheet-header p, .sheet-header .tgl-line {
                color: #000 !important;
            }
            table.rekap-tbl thead th {
                background: #f0f0f0 !important;
                color: #000 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            table.rekap-tbl tfoot td {
                background: #f7f7f7 !important;
                color: #000 !important;
            }
            .grand-bar {
                background: #f5f5f5 !important;
                border: 1.5pt solid #000;
            }
            .grand-bar-title, .grand-pill strong { color: #000 !important; }
            .rekap-section { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
<div class="container">
    <?= rme_back_to_dashboard_bar() ?>

    <!-- Header Banner -->
    <div class="header-card">
        <div class="header-left">
            <div class="header-icon"><i class="bi bi-cash-stack"></i></div>
            <div>
                <h1 class="header-title">Rekapan Pendapatan Obat — Pasien Umum &amp; Asuransi</h1>
                <p class="header-sub"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Kasir (Basis Tanggal Nota Kasir)</p>
            </div>
        </div>
        <div class="header-meta">
            <div class="badge-period"><i class="bi bi-calendar3"></i> <?= htmlspecialchars($periodeHeading, ENT_QUOTES, 'UTF-8') ?></div>
            <div><?= number_format($grandTotalPasien, 0, ',', '.') ?> transaksi &bull; <?= $queryMs ?> ms</div>
        </div>
    </div>

    <!-- Filter Form -->
    <form class="filter-card" method="get" action="pendapatan_obat_kasir.php">
        <div class="filter-grid">
            <div class="form-group">
                <label for="tgl1"><i class="bi bi-calendar-event"></i> Dari Tanggal Nota</label>
                <input type="date" id="tgl1" name="tgl1" class="form-control" value="<?= htmlspecialchars($tgl1, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label for="tgl2"><i class="bi bi-calendar-check"></i> Sampai Tanggal Nota</label>
                <input type="date" id="tgl2" name="tgl2" class="form-control" value="<?= htmlspecialchars($tgl2, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label for="layanan"><i class="bi bi-hospital"></i> Jenis Layanan</label>
                <select id="layanan" name="layanan" class="form-control">
                    <option value="Ralan" <?= $layanan === 'Ralan' ? 'selected' : '' ?>>Rawat Jalan / IGD / APS</option>
                    <option value="Ranap" <?= $layanan === 'Ranap' ? 'selected' : '' ?>>Rawat Inap (Ranap)</option>
                    <option value="semua" <?= $layanan === 'semua' ? 'selected' : '' ?>>Semua (Ralan + Ranap)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="shift"><i class="bi bi-clock-history"></i> Shift Kasir</label>
                <select id="shift" name="shift" class="form-control">
                    <option value="semua" <?= $shiftFilter === 'semua' ? 'selected' : '' ?>>Semua Shift (1, 2, 3)</option>
                    <option value="1" <?= $shiftFilter === '1' ? 'selected' : '' ?>>Shift 1 (07:00 - 14:00)</option>
                    <option value="2" <?= $shiftFilter === '2' ? 'selected' : '' ?>>Shift 2 (14:01 - 21:00)</option>
                    <option value="3" <?= $shiftFilter === '3' ? 'selected' : '' ?>>Shift 3 (21:01 - 06:59)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="persen"><i class="bi bi-percent"></i> Persentase (%)</label>
                <input type="number" id="persen" name="persen" class="form-control" min="1" max="100" step="0.5" value="<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label for="keyword"><i class="bi bi-search"></i> Cari Pasien / Poli</label>
                <input type="text" id="keyword" name="keyword" class="form-control" placeholder="Nama pasien / poli / asuransi..." value="<?= htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8') ?>">
            </div>
        </div>
        <div class="filter-actions">
            <div class="btn-group">
                <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Tampilkan</button>
                <a href="pendapatan_obat_kasir.php" class="btn btn-outline"><i class="bi bi-arrow-counterclockwise"></i> Hari Ini</a>
                <button type="button" class="btn btn-orange" onclick="window.print()"><i class="bi bi-printer-fill"></i> Cetak</button>
                <a href="<?= htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-excel"><i class="bi bi-file-earmark-excel-fill"></i> Export Excel</a>
            </div>
            <div class="shift-hint">
                <i class="bi bi-info-circle"></i> Shift 1: 07.00–14.00 &bull; Shift 2: 14.01–21.00 &bull; Shift 3: 21.01–06.59 (Non-BPJS)
            </div>
        </div>
    </form>

    <!-- Summary KPI Cards -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-label">Umum / Tunai (<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>%)</div>
            <div class="kpi-value">Rp <?= fmtRp($sections['umum_tunai']['total_pendapatan']) ?></div>
            <div class="kpi-sub"><?= count($sections['umum_tunai']['rows']) ?> pasien &bull; Tagihan: Rp <?= fmtRp($sections['umum_tunai']['total_tagihan']) ?></div>
        </div>
        <div class="kpi-card orange">
            <div class="kpi-label">Umum / Bank BNI<?= !empty($sections['umum_lain']['rows']) ? ' &amp; Bank Lain' : '' ?> (<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>%)</div>
            <div class="kpi-value">Rp <?= fmtRp($sections['umum_bni']['total_pendapatan'] + $sections['umum_lain']['total_pendapatan']) ?></div>
            <div class="kpi-sub"><?= count($sections['umum_bni']['rows']) + count($sections['umum_lain']['rows']) ?> pasien &bull; Tagihan: Rp <?= fmtRp($sections['umum_bni']['total_tagihan'] + $sections['umum_lain']['total_tagihan']) ?></div>
        </div>
        <div class="kpi-card purple">
            <div class="kpi-label">Pasien Asuransi (<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>%)</div>
            <div class="kpi-value">Rp <?= fmtRp($sections['asuransi']['total_pendapatan']) ?></div>
            <div class="kpi-sub"><?= count($sections['asuransi']['rows']) ?> pasien &bull; Tagihan: Rp <?= fmtRp($sections['asuransi']['total_tagihan']) ?></div>
        </div>
        <div class="kpi-card grand">
            <div class="kpi-label">Total Pendapatan (<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>%)</div>
            <div class="kpi-value">Rp <?= fmtRp($grandTotalPendapatan) ?></div>
            <div class="kpi-sub"><?= $grandTotalPasien ?> pasien &bull; Total Tagihan: Rp <?= fmtRp($grandTotalTagihan) ?></div>
        </div>
    </div>

    <!-- Main Sheet View (Matches Excel Reference) -->
    <div class="sheet-paper">
        <div class="sheet-header">
            <div>
                <h2>REKAPAN PENDAPATAN OBAT</h2>
                <p>PASIEN UMUM DAN ASURANSI<?= $layanan !== 'Ralan' ? ' (' . strtoupper($layanan) . ')' : '' ?></p>
                <div class="tgl-line"><?= htmlspecialchars($periodeHeading, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div style="text-align:right;font-size:12px;color:var(--muted);">
                <strong><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></strong><br>
                <span>Perhitungan: <?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>% dari Total Tagihan Obat</span>
            </div>
        </div>

        <?php foreach ($sections as $secKey => $sec): ?>
            <?php if (!$sec['always_show'] && empty($sec['rows'])) continue; ?>
            <div class="rekap-section">
                <div class="rekap-sec-head">
                    <div class="rekap-sec-title">
                        <span class="sec-dot" style="background:<?= $sec['badge_color'] ?>;"></span>
                        <?= htmlspecialchars($sec['title'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <span class="rekap-sec-count"><?= count($sec['rows']) ?> pasien</span>
                </div>
                <div class="table-wrap">
                    <table class="rekap-tbl">
                        <thead>
                            <tr>
                                <th style="width:68px;">SHIFT</th>
                                <th>NAMA PASIEN</th>
                                <th style="width:175px;">POLIKLINIK</th>
                                <th style="width:165px;">TOTAL TAGIHAN</th>
                                <th style="width:185px;"><?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>% DARI TOTAL<br>TAGIHAN</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($sec['rows'])): ?>
                                <tr class="empty-row">
                                    <td colspan="5">Tidak ada data transaksi pada periode / filter yang dipilih.</td>
                                </tr>
                            <?php else: ?>
                                <?php $prevShift = null; ?>
                                <?php foreach ($sec['rows'] as $r): ?>
                                    <?php
                                    $showShift = ($prevShift !== $r['shift']) ? (string)$r['shift'] : '';
                                    $prevShift = $r['shift'];
                                    ?>
                                    <tr>
                                        <td class="col-shift"><?= $showShift ?></td>
                                        <td class="col-pasien">
                                            <?= htmlspecialchars($r['nm_pasien'], ENT_QUOTES, 'UTF-8') ?>
                                            <span class="sub-meta">
                                                <?= htmlspecialchars($r['no_rawat'], ENT_QUOTES, 'UTF-8') ?>
                                                &bull; Nota <?= htmlspecialchars(substr($r['jam_nota'], 0, 5), ENT_QUOTES, 'UTF-8') ?>
                                                <?php if ($secKey === 'asuransi' || $secKey === 'umum_lain'): ?>
                                                    &bull; <?= htmlspecialchars($secKey === 'asuransi' ? $r['png_jawab'] : $r['nama_bayar'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php endif; ?>
                                                <?php if ($r['potongan'] < 0): ?>
                                                    &bull; <span style="color:#d96b0c;">Pot. Rp <?= fmtRp(abs($r['potongan'])) ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td class="col-poli">
                                            <?= htmlspecialchars($r['poli_label'], ENT_QUOTES, 'UTF-8') ?>
                                            <?php if (strtoupper($r['poli_detail']) !== strtoupper($r['poli_label'])): ?>
                                                <span class="sub-meta"><?= htmlspecialchars($r['poli_detail'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="col-rp">
                                            <div class="rp-flex">
                                                <span class="rp-prefix">Rp</span>
                                                <span class="rp-num"><?= fmtRp($r['tagihan_obat']) ?></span>
                                            </div>
                                        </td>
                                        <td class="col-rp">
                                            <div class="rp-flex">
                                                <span class="rp-prefix">Rp</span>
                                                <span class="rp-num"><?= fmtRp($r['pendapatan']) ?></span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3" class="tot-label">TOTAL PENDAPATAN</td>
                                <td class="col-rp">
                                    <div class="rp-flex">
                                        <span class="rp-prefix">Rp</span>
                                        <span class="rp-num"><?= fmtRp($sec['total_tagihan']) ?></span>
                                    </div>
                                </td>
                                <td class="col-rp tot-70">
                                    <div class="rp-flex">
                                        <span class="rp-prefix">Rp</span>
                                        <span class="rp-num"><?= fmtRp($sec['total_pendapatan']) ?></span>
                                    </div>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>

        <!-- Grand Total Bar -->
        <div class="grand-bar">
            <div class="grand-bar-title">
                <i class="bi bi-calculator-fill no-print"></i> GRAND TOTAL PENDAPATAN OBAT (UMUM &amp; ASURANSI)
            </div>
            <div class="grand-bar-vals">
                <div class="grand-pill">
                    <small>TOTAL TAGIHAN (100%)</small>
                    <strong>Rp <?= fmtRp($grandTotalTagihan) ?></strong>
                </div>
                <div class="grand-pill highlight">
                    <small>TOTAL PENDAPATAN (<?= htmlspecialchars($persenLabel, ENT_QUOTES, 'UTF-8') ?>%)</small>
                    <strong>Rp <?= fmtRp($grandTotalPendapatan) ?></strong>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
