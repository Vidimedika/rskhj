<?php
require_once __DIR__ . '/auth.php';

try {
    $pdo = rme_database();
} catch (PDOException $e) {
    die("Koneksi Gagal: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

$hospital = rme_hospital_info();

function isValidDateYmd($dateStr) {
    if (!is_string($dateStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $dateStr);
    return $dt && $dt->format('Y-m-d') === $dateStr;
}

function fmtTglIndo($dateStr) {
    if (empty($dateStr) || $dateStr === '0000-00-00') return '-';
    $bln = [1=>'Januari',2=>'Februari',3=>'Maret',4=>'April',5=>'Mei',6=>'Juni',7=>'Juli',8=>'Agustus',9=>'September',10=>'Oktober',11=>'November',12=>'Desember'];
    $ts = strtotime($dateStr);
    if (!$ts) return htmlspecialchars($dateStr);
    return date('d', $ts) . ' ' . $bln[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

// 1. TANGKAP FILTER
$jenis = trim($_GET['jenis'] ?? 'sakit');
if (!in_array($jenis, ['sakit', 'sehat', 'dirawat', 'skl'], true)) {
    $jenis = 'sakit';
}

$default_tgl1 = date('Y-m-d');
$all_dates    = (($_GET['all_dates'] ?? '') === '1');
$tgl1         = isValidDateYmd($_GET['tgl1'] ?? '') ? $_GET['tgl1'] : $default_tgl1;
$tgl2         = isValidDateYmd($_GET['tgl2'] ?? '') ? $_GET['tgl2'] : date('Y-m-d');
if ($tgl1 > $tgl2) {
    $tmp = $tgl1; $tgl1 = $tgl2; $tgl2 = $tmp;
}
$kd_dokter = trim($_GET['kd_dokter'] ?? 'semua');
$kd_pj     = trim($_GET['kd_pj'] ?? 'semua');
$keyword   = trim($_GET['keyword'] ?? '');
$action    = trim($_GET['action'] ?? '');
$print_id  = trim($_GET['id'] ?? '');

$bpjs_codes_sql = "'143','208','380','489','494','495','496','BPJ'";

// =========================================================================
// MODE CETAK SURAT RESMI (?action=print&jenis=...&id=...)
// =========================================================================
if ($action === 'print' && $print_id !== '') {
    $rec = null;
    if ($jenis === 'sakit') {
        $st = $pdo->prepare("SELECT ss.*, r.no_rkm_medis, r.tgl_registrasi, r.kd_dokter, r.umurdaftar, r.sttsumur,
                                    p.nm_pasien, p.jk, p.tgl_lahir, p.alamat, p.pekerjaan,
                                    d.nm_dokter, pl.nm_poli,
                                    COALESCE(
                                        (SELECT CONCAT(dp.kd_penyakit, ' ', pk.nm_penyakit)
                                         FROM diagnosa_pasien dp
                                         INNER JOIN penyakit pk ON dp.kd_penyakit = pk.kd_penyakit
                                         WHERE dp.no_rawat = ss.no_rawat
                                         ORDER BY dp.prioritas ASC
                                         LIMIT 1),
                                        (SELECT NULLIF(TRIM(pmi.diagnosis), '')
                                         FROM penilaian_medis_igd pmi
                                         WHERE pmi.no_rawat = ss.no_rawat
                                         LIMIT 1),
                                        (SELECT NULLIF(TRIM(pr.penilaian), '')
                                         FROM pemeriksaan_ralan pr
                                         WHERE pr.no_rawat = ss.no_rawat
                                           AND NULLIF(TRIM(pr.penilaian), '') IS NOT NULL
                                         ORDER BY pr.tgl_perawatan DESC, pr.jam_rawat DESC
                                         LIMIT 1),
                                        '-'
                                    ) AS diagnosa,
                                    (SELECT sf.sidikjari
                                     FROM sidikjari sf
                                     INNER JOIN pegawai pg ON sf.id = pg.id
                                     WHERE pg.nik = r.kd_dokter
                                     LIMIT 1) AS finger_id
                             FROM suratsakit ss
                             INNER JOIN reg_periksa r ON ss.no_rawat = r.no_rawat
                             INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
                             LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
                             LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
                             WHERE ss.no_surat = :id LIMIT 1");
        $st->execute(['id' => $print_id]);
        $rec = $st->fetch(PDO::FETCH_ASSOC);
    } elseif ($jenis === 'sehat') {
        $st = $pdo->prepare("SELECT sks.*, r.no_rkm_medis, r.tgl_registrasi, r.kd_dokter, r.umurdaftar, r.sttsumur,
                                    p.nm_pasien, p.jk, p.tgl_lahir, p.alamat, p.pekerjaan,
                                    d.nm_dokter, pl.nm_poli,
                                    (SELECT sf.sidikjari FROM sidikjari sf INNER JOIN pegawai pg ON sf.id = pg.id WHERE pg.nik = r.kd_dokter LIMIT 1) AS finger_id
                             FROM surat_keterangan_sehat sks
                             INNER JOIN reg_periksa r ON sks.no_rawat = r.no_rawat
                             INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
                             LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
                             LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
                             WHERE sks.no_surat = :id LIMIT 1");
        $st->execute(['id' => $print_id]);
        $rec = $st->fetch(PDO::FETCH_ASSOC);
    } elseif ($jenis === 'dirawat') {
        $st = $pdo->prepare("SELECT skr.*, r.no_rkm_medis, r.tgl_registrasi, r.umurdaftar, r.sttsumur,
                                    p.nm_pasien, p.jk, p.tgl_lahir, p.alamat, p.pekerjaan,
                                    COALESCE(
                                        (SELECT dr.kd_dokter FROM dpjp_ranap dr WHERE dr.no_rawat = skr.no_rawat LIMIT 1),
                                        r.kd_dokter
                                    ) AS kd_dokter,
                                    COALESCE(
                                        (SELECT GROUP_CONCAT(DISTINCT dk.nm_dokter SEPARATOR ' / ')
                                         FROM dpjp_ranap dr JOIN dokter dk ON dr.kd_dokter = dk.kd_dokter
                                         WHERE dr.no_rawat = skr.no_rawat),
                                        d.nm_dokter
                                    ) AS nm_dokter,
                                    (SELECT sf.sidikjari FROM sidikjari sf INNER JOIN pegawai pg ON sf.id = pg.id
                                     WHERE pg.nik = COALESCE((SELECT dr.kd_dokter FROM dpjp_ranap dr WHERE dr.no_rawat = skr.no_rawat LIMIT 1), r.kd_dokter)
                                     LIMIT 1) AS finger_id,
                                    (SELECT CONCAT(k.kd_kamar, ' - ', b.nm_bangsal)
                                     FROM kamar_inap ki JOIN kamar k ON ki.kd_kamar = k.kd_kamar JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                                     WHERE ki.no_rawat = skr.no_rawat ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC LIMIT 1) AS ruang
                             FROM surat_keterangan_rawat_inap skr
                             INNER JOIN reg_periksa r ON skr.no_rawat = r.no_rawat
                             INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
                             LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
                             WHERE skr.no_surat = :id LIMIT 1");
        $st->execute(['id' => $print_id]);
        $rec = $st->fetch(PDO::FETCH_ASSOC);
    } elseif ($jenis === 'skl') {
        $st = $pdo->prepare("SELECT pb.*, pb.penolong AS kd_dokter, p.nm_pasien, p.jk, p.tmp_lahir, p.tgl_lahir, p.nm_ibu, p.alamat,
                                    COALESCE(d.nm_dokter, pg.nama, pb.penolong) AS nm_penolong,
                                    (SELECT sf.sidikjari FROM sidikjari sf INNER JOIN pegawai pg2 ON sf.id = pg2.id WHERE pg2.nik = pb.penolong LIMIT 1) AS finger_id
                             FROM pasien_bayi pb
                             INNER JOIN pasien p ON pb.no_rkm_medis = p.no_rkm_medis
                             LEFT JOIN dokter d ON pb.penolong = d.kd_dokter
                             LEFT JOIN pegawai pg ON pb.penolong = pg.nik
                             WHERE pb.no_rkm_medis = :id OR pb.no_skl = :id2 LIMIT 1");
        $st->execute(['id' => $print_id, 'id2' => $print_id]);
        $rec = $st->fetch(PDO::FETCH_ASSOC);
    }

    if (!$rec) {
        die("Data surat tidak ditemukan.");
    }

    $setting_kop = [
        'alamat_instansi' => '',
        'kabupaten'       => '',
        'propinsi'        => '',
        'kontak'          => '',
        'email'           => '',
    ];
    try {
        $st_kop = $pdo->query("SELECT alamat_instansi, kabupaten, propinsi, kontak, email FROM setting LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (is_array($st_kop)) {
            $setting_kop = array_merge($setting_kop, $st_kop);
        }
    } catch (Throwable $e) {
    }

    $judul_cetak = [
        'sakit'   => 'SURAT KETERANGAN SAKIT',
        'sehat'   => 'SURAT KETERANGAN SEHAT',
        'dirawat' => 'SURAT KETERANGAN DIRAWAT',
        'skl'     => 'SURAT KETERANGAN LAHIR (SKL)',
    ][$jenis];
    $no_surat_cetak = $jenis === 'skl' ? ($rec['no_skl'] ?: '-') : ($rec['no_surat'] ?: '-');
    $jk_label = (($rec['jk'] ?? '') === 'L') ? 'Laki-laki' : ((($rec['jk'] ?? '') === 'P') ? 'Perempuan' : '-');
    $umur_str = trim(($rec['umurdaftar'] ?? '') . ' ' . ($rec['sttsumur'] ?? ''));
    $tgl_ttd  = date('Y-m-d');
    if ($jenis === 'sehat' && !empty($rec['tanggalsurat'])) $tgl_ttd = $rec['tanggalsurat'];
    elseif ($jenis === 'sakit' && !empty($rec['tgl_registrasi'])) $tgl_ttd = $rec['tgl_registrasi'];
    elseif (($jenis === 'sakit' || $jenis === 'dirawat') && !empty($rec['tanggalawal'])) $tgl_ttd = $rec['tanggalawal'];
    elseif ($jenis === 'skl' && !empty($rec['tgl_lahir'])) $tgl_ttd = $rec['tgl_lahir'];
    $dok_ttd  = $jenis === 'skl' ? ($rec['nm_penolong'] ?: '-') : ($rec['nm_dokter'] ?: '-');

    $kab_str       = !empty($setting_kop['kabupaten']) ? $setting_kop['kabupaten'] : 'Bekasi';
    $prov_str      = !empty($setting_kop['propinsi']) ? $setting_kop['propinsi'] : 'Jawa Barat';
    $tgl_awal_dmy  = (!empty($rec['tanggalawal']) && $rec['tanggalawal'] !== '0000-00-00') ? date('d-m-Y', strtotime($rec['tanggalawal'])) : '-';
    $tgl_akhir_dmy = (!empty($rec['tanggalakhir']) && $rec['tanggalakhir'] !== '0000-00-00') ? date('d-m-Y', strtotime($rec['tanggalakhir'])) : '-';
    $tgl_ttd_dmy   = (!empty($tgl_ttd) && $tgl_ttd !== '0000-00-00') ? date('d-m-Y', strtotime($tgl_ttd)) : date('d-m-Y');
    $finger_str    = !empty($rec['finger_id']) ? sha1($rec['finger_id']) : ($rec['kd_dokter'] ?: '-');
    $qr_payload    = "Dikeluarkan di " . $hospital['nama_instansi'] . ", Kabupaten/Kota " . $kab_str . "\n"
                   . "Ditandatangani secara elektronik oleh " . $dok_ttd . "\n"
                   . "ID " . $finger_str . "\n"
                   . $tgl_ttd_dmy;
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title><?= htmlspecialchars($judul_cetak) ?> - <?= htmlspecialchars($no_surat_cetak) ?></title>
        <style>
            @page { size: 148mm 210mm; margin: 0; }
            body {
                font-family: Tahoma, 'Segoe UI', Arial, sans-serif;
                background: #e9ecef;
                margin: 0;
                padding: 18px;
                color: #000;
            }
            .toolbar {
                width: 148mm;
                margin: 0 auto 12px;
                display: flex;
                justify-content: space-between;
                gap: 10px;
            }
            .btn {
                padding: 8px 15px;
                border-radius: 6px;
                border: none;
                font-weight: 700;
                font-size: 12px;
                cursor: pointer;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
            }
            .btn-print { background: #0f6e3a; color: #fff; }
            .btn-back  { background: #f58220; color: #fff; }
            .sheet {
                width: 148mm;
                min-height: 210mm;
                margin: 0 auto;
                background: #fff;
                padding: 10mm 11mm 12mm;
                border: 1.5px solid #111;
                box-shadow: 6px 6px 0 rgba(0, 0, 0, 0.22);
                box-sizing: border-box;
            }
            .kop {
                display: flex;
                align-items: center;
                gap: 8px;
                padding-bottom: 6px;
                border-bottom: 1.5px solid #000;
                margin-bottom: 8px;
            }
            .kop-logo {
                width: 64px;
                flex: 0 0 64px;
                text-align: center;
            }
            .kop-logo img {
                width: 58px;
                height: 58px;
                object-fit: contain;
                display: block;
                margin: 0 auto;
            }
            .kop-text {
                flex: 1;
                text-align: center;
                padding-right: 18px;
            }
            .kop-text .rs-name {
                font-size: 14.5px;
                font-weight: 700;
                letter-spacing: 0.2px;
                margin: 0 0 2px;
                color: #000;
            }
            .kop-text .rs-addr {
                font-size: 9px;
                line-height: 1.4;
                margin: 0;
                color: #111;
            }
            .kop-text .rs-telp {
                font-size: 10px;
                margin: 2px 0 0;
                color: #000;
            }
            .doc-title {
                text-align: center;
                margin: 8px 0 12px;
            }
            .doc-title h3 {
                margin: 0;
                font-size: 13.5px;
                font-weight: 700;
                text-decoration: underline;
                letter-spacing: 0.3px;
            }
            .doc-title .no-srt {
                margin-top: 2px;
                font-size: 11.5px;
            }
            .intro {
                font-size: 11.5px;
                margin: 0 0 8px;
                line-height: 1.45;
            }
            table.bio {
                width: 100%;
                border-collapse: collapse;
                margin: 0 0 12px;
            }
            table.bio td {
                padding: 3px 2px;
                vertical-align: top;
                font-size: 11.5px;
                line-height: 1.38;
            }
            table.bio td.lbl { width: 118px; }
            table.bio td.lbl-sks { width: 88px; }
            table.bio td.sep { width: 12px; text-align: center; }
            .ket-par {
                font-size: 11.5px;
                line-height: 1.5;
                margin: 0 0 24px;
                text-align: justify;
            }
            .ket-par-sks {
                margin-bottom: 34px;
            }
            .sign-grid {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                gap: 12px;
                font-size: 11px;
                line-height: 1.4;
            }
            .sign-single {
                display: flex;
                justify-content: flex-end;
                font-size: 11px;
                line-height: 1.4;
                margin-top: 12px;
            }
            .sign-left {
                width: 48%;
                text-align: center;
            }
            .sign-left .consent {
                margin: 0;
                min-height: 64px;
            }
            .sign-left .sign-space {
                height: 66px;
            }
            .sign-right {
                width: 48%;
                text-align: center;
            }
            .qr-box {
                width: 92px;
                height: 92px;
                margin: 8px auto 10px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            .qr-box img, .qr-box canvas {
                width: 92px !important;
                height: 92px !important;
                display: block;
            }
            .sign-name {
                font-size: 11px;
                margin-top: 2px;
            }
            @media print {
                html, body {
                    width: 148mm;
                    height: 210mm;
                    background: #fff;
                    margin: 0;
                    padding: 0;
                }
                .toolbar { display: none !important; }
                .sheet {
                    width: 148mm;
                    min-height: auto;
                    max-height: 210mm;
                    margin: 0;
                    padding: 9mm 10mm;
                    border: none;
                    box-shadow: none;
                    page-break-after: avoid;
                }
            }
        </style>
    </head>
    <body>
        <div class="toolbar">
            <a href="surat_kasir.php?jenis=<?= urlencode($jenis) ?>" class="btn btn-back">&larr; Kembali ke Daftar Surat</a>
            <button type="button" onclick="window.print()" class="btn btn-print">Cetak / Print Surat</button>
        </div>
        <div class="sheet">
            <div class="kop">
                <div class="kop-logo">
                    <?php if (!empty($hospital['logo_data_uri'])): ?>
                        <img src="<?= htmlspecialchars($hospital['logo_data_uri'], ENT_QUOTES, 'UTF-8') ?>" alt="Logo">
                    <?php endif; ?>
                </div>
                <div class="kop-text">
                    <div class="rs-name"><?= htmlspecialchars($hospital['nama_instansi'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php if (!empty($setting_kop['alamat_instansi'])): ?>
                        <p class="rs-addr"><?= htmlspecialchars($setting_kop['alamat_instansi'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <p class="rs-addr"><?= htmlspecialchars($kab_str . ',  ' . $prov_str, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php if (!empty($setting_kop['kontak'])): ?>
                        <p class="rs-telp"><?= htmlspecialchars($setting_kop['kontak'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="doc-title">
                <h3><?= htmlspecialchars($judul_cetak, ENT_QUOTES, 'UTF-8') ?></h3>
                <div class="no-srt">No. <?= htmlspecialchars($no_surat_cetak, ENT_QUOTES, 'UTF-8') ?></div>
            </div>

            <?php if ($jenis === 'sakit'): ?>
                <p class="intro">Yang bertanda tangan dibawah ini menerangkan bahwa :</p>
                <table class="bio">
                    <tr><td class="lbl-sks">Nama Pasien</td><td class="sep">:</td><td><?= htmlspecialchars($rec['nm_pasien'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl-sks">Umur</td><td class="sep">:</td><td><?= htmlspecialchars($umur_str ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl-sks">Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($jk_label, ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl-sks">Pekerjaan</td><td class="sep">:</td><td><?= htmlspecialchars($rec['pekerjaan'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl-sks">Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($rec['alamat'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl-sks">Diagnosa</td><td class="sep">:</td><td><?= htmlspecialchars($rec['diagnosa'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                </table>
                <p class="ket-par ket-par-sks">
                    Telah diperiksa kesehatan badannya dan sekarang dalam keadaan sakit dan perlu istirahat
                    <?= htmlspecialchars($rec['lamasakit'] ?: '-', ENT_QUOTES, 'UTF-8') ?> hari dari tanggal
                    <?= htmlspecialchars($tgl_awal_dmy, ENT_QUOTES, 'UTF-8') ?> sampai dengan
                    <?= htmlspecialchars($tgl_akhir_dmy, ENT_QUOTES, 'UTF-8') ?>
                </p>
                <div class="sign-grid">
                    <div class="sign-left">
                        <p class="consent">
                            Saya memberi ijin kepada<br>
                            <?= htmlspecialchars($hospital['nama_instansi'], ENT_QUOTES, 'UTF-8') ?><br>
                            untuk memberikan keterangan<br>
                            diagnosa kepada pihak yang<br>
                            berkepentingan
                        </p>
                        <div class="sign-space"></div>
                        <div class="sign-name"><?= htmlspecialchars($rec['nm_pasien'] ?: '-', ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="sign-right">
                        <div><?= htmlspecialchars($kab_str, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($tgl_ttd_dmy, ENT_QUOTES, 'UTF-8') ?></div>
                        <div>Dokter Pemeriksa</div>
                        <div class="qr-box" id="qrDokterSurat"></div>
                        <div class="sign-name"><?= htmlspecialchars($dok_ttd, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>

            <?php elseif ($jenis === 'sehat'): ?>
                <p class="intro">Yang bertanda tangan dibawah ini, Dokter pada <?= htmlspecialchars($hospital['nama_instansi'], ENT_QUOTES, 'UTF-8') ?>, menerangkan bahwa telah melakukan pemeriksaan kesehatan terhadap :</p>
                <table class="bio">
                    <tr><td class="lbl">Nama Pasien</td><td class="sep">:</td><td><?= htmlspecialchars($rec['nm_pasien'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Umur</td><td class="sep">:</td><td><?= htmlspecialchars($umur_str ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($jk_label, ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Pekerjaan</td><td class="sep">:</td><td><?= htmlspecialchars($rec['pekerjaan'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($rec['alamat'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Berat / Tinggi Badan</td><td class="sep">:</td><td><?= htmlspecialchars(($rec['berat'] ?: '-') . ' Kg / ' . ($rec['tinggi'] ?: '-') . ' Cm', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Tensi / Suhu</td><td class="sep">:</td><td><?= htmlspecialchars(($rec['tensi'] ?: '-') . ' mmHg / ' . ($rec['suhu'] ?: '-') . ' °C', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Buta Warna</td><td class="sep">:</td><td><?= htmlspecialchars($rec['butawarna'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Keperluan</td><td class="sep">:</td><td><?= htmlspecialchars($rec['keperluan'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                </table>
                <p class="ket-par">
                    Berdasarkan hasil pemeriksaan kesehatan tersebut diatas, yang bersangkutan dinyatakan dalam keadaan
                    <strong><?= htmlspecialchars(strtoupper($rec['kesimpulan'] ?: 'SEHAT'), ENT_QUOTES, 'UTF-8') ?></strong>.
                    Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat digunakan sesuai dengan keperluannya.
                </p>
                <div class="sign-single">
                    <div class="sign-right">
                        <div><?= htmlspecialchars($kab_str, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($tgl_ttd_dmy, ENT_QUOTES, 'UTF-8') ?></div>
                        <div>Dokter Pemeriksa</div>
                        <div class="qr-box" id="qrDokterSurat"></div>
                        <div class="sign-name"><?= htmlspecialchars($dok_ttd, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>

            <?php elseif ($jenis === 'dirawat'): ?>
                <p class="intro">Yang bertanda tangan dibawah ini menerangkan bahwa pasien dibawah ini :</p>
                <table class="bio">
                    <tr><td class="lbl">Nama Pasien</td><td class="sep">:</td><td><?= htmlspecialchars($rec['nm_pasien'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">No. Rekam Medis</td><td class="sep">:</td><td><?= htmlspecialchars($rec['no_rkm_medis'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Umur</td><td class="sep">:</td><td><?= htmlspecialchars($umur_str ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($jk_label, ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Ruang / Bangsal</td><td class="sep">:</td><td><?= htmlspecialchars($rec['ruang'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($rec['alamat'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                </table>
                <p class="ket-par">
                    Benar sedang / telah menjalani <strong>Perawatan Rawat Inap</strong> di <?= htmlspecialchars($hospital['nama_instansi'], ENT_QUOTES, 'UTF-8') ?>
                    dari tanggal <?= htmlspecialchars($tgl_awal_dmy, ENT_QUOTES, 'UTF-8') ?> sampai dengan tanggal <?= htmlspecialchars($tgl_akhir_dmy, ENT_QUOTES, 'UTF-8') ?>.
                    Demikian surat keterangan dirawat ini dibuat dengan sebenarnya untuk dapat digunakan sesuai dengan keperluannya.
                </p>
                <div class="sign-single">
                    <div class="sign-right">
                        <div><?= htmlspecialchars($kab_str, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($tgl_ttd_dmy, ENT_QUOTES, 'UTF-8') ?></div>
                        <div>Dokter Pemeriksa</div>
                        <div class="qr-box" id="qrDokterSurat"></div>
                        <div class="sign-name"><?= htmlspecialchars($dok_ttd, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>

            <?php elseif ($jenis === 'skl'): ?>
                <p class="intro">Yang bertanda tangan dibawah ini menerangkan bahwa telah lahir seorang bayi di <?= htmlspecialchars($hospital['nama_instansi'], ENT_QUOTES, 'UTF-8') ?> dengan data sebagai berikut :</p>
                <table class="bio">
                    <tr><td class="lbl">Nama Bayi</td><td class="sep">:</td><td><?= htmlspecialchars($rec['nm_pasien'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">No. Rekam Medis</td><td class="sep">:</td><td><?= htmlspecialchars($rec['no_rkm_medis'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($jk_label, ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Tgl / Jam Lahir</td><td class="sep">:</td><td><?= htmlspecialchars((!empty($rec['tgl_lahir']) && $rec['tgl_lahir'] !== '0000-00-00' ? date('d-m-Y', strtotime($rec['tgl_lahir'])) : '-') . ' / ' . ($rec['jam_lahir'] ?: '-') . ' WIB', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Anak Ke</td><td class="sep">:</td><td><?= htmlspecialchars($rec['anakke'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Proses Lahir</td><td class="sep">:</td><td><?= htmlspecialchars($rec['proses_lahir'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">BB / PB / LK</td><td class="sep">:</td><td><?= htmlspecialchars(($rec['berat_badan'] ?: '-') . ' gr / ' . ($rec['panjang_badan'] ?: '-') . ' cm / ' . ($rec['lingkar_kepala'] ?: '-') . ' cm', ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Nama Ibu</td><td class="sep">:</td><td><?= htmlspecialchars(($rec['nm_ibu'] ?: '-') . (!empty($rec['umur_ibu']) ? ' (' . $rec['umur_ibu'] . ')' : ''), ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Nama Ayah</td><td class="sep">:</td><td><?= htmlspecialchars(($rec['nama_ayah'] ?: '-') . (!empty($rec['umur_ayah']) ? ' (' . $rec['umur_ayah'] . ')' : ''), ENT_QUOTES, 'UTF-8') ?></td></tr>
                    <tr><td class="lbl">Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($rec['alamat'] ?: '-', ENT_QUOTES, 'UTF-8') ?></td></tr>
                </table>
                <p class="ket-par">
                    Demikian Surat Keterangan Lahir ini dibuat dengan sebenarnya untuk dapat digunakan sesuai dengan keperluannya.
                </p>
                <div class="sign-single">
                    <div class="sign-right">
                        <div><?= htmlspecialchars($kab_str, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($tgl_ttd_dmy, ENT_QUOTES, 'UTF-8') ?></div>
                        <div>Dokter / Penolong Persalinan</div>
                        <div class="qr-box" id="qrDokterSurat"></div>
                        <div class="sign-name"><?= htmlspecialchars($dok_ttd, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
        <script>
            (function() {
                var el = document.getElementById('qrDokterSurat');
                if (el && typeof QRCode !== 'undefined') {
                    new QRCode(el, {
                        text: <?= json_encode($qr_payload, JSON_UNESCAPED_UNICODE) ?>,
                        width: 92,
                        height: 92,
                        colorDark: '#000000',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                }
            })();
        </script>
    </body>
    </html>
    <?php
    exit;
}

// 2. MASTER DROPDOWN
$map_dokter = [];
$map_pj     = [];
foreach ($pdo->query("SELECT kd_dokter, nm_dokter FROM dokter WHERE status = '1' ORDER BY nm_dokter ASC") as $r) {
    $map_dokter[$r['kd_dokter']] = $r['nm_dokter'];
}
foreach ($pdo->query("SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC") as $r) {
    $map_pj[$r['kd_pj']] = $r['png_jawab'];
}

// 3. HITUNG KPI RINGKAS SEMUA 4 JENIS SURAT (SESUAI PERIODE TANGGAL)
$kpi_counts = ['sakit' => 0, 'sehat' => 0, 'dirawat' => 0, 'skl' => 0];
if ($all_dates) {
    $kpi_counts['sakit']   = (int)$pdo->query("SELECT COUNT(*) FROM suratsakit")->fetchColumn();
    $kpi_counts['sehat']   = (int)$pdo->query("SELECT COUNT(*) FROM surat_keterangan_sehat")->fetchColumn();
    $kpi_counts['dirawat'] = (int)$pdo->query("SELECT COUNT(*) FROM surat_keterangan_rawat_inap")->fetchColumn();
    $kpi_counts['skl']     = (int)$pdo->query("SELECT COUNT(*) FROM pasien_bayi")->fetchColumn();
} else {
    $st = $pdo->prepare("SELECT COUNT(*) FROM suratsakit WHERE tanggalawal BETWEEN :t1 AND :t2");
    $st->execute(['t1' => $tgl1, 't2' => $tgl2]);
    $kpi_counts['sakit'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) FROM surat_keterangan_sehat WHERE tanggalsurat BETWEEN :t1 AND :t2");
    $st->execute(['t1' => $tgl1, 't2' => $tgl2]);
    $kpi_counts['sehat'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) FROM surat_keterangan_rawat_inap WHERE tanggalawal BETWEEN :t1 AND :t2");
    $st->execute(['t1' => $tgl1, 't2' => $tgl2]);
    $kpi_counts['dirawat'] = (int)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) FROM pasien_bayi pb INNER JOIN pasien p ON pb.no_rkm_medis = p.no_rkm_medis WHERE p.tgl_lahir BETWEEN :t1 AND :t2");
    $st->execute(['t1' => $tgl1, 't2' => $tgl2]);
    $kpi_counts['skl'] = (int)$st->fetchColumn();
}

// 4. QUERY DATA SESUAI JENIS SURAT AKTIF
$rows   = [];
$where  = [];
$params = [];

if ($jenis === 'sakit') {
    if (!$all_dates) {
        $where[]      = "ss.tanggalawal BETWEEN :t1 AND :t2";
        $params['t1'] = $tgl1;
        $params['t2'] = $tgl2;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $where[]      = "r.kd_dokter = :dok";
        $params['dok']= $kd_dokter;
    }
    if ($kd_pj === 'BPJS_ALL') {
        $where[] = "r.kd_pj IN ($bpjs_codes_sql)";
    } elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
        $where[]     = "r.kd_pj = :pj";
        $params['pj']= $kd_pj;
    }
    if ($keyword !== '') {
        $where[]     = "(ss.no_surat LIKE :kw1 OR ss.no_rawat LIKE :kw2 OR r.no_rkm_medis LIKE :kw3 OR p.nm_pasien LIKE :kw4)";
        $lk = '%' . $keyword . '%';
        $params['kw1'] = $lk; $params['kw2'] = $lk; $params['kw3'] = $lk; $params['kw4'] = $lk;
    }
    $wsql = !empty($where) ? ("WHERE " . implode(" AND ", $where)) : "";
    $sql = "SELECT ss.no_surat, ss.no_rawat, ss.tanggalawal, ss.tanggalakhir, ss.lamasakit,
                   r.no_rkm_medis, r.umurdaftar, r.sttsumur,
                   p.nm_pasien, p.jk,
                   COALESCE(pl.nm_poli, '-') AS nm_poli,
                   COALESCE(d.nm_dokter, '-') AS nm_dokter,
                   COALESCE(pj.png_jawab, '-') AS png_jawab
            FROM suratsakit ss
            INNER JOIN reg_periksa r ON ss.no_rawat = r.no_rawat
            INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
            LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
            LEFT JOIN penjab pj ON r.kd_pj = pj.kd_pj
            $wsql
            ORDER BY ss.tanggalawal DESC, ss.no_surat DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

} elseif ($jenis === 'sehat') {
    if (!$all_dates) {
        $where[]      = "sks.tanggalsurat BETWEEN :t1 AND :t2";
        $params['t1'] = $tgl1;
        $params['t2'] = $tgl2;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $where[]      = "r.kd_dokter = :dok";
        $params['dok']= $kd_dokter;
    }
    if ($kd_pj === 'BPJS_ALL') {
        $where[] = "r.kd_pj IN ($bpjs_codes_sql)";
    } elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
        $where[]     = "r.kd_pj = :pj";
        $params['pj']= $kd_pj;
    }
    if ($keyword !== '') {
        $where[]     = "(sks.no_surat LIKE :kw1 OR sks.no_rawat LIKE :kw2 OR r.no_rkm_medis LIKE :kw3 OR p.nm_pasien LIKE :kw4 OR sks.keperluan LIKE :kw5)";
        $lk = '%' . $keyword . '%';
        $params['kw1'] = $lk; $params['kw2'] = $lk; $params['kw3'] = $lk; $params['kw4'] = $lk; $params['kw5'] = $lk;
    }
    $wsql = !empty($where) ? ("WHERE " . implode(" AND ", $where)) : "";
    $sql = "SELECT sks.no_surat, sks.no_rawat, sks.tanggalsurat, sks.berat, sks.tinggi, sks.tensi, sks.suhu,
                   sks.butawarna, sks.keperluan, sks.kesimpulan,
                   r.no_rkm_medis, r.umurdaftar, r.sttsumur,
                   p.nm_pasien, p.jk,
                   COALESCE(d.nm_dokter, '-') AS nm_dokter,
                   COALESCE(pj.png_jawab, '-') AS png_jawab
            FROM surat_keterangan_sehat sks
            INNER JOIN reg_periksa r ON sks.no_rawat = r.no_rawat
            INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
            LEFT JOIN penjab pj ON r.kd_pj = pj.kd_pj
            $wsql
            ORDER BY sks.tanggalsurat DESC, sks.no_surat DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

} elseif ($jenis === 'dirawat') {
    if (!$all_dates) {
        $where[]      = "skr.tanggalawal BETWEEN :t1 AND :t2";
        $params['t1'] = $tgl1;
        $params['t2'] = $tgl2;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $where[]      = "(r.kd_dokter = :dok1 OR EXISTS (SELECT 1 FROM dpjp_ranap dr WHERE dr.no_rawat = skr.no_rawat AND dr.kd_dokter = :dok2))";
        $params['dok1']= $kd_dokter;
        $params['dok2']= $kd_dokter;
    }
    if ($kd_pj === 'BPJS_ALL') {
        $where[] = "r.kd_pj IN ($bpjs_codes_sql)";
    } elseif ($kd_pj !== 'semua' && $kd_pj !== '') {
        $where[]     = "r.kd_pj = :pj";
        $params['pj']= $kd_pj;
    }
    if ($keyword !== '') {
        $where[]     = "(skr.no_surat LIKE :kw1 OR skr.no_rawat LIKE :kw2 OR r.no_rkm_medis LIKE :kw3 OR p.nm_pasien LIKE :kw4)";
        $lk = '%' . $keyword . '%';
        $params['kw1'] = $lk; $params['kw2'] = $lk; $params['kw3'] = $lk; $params['kw4'] = $lk;
    }
    $wsql = !empty($where) ? ("WHERE " . implode(" AND ", $where)) : "";
    $sql = "SELECT skr.no_surat, skr.no_rawat, skr.tanggalawal, skr.tanggalakhir,
                   r.no_rkm_medis, r.umurdaftar, r.sttsumur,
                   p.nm_pasien, p.jk,
                   COALESCE(pj.png_jawab, '-') AS png_jawab,
                   COALESCE(
                       (SELECT GROUP_CONCAT(DISTINCT dk.nm_dokter SEPARATOR ' | ')
                        FROM dpjp_ranap dr JOIN dokter dk ON dr.kd_dokter = dk.kd_dokter
                        WHERE dr.no_rawat = skr.no_rawat),
                       d.nm_dokter, '-'
                   ) AS nm_dokter,
                   COALESCE(
                       (SELECT CONCAT(k.kd_kamar, ' - ', b.nm_bangsal)
                        FROM kamar_inap ki JOIN kamar k ON ki.kd_kamar = k.kd_kamar JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                        WHERE ki.no_rawat = skr.no_rawat ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC LIMIT 1),
                       '-'
                   ) AS ruang
            FROM surat_keterangan_rawat_inap skr
            INNER JOIN reg_periksa r ON skr.no_rawat = r.no_rawat
            INNER JOIN pasien p ON r.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN dokter d ON r.kd_dokter = d.kd_dokter
            LEFT JOIN penjab pj ON r.kd_pj = pj.kd_pj
            $wsql
            ORDER BY skr.tanggalawal DESC, skr.no_surat DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

} elseif ($jenis === 'skl') {
    if (!$all_dates) {
        $where[]      = "p.tgl_lahir BETWEEN :t1 AND :t2";
        $params['t1'] = $tgl1;
        $params['t2'] = $tgl2;
    }
    if ($kd_dokter !== 'semua' && $kd_dokter !== '') {
        $where[]      = "pb.penolong = :dok";
        $params['dok']= $kd_dokter;
    }
    if ($keyword !== '') {
        $where[]     = "(pb.no_skl LIKE :kw1 OR pb.no_rkm_medis LIKE :kw2 OR p.nm_pasien LIKE :kw3 OR p.nm_ibu LIKE :kw4 OR pb.nama_ayah LIKE :kw5)";
        $lk = '%' . $keyword . '%';
        $params['kw1'] = $lk; $params['kw2'] = $lk; $params['kw3'] = $lk; $params['kw4'] = $lk; $params['kw5'] = $lk;
    }
    $wsql = !empty($where) ? ("WHERE " . implode(" AND ", $where)) : "";
    $sql = "SELECT pb.no_rkm_medis, pb.no_skl, pb.nama_ayah, pb.umur_ibu, pb.umur_ayah,
                   pb.berat_badan, pb.panjang_badan, pb.lingkar_kepala, pb.proses_lahir,
                   pb.anakke, pb.jam_lahir, pb.penolong, pb.keterangan,
                   p.nm_pasien, p.jk, p.tgl_lahir, p.nm_ibu, p.alamat,
                   COALESCE(d.nm_dokter, pg.nama, pb.penolong, '-') AS nm_penolong
            FROM pasien_bayi pb
            INNER JOIN pasien p ON pb.no_rkm_medis = p.no_rkm_medis
            LEFT JOIN dokter d ON pb.penolong = d.kd_dokter
            LEFT JOIN pegawai pg ON pb.penolong = pg.nik
            $wsql
            ORDER BY p.tgl_lahir DESC, pb.jam_lahir DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

$meta_jenis = [
    'sakit'   => ['title' => 'Surat Keterangan Sakit', 'icon' => 'bi-file-earmark-medical', 'short' => 'Surat Sakit'],
    'sehat'   => ['title' => 'Surat Keterangan Sehat', 'icon' => 'bi-file-earmark-check', 'short' => 'Surat Sehat'],
    'dirawat' => ['title' => 'Surat Keterangan Dirawat', 'icon' => 'bi-hospital', 'short' => 'Surat Keterangan Dirawat'],
    'skl'     => ['title' => 'Surat Keterangan Lahir (SKL)', 'icon' => 'bi-balloon-heart', 'short' => 'SKL'],
];
$cur_meta = $meta_jenis[$jenis];

// 5. EXPORT EXCEL
if ($action === 'export') {
    $fname = "Rekap_" . strtoupper($jenis) . "_" . ($all_dates ? "SEMUA" : "{$tgl1}_sd_{$tgl2}") . ".xls";
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=" . $fname);
    header("Pragma: no-cache");
    header("Expires: 0");
    ?>
    <html>
    <head><meta charset="UTF-8"></head>
    <body>
        <h3><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></h3>
        <h4>REKAP <?= htmlspecialchars(strtoupper($cur_meta['title'])) ?> (KASIR)</h4>
        <p>Periode: <?= $all_dates ? 'Semua Periode' : (date('d/m/Y', strtotime($tgl1)) . ' s/d ' . date('d/m/Y', strtotime($tgl2))) ?> | Total: <?= count($rows) ?> Surat</p>

        <table border="1" cellpadding="5" cellspacing="0">
            <thead>
                <tr style="background:#0f6e3a; color:#fff;">
                    <?php if ($jenis === 'sakit'): ?>
                        <th>No</th><th>No. Surat</th><th>Tgl Mulai</th><th>Tgl Akhir</th><th>Lama Istirahat</th><th>No. Rawat</th><th>No. RM</th><th>Nama Pasien</th><th>JK</th><th>Poliklinik</th><th>Dokter</th><th>Jenis Bayar</th>
                    <?php elseif ($jenis === 'sehat'): ?>
                        <th>No</th><th>No. Surat</th><th>Tgl Surat</th><th>No. Rawat</th><th>No. RM</th><th>Nama Pasien</th><th>BB/TB</th><th>TD/Suhu</th><th>Buta Warna</th><th>Keperluan</th><th>Kesimpulan</th><th>Dokter</th>
                    <?php elseif ($jenis === 'dirawat'): ?>
                        <th>No</th><th>No. Surat</th><th>Tgl Mulai</th><th>Tgl Akhir</th><th>No. Rawat</th><th>No. RM</th><th>Nama Pasien</th><th>Ruang / Bangsal</th><th>Dokter / DPJP</th><th>Jenis Bayar</th>
                    <?php else: ?>
                        <th>No</th><th>No. SKL</th><th>Tgl Lahir</th><th>Jam Lahir</th><th>No. RM Bayi</th><th>Nama Bayi</th><th>JK</th><th>Nama Ibu</th><th>Nama Ayah</th><th>BB/PB/LK</th><th>Anak Ke</th><th>Proses Lahir</th><th>Penolong</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; foreach ($rows as $r): ?>
                <tr>
                    <td><?= $no++ ?></td>
                    <?php if ($jenis === 'sakit'): ?>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_surat']) ?></td>
                        <td><?= htmlspecialchars($r['tanggalawal']) ?></td>
                        <td><?= htmlspecialchars($r['tanggalakhir']) ?></td>
                        <td><?= htmlspecialchars($r['lamasakit']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                        <td><?= htmlspecialchars($r['jk']) ?></td>
                        <td><?= htmlspecialchars($r['nm_poli']) ?></td>
                        <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                        <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                    <?php elseif ($jenis === 'sehat'): ?>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_surat']) ?></td>
                        <td><?= htmlspecialchars($r['tanggalsurat']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                        <td><?= htmlspecialchars($r['berat'] . ' kg / ' . $r['tinggi'] . ' cm') ?></td>
                        <td><?= htmlspecialchars($r['tensi'] . ' / ' . $r['suhu'] . ' C') ?></td>
                        <td><?= htmlspecialchars($r['butawarna']) ?></td>
                        <td><?= htmlspecialchars($r['keperluan']) ?></td>
                        <td><?= htmlspecialchars($r['kesimpulan']) ?></td>
                        <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                    <?php elseif ($jenis === 'dirawat'): ?>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_surat']) ?></td>
                        <td><?= htmlspecialchars($r['tanggalawal']) ?></td>
                        <td><?= htmlspecialchars($r['tanggalakhir']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rawat']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                        <td><?= htmlspecialchars($r['ruang']) ?></td>
                        <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                        <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                    <?php else: ?>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_skl'] ?: '-') ?></td>
                        <td><?= htmlspecialchars($r['tgl_lahir']) ?></td>
                        <td><?= htmlspecialchars($r['jam_lahir']) ?></td>
                        <td style="mso-number-format:'\@';"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                        <td><?= htmlspecialchars($r['nm_pasien']) ?></td>
                        <td><?= htmlspecialchars($r['jk']) ?></td>
                        <td><?= htmlspecialchars($r['nm_ibu']) ?></td>
                        <td><?= htmlspecialchars($r['nama_ayah']) ?></td>
                        <td><?= htmlspecialchars(($r['berat_badan'] ?: '-') . ' / ' . ($r['panjang_badan'] ?: '-') . ' / ' . ($r['lingkar_kepala'] ?: '-')) ?></td>
                        <td><?= htmlspecialchars($r['anakke']) ?></td>
                        <td><?= htmlspecialchars($r['proses_lahir']) ?></td>
                        <td><?= htmlspecialchars($r['nm_penolong']) ?></td>
                    <?php endif; ?>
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
    'action'    => 'export',
    'jenis'     => $jenis,
    'tgl1'      => $tgl1,
    'tgl2'      => $tgl2,
    'all_dates' => $all_dates ? '1' : '',
    'kd_dokter' => $kd_dokter,
    'kd_pj'     => $kd_pj,
    'keyword'   => $keyword,
]);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($cur_meta['title']) ?> - <?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?></title>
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
        .kpi-link { text-decoration: none; color: inherit; display: block; height: 100%; }
        .kpi-card {
            background: #fff; border: 1px solid #dce5df; border-radius: 10px; padding: 13px 16px;
            border-left: 5px solid #0f6e3a; height: 100%; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
            transition: all 0.16s ease;
        }
        .kpi-card:hover { transform: translateY(-2px); box-shadow: 0 6px 14px rgba(15,110,58,0.1); }
        .kpi-card.active-kpi { background: #f0faf4; border-color: #0f6e3a; box-shadow: 0 4px 12px rgba(15,110,58,0.14); }
        .kpi-card.kpi-sehat { border-left-color: #16a34a; }
        .kpi-card.kpi-dirawat { border-left-color: #f58220; }
        .kpi-card.kpi-skl { border-left-color: #0284c7; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #64748b; }
        .kpi-val { font-size: 1.55rem; font-weight: 800; line-height: 1.2; margin: 2px 0; color: #0f6e3a; }
        .kpi-dirawat .kpi-val { color: #d96b0b; }
        .kpi-skl .kpi-val { color: #0369a1; }
        .kpi-sub { font-size: 0.71rem; color: #64748b; }
        .panel-box {
            background: #fff; border: 1px solid #dce5df; border-top: 3.5px solid #0f6e3a;
            border-radius: 10px; padding: 14px 16px; box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .panel-title { font-size: 0.85rem; font-weight: 800; color: #0f6e3a; text-transform: uppercase; margin-bottom: 10px; }
        .table thead th { background-color: #0f6e3a; color: #fff; vertical-align: middle; font-size: 0.73rem; white-space: nowrap; }
        .btn-kh-hijau { background-color: #0f6e3a; color: #fff; border: none; font-weight: 600; }
        .btn-kh-hijau:hover { background-color: #0b512b; color: #fff; }
        .btn-kh-oranye { background-color: #f58220; color: #fff; border: none; font-weight: 600; }
        .btn-kh-oranye:hover { background-color: #d96b0b; color: #fff; }
        .mode-pills .btn { font-weight: 700; font-size: 0.76rem; }
    </style>
</head>
<body>
<?= rme_back_to_dashboard_bar() ?>

<div class="container-fluid px-3 px-md-4 mt-2">
    <div class="header-title d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h5 class="mb-0 fw-bold"><i class="bi <?= htmlspecialchars($cur_meta['icon']) ?> me-2"></i><?= htmlspecialchars($cur_meta['title']) ?></h5>
            <small class="opacity-75"><?= htmlspecialchars($nama_instansi, ENT_QUOTES, 'UTF-8') ?> &bull; Modul Kasir &rarr; Surat-Surat</small>
        </div>
        <div class="mode-pills d-flex flex-wrap gap-1">
            <?php foreach ($meta_jenis as $jk => $jm): ?>
                <a href="surat_kasir.php?jenis=<?= urlencode($jk) ?>"
                   class="btn btn-sm <?= $jenis === $jk ? 'btn-warning text-dark' : 'btn-outline-light' ?>">
                    <i class="bi <?= htmlspecialchars($jm['icon']) ?> me-1"></i><?= htmlspecialchars($jm['short']) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="filter-card">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="jenis" value="<?= htmlspecialchars($jenis) ?>">
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Dari Tanggal</label>
                <input type="date" name="tgl1" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl1) ?>" <?= $all_dates ? 'disabled' : '' ?>>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Sampai Tanggal</label>
                <input type="date" name="tgl2" class="form-control form-control-sm" value="<?= htmlspecialchars($tgl2) ?>" <?= $all_dates ? 'disabled' : '' ?>>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small"><?= $jenis === 'skl' ? 'Dokter / Penolong' : 'Dokter' ?></label>
                <select name="kd_dokter" class="form-select form-select-sm">
                    <option value="semua">- Semua Dokter -</option>
                    <?php foreach ($map_dokter as $kd => $nd): ?>
                        <option value="<?= htmlspecialchars($kd) ?>" <?= $kd_dokter === $kd ? 'selected' : '' ?>><?= htmlspecialchars($nd) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($jenis !== 'skl'): ?>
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
            <?php endif; ?>
            <div class="col-6 col-md-2">
                <label class="form-label fw-bold text-success mb-1 small">Cari Data</label>
                <input type="text" name="keyword" class="form-control form-control-sm" value="<?= htmlspecialchars($keyword) ?>" placeholder="No. Surat / RM / Nama">
            </div>
            <div class="col-6 col-md-2">
                <div class="form-check mb-1">
                    <input class="form-check-input" type="checkbox" id="chkAllDates" name="all_dates" value="1" <?= $all_dates ? 'checked' : '' ?> onchange="this.form.tgl1.disabled=this.checked; this.form.tgl2.disabled=this.checked;">
                    <label class="form-check-label small fw-bold text-success" for="chkAllDates">Semua Periode</label>
                </div>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2 justify-content-end mt-1">
                <button type="submit" class="btn btn-sm btn-kh-hijau px-3"><i class="bi bi-funnel-fill me-1"></i>Tampilkan</button>
                <a href="<?= htmlspecialchars($export_url) ?>" class="btn btn-sm btn-kh-oranye px-3"><i class="bi bi-file-earmark-excel-fill me-1"></i>Export Excel</a>
                <a href="surat_kasir.php?jenis=<?= urlencode($jenis) ?>" class="btn btn-sm btn-outline-secondary px-3">Reset</a>
            </div>
        </form>
    </div>

    <!-- 4 KPI CARDS -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <a class="kpi-link" href="surat_kasir.php?jenis=sakit&tgl1=<?= urlencode($tgl1) ?>&tgl2=<?= urlencode($tgl2) ?>&all_dates=<?= $all_dates ? '1' : '' ?>">
                <div class="kpi-card <?= $jenis === 'sakit' ? 'active-kpi' : '' ?>">
                    <div class="kpi-label"><i class="bi bi-file-earmark-medical me-1"></i>Surat Sakit</div>
                    <div class="kpi-val"><?= number_format($kpi_counts['sakit'], 0, ',', '.') ?></div>
                    <div class="kpi-sub">Klik untuk lihat daftar Surat Sakit</div>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a class="kpi-link" href="surat_kasir.php?jenis=sehat&tgl1=<?= urlencode($tgl1) ?>&tgl2=<?= urlencode($tgl2) ?>&all_dates=<?= $all_dates ? '1' : '' ?>">
                <div class="kpi-card kpi-sehat <?= $jenis === 'sehat' ? 'active-kpi' : '' ?>">
                    <div class="kpi-label"><i class="bi bi-file-earmark-check me-1"></i>Surat Sehat</div>
                    <div class="kpi-val"><?= number_format($kpi_counts['sehat'], 0, ',', '.') ?></div>
                    <div class="kpi-sub">Klik untuk lihat daftar Surat Sehat</div>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a class="kpi-link" href="surat_kasir.php?jenis=dirawat&tgl1=<?= urlencode($tgl1) ?>&tgl2=<?= urlencode($tgl2) ?>&all_dates=<?= $all_dates ? '1' : '' ?>">
                <div class="kpi-card kpi-dirawat <?= $jenis === 'dirawat' ? 'active-kpi' : '' ?>">
                    <div class="kpi-label"><i class="bi bi-hospital me-1"></i>Surat Keterangan Dirawat</div>
                    <div class="kpi-val"><?= number_format($kpi_counts['dirawat'], 0, ',', '.') ?></div>
                    <div class="kpi-sub">Klik untuk lihat Surat Rawat Inap</div>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a class="kpi-link" href="surat_kasir.php?jenis=skl&tgl1=<?= urlencode($tgl1) ?>&tgl2=<?= urlencode($tgl2) ?>&all_dates=<?= $all_dates ? '1' : '' ?>">
                <div class="kpi-card kpi-skl <?= $jenis === 'skl' ? 'active-kpi' : '' ?>">
                    <div class="kpi-label"><i class="bi bi-balloon-heart me-1"></i>SKL (Keterangan Lahir)</div>
                    <div class="kpi-val"><?= number_format($kpi_counts['skl'], 0, ',', '.') ?></div>
                    <div class="kpi-sub">Klik untuk lihat daftar SKL</div>
                </div>
            </a>
        </div>
    </div>

    <!-- TABEL DATA SURAT -->
    <div class="panel-box">
        <div class="panel-title d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi <?= htmlspecialchars($cur_meta['icon']) ?> me-1"></i>Daftar <?= htmlspecialchars($cur_meta['title']) ?> (<?= number_format(count($rows), 0, ',', '.') ?> Surat)</span>
            <span class="badge bg-light text-success border">
                <?= $all_dates ? 'Semua Periode' : (date('d/m/Y', strtotime($tgl1)) . ' s/d ' . date('d/m/Y', strtotime($tgl2))) ?>
            </span>
        </div>

        <div class="table-responsive">
            <table id="tblSurat" class="table table-sm table-bordered table-striped table-hover w-100">
                <thead>
                    <?php if ($jenis === 'sakit'): ?>
                    <tr>
                        <th class="text-center">No</th>
                        <th>No. Surat</th>
                        <th>Tgl Mulai</th>
                        <th>Tgl Akhir</th>
                        <th class="text-center">Lama</th>
                        <th>No. Rawat</th>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th class="text-center">JK</th>
                        <th>Poliklinik</th>
                        <th>Dokter</th>
                        <th>Jenis Bayar</th>
                        <th class="text-center">Aksi</th>
                    </tr>
                    <?php elseif ($jenis === 'sehat'): ?>
                    <tr>
                        <th class="text-center">No</th>
                        <th>No. Surat</th>
                        <th>Tgl Surat</th>
                        <th>No. Rawat</th>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th class="text-center">BB / TB</th>
                        <th class="text-center">TD / Suhu</th>
                        <th class="text-center">Buta Warna</th>
                        <th>Keperluan</th>
                        <th class="text-center">Kesimpulan</th>
                        <th>Dokter</th>
                        <th class="text-center">Aksi</th>
                    </tr>
                    <?php elseif ($jenis === 'dirawat'): ?>
                    <tr>
                        <th class="text-center">No</th>
                        <th>No. Surat</th>
                        <th>Tgl Mulai</th>
                        <th>Tgl Akhir</th>
                        <th>No. Rawat</th>
                        <th>No. RM</th>
                        <th>Nama Pasien</th>
                        <th>Ruang / Bangsal</th>
                        <th>Dokter / DPJP</th>
                        <th>Jenis Bayar</th>
                        <th class="text-center">Aksi</th>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <th class="text-center">No</th>
                        <th>No. SKL</th>
                        <th>Tgl &amp; Jam Lahir</th>
                        <th>No. RM Bayi</th>
                        <th>Nama Bayi</th>
                        <th class="text-center">JK</th>
                        <th>Nama Ibu</th>
                        <th>Nama Ayah</th>
                        <th class="text-center">BB / PB / LK</th>
                        <th class="text-center">Anak Ke</th>
                        <th>Proses Lahir</th>
                        <th>Penolong</th>
                        <th class="text-center">Aksi</th>
                    </tr>
                    <?php endif; ?>
                </thead>
                <tbody>
                    <?php $no = 1; foreach ($rows as $r): ?>
                    <tr>
                        <td class="text-center"><?= $no++ ?></td>
                        <?php if ($jenis === 'sakit'): ?>
                            <td class="font-monospace fw-bold text-success text-nowrap"><?= htmlspecialchars($r['no_surat']) ?></td>
                            <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tanggalawal'])) ?></td>
                            <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tanggalakhir'])) ?></td>
                            <td class="text-center fw-bold text-nowrap"><?= htmlspecialchars($r['lamasakit']) ?></td>
                            <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                            <td class="font-monospace fw-bold"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($r['jk']) ?></td>
                            <td><?= htmlspecialchars($r['nm_poli']) ?></td>
                            <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                            <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                            <td class="text-center text-nowrap">
                                <a href="?action=print&jenis=sakit&id=<?= urlencode($r['no_surat']) ?>" target="_blank" class="btn btn-xs btn-sm btn-kh-hijau py-0 px-2"><i class="bi bi-printer me-1"></i>Cetak</a>
                            </td>
                        <?php elseif ($jenis === 'sehat'): ?>
                            <td class="font-monospace fw-bold text-success text-nowrap"><?= htmlspecialchars($r['no_surat']) ?></td>
                            <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tanggalsurat'])) ?></td>
                            <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                            <td class="font-monospace fw-bold"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(($r['berat'] ?: '-') . ' kg / ' . ($r['tinggi'] ?: '-') . ' cm') ?></td>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(($r['tensi'] ?: '-') . ' / ' . ($r['suhu'] ?: '-') . '°C') ?></td>
                            <td class="text-center"><?= htmlspecialchars($r['butawarna']) ?></td>
                            <td><?= htmlspecialchars($r['keperluan'] ?: '-') ?></td>
                            <td class="text-center">
                                <span class="badge <?= $r['kesimpulan'] === 'Sehat' ? 'bg-success' : 'bg-danger' ?>"><?= htmlspecialchars($r['kesimpulan']) ?></span>
                            </td>
                            <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                            <td class="text-center text-nowrap">
                                <a href="?action=print&jenis=sehat&id=<?= urlencode($r['no_surat']) ?>" target="_blank" class="btn btn-sm btn-kh-hijau py-0 px-2"><i class="bi bi-printer me-1"></i>Cetak</a>
                            </td>
                        <?php elseif ($jenis === 'dirawat'): ?>
                            <td class="font-monospace fw-bold text-success text-nowrap"><?= htmlspecialchars($r['no_surat']) ?></td>
                            <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tanggalawal'])) ?></td>
                            <td class="text-nowrap"><?= date('d/m/Y', strtotime($r['tanggalakhir'])) ?></td>
                            <td class="font-monospace text-nowrap"><?= htmlspecialchars($r['no_rawat']) ?></td>
                            <td class="font-monospace fw-bold"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                            <td><?= htmlspecialchars($r['ruang']) ?></td>
                            <td><?= htmlspecialchars($r['nm_dokter']) ?></td>
                            <td><?= htmlspecialchars($r['png_jawab']) ?></td>
                            <td class="text-center text-nowrap">
                                <a href="?action=print&jenis=dirawat&id=<?= urlencode($r['no_surat']) ?>" target="_blank" class="btn btn-sm btn-kh-hijau py-0 px-2"><i class="bi bi-printer me-1"></i>Cetak</a>
                            </td>
                        <?php else: ?>
                            <td class="font-monospace fw-bold text-success text-nowrap"><?= htmlspecialchars($r['no_skl'] ?: '-') ?></td>
                            <td class="text-nowrap"><?= ($r['tgl_lahir'] && $r['tgl_lahir'] !== '0000-00-00') ? date('d/m/Y', strtotime($r['tgl_lahir'])) : '-' ?> <small class="text-muted"><?= substr((string)$r['jam_lahir'], 0, 5) ?></small></td>
                            <td class="font-monospace fw-bold"><?= htmlspecialchars($r['no_rkm_medis']) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($r['nm_pasien']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($r['jk']) ?></td>
                            <td><?= htmlspecialchars($r['nm_ibu'] ?: '-') ?></td>
                            <td><?= htmlspecialchars($r['nama_ayah'] ?: '-') ?></td>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(($r['berat_badan'] ?: '-') . ' / ' . ($r['panjang_badan'] ?: '-') . ' / ' . ($r['lingkar_kepala'] ?: '-')) ?></td>
                            <td class="text-center"><?= htmlspecialchars($r['anakke'] ?: '-') ?></td>
                            <td><?= htmlspecialchars($r['proses_lahir'] ?: '-') ?></td>
                            <td><?= htmlspecialchars($r['nm_penolong']) ?></td>
                            <td class="text-center text-nowrap">
                                <a href="?action=print&jenis=skl&id=<?= urlencode($r['no_rkm_medis']) ?>" target="_blank" class="btn btn-sm btn-kh-hijau py-0 px-2"><i class="bi bi-printer me-1"></i>Cetak</a>
                            </td>
                        <?php endif; ?>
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
<script>
$(document).ready(function() {
    $('#tblSurat').DataTable({
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Semua']],
        order: [],
        language: {
            search: 'Cari:',
            info: 'Menampilkan _START_-_END_ dari _TOTAL_ surat',
            infoEmpty: '0 data',
            infoFiltered: '(dari _MAX_)',
            zeroRecords: 'Tidak ada data surat pada filter ini (coba centang Semua Periode)',
            paginate: { previous: 'Prev', next: 'Next' }
        }
    });
});
</script>
</body>
</html>
