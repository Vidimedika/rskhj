<?php
/* RS KARTIKA HUSADA JATIASIH - Sistem Rekruitmen HRD & Daftar Riwayat Hidup Pelamar
   Update: Nov 2026
   Developer: Vidi Medika Konsultan IT
*/
session_start();

// 1. KONEKSI DATABASE
$host = "192.168.10.29";
$user = "root";
$pass = "1nternet";
$db   = "rskhj";

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die("Koneksi database gagal: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");

// 2. AUTO-CREATE TABEL REKRUITMEN HRD JIKA BELUM ADA
$conn->query("CREATE TABLE IF NOT EXISTS hrd_pelamar (
    id INT AUTO_INCREMENT PRIMARY KEY,
    no_registrasi VARCHAR(30) NOT NULL,
    tgl_melamar DATE NOT NULL,
    nama_lengkap VARCHAR(150) NOT NULL,
    nama_panggilan VARCHAR(60) DEFAULT '',
    suku VARCHAR(60) DEFAULT '',
    alamat_sekarang TEXT,
    no_telp_rumah VARCHAR(40) DEFAULT '',
    no_hp VARCHAR(40) DEFAULT '',
    alamat_ktp TEXT,
    email VARCHAR(120) DEFAULT '',
    tempat_lahir VARCHAR(80) DEFAULT '',
    tgl_lahir DATE DEFAULT NULL,
    agama VARCHAR(40) DEFAULT '',
    kewarganegaraan VARCHAR(60) DEFAULT 'Indonesia',
    jenis_kelamin VARCHAR(20) DEFAULT 'Pria',
    tinggi_cm VARCHAR(15) DEFAULT '',
    berat_kg VARCHAR(15) DEFAULT '',
    gol_darah VARCHAR(10) DEFAULT '',
    jabatan_dilamar VARCHAR(150) DEFAULT '',
    status_perkawinan VARCHAR(30) DEFAULT 'Tidak Kawin',
    keluarga_kandung_json LONGTEXT,
    keluarga_inti_json LONGTEXT,
    pendidikan_json LONGTEXT,
    pelatihan_json LONGTEXT,
    pengalaman_kerja_json LONGTEXT,
    darurat_nama VARCHAR(120) DEFAULT '',
    darurat_hubungan VARCHAR(60) DEFAULT '',
    darurat_alamat TEXT,
    darurat_telp VARCHAR(50) DEFAULT '',
    kerabat_rs_json LONGTEXT,
    gaji_diharapkan TEXT,
    tgl_ttd DATE DEFAULT NULL,
    ttd_base64 LONGTEXT,
    status_seleksi VARCHAR(50) DEFAULT 'Baru',
    catatan_hrd TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tgl_melamar (tgl_melamar),
    INDEX idx_jabatan (jabatan_dilamar),
    INDEX idx_status (status_seleksi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$daftar_status_seleksi = [
    'Baru',
    'Screening Berkas',
    'Psikotes / Tes Tulis',
    'Interview HRD',
    'Interview User',
    'MCU',
    'Diterima',
    'Ditolak'
];

$action = $_GET['action'] ?? '';
$tab    = $_GET['tab'] ?? 'dashboard';
$mode   = $_GET['mode'] ?? ''; // 'pelamar' untuk mode form mandiri pelamar
if ($mode === 'pelamar' && $action === '') {
    $tab = 'form';
}

$flash_msg  = $_SESSION['hrd_flash_msg'] ?? '';
$flash_type = $_SESSION['hrd_flash_type'] ?? 'success';
unset($_SESSION['hrd_flash_msg'], $_SESSION['hrd_flash_type']);

// 3. PROSES POST (SIMPAN PELAMAR / UPDATE STATUS / HAPUS)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_action = $_POST['post_action'] ?? '';

    if ($post_action === 'save_pelamar') {
        $edit_id           = isset($_POST['edit_id']) ? (int)$_POST['edit_id'] : 0;
        $tgl_melamar       = !empty($_POST['tgl_melamar']) ? $_POST['tgl_melamar'] : date('Y-m-d');
        $nama_lengkap      = strtoupper(trim($_POST['nama_lengkap'] ?? ''));
        $nama_panggilan    = trim($_POST['nama_panggilan'] ?? '');
        $suku              = trim($_POST['suku'] ?? '');
        $alamat_sekarang   = trim($_POST['alamat_sekarang'] ?? '');
        $no_telp_rumah     = trim($_POST['no_telp_rumah'] ?? '');
        $no_hp             = trim($_POST['no_hp'] ?? '');
        $alamat_ktp        = trim($_POST['alamat_ktp'] ?? '');
        $email             = trim($_POST['email'] ?? '');
        $tempat_lahir      = trim($_POST['tempat_lahir'] ?? '');
        $tgl_lahir         = !empty($_POST['tgl_lahir']) ? $_POST['tgl_lahir'] : null;
        $agama             = trim($_POST['agama'] ?? '');
        $kewarganegaraan   = trim($_POST['kewarganegaraan'] ?? 'Indonesia');
        $jenis_kelamin     = trim($_POST['jenis_kelamin'] ?? 'Pria');
        $tinggi_cm         = trim($_POST['tinggi_cm'] ?? '');
        $berat_kg          = trim($_POST['berat_kg'] ?? '');
        $gol_darah         = trim($_POST['gol_darah'] ?? '');
        $jabatan_dilamar   = trim($_POST['jabatan_dilamar'] ?? '');
        $status_perkawinan = trim($_POST['status_perkawinan'] ?? 'Tidak Kawin');

        // Susunan Keluarga Kandung
        $kel_kandung = [];
        $kk_nama = $_POST['kk_nama'] ?? [];
        for ($i = 0; $i < count($kk_nama); $i++) {
            $nm = trim($kk_nama[$i] ?? '');
            $tl = trim($_POST['kk_tgl_lahir'][$i] ?? '');
            $pk = trim($_POST['kk_pekerjaan'][$i] ?? '');
            $hb = trim($_POST['kk_hubungan'][$i] ?? '');
            $kt = trim($_POST['kk_keterangan'][$i] ?? '');
            if ($nm !== '' || $hb !== '' || $pk !== '') {
                $kel_kandung[] = [
                    'nama'       => $nm,
                    'tgl_lahir'  => $tl,
                    'pekerjaan'  => $pk,
                    'hubungan'   => $hb,
                    'keterangan' => $kt
                ];
            }
        }

        // Susunan Keluarga Saat Ini (Istri/Suami/Anak)
        $kel_inti = [];
        $ki_nama = $_POST['ki_nama'] ?? [];
        for ($i = 0; $i < count($ki_nama); $i++) {
            $nm = trim($ki_nama[$i] ?? '');
            $tl = trim($_POST['ki_tgl_lahir'][$i] ?? '');
            $pk = trim($_POST['ki_pekerjaan'][$i] ?? '');
            $hb = trim($_POST['ki_hubungan'][$i] ?? '');
            $kt = trim($_POST['ki_keterangan'][$i] ?? '');
            if ($nm !== '' || $hb !== '' || $pk !== '') {
                $kel_inti[] = [
                    'nama'       => $nm,
                    'tgl_lahir'  => $tl,
                    'pekerjaan'  => $pk,
                    'hubungan'   => $hb,
                    'keterangan' => $kt
                ];
            }
        }

        // Pendidikan
        $pendidikan = [];
        $edu_jenjang = $_POST['edu_jenjang'] ?? [];
        for ($i = 0; $i < count($edu_jenjang); $i++) {
            $pendidikan[] = [
                'jenjang'      => trim($edu_jenjang[$i] ?? ''),
                'nama_sekolah' => trim($_POST['edu_sekolah'][$i] ?? ''),
                'dari'         => trim($_POST['edu_dari'][$i] ?? ''),
                'sampai'       => trim($_POST['edu_sampai'][$i] ?? ''),
                'lulus_tahun'  => trim($_POST['edu_lulus'][$i] ?? ''),
                'jurusan'      => trim($_POST['edu_jurusan'][$i] ?? '')
            ];
        }

        // Pelatihan / Training
        $pelatihan = [];
        $tr_nama = $_POST['tr_nama'] ?? [];
        for ($i = 0; $i < count($tr_nama); $i++) {
            $nm = trim($tr_nama[$i] ?? '');
            $tg = trim($_POST['tr_tanggal'][$i] ?? '');
            $mb = trim($_POST['tr_masa_berlaku'][$i] ?? '');
            if ($nm !== '' || $tg !== '' || $mb !== '') {
                $pelatihan[] = [
                    'nama_pelatihan' => $nm,
                    'tgl_training'   => $tg,
                    'masa_berlaku'   => $mb
                ];
            }
        }

        // Pengalaman Kerja Sebelumnya (minimal 2 perusahaan)
        $pengalaman = [];
        $pk_perusahaan = $_POST['pk_perusahaan'] ?? [];
        for ($i = 0; $i < count($pk_perusahaan); $i++) {
            $pengalaman[] = [
                'perusahaan'      => trim($pk_perusahaan[$i] ?? ''),
                'periode'         => trim($_POST['pk_periode'][$i] ?? ''),
                'jabatan'         => trim($_POST['pk_jabatan'][$i] ?? ''),
                'job_desk'        => trim($_POST['pk_job_desk'][$i] ?? ''),
                'gaji_terakhir'   => trim($_POST['pk_gaji'][$i] ?? ''),
                'alasan_berhenti' => trim($_POST['pk_alasan'][$i] ?? ''),
                'referensi'       => trim($_POST['pk_referensi'][$i] ?? '')
            ];
        }

        // Kontak Darurat
        $darurat_nama     = trim($_POST['darurat_nama'] ?? '');
        $darurat_hubungan = trim($_POST['darurat_hubungan'] ?? '');
        $darurat_alamat   = trim($_POST['darurat_alamat'] ?? '');
        $darurat_telp     = trim($_POST['darurat_telp'] ?? '');

        // Sanak Saudara atau Teman di RS Kartika Husada Jatiasih
        $kerabat_rs = [];
        $kr_nama = $_POST['kr_nama'] ?? [];
        for ($i = 0; $i < count($kr_nama); $i++) {
            $nm = trim($kr_nama[$i] ?? '');
            $jb = trim($_POST['kr_jabatan'][$i] ?? '');
            $kt = trim($_POST['kr_keterangan'][$i] ?? '');
            if ($nm !== '' || $jb !== '') {
                $kerabat_rs[] = [
                    'nama'       => $nm,
                    'jabatan'    => $jb,
                    'keterangan' => $kt
                ];
            }
        }

        $gaji_diharapkan = trim($_POST['gaji_diharapkan'] ?? '');
        $tgl_ttd         = !empty($_POST['tgl_ttd']) ? $_POST['tgl_ttd'] : date('Y-m-d');
        $ttd_base64      = trim($_POST['ttd_base64'] ?? '');
        $status_seleksi  = trim($_POST['status_seleksi'] ?? 'Baru');
        $catatan_hrd     = trim($_POST['catatan_hrd'] ?? '');

        $json_kk = json_encode($kel_kandung, JSON_UNESCAPED_UNICODE);
        $json_ki = json_encode($kel_inti, JSON_UNESCAPED_UNICODE);
        $json_ed = json_encode($pendidikan, JSON_UNESCAPED_UNICODE);
        $json_tr = json_encode($pelatihan, JSON_UNESCAPED_UNICODE);
        $json_pk = json_encode($pengalaman, JSON_UNESCAPED_UNICODE);
        $json_kr = json_encode($kerabat_rs, JSON_UNESCAPED_UNICODE);

        if ($edit_id > 0) {
            $stmt_up = $conn->prepare("UPDATE hrd_pelamar SET
                tgl_melamar=?, nama_lengkap=?, nama_panggilan=?, suku=?, alamat_sekarang=?,
                no_telp_rumah=?, no_hp=?, alamat_ktp=?, email=?, tempat_lahir=?, tgl_lahir=?,
                agama=?, kewarganegaraan=?, jenis_kelamin=?, tinggi_cm=?, berat_kg=?, gol_darah=?,
                jabatan_dilamar=?, status_perkawinan=?, keluarga_kandung_json=?, keluarga_inti_json=?,
                pendidikan_json=?, pelatihan_json=?, pengalaman_kerja_json=?,
                darurat_nama=?, darurat_hubungan=?, darurat_alamat=?, darurat_telp=?,
                kerabat_rs_json=?, gaji_diharapkan=?, tgl_ttd=?, ttd_base64=?, status_seleksi=?, catatan_hrd=?
                WHERE id=?");
            $stmt_up->bind_param(
                "ssssssssssssssssssssssssssssssssssi",
                $tgl_melamar, $nama_lengkap, $nama_panggilan, $suku, $alamat_sekarang,
                $no_telp_rumah, $no_hp, $alamat_ktp, $email, $tempat_lahir, $tgl_lahir,
                $agama, $kewarganegaraan, $jenis_kelamin, $tinggi_cm, $berat_kg, $gol_darah,
                $jabatan_dilamar, $status_perkawinan, $json_kk, $json_ki,
                $json_ed, $json_tr, $json_pk,
                $darurat_nama, $darurat_hubungan, $darurat_alamat, $darurat_telp,
                $json_kr, $gaji_diharapkan, $tgl_ttd, $ttd_base64, $status_seleksi, $catatan_hrd,
                $edit_id
            );
            $stmt_up->execute();
            $stmt_up->close();
            $_SESSION['hrd_flash_msg']  = "Data pelamar <b>" . htmlspecialchars($nama_lengkap) . "</b> berhasil diperbarui.";
            $_SESSION['hrd_flash_type'] = "success";
            header("Location: ?tab=dashboard");
            exit;
        } else {
            $no_reg = "HRD-" . date('Ym') . "-" . strtoupper(substr(uniqid(), -4));
            $stmt_in = $conn->prepare("INSERT INTO hrd_pelamar (
                no_registrasi, tgl_melamar, nama_lengkap, nama_panggilan, suku, alamat_sekarang,
                no_telp_rumah, no_hp, alamat_ktp, email, tempat_lahir, tgl_lahir,
                agama, kewarganegaraan, jenis_kelamin, tinggi_cm, berat_kg, gol_darah,
                jabatan_dilamar, status_perkawinan, keluarga_kandung_json, keluarga_inti_json,
                pendidikan_json, pelatihan_json, pengalaman_kerja_json,
                darurat_nama, darurat_hubungan, darurat_alamat, darurat_telp,
                kerabat_rs_json, gaji_diharapkan, tgl_ttd, ttd_base64, status_seleksi, catatan_hrd
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt_in->bind_param(
                "sssssssssssssssssssssssssssssssssss",
                $no_reg, $tgl_melamar, $nama_lengkap, $nama_panggilan, $suku, $alamat_sekarang,
                $no_telp_rumah, $no_hp, $alamat_ktp, $email, $tempat_lahir, $tgl_lahir,
                $agama, $kewarganegaraan, $jenis_kelamin, $tinggi_cm, $berat_kg, $gol_darah,
                $jabatan_dilamar, $status_perkawinan, $json_kk, $json_ki,
                $json_ed, $json_tr, $json_pk,
                $darurat_nama, $darurat_hubungan, $darurat_alamat, $darurat_telp,
                $json_kr, $gaji_diharapkan, $tgl_ttd, $ttd_base64, $status_seleksi, $catatan_hrd
            );
            $stmt_in->execute();
            $new_id = $stmt_in->insert_id;
            $stmt_in->close();

            $_SESSION['hrd_flash_msg']  = "Formulir Daftar Riwayat Hidup Pelamar <b>" . htmlspecialchars($nama_lengkap) . "</b> (No. Reg: <b>$no_reg</b>) berhasil disimpan!";
            $_SESSION['hrd_flash_type'] = "success";
            if ($mode === 'pelamar') {
                header("Location: ?mode=pelamar&saved_id=" . $new_id);
            } else {
                header("Location: ?tab=dashboard");
            }
            exit;
        }
    }

    if ($post_action === 'update_status') {
        $id_pelamar     = (int)($_POST['id_pelamar'] ?? 0);
        $status_seleksi = trim($_POST['status_seleksi'] ?? 'Baru');
        $catatan_hrd    = trim($_POST['catatan_hrd'] ?? '');
        if ($id_pelamar > 0) {
            $stmt_st = $conn->prepare("UPDATE hrd_pelamar SET status_seleksi=?, catatan_hrd=? WHERE id=?");
            $stmt_st->bind_param("ssi", $status_seleksi, $catatan_hrd, $id_pelamar);
            $stmt_st->execute();
            $stmt_st->close();
            $_SESSION['hrd_flash_msg']  = "Status seleksi & catatan HRD berhasil diperbarui.";
            $_SESSION['hrd_flash_type'] = "success";
        }
        header("Location: ?tab=dashboard");
        exit;
    }

    if ($post_action === 'delete_pelamar') {
        $id_pelamar = (int)($_POST['id_pelamar'] ?? 0);
        if ($id_pelamar > 0) {
            $stmt_dl = $conn->prepare("DELETE FROM hrd_pelamar WHERE id=?");
            $stmt_dl->bind_param("i", $id_pelamar);
            $stmt_dl->execute();
            $stmt_dl->close();
            $_SESSION['hrd_flash_msg']  = "Data pelamar berhasil dihapus.";
            $_SESSION['hrd_flash_type'] = "warning";
        }
        header("Location: ?tab=dashboard");
        exit;
    }
}

// 4. MODE CETAK DRH 2 HALAMAN PERSIS PDF RS KARTIKA HUSADA JATIASIH
if ($action === 'cetak' || $action === 'cetak_kosong') {
    $cetak_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $p = null;
    if ($action === 'cetak' && $cetak_id > 0) {
        $res_p = $conn->query("SELECT * FROM hrd_pelamar WHERE id = $cetak_id LIMIT 1");
        if ($res_p) {
            $p = $res_p->fetch_assoc();
        }
    }

    $kk_list = $p ? (json_decode($p['keluarga_kandung_json'] ?? '[]', true) ?: []) : [];
    $ki_list = $p ? (json_decode($p['keluarga_inti_json'] ?? '[]', true) ?: []) : [];
    $ed_list = $p ? (json_decode($p['pendidikan_json'] ?? '[]', true) ?: []) : [];
    $tr_list = $p ? (json_decode($p['pelatihan_json'] ?? '[]', true) ?: []) : [];
    $pk_list = $p ? (json_decode($p['pengalaman_kerja_json'] ?? '[]', true) ?: []) : [];
    $kr_list = $p ? (json_decode($p['kerabat_rs_json'] ?? '[]', true) ?: []) : [];

    $edu_map = [
        'SD'                  => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'SLTP'                => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'SLTA'                => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'Akademi/Universitas' => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'Lainnya'             => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => '']
    ];
    foreach ($ed_list as $ed) {
        $j = $ed['jenjang'] ?? '';
        if (isset($edu_map[$j])) {
            $edu_map[$j] = $ed;
        }
    }

    $pk1 = $pk_list[0] ?? ['perusahaan' => '', 'periode' => '', 'jabatan' => '', 'job_desk' => '', 'gaji_terakhir' => '', 'alasan_berhenti' => '', 'referensi' => ''];
    $pk2 = $pk_list[1] ?? ['perusahaan' => '', 'periode' => '', 'jabatan' => '', 'job_desk' => '', 'gaji_terakhir' => '', 'alasan_berhenti' => '', 'referensi' => ''];

    $jk   = strtolower(trim($p['jenis_kelamin'] ?? ''));
    $stts = strtolower(trim($p['status_perkawinan'] ?? ''));
    $ttl  = '';
    if ($p) {
        $ttl = trim($p['tempat_lahir'] ?? '');
        if (!empty($p['tgl_lahir']) && $p['tgl_lahir'] !== '0000-00-00') {
            $ttl .= ($ttl ? ', ' : '') . date('d-m-Y', strtotime($p['tgl_lahir']));
        }
    }
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Cetak Daftar Riwayat Hidup Pelamar - <?= htmlspecialchars($p['nama_lengkap'] ?? 'Formulir Kosong') ?></title>
        <style>
            @page { size: A4 portrait; margin: 10mm 12mm; }
            body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; background: #e2e8f0; margin: 0; padding: 15px; }
            .print-toolbar { max-width: 210mm; margin: 0 auto 12px auto; background: #0f7541; color: #fff; padding: 10px 16px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #e67e22; }
            .print-toolbar a, .print-toolbar button { background: #fff; color: #0f7541; border: none; padding: 7px 14px; border-radius: 5px; font-weight: bold; font-size: 12px; cursor: pointer; text-decoration: none; display: inline-block; }
            .print-toolbar button.btn-orange { background: #e67e22; color: #fff; }
            .page-sheet { width: 210mm; min-height: 292mm; box-sizing: border-box; background: #fff; margin: 0 auto 18px auto; padding: 10mm 12mm; box-shadow: 0 4px 16px rgba(0,0,0,0.12); }
            .page-break { page-break-before: always; }
            .drh-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; }
            .rs-brand { display: flex; align-items: center; gap: 8px; }
            .rs-cross { width: 32px; height: 32px; position: relative; flex-shrink: 0; }
            .rs-cross::before, .rs-cross::after { content: ''; position: absolute; background: #1e9d57; border-radius: 2px; }
            .rs-cross::before { width: 12px; height: 32px; left: 10px; top: 0; }
            .rs-cross::after { width: 32px; height: 12px; left: 0; top: 10px; }
            .rs-cross-dot { position: absolute; width: 10px; height: 10px; background: #e67e22; right: 2px; top: 2px; z-index: 2; border-radius: 2px; }
            .rs-name { color: #1e9d57; font-weight: 800; font-size: 13px; line-height: 1.15; }
            .rs-name span { font-weight: 600; font-size: 12px; display: block; }
            .drh-title { font-weight: bold; font-size: 12px; text-transform: uppercase; text-align: center; flex: 1; padding-right: 90px; }
            table.drh-tbl { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
            table.drh-tbl th, table.drh-tbl td { border: 1px solid #000; padding: 3.5px 6px; font-size: 10.5px; vertical-align: middle; height: 17px; }
            table.drh-tbl th { font-weight: normal; text-align: center; }
            .sec-title { text-align: center; font-size: 11px; margin: 10px 0 4px 0; line-height: 1.3; }
            .val-text { font-weight: bold; color: #000; }
            @media print {
                body { background: #fff; padding: 0; }
                .print-toolbar { display: none !important; }
                .page-sheet { width: 100%; min-height: auto; margin: 0; padding: 0; box-shadow: none; }
            }
        </style>
    </head>
    <body>

    <div class="print-toolbar">
        <div>
            <strong>FORMULIR DAFTAR RIWAYAT HIDUP PELAMAR</strong>
            <?= $p ? ' — ' . htmlspecialchars($p['nama_lengkap']) . ' (' . htmlspecialchars($p['no_registrasi']) . ')' : ' (Formulir Kosong)' ?>
        </div>
        <div style="display:flex; gap:8px;">
            <button type="button" class="btn-orange" onclick="window.print()">Cetak / Simpan PDF (2 Halaman)</button>
            <a href="?tab=dashboard">Kembali ke Dashboard HRD</a>
        </div>
    </div>

    <!-- ==================== HALAMAN 1 ==================== -->
    <div class="page-sheet">
        <div class="drh-header">
            <div class="rs-brand">
                <div class="rs-cross"><div class="rs-cross-dot"></div></div>
                <div class="rs-name">
                    RS. KARTIKA HUSADA
                    <span>Jatiasih - Bekasi</span>
                </div>
            </div>
            <div class="drh-title">DAFTAR RIWAYAT HIDUP PELAMAR</div>
        </div>

        <!-- TABEL BIODATA UTAMA -->
        <table class="drh-tbl">
            <tr>
                <td colspan="4">Nama Lengkap (dengan huruf cetak) : <span class="val-text"><?= htmlspecialchars($p['nama_lengkap'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td width="42%">Nama Panggilan : <span class="val-text"><?= htmlspecialchars($p['nama_panggilan'] ?? '') ?></span></td>
                <td colspan="3">Suku : <span class="val-text"><?= htmlspecialchars($p['suku'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td>Alamat Sekarang : <span class="val-text"><?= htmlspecialchars($p['alamat_sekarang'] ?? '') ?></span></td>
                <td colspan="3">No Telp Rumah : <span class="val-text"><?= htmlspecialchars($p['no_telp_rumah'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td></td>
                <td colspan="3">No HP : <span class="val-text"><?= htmlspecialchars($p['no_hp'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td>Alamat sesuai KTP : <span class="val-text"><?= htmlspecialchars($p['alamat_ktp'] ?? '') ?></span></td>
                <td colspan="3">Alamat email : <span class="val-text"><?= htmlspecialchars($p['email'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td></td>
                <td colspan="3"></td>
            </tr>
            <tr>
                <td>Tempat &amp; Tanggal Lahir : <span class="val-text"><?= htmlspecialchars($ttl) ?></span></td>
                <td width="16%">Agama : <span class="val-text"><?= htmlspecialchars($p['agama'] ?? '') ?></span></td>
                <td colspan="2">Kewarganegaraan : <span class="val-text"><?= htmlspecialchars($p['kewarganegaraan'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td colspan="2"></td>
            </tr>
            <tr>
                <td>Jenis Kelamin :</td>
                <td>Tinggi : <span class="val-text"><?= htmlspecialchars($p['tinggi_cm'] ?? '') ?></span> cm</td>
                <td width="13%">Berat : <span class="val-text"><?= htmlspecialchars($p['berat_kg'] ?? '') ?></span> kg</td>
                <td>Gol Darah : <span class="val-text"><?= htmlspecialchars($p['gol_darah'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td style="padding-left:28px;">
                    ( <?= ($p && $jk === 'pria') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) pria
                    &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                    ( <?= ($p && $jk === 'wanita') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) wanita
                </td>
                <td colspan="3"></td>
            </tr>
            <tr>
                <td colspan="4">Jabatan/Jenis Pekerjaan yang di lamar : <span class="val-text"><?= htmlspecialchars($p['jabatan_dilamar'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td colspan="4">Status Perkawinan :</td>
            </tr>
            <tr>
                <td colspan="4" style="padding-left:70px;">
                    ( <?= ($p && $stts === 'tidak kawin') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) Tidak Kawin
                    &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                    ( <?= ($p && $stts === 'kawin') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) Kawin
                    &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                    ( <?= ($p && $stts === 'janda') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) Janda
                    &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                    ( <?= ($p && $stts === 'duda') ? '<b>&check;</b>' : '&nbsp;&nbsp;' ?> ) Duda
                </td>
            </tr>
        </table>

        <!-- SUSUNAN KELUARGA KANDUNG -->
        <div class="sec-title">
            SUSUNAN KELUARGA KANDUNG<br>
            (orang tua/kakak/adik)
        </div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="6%">No</th>
                    <th width="22%">Nama</th>
                    <th width="15%">Tanggal lahir</th>
                    <th width="16%">Pekerjaan</th>
                    <th width="17%">Hubungan Keluarga</th>
                    <th width="24%">Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < 9; $i++):
                    $row_kk = $kk_list[$i] ?? null;
                ?>
                <tr>
                    <td style="text-align:center;"><?= $row_kk ? ($i + 1) : '' ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_kk['nama'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_kk['tgl_lahir'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_kk['pekerjaan'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_kk['hubungan'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_kk['keterangan'] ?? '') ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <!-- SUSUNAN KELUARGA SAAT INI -->
        <div class="sec-title">
            SUSUNAN KELUARGA SAAT INI<br>
            (istri/suami/anak)
        </div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="6%">No</th>
                    <th width="22%">Nama</th>
                    <th width="15%">Tanggal lahir</th>
                    <th width="16%">Pekerjaan</th>
                    <th width="17%">Hubungan Keluarga</th>
                    <th width="24%">Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < 5; $i++):
                    $row_ki = $ki_list[$i] ?? null;
                ?>
                <tr>
                    <td style="text-align:center;"><?= $row_ki ? ($i + 1) : '' ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_ki['nama'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_ki['tgl_lahir'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_ki['pekerjaan'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_ki['hubungan'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_ki['keterangan'] ?? '') ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <!-- PENDIDIKAN -->
        <div class="sec-title">PENDIDIKAN</div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="42%">Nama Sekolah</th>
                    <th width="9%">Dari</th>
                    <th width="9%">Sampai</th>
                    <th width="12%">Lulus Tahun</th>
                    <th width="28%">Jurusan</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $jenjang_labels = [
                    'SD'                  => 'SD : ',
                    'SLTP'                => 'SLTP : ',
                    'SLTA'                => 'SLTA : ',
                    'Akademi/Universitas' => 'Akademi/Universitas : ',
                    'Lainnya'             => ''
                ];
                foreach ($jenjang_labels as $k_jen => $lbl_jen):
                    $ed_item = $edu_map[$k_jen];
                ?>
                <tr>
                    <td><?= $lbl_jen ?><span class="val-text"><?= htmlspecialchars($ed_item['nama_sekolah'] ?? '') ?></span></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($ed_item['dari'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($ed_item['sampai'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($ed_item['lulus_tahun'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($ed_item['jurusan'] ?? '') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <!-- PELATIHAN/TRAINING YANG SUDAH DIIKUTI -->
        <div class="sec-title">PELATIHAN/TRAINING YANG SUDAH DIIKUTI</div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="50%">Pelatihan/Training</th>
                    <th width="20%">Tanggal Training</th>
                    <th width="30%">Masa Berlaku Training</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < 4; $i++):
                    $row_tr = $tr_list[$i] ?? null;
                ?>
                <tr>
                    <td class="val-text"><?= htmlspecialchars($row_tr['nama_pelatihan'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_tr['tgl_training'] ?? '') ?></td>
                    <td style="text-align:center;" class="val-text"><?= htmlspecialchars($row_tr['masa_berlaku'] ?? '') ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>

    <!-- ==================== HALAMAN 2 ==================== -->
    <div class="page-sheet page-break">
        <div class="sec-title" style="margin-top:0;">
            PENGALAMAN KERJA SEBELUMNYA<br>
            (minimal 2 perusahaan dari pekerjaan terakhir)
        </div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="50%">Nama Perusahaan/Dari/Sampai/Job Disk</th>
                    <th width="50%">Nama Perusahaan/Dari/Sampai/Job Disk</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Perusahaan : <span class="val-text"><?= htmlspecialchars($pk1['perusahaan'] ?? '') ?></span></td>
                    <td>Perusahaan : <span class="val-text"><?= htmlspecialchars($pk2['perusahaan'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Tanggal/Bulan/Tahun : <span class="val-text"><?= htmlspecialchars($pk1['periode'] ?? '') ?></span></td>
                    <td>Tanggal/Bulan/Tahun : <span class="val-text"><?= htmlspecialchars($pk2['periode'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Jabatan : <span class="val-text"><?= htmlspecialchars($pk1['jabatan'] ?? '') ?></span></td>
                    <td>Jabatan : <span class="val-text"><?= htmlspecialchars($pk2['jabatan'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Job disk : <span class="val-text"><?= htmlspecialchars($pk1['job_desk'] ?? '') ?></span></td>
                    <td>Job disk : <span class="val-text"><?= htmlspecialchars($pk2['job_desk'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Range salary/gaji terakhir : <span class="val-text"><?= htmlspecialchars($pk1['gaji_terakhir'] ?? '') ?></span></td>
                    <td>Range salary/gaji terakhir : <span class="val-text"><?= htmlspecialchars($pk2['gaji_terakhir'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Alasan berhenti : <span class="val-text"><?= htmlspecialchars($pk1['alasan_berhenti'] ?? '') ?></span></td>
                    <td>Alasan berhenti : <span class="val-text"><?= htmlspecialchars($pk2['alasan_berhenti'] ?? '') ?></span></td>
                </tr>
                <tr><td></td><td></td></tr>
                <tr><td></td><td></td></tr>
                <tr>
                    <td>Keterangan pengalaman kerja dapat diminta kepada :</td>
                    <td>Keterangan pengalaman kerja dapat diminta kepada :</td>
                </tr>
                <tr>
                    <td class="val-text"><?= htmlspecialchars($pk1['referensi'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($pk2['referensi'] ?? '') ?></td>
                </tr>
                <tr><td></td><td></td></tr>
            </tbody>
        </table>

        <!-- KONTAK DARURAT -->
        <div style="margin: 14px 0 5px 0; font-size:11px;">
            DALAM HAL DARURAT HARAP MENGHUBUNGI (kelg/kerabat yang tidak serumah):
        </div>
        <table class="drh-tbl">
            <tr>
                <td width="28%">Nama Lengkap : <span class="val-text"><?= htmlspecialchars($p['darurat_nama'] ?? '') ?></span></td>
                <td width="22%" style="text-align:center;">Hubungan</td>
                <td width="50%">Alamat : <span class="val-text"><?= htmlspecialchars($p['darurat_alamat'] ?? '') ?></span></td>
            </tr>
            <tr>
                <td></td>
                <td style="text-align:center;" class="val-text"><?= htmlspecialchars($p['darurat_hubungan'] ?? '') ?></td>
                <td></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td>No. telp rumah/HP : <span class="val-text"><?= htmlspecialchars($p['darurat_telp'] ?? '') ?></span></td>
            </tr>
        </table>

        <!-- SANAK SAUDARA ATAU TEMAN DI RS -->
        <div style="margin: 14px 0 5px 0; font-size:11px;">
            SANAK SAUDARA ATAU TEMAN DI RSIA KARTIKA HUSADA JATIASIH :
        </div>
        <table class="drh-tbl">
            <thead>
                <tr>
                    <th width="42%">Nama</th>
                    <th width="22%">Jabatan</th>
                    <th width="36%"></th>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < 2; $i++):
                    $row_kr = $kr_list[$i] ?? null;
                ?>
                <tr>
                    <td class="val-text"><?= htmlspecialchars($row_kr['nama'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_kr['jabatan'] ?? '') ?></td>
                    <td class="val-text"><?= htmlspecialchars($row_kr['keterangan'] ?? '') ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <!-- GAJI DAN PERSYARATAN KERJA YANG DIHARAPKAN -->
        <table class="drh-tbl" style="margin-top:14px;">
            <tr>
                <td>GAJI DAN PERSYARATAN KERJA YANG DIHARAPKAN :</td>
            </tr>
            <tr>
                <td class="val-text"><?= htmlspecialchars($p['gaji_diharapkan'] ?? '') ?></td>
            </tr>
            <tr>
                <td></td>
            </tr>
        </table>

        <!-- PERNYATAAN & TANDA TANGAN -->
        <div style="margin: 14px 0 8px 0; font-size: 10.5px; line-height: 1.6;">
            KETERANGAN DIATAS SAYA BERIKAN DENGAN SEBENAR-BENARNYA DAN DAPAT PERTANGGUNGJAWABKAN<br>
            DENGAN INI SAYA MENYATAKAN BERSEDIA DITEMPATKAN PADA UNIT/JABATAN MANAPUN SESUAI DENGAN<br>
            PENDIDIKAN DAN STANDAR KOMPETENSI YANG SAYA MILIKI
        </div>

        <table class="drh-tbl">
            <tr>
                <td width="45%">NAMA LENGKAP PELAMAR</td>
                <td width="55%">TANDA TANGAN PELAMAR/TANGGAL TANDA TANGAN</td>
            </tr>
            <tr>
                <td style="height:75px; vertical-align:bottom; font-weight:bold; font-size:12px;">
                    <?= htmlspecialchars($p['nama_lengkap'] ?? '') ?>
                </td>
                <td style="height:75px; vertical-align:middle; text-align:center;">
                    <?php if (!empty($p['ttd_base64'])): ?>
                        <img src="<?= htmlspecialchars($p['ttd_base64']) ?>" alt="Tanda Tangan" style="max-height:55px; max-width:200px; display:block; margin:0 auto;">
                    <?php endif; ?>
                    <?php if (!empty($p['tgl_ttd']) && $p['tgl_ttd'] !== '0000-00-00'): ?>
                        <div style="font-size:10px; margin-top:4px;">Jatiasih, <?= date('d/m/Y', strtotime($p['tgl_ttd'])) ?></div>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>

    </body>
    </html>
    <?php
    exit;
}

// 5. FILTER & QUERY DATA PELAMAR (UNTUK DASHBOARD & EXPORT EXCEL)
$tgl_awal       = $_GET['tgl_awal'] ?? date('Y-01-01');
$tgl_akhir      = $_GET['tgl_akhir'] ?? date('Y-m-d');
$f_jabatan      = trim($_GET['f_jabatan'] ?? '');
$f_status       = trim($_GET['f_status'] ?? '');
$keyword        = trim($_GET['keyword'] ?? '');
$isExcel        = ($action === 'excel');
$limit          = 15;
$page           = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset         = ($page - 1) * $limit;

if ($isExcel) {
    header("Content-type: application/vnd-ms-excel");
    header("Content-Disposition: attachment; filename=Data_Pelamar_HRD_RSKHJ_" . date('YmdHis') . ".xls");
    header("Pragma: no-cache");
    header("Expires: 0");
}

$where = ["tgl_melamar BETWEEN ? AND ?"];
$params = [$tgl_awal, $tgl_akhir];
$types = "ss";

if ($f_jabatan !== '') {
    $where[] = "jabatan_dilamar = ?";
    $params[] = $f_jabatan;
    $types .= "s";
}
if ($f_status !== '') {
    $where[] = "status_seleksi = ?";
    $params[] = $f_status;
    $types .= "s";
}
if ($keyword !== '') {
    $where[] = "(nama_lengkap LIKE ? OR no_registrasi LIKE ? OR no_hp LIKE ? OR email LIKE ? OR jabatan_dilamar LIKE ?)";
    $lk = "%$keyword%";
    array_push($params, $lk, $lk, $lk, $lk, $lk);
    $types .= "sssss";
}
$where_sql = implode(" AND ", $where);

// Hitung Statistik Kartu
$stat_total     = 0;
$stat_baru      = 0;
$stat_proses    = 0;
$stat_diterima  = 0;
$stat_ditolak   = 0;

$res_stat = $conn->query("SELECT
    COUNT(*) AS total,
    SUM(CASE WHEN status_seleksi IN ('Baru', 'Screening Berkas') THEN 1 ELSE 0 END) AS baru,
    SUM(CASE WHEN status_seleksi IN ('Psikotes / Tes Tulis', 'Interview HRD', 'Interview User', 'MCU') THEN 1 ELSE 0 END) AS proses,
    SUM(CASE WHEN status_seleksi = 'Diterima' THEN 1 ELSE 0 END) AS diterima,
    SUM(CASE WHEN status_seleksi = 'Ditolak' THEN 1 ELSE 0 END) AS ditolak
FROM hrd_pelamar");
if ($res_stat && ($rs = $res_stat->fetch_assoc())) {
    $stat_total    = (int)($rs['total'] ?? 0);
    $stat_baru     = (int)($rs['baru'] ?? 0);
    $stat_proses   = (int)($rs['proses'] ?? 0);
    $stat_diterima = (int)($rs['diterima'] ?? 0);
    $stat_ditolak  = (int)($rs['ditolak'] ?? 0);
}

// Hitung Total Filter & Ambil Daftar Pelamar
$total_filtered = 0;
$stmt_cnt = $conn->prepare("SELECT COUNT(*) AS cnt FROM hrd_pelamar WHERE $where_sql");
if ($stmt_cnt) {
    $stmt_cnt->bind_param($types, ...$params);
    $stmt_cnt->execute();
    if ($rc = $stmt_cnt->get_result()->fetch_assoc()) {
        $total_filtered = (int)($rc['cnt'] ?? 0);
    }
    $stmt_cnt->close();
}

$total_pages = max(1, (int)ceil($total_filtered / $limit));
if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}
$limit_sql = $isExcel ? "" : "LIMIT $limit OFFSET $offset";

$pelamar_rows = [];
$stmt_list = $conn->prepare("SELECT * FROM hrd_pelamar WHERE $where_sql ORDER BY tgl_melamar DESC, id DESC $limit_sql");
if ($stmt_list) {
    $stmt_list->bind_param($types, ...$params);
    $stmt_list->execute();
    $res_list = $stmt_list->get_result();
    while ($rl = $res_list->fetch_assoc()) {
        $pelamar_rows[] = $rl;
    }
    $stmt_list->close();
}

// Ambil Data Pelamar jika sedang Mode Edit
$edit_data = null;
$edit_id = isset($_GET['edit_id']) ? (int)$_GET['edit_id'] : 0;
if ($edit_id > 0) {
    $res_ed = $conn->query("SELECT * FROM hrd_pelamar WHERE id = $edit_id LIMIT 1");
    if ($res_ed && ($edit_data = $res_ed->fetch_assoc())) {
        $tab = 'form';
    }
}

// Daftar Jabatan Unik untuk Filter
$list_jabatan = [];
$res_jab = $conn->query("SELECT DISTINCT jabatan_dilamar FROM hrd_pelamar WHERE jabatan_dilamar != '' ORDER BY jabatan_dilamar ASC");
if ($res_jab) {
    while ($rj = $res_jab->fetch_assoc()) {
        $list_jabatan[] = $rj['jabatan_dilamar'];
    }
}

function badge_status_hrd($status) {
    $map = [
        'Baru'                 => ['bg' => '#e0f2fe', 'color' => '#0369a1'],
        'Screening Berkas'     => ['bg' => '#fef3c7', 'color' => '#b45309'],
        'Psikotes / Tes Tulis' => ['bg' => '#f3e8ff', 'color' => '#7e22ce'],
        'Interview HRD'        => ['bg' => '#ffedd5', 'color' => '#c2410c'],
        'Interview User'       => ['bg' => '#fae8ff', 'color' => '#a21caf'],
        'MCU'                  => ['bg' => '#dcfce7', 'color' => '#15803d'],
        'Diterima'             => ['bg' => '#0f7541', 'color' => '#ffffff'],
        'Ditolak'              => ['bg' => '#fee2e2', 'color' => '#b91c1c'],
    ];
    $st = $map[$status] ?? ['bg' => '#f1f5f9', 'color' => '#475569'];
    return "<span style='display:inline-block; padding:4px 10px; border-radius:12px; font-weight:700; font-size:10.5px; background:{$st['bg']}; color:{$st['color']};'>" . htmlspecialchars($status) . "</span>";
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistem Rekruitmen HRD - RS Kartika Husada Jatiasih</title>
    <?php if (!$isExcel): ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --kh-hijau: #0f7541;
            --kh-hijau-dark: #0b5730;
            --kh-oranye: #e67e22;
            --kh-oranye-dark: #d35400;
        }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f4f7f5; margin: 0; padding: 20px; font-size: 12px; color: #333; }
        .container { max-width: 1440px; margin: 0 auto; background: #fff; padding: 0 22px 24px 22px; border-radius: 12px; box-shadow: 0 6px 20px rgba(15, 117, 65, 0.08); border: 1px solid #dce5df; overflow: hidden; }
        .header-banner { background: linear-gradient(135deg, var(--kh-hijau) 0%, var(--kh-hijau-dark) 100%); color: #fff; margin: 0 -22px 18px -22px; padding: 18px 24px; border-bottom: 4px solid var(--kh-oranye); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .header-banner h2 { margin: 0; font-size: 19px; letter-spacing: 0.7px; text-transform: uppercase; }
        .header-banner h3 { margin: 4px 0 0 0; font-size: 13px; color: #ffe0b2; font-weight: 600; }
        .header-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-top { background: rgba(255,255,255,0.15); color: #fff; border: 1px solid rgba(255,255,255,0.35); padding: 8px 14px; border-radius: 6px; font-weight: 700; font-size: 11px; text-decoration: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: 0.2s; }
        .btn-top:hover { background: var(--kh-oranye); border-color: var(--kh-oranye); color: #fff; }
        .stat-cards-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 12px; margin-bottom: 18px; }
        .stat-card { background: #fff; border: 1px solid #d4ede1; border-radius: 10px; padding: 13px 15px; display: flex; align-items: center; gap: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); }
        .stat-icon { width: 42px; height: 42px; border-radius: 8px; background: #e2f7ec; color: var(--kh-hijau); display: flex; align-items: center; justify-content: center; font-size: 17px; flex-shrink: 0; }
        .stat-label { font-size: 10px; font-weight: 700; color: #6b8577; text-transform: uppercase; }
        .stat-val { font-size: 20px; font-weight: 800; color: #094f2b; line-height: 1.2; margin-top: 2px; }
        .stat-sub { font-size: 10.5px; color: #6b8577; margin-top: 2px; }
        .tab-nav { display: flex; gap: 8px; border-bottom: 3px solid var(--kh-hijau); margin-bottom: 18px; }
        .tab-btn { background: #e8f5e9; color: var(--kh-hijau); border: 1px solid #b7e1cd; border-bottom: none; padding: 10px 20px; border-radius: 8px 8px 0 0; font-weight: 700; font-size: 12px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; text-transform: uppercase; }
        .tab-btn.active { background: var(--kh-hijau); color: #fff; border-color: var(--kh-hijau); }
        .tab-pane { display: none; }
        .tab-pane.active { display: block; }
        .filter-box { background: #fff; padding: 14px; border-radius: 8px; margin-bottom: 16px; border: 1px solid #e0e6ed; border-top: 3px solid var(--kh-oranye); }
        .filter-row { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
        .f-group { display: flex; flex-direction: column; gap: 4px; }
        .f-group label { font-weight: 700; font-size: 10px; color: var(--kh-hijau); text-transform: uppercase; }
        input, select, textarea, button { padding: 8px 10px; border-radius: 5px; border: 1px solid #cbd5e1; font-size: 12px; font-family: inherit; outline: none; }
        input:focus, select:focus, textarea:focus { border-color: var(--kh-oranye); box-shadow: 0 0 0 2px rgba(230, 126, 34, 0.15); }
        .btn-hijau { background: var(--kh-hijau); color: #fff; border: none; font-weight: 700; cursor: pointer; padding: 8px 16px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-hijau:hover { background: var(--kh-hijau-dark); color: #fff; }
        .btn-oranye { background: var(--kh-oranye); color: #fff; border: none; font-weight: 700; cursor: pointer; padding: 8px 16px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-oranye:hover { background: var(--kh-oranye-dark); color: #fff; }
        .btn-sm { padding: 5px 9px; font-size: 11px; border-radius: 4px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; border: none; }
        .table-wrap { overflow-x: auto; border: 1px solid #dce5df; border-radius: 8px; }
        table.data-tbl { width: 100%; border-collapse: collapse; }
        table.data-tbl thead th { background: var(--kh-hijau); color: #fff; padding: 11px 8px; border: 1px solid var(--kh-hijau-dark); border-bottom: 3px solid var(--kh-oranye); text-align: center; font-size: 11px; text-transform: uppercase; }
        table.data-tbl tbody td { padding: 9px 8px; border: 1px solid #e9ecef; vertical-align: middle; font-size: 11.5px; }
        table.data-tbl tbody tr:hover td { background: #f9fbf9; }
        .pagination-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 15px; padding: 12px 15px; background: #fff; border: 1px solid #e0e6ed; border-left: 4px solid var(--kh-oranye); border-radius: 6px; flex-wrap: wrap; gap: 10px; }
        .pagination-info { font-size: 12px; color: var(--kh-hijau); font-weight: 700; }
        .pagination-links { display: flex; gap: 6px; align-items: center; }
        .page-btn { padding: 6px 12px; border: 1px solid var(--kh-hijau); border-radius: 5px; text-decoration: none; color: var(--kh-hijau); font-weight: 700; font-size: 11px; background: #fff; }
        .page-btn.active { background: var(--kh-oranye); border-color: var(--kh-oranye); color: #fff; }
        .page-btn.disabled { border-color: #cbd5e1; color: #94a3b8; pointer-events: none; background: #f8fafc; }
        /* Form DRH Section Cards */
        .drh-card { background: #fff; border: 1px solid #dce5df; border-top: 3px solid var(--kh-hijau); border-radius: 8px; padding: 16px; margin-bottom: 18px; box-shadow: 0 2px 6px rgba(0,0,0,0.02); }
        .drh-card-oranye { border-top-color: var(--kh-oranye); }
        .drh-card-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 14px; }
        .drh-card-title { font-size: 13px; font-weight: 800; color: var(--kh-hijau); text-transform: uppercase; margin: 0; display: flex; align-items: center; gap: 8px; }
        .form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .form-grid-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; }
        .form-grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
        .form-field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 8px; }
        .form-field label { font-weight: 700; font-size: 11px; color: #1e293b; }
        .form-field label span.req { color: #dc2626; }
        table.form-tbl { width: 100%; border-collapse: collapse; }
        table.form-tbl th { background: #e8f5e9; color: var(--kh-hijau); padding: 8px; border: 1px solid #b7e1cd; font-size: 11px; text-transform: uppercase; text-align: center; }
        table.form-tbl td { padding: 6px; border: 1px solid #dce5df; }
        table.form-tbl input { width: 100%; }
        .sig-pad-wrap { border: 2px dashed #94a3b8; border-radius: 8px; background: #fffdf9; padding: 8px; text-align: center; }
        canvas#sig-canvas { border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: crosshair; touch-action: none; }
        .flash-alert { padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: 600; display: flex; justify-content: space-between; align-items: center; }
        .flash-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; border-left: 5px solid #0f7541; }
        .flash-warning { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; border-left: 5px solid #e67e22; }
        /* Modal Status */
        .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.45); z-index: 999; align-items: center; justify-content: center; }
        .modal-overlay.show { display: flex; }
        .modal-box { background: #fff; width: 100%; max-width: 480px; border-radius: 10px; overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.2); border-top: 4px solid var(--kh-oranye); }
        .modal-head { background: var(--kh-hijau); color: #fff; padding: 14px 18px; font-weight: 700; font-size: 14px; display: flex; justify-content: space-between; align-items: center; }
        .modal-body { padding: 18px; }
        @media (max-width: 992px) {
            .stat-cards-grid { grid-template-columns: repeat(2, 1fr); }
            .form-grid-2, .form-grid-3, .form-grid-4 { grid-template-columns: 1fr; }
        }
    </style>
    <?php endif; ?>
</head>
<body>

<?php if ($isExcel): ?>
    <table border="1" cellpadding="5" cellspacing="0">
        <thead>
            <tr>
                <th colspan="13" style="background:#0F7541; color:#fff; font-size:15px;">REKAPITULASI DATA PELAMAR HRD - RS KARTIKA HUSADA JATIASIH</th>
            </tr>
            <tr>
                <th colspan="13" style="text-align:center;">Periode Melamar: <?= htmlspecialchars($tgl_awal) ?> s/d <?= htmlspecialchars($tgl_akhir) ?></th>
            </tr>
            <tr style="background:#0F7541; color:#fff;">
                <th>No</th>
                <th>No. Registrasi</th>
                <th>Tgl Melamar</th>
                <th>Nama Lengkap</th>
                <th>Panggilan</th>
                <th>JK</th>
                <th>Tempat, Tgl Lahir</th>
                <th>Jabatan Dilamar</th>
                <th>Status Perkawinan</th>
                <th>No. HP</th>
                <th>Email</th>
                <th>Gaji Diharapkan</th>
                <th>Status Seleksi</th>
            </tr>
        </thead>
        <tbody>
            <?php $no_ex = 1; foreach ($pelamar_rows as $pr): ?>
            <tr>
                <td style="text-align:center;"><?= $no_ex++ ?></td>
                <td><?= htmlspecialchars($pr['no_registrasi']) ?></td>
                <td><?= date('d/m/Y', strtotime($pr['tgl_melamar'])) ?></td>
                <td><?= htmlspecialchars($pr['nama_lengkap']) ?></td>
                <td><?= htmlspecialchars($pr['nama_panggilan']) ?></td>
                <td><?= htmlspecialchars($pr['jenis_kelamin']) ?></td>
                <td><?= htmlspecialchars($pr['tempat_lahir'] . ($pr['tgl_lahir'] ? ', ' . date('d/m/Y', strtotime($pr['tgl_lahir'])) : '')) ?></td>
                <td><?= htmlspecialchars($pr['jabatan_dilamar']) ?></td>
                <td><?= htmlspecialchars($pr['status_perkawinan']) ?></td>
                <td style="mso-number-format:'\@';"><?= htmlspecialchars($pr['no_hp']) ?></td>
                <td><?= htmlspecialchars($pr['email']) ?></td>
                <td><?= htmlspecialchars($pr['gaji_diharapkan']) ?></td>
                <td><?= htmlspecialchars($pr['status_seleksi']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php exit; endif; ?>

<div class="container">
    <div class="header-banner">
        <div>
            <h2><i class="fa-solid fa-user-tie"></i> RS KARTIKA HUSADA JATIASIH - BEKASI</h2>
            <h3>SISTEM REKRUITMEN HRD &amp; DAFTAR RIWAYAT HIDUP PELAMAR</h3>
        </div>
        <div class="header-actions">
            <?php if ($mode !== 'pelamar'): ?>
                <a href="?action=cetak_kosong" target="_blank" class="btn-top">
                    <i class="fa-solid fa-print"></i> Cetak Formulir Kosong (2 Hal)
                </a>
                <a href="?mode=pelamar" target="_blank" class="btn-top">
                    <i class="fa-solid fa-up-right-from-square"></i> Mode Pengisian Mandiri Pelamar
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash_msg): ?>
    <div class="flash-alert <?= $flash_type === 'warning' ? 'flash-warning' : 'flash-success' ?>">
        <div><i class="fa-solid fa-circle-check"></i> <?= $flash_msg ?></div>
        <?php if ($mode === 'pelamar' && !empty($_GET['saved_id'])): ?>
            <a href="?action=cetak&id=<?= (int)$_GET['saved_id'] ?>" target="_blank" class="btn-hijau">
                <i class="fa-solid fa-print"></i> Cetak Bukti Daftar Riwayat Hidup (PDF)
            </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($mode !== 'pelamar'): ?>
    <!-- KARTU STATISTIK HRD -->
    <div class="stat-cards-grid">
        <div class="stat-card">
            <div class="stat-icon"><i class="fa-solid fa-users"></i></div>
            <div>
                <div class="stat-label">Total Pelamar</div>
                <div class="stat-val"><?= number_format($stat_total, 0, ',', '.') ?></div>
                <div class="stat-sub">Seluruh database kandidat</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="background:#e0f2fe; color:#0369a1;"><i class="fa-solid fa-file-circle-plus"></i></div>
            <div>
                <div class="stat-label">Baru / Screening</div>
                <div class="stat-val"><?= number_format($stat_baru, 0, ',', '.') ?></div>
                <div class="stat-sub">Menunggu seleksi berkas</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="background:#ffedd5; color:#c2410c;"><i class="fa-solid fa-comments"></i></div>
            <div>
                <div class="stat-label">Tes &amp; Interview</div>
                <div class="stat-val"><?= number_format($stat_proses, 0, ',', '.') ?></div>
                <div class="stat-sub">Psikotes / Interview / MCU</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="background:#dcfce7; color:#0f7541;"><i class="fa-solid fa-user-check"></i></div>
            <div>
                <div class="stat-label">Diterima</div>
                <div class="stat-val"><?= number_format($stat_diterima, 0, ',', '.') ?></div>
                <div class="stat-sub">Lolos seleksi rekruitmen</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="background:#fee2e2; color:#b91c1c;"><i class="fa-solid fa-user-xmark"></i></div>
            <div>
                <div class="stat-label">Tidak Lolos</div>
                <div class="stat-val"><?= number_format($stat_ditolak, 0, ',', '.') ?></div>
                <div class="stat-sub">Belum memenuhi kriteria</div>
            </div>
        </div>
    </div>

    <!-- TAB NAVIGASI HRD -->
    <div class="tab-nav">
        <a href="?tab=dashboard" class="tab-btn <?= $tab === 'dashboard' ? 'active' : '' ?>">
            <i class="fa-solid fa-table-list"></i> DATA &amp; SELEKSI PELAMAR HRD
        </a>
        <a href="?tab=form" class="tab-btn <?= $tab === 'form' ? 'active' : '' ?>">
            <i class="fa-solid fa-file-signature"></i> <?= $edit_data ? 'EDIT DAFTAR RIWAYAT HIDUP PELAMAR' : 'INPUT FORMULIR RIWAYAT HIDUP PELAMAR BARU' ?>
        </a>
    </div>
    <?php endif; ?>

    <!-- ==================== TAB 1: DASHBOARD DATA PELAMAR HRD ==================== -->
    <?php if ($mode !== 'pelamar'): ?>
    <div class="tab-pane <?= $tab === 'dashboard' ? 'active' : '' ?>">
        <div class="filter-box">
            <form method="GET">
                <input type="hidden" name="tab" value="dashboard">
                <div class="filter-row">
                    <div class="f-group">
                        <label>PERIODE MELAMAR</label>
                        <div>
                            <input type="date" name="tgl_awal" value="<?= htmlspecialchars($tgl_awal) ?>"> s/d
                            <input type="date" name="tgl_akhir" value="<?= htmlspecialchars($tgl_akhir) ?>">
                        </div>
                    </div>
                    <div class="f-group">
                        <label>JABATAN YANG DILAMAR</label>
                        <select name="f_jabatan">
                            <option value="">- Semua Jabatan -</option>
                            <?php foreach ($list_jabatan as $jb_opt): ?>
                                <option value="<?= htmlspecialchars($jb_opt) ?>" <?= $f_jabatan === $jb_opt ? 'selected' : '' ?>><?= htmlspecialchars($jb_opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="f-group">
                        <label>STATUS SELEKSI</label>
                        <select name="f_status">
                            <option value="">- Semua Status -</option>
                            <?php foreach ($daftar_status_seleksi as $st_opt): ?>
                                <option value="<?= htmlspecialchars($st_opt) ?>" <?= $f_status === $st_opt ? 'selected' : '' ?>><?= htmlspecialchars($st_opt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="f-group">
                        <label>CARI KANDIDAT / PELAMAR</label>
                        <input type="text" name="keyword" value="<?= htmlspecialchars($keyword) ?>" placeholder="Nama / No. Reg / HP / Jabatan" style="width:200px;">
                    </div>
                    <button type="submit" class="btn-hijau"><i class="fa-solid fa-filter"></i> FILTER</button>
                    <a href="?action=excel&tgl_awal=<?= urlencode($tgl_awal) ?>&tgl_akhir=<?= urlencode($tgl_akhir) ?>&f_jabatan=<?= urlencode($f_jabatan) ?>&f_status=<?= urlencode($f_status) ?>&keyword=<?= urlencode($keyword) ?>" class="btn-oranye">
                        <i class="fa-solid fa-file-excel"></i> EXPORT EXCEL
                    </a>
                    <a href="?tab=form" class="btn-hijau" style="background:#0b5730;">
                        <i class="fa-solid fa-user-plus"></i> + TAMBAH PELAMAR
                    </a>
                    <a href="?tab=dashboard" style="color:var(--kh-oranye-dark); font-weight:700; text-decoration:none; padding:8px 6px;">Reset</a>
                </div>
            </form>
        </div>

        <div class="table-wrap">
            <table class="data-tbl">
                <thead>
                    <tr>
                        <th width="40">No</th>
                        <th width="115">No. Reg / Tgl</th>
                        <th width="210">Nama Lengkap Pelamar</th>
                        <th width="130">TTL &amp; JK</th>
                        <th width="160">Jabatan Dilamar</th>
                        <th width="180">Pendidikan Terakhir</th>
                        <th width="150">Kontak (HP &amp; Email)</th>
                        <th width="140">Ekspektasi Gaji</th>
                        <th width="140">Status Seleksi</th>
                        <th width="175">Aksi / Formulir DRH</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $no_p = $offset + 1;
                    foreach ($pelamar_rows as $row):
                        $ed_arr = json_decode($row['pendidikan_json'] ?? '[]', true) ?: [];
                        $pend_terakhir = '-';
                        foreach (array_reverse($ed_arr) as $ed_item) {
                            if (!empty($ed_item['nama_sekolah'])) {
                                $pend_terakhir = ($ed_item['jenjang'] ? $ed_item['jenjang'] . ' - ' : '') . $ed_item['nama_sekolah'] . (!empty($ed_item['jurusan']) ? ' (' . $ed_item['jurusan'] . ')' : '');
                                break;
                            }
                        }
                    ?>
                    <tr>
                        <td style="text-align:center;"><?= $no_p++ ?></td>
                        <td style="text-align:center;">
                            <strong style="color:var(--kh-hijau); font-family:monospace;"><?= htmlspecialchars($row['no_registrasi']) ?></strong><br>
                            <span style="font-size:10.5px; color:#64748b;"><?= date('d/m/Y', strtotime($row['tgl_melamar'])) ?></span>
                        </td>
                        <td>
                            <strong style="font-size:12px; color:#0f172a;"><?= htmlspecialchars($row['nama_lengkap']) ?></strong>
                            <?php if ($row['nama_panggilan']): ?>
                                <span style="color:#64748b; font-size:11px;">(<?= htmlspecialchars($row['nama_panggilan']) ?>)</span>
                            <?php endif; ?>
                            <div style="font-size:10.5px; color:#64748b; margin-top:2px;">
                                Status: <?= htmlspecialchars($row['status_perkawinan']) ?>
                                <?= $row['agama'] ? ' &bull; ' . htmlspecialchars($row['agama']) : '' ?>
                            </div>
                        </td>
                        <td>
                            <div><?= htmlspecialchars($row['tempat_lahir'] ?: '-') ?></div>
                            <div style="font-size:10.5px; color:#64748b;">
                                <?= (!empty($row['tgl_lahir']) && $row['tgl_lahir'] !== '0000-00-00') ? date('d/m/Y', strtotime($row['tgl_lahir'])) : '-' ?>
                                &bull; <strong><?= htmlspecialchars($row['jenis_kelamin']) ?></strong>
                            </div>
                        </td>
                        <td>
                            <span style="font-weight:700; color:var(--kh-hijau);"><?= htmlspecialchars($row['jabatan_dilamar'] ?: '-') ?></span>
                        </td>
                        <td><?= htmlspecialchars($pend_terakhir) ?></td>
                        <td>
                            <div><i class="fa-solid fa-phone" style="color:var(--kh-hijau); font-size:10px;"></i> <?= htmlspecialchars($row['no_hp'] ?: '-') ?></div>
                            <?php if ($row['email']): ?>
                                <div style="font-size:10.5px; color:#64748b; word-break:break-all;"><?= htmlspecialchars($row['email']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($row['gaji_diharapkan'] ?: '-') ?></td>
                        <td style="text-align:center;">
                            <?= badge_status_hrd($row['status_seleksi']) ?>
                            <?php if (!empty($row['catatan_hrd'])): ?>
                                <div style="font-size:10px; color:#64748b; margin-top:4px; text-align:left; background:#f8fafc; padding:3px 6px; border-radius:4px;">
                                    <i class="fa-solid fa-note-sticky"></i> <?= htmlspecialchars($row['catatan_hrd']) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;">
                            <div style="display:flex; gap:4px; justify-content:center; flex-wrap:wrap;">
                                <a href="?action=cetak&id=<?= (int)$row['id'] ?>" target="_blank" class="btn-sm" style="background:#0f7541; color:#fff;" title="Cetak DRH 2 Halaman Persis PDF">
                                    <i class="fa-solid fa-print"></i> Cetak DRH
                                </a>
                                <button type="button" class="btn-sm" style="background:#e67e22; color:#fff;"
                                    onclick="openStatusModal(<?= (int)$row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_lengkap']), ENT_QUOTES) ?>', '<?= htmlspecialchars(addslashes($row['status_seleksi']), ENT_QUOTES) ?>', '<?= htmlspecialchars(addslashes($row['catatan_hrd'] ?? ''), ENT_QUOTES) ?>')"
                                    title="Update Status Seleksi & Catatan HRD">
                                    <i class="fa-solid fa-user-pen"></i> Seleksi
                                </button>
                                <a href="?tab=form&edit_id=<?= (int)$row['id'] ?>" class="btn-sm" style="background:#0284c7; color:#fff;" title="Edit Biodata DRH">
                                    <i class="fa-solid fa-pen"></i>
                                </a>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus data pelamar <?= htmlspecialchars(addslashes($row['nama_lengkap']), ENT_QUOTES) ?>?');">
                                    <input type="hidden" name="post_action" value="delete_pelamar">
                                    <input type="hidden" name="id_pelamar" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="btn-sm" style="background:#dc2626; color:#fff;" title="Hapus">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (count($pelamar_rows) === 0): ?>
                    <tr>
                        <td colspan="10" style="text-align:center; padding:26px; color:#64748b; font-weight:600;">
                            Belum ada data pelamar pada filter yang dipilih. Silakan klik tab <b>Input Formulir Riwayat Hidup Pelamar Baru</b> untuk menambahkan data.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total_filtered > 0):
            $base_q = [
                'tab'       => 'dashboard',
                'tgl_awal'  => $tgl_awal,
                'tgl_akhir' => $tgl_akhir,
                'f_jabatan' => $f_jabatan,
                'f_status'  => $f_status,
                'keyword'   => $keyword
            ];
            $start_i = $offset + 1;
            $end_i   = min($offset + $limit, $total_filtered);
        ?>
        <div class="pagination-bar">
            <div class="pagination-info">
                Menampilkan <?= $start_i ?> - <?= $end_i ?> dari <?= number_format($total_filtered, 0, ',', '.') ?> pelamar (Halaman <?= $page ?> dari <?= $total_pages ?>)
            </div>
            <div class="pagination-links">
                <a class="page-btn <?= ($page <= 1) ? 'disabled' : '' ?>" href="?<?= http_build_query(array_merge($base_q, ['page' => $page - 1])) ?>">&laquo; Prev</a>
                <?php
                $sp = max(1, $page - 2);
                $ep = min($total_pages, $page + 2);
                for ($p_num = $sp; $p_num <= $ep; $p_num++):
                ?>
                    <a class="page-btn <?= ($p_num == $page) ? 'active' : '' ?>" href="?<?= http_build_query(array_merge($base_q, ['page' => $p_num])) ?>"><?= $p_num ?></a>
                <?php endfor; ?>
                <a class="page-btn <?= ($page >= $total_pages) ? 'disabled' : '' ?>" href="?<?= http_build_query(array_merge($base_q, ['page' => $page + 1])) ?>">Next &raquo;</a>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ==================== TAB 2: FORMULIR DAFTAR RIWAYAT HIDUP PELAMAR ==================== -->
    <?php
    $ed_kk = $edit_data ? (json_decode($edit_data['keluarga_kandung_json'] ?? '[]', true) ?: []) : [];
    $ed_ki = $edit_data ? (json_decode($edit_data['keluarga_inti_json'] ?? '[]', true) ?: []) : [];
    $ed_ed = $edit_data ? (json_decode($edit_data['pendidikan_json'] ?? '[]', true) ?: []) : [];
    $ed_tr = $edit_data ? (json_decode($edit_data['pelatihan_json'] ?? '[]', true) ?: []) : [];
    $ed_pk = $edit_data ? (json_decode($edit_data['pengalaman_kerja_json'] ?? '[]', true) ?: []) : [];
    $ed_kr = $edit_data ? (json_decode($edit_data['kerabat_rs_json'] ?? '[]', true) ?: []) : [];

    $form_edu = [
        'SD'                  => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'SLTP'                => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'SLTA'                => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'Akademi/Universitas' => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
        'Lainnya'             => ['nama_sekolah' => '', 'dari' => '', 'sampai' => '', 'lulus_tahun' => '', 'jurusan' => ''],
    ];
    foreach ($ed_ed as $item_e) {
        $jn = $item_e['jenjang'] ?? '';
        if (isset($form_edu[$jn])) {
            $form_edu[$jn] = $item_e;
        }
    }
    ?>
    <div class="tab-pane <?= ($tab === 'form' || $mode === 'pelamar') ? 'active' : '' ?>">
        <form method="POST" id="form-drh">
            <input type="hidden" name="post_action" value="save_pelamar">
            <input type="hidden" name="edit_id" value="<?= (int)($edit_data['id'] ?? 0) ?>">

            <!-- BAGIAN 1: DATA PRIBADI PELAMAR (HALAMAN 1 ATAS) -->
            <div class="drh-card">
                <div class="drh-card-header">
                    <h4 class="drh-card-title"><i class="fa-solid fa-id-card"></i> 1. DATA PRIBADI PELAMAR (DAFTAR RIWAYAT HIDUP PELAMAR)</h4>
                    <span style="font-size:11px; color:#64748b;">Sesuai Formulir Standar HRD RS. Kartika Husada Jatiasih</span>
                </div>

                <div class="form-grid-3">
                    <div class="form-field" style="grid-column: span 2;">
                        <label>Nama Lengkap (Dengan Huruf Cetak) <span class="req">*</span></label>
                        <input type="text" name="nama_lengkap" required style="text-transform:uppercase; font-weight:700;" value="<?= htmlspecialchars($edit_data['nama_lengkap'] ?? '') ?>" placeholder="CONTOH: BUDI SANTOSO, S.KEP., NERS">
                    </div>
                    <div class="form-field">
                        <label>Jabatan / Jenis Pekerjaan yang Dilamar <span class="req">*</span></label>
                        <input type="text" name="jabatan_dilamar" required value="<?= htmlspecialchars($edit_data['jabatan_dilamar'] ?? '') ?>" placeholder="Contoh: Perawat Rawat Inap / Bidan / Analis">
                    </div>
                </div>

                <div class="form-grid-4">
                    <div class="form-field">
                        <label>Nama Panggilan</label>
                        <input type="text" name="nama_panggilan" value="<?= htmlspecialchars($edit_data['nama_panggilan'] ?? '') ?>">
                    </div>
                    <div class="form-field">
                        <label>Suku</label>
                        <input type="text" name="suku" value="<?= htmlspecialchars($edit_data['suku'] ?? '') ?>" placeholder="Contoh: Jawa / Sunda / Betawi">
                    </div>
                    <div class="form-field">
                        <label>No. Telp Rumah</label>
                        <input type="text" name="no_telp_rumah" value="<?= htmlspecialchars($edit_data['no_telp_rumah'] ?? '') ?>">
                    </div>
                    <div class="form-field">
                        <label>No. HP / WhatsApp <span class="req">*</span></label>
                        <input type="text" name="no_hp" required value="<?= htmlspecialchars($edit_data['no_hp'] ?? '') ?>" placeholder="08xxxxxxxxxx">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-field">
                        <label>Alamat Sekarang</label>
                        <textarea name="alamat_sekarang" rows="2" placeholder="Alamat domisili saat ini..."><?= htmlspecialchars($edit_data['alamat_sekarang'] ?? '') ?></textarea>
                    </div>
                    <div class="form-field">
                        <label>Alamat Sesuai KTP</label>
                        <textarea name="alamat_ktp" rows="2" placeholder="Alamat lengkap sesuai KTP..."><?= htmlspecialchars($edit_data['alamat_ktp'] ?? '') ?></textarea>
                    </div>
                </div>

                <div class="form-grid-4">
                    <div class="form-field">
                        <label>Alamat Email</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($edit_data['email'] ?? '') ?>" placeholder="email@domain.com">
                    </div>
                    <div class="form-field">
                        <label>Tempat Lahir</label>
                        <input type="text" name="tempat_lahir" value="<?= htmlspecialchars($edit_data['tempat_lahir'] ?? '') ?>" placeholder="Kota kelahiran">
                    </div>
                    <div class="form-field">
                        <label>Tanggal Lahir</label>
                        <input type="date" name="tgl_lahir" value="<?= htmlspecialchars($edit_data['tgl_lahir'] ?? '') ?>">
                    </div>
                    <div class="form-field">
                        <label>Agama</label>
                        <select name="agama">
                            <?php
                            $agama_opts = ['Islam', 'Kristen', 'Katolik', 'Hindu', 'Buddha', 'Konghucu', 'Lainnya'];
                            $cur_agama  = $edit_data['agama'] ?? 'Islam';
                            foreach ($agama_opts as $ag):
                            ?>
                                <option value="<?= $ag ?>" <?= $cur_agama === $ag ? 'selected' : '' ?>><?= $ag ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-4">
                    <div class="form-field">
                        <label>Kewarganegaraan</label>
                        <input type="text" name="kewarganegaraan" value="<?= htmlspecialchars($edit_data['kewarganegaraan'] ?? 'Indonesia') ?>">
                    </div>
                    <div class="form-field">
                        <label>Jenis Kelamin</label>
                        <select name="jenis_kelamin">
                            <option value="Pria" <?= ($edit_data['jenis_kelamin'] ?? '') === 'Pria' ? 'selected' : '' ?>>Pria</option>
                            <option value="Wanita" <?= ($edit_data['jenis_kelamin'] ?? '') === 'Wanita' ? 'selected' : '' ?>>Wanita</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label>Tinggi Badan (cm) &amp; Berat (kg)</label>
                        <div style="display:flex; gap:6px;">
                            <input type="number" name="tinggi_cm" placeholder="Tinggi (cm)" value="<?= htmlspecialchars($edit_data['tinggi_cm'] ?? '') ?>" style="width:50%;">
                            <input type="number" name="berat_kg" placeholder="Berat (kg)" value="<?= htmlspecialchars($edit_data['berat_kg'] ?? '') ?>" style="width:50%;">
                        </div>
                    </div>
                    <div class="form-field">
                        <label>Golongan Darah &amp; Status Perkawinan</label>
                        <div style="display:flex; gap:6px;">
                            <input type="text" name="gol_darah" placeholder="Gol. Darah (A/B/AB/O)" value="<?= htmlspecialchars($edit_data['gol_darah'] ?? '') ?>" style="width:40%;">
                            <select name="status_perkawinan" style="width:60%;">
                                <?php foreach (['Tidak Kawin', 'Kawin', 'Janda', 'Duda'] as $sp_opt): ?>
                                    <option value="<?= $sp_opt ?>" <?= ($edit_data['status_perkawinan'] ?? 'Tidak Kawin') === $sp_opt ? 'selected' : '' ?>><?= $sp_opt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- BAGIAN 2: SUSUNAN KELUARGA KANDUNG -->
            <div class="drh-card">
                <div class="drh-card-header">
                    <h4 class="drh-card-title"><i class="fa-solid fa-people-roof"></i> 2. SUSUNAN KELUARGA KANDUNG (ORANG TUA / KAKAK / ADIK)</h4>
                    <button type="button" class="btn-sm btn-hijau" onclick="addRowKeluarga('tbody-kk', 'kk')"><i class="fa-solid fa-plus"></i> Tambah Baris</button>
                </div>
                <table class="form-tbl">
                    <thead>
                        <tr>
                            <th width="25%">Nama</th>
                            <th width="16%">Tanggal Lahir</th>
                            <th width="20%">Pekerjaan</th>
                            <th width="19%">Hubungan Keluarga</th>
                            <th width="20%">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-kk">
                        <?php
                        $kk_rows_cnt = max(4, count($ed_kk));
                        $default_kk_hub = ['Ayah', 'Ibu', 'Anak ke-1', 'Anak ke-2'];
                        for ($i = 0; $i < $kk_rows_cnt; $i++):
                            $r_kk = $ed_kk[$i] ?? ['nama' => '', 'tgl_lahir' => '', 'pekerjaan' => '', 'hubungan' => ($default_kk_hub[$i] ?? ''), 'keterangan' => ''];
                        ?>
                        <tr>
                            <td><input type="text" name="kk_nama[]" value="<?= htmlspecialchars($r_kk['nama']) ?>" placeholder="Nama anggota keluarga"></td>
                            <td><input type="text" name="kk_tgl_lahir[]" value="<?= htmlspecialchars($r_kk['tgl_lahir']) ?>" placeholder="dd-mm-yyyy"></td>
                            <td><input type="text" name="kk_pekerjaan[]" value="<?= htmlspecialchars($r_kk['pekerjaan']) ?>" placeholder="Pekerjaan"></td>
                            <td><input type="text" name="kk_hubungan[]" value="<?= htmlspecialchars($r_kk['hubungan']) ?>" placeholder="Ayah / Ibu / Kakak / Adik"></td>
                            <td><input type="text" name="kk_keterangan[]" value="<?= htmlspecialchars($r_kk['keterangan']) ?>" placeholder="Keterangan"></td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>

            <!-- BAGIAN 3: SUSUNAN KELUARGA SAAT INI (ISTRI/SUAMI/ANAK) -->
            <div class="drh-card">
                <div class="drh-card-header">
                    <h4 class="drh-card-title"><i class="fa-solid fa-house-user"></i> 3. SUSUNAN KELUARGA SAAT INI (ISTRI / SUAMI / ANAK)</h4>
                    <button type="button" class="btn-sm btn-hijau" onclick="addRowKeluarga('tbody-ki', 'ki')"><i class="fa-solid fa-plus"></i> Tambah Baris</button>
                </div>
                <table class="form-tbl">
                    <thead>
                        <tr>
                            <th width="25%">Nama</th>
                            <th width="16%">Tanggal Lahir</th>
                            <th width="20%">Pekerjaan</th>
                            <th width="19%">Hubungan Keluarga</th>
                            <th width="20%">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody id="tbody-ki">
                        <?php
                        $ki_rows_cnt = max(3, count($ed_ki));
                        for ($i = 0; $i < $ki_rows_cnt; $i++):
                            $r_ki = $ed_ki[$i] ?? ['nama' => '', 'tgl_lahir' => '', 'pekerjaan' => '', 'hubungan' => '', 'keterangan' => ''];
                        ?>
                        <tr>
                            <td><input type="text" name="ki_nama[]" value="<?= htmlspecialchars($r_ki['nama']) ?>" placeholder="Nama suami/istri/anak"></td>
                            <td><input type="text" name="ki_tgl_lahir[]" value="<?= htmlspecialchars($r_ki['tgl_lahir']) ?>" placeholder="dd-mm-yyyy"></td>
                            <td><input type="text" name="ki_pekerjaan[]" value="<?= htmlspecialchars($r_ki['pekerjaan']) ?>" placeholder="Pekerjaan"></td>
                            <td><input type="text" name="ki_hubungan[]" value="<?= htmlspecialchars($r_ki['hubungan']) ?>" placeholder="Suami / Istri / Anak"></td>
                            <td><input type="text" name="ki_keterangan[]" value="<?= htmlspecialchars($r_ki['keterangan']) ?>" placeholder="Keterangan"></td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>

            <!-- BAGIAN 4: PENDIDIKAN & PELATIHAN/TRAINING -->
            <div class="form-grid-2">
                <div class="drh-card">
                    <div class="drh-card-header">
                        <h4 class="drh-card-title"><i class="fa-solid fa-graduation-cap"></i> 4. RIWAYAT PENDIDIKAN</h4>
                    </div>
                    <table class="form-tbl">
                        <thead>
                            <tr>
                                <th width="22%">Jenjang</th>
                                <th width="30%">Nama Sekolah / Univ</th>
                                <th width="11%">Dari</th>
                                <th width="11%">Sampai</th>
                                <th width="11%">Lulus</th>
                                <th width="15%">Jurusan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($form_edu as $jen_key => $jen_val): ?>
                            <tr>
                                <td style="font-weight:700; color:var(--kh-hijau);">
                                    <?= htmlspecialchars($jen_key) ?>
                                    <input type="hidden" name="edu_jenjang[]" value="<?= htmlspecialchars($jen_key) ?>">
                                </td>
                                <td><input type="text" name="edu_sekolah[]" value="<?= htmlspecialchars($jen_val['nama_sekolah']) ?>" placeholder="Nama sekolah"></td>
                                <td><input type="text" name="edu_dari[]" value="<?= htmlspecialchars($jen_val['dari']) ?>" placeholder="Thn"></td>
                                <td><input type="text" name="edu_sampai[]" value="<?= htmlspecialchars($jen_val['sampai']) ?>" placeholder="Thn"></td>
                                <td><input type="text" name="edu_lulus[]" value="<?= htmlspecialchars($jen_val['lulus_tahun']) ?>" placeholder="Thn"></td>
                                <td><input type="text" name="edu_jurusan[]" value="<?= htmlspecialchars($jen_val['jurusan']) ?>" placeholder="Jurusan"></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="drh-card">
                    <div class="drh-card-header">
                        <h4 class="drh-card-title"><i class="fa-solid fa-certificate"></i> 5. PELATIHAN / TRAINING YANG SUDAH DIIKUTI</h4>
                        <button type="button" class="btn-sm btn-hijau" onclick="addRowTraining()"><i class="fa-solid fa-plus"></i> Tambah</button>
                    </div>
                    <table class="form-tbl">
                        <thead>
                            <tr>
                                <th width="46%">Pelatihan / Training (BTCLS, ACLS, dll)</th>
                                <th width="27%">Tanggal Training</th>
                                <th width="27%">Masa Berlaku Training</th>
                            </tr>
                        </thead>
                        <tbody id="tbody-tr">
                            <?php
                            $tr_cnt = max(4, count($ed_tr));
                            for ($i = 0; $i < $tr_cnt; $i++):
                                $r_tr = $ed_tr[$i] ?? ['nama_pelatihan' => '', 'tgl_training' => '', 'masa_berlaku' => ''];
                            ?>
                            <tr>
                                <td><input type="text" name="tr_nama[]" value="<?= htmlspecialchars($r_tr['nama_pelatihan']) ?>" placeholder="Nama pelatihan/sertifikat"></td>
                                <td><input type="text" name="tr_tanggal[]" value="<?= htmlspecialchars($r_tr['tgl_training']) ?>" placeholder="Tgl/Bln/Thn"></td>
                                <td><input type="text" name="tr_masa_berlaku[]" value="<?= htmlspecialchars($r_tr['masa_berlaku']) ?>" placeholder="s/d Tanggal / Seumur Hidup"></td>
                            </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- BAGIAN 6: PENGALAMAN KERJA SEBELUMNYA (HALAMAN 2 ATAS - 2 KOLOM PERUSAHAAN) -->
            <div class="drh-card drh-card-oranye">
                <div class="drh-card-header">
                    <h4 class="drh-card-title" style="color:var(--kh-oranye-dark);"><i class="fa-solid fa-briefcase"></i> 6. PENGALAMAN KERJA SEBELUMNYA (MINIMAL 2 PERUSAHAAN DARI PEKERJAAN TERAKHIR)</h4>
                </div>
                <div class="form-grid-2">
                    <?php for ($p_idx = 0; $p_idx < 2; $p_idx++):
                        $cur_pk = $ed_pk[$p_idx] ?? ['perusahaan' => '', 'periode' => '', 'jabatan' => '', 'job_desk' => '', 'gaji_terakhir' => '', 'alasan_berhenti' => '', 'referensi' => ''];
                    ?>
                    <div style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:12px;">
                        <div style="font-weight:800; color:var(--kh-hijau); margin-bottom:10px; border-bottom:2px solid var(--kh-oranye); padding-bottom:4px;">
                            RIWAYAT PERUSAHAAN #<?= $p_idx + 1 ?>
                        </div>
                        <div class="form-field">
                            <label>Nama Perusahaan</label>
                            <input type="text" name="pk_perusahaan[]" value="<?= htmlspecialchars($cur_pk['perusahaan']) ?>" placeholder="Nama RS / Perusahaan">
                        </div>
                        <div class="form-grid-2">
                            <div class="form-field">
                                <label>Tanggal / Bulan / Tahun (Dari - Sampai)</label>
                                <input type="text" name="pk_periode[]" value="<?= htmlspecialchars($cur_pk['periode']) ?>" placeholder="Contoh: Jan 2022 - Okt 2025">
                            </div>
                            <div class="form-field">
                                <label>Jabatan</label>
                                <input type="text" name="pk_jabatan[]" value="<?= htmlspecialchars($cur_pk['jabatan']) ?>" placeholder="Jabatan terakhir">
                            </div>
                        </div>
                        <div class="form-field">
                            <label>Job Disk (Uraian Tugas Utama)</label>
                            <textarea name="pk_job_desk[]" rows="3" placeholder="Uraikan tugas dan tanggung jawab pekerjaan..."><?= htmlspecialchars($cur_pk['job_desk']) ?></textarea>
                        </div>
                        <div class="form-grid-2">
                            <div class="form-field">
                                <label>Range Salary / Gaji Terakhir</label>
                                <input type="text" name="pk_gaji[]" value="<?= htmlspecialchars($cur_pk['gaji_terakhir']) ?>" placeholder="Contoh: Rp 4.500.000">
                            </div>
                            <div class="form-field">
                                <label>Alasan Berhenti</label>
                                <input type="text" name="pk_alasan[]" value="<?= htmlspecialchars($cur_pk['alasan_berhenti']) ?>" placeholder="Contoh: Habis kontrak / Pindah domisili">
                            </div>
                        </div>
                        <div class="form-field">
                            <label>Keterangan Pengalaman Kerja Dapat Diminta Kepada (Nama &amp; No. Telp Referensi)</label>
                            <input type="text" name="pk_referensi[]" value="<?= htmlspecialchars($cur_pk['referensi']) ?>" placeholder="Contoh: Ibu Rina (HRD / Kepala Ruangan) - 0812xxxxxxx">
                        </div>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <!-- BAGIAN 7: KONTAK DARURAT & SANAK SAUDARA DI RS -->
            <div class="form-grid-2">
                <div class="drh-card">
                    <div class="drh-card-header">
                        <h4 class="drh-card-title"><i class="fa-solid fa-phone-volume"></i> 7. KONTAK DARURAT (KELUARGA/KERABAT TIDAK SERUMAH)</h4>
                    </div>
                    <div class="form-grid-2">
                        <div class="form-field">
                            <label>Nama Lengkap</label>
                            <input type="text" name="darurat_nama" value="<?= htmlspecialchars($edit_data['darurat_nama'] ?? '') ?>" placeholder="Nama kerabat darurat">
                        </div>
                        <div class="form-field">
                            <label>Hubungan</label>
                            <input type="text" name="darurat_hubungan" value="<?= htmlspecialchars($edit_data['darurat_hubungan'] ?? '') ?>" placeholder="Contoh: Paman / Kakak Kandung">
                        </div>
                    </div>
                    <div class="form-field">
                        <label>Alamat Lengkap</label>
                        <input type="text" name="darurat_alamat" value="<?= htmlspecialchars($edit_data['darurat_alamat'] ?? '') ?>" placeholder="Alamat kerabat yang tidak serumah">
                    </div>
                    <div class="form-field">
                        <label>No. Telp Rumah / HP</label>
                        <input type="text" name="darurat_telp" value="<?= htmlspecialchars($edit_data['darurat_telp'] ?? '') ?>" placeholder="08xxxxxxxxxx">
                    </div>
                </div>

                <div class="drh-card">
                    <div class="drh-card-header">
                        <h4 class="drh-card-title"><i class="fa-solid fa-hospital-user"></i> 8. SANAK SAUDARA / TEMAN DI RS KARTIKA HUSADA JATIASIH</h4>
                    </div>
                    <table class="form-tbl" style="margin-bottom:12px;">
                        <thead>
                            <tr>
                                <th width="40%">Nama</th>
                                <th width="30%">Jabatan</th>
                                <th width="30%">Keterangan / Hubungan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php for ($i = 0; $i < 2; $i++):
                                $r_kr = $ed_kr[$i] ?? ['nama' => '', 'jabatan' => '', 'keterangan' => ''];
                            ?>
                            <tr>
                                <td><input type="text" name="kr_nama[]" value="<?= htmlspecialchars($r_kr['nama']) ?>" placeholder="Nama karyawan (jika ada)"></td>
                                <td><input type="text" name="kr_jabatan[]" value="<?= htmlspecialchars($r_kr['jabatan']) ?>" placeholder="Jabatan / Unit"></td>
                                <td><input type="text" name="kr_keterangan[]" value="<?= htmlspecialchars($r_kr['keterangan'] ?? '') ?>" placeholder="Teman / Saudara"></td>
                            </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>

                    <div class="form-field">
                        <label>9. GAJI DAN PERSYARATAN KERJA YANG DIHARAPKAN</label>
                        <textarea name="gaji_diharapkan" rows="2" placeholder="Contoh: Rp 4.500.000 - Rp 5.500.000 / Sesuai standar RS Kartika Husada Jatiasih"><?= htmlspecialchars($edit_data['gaji_diharapkan'] ?? '') ?></textarea>
                    </div>
                </div>
            </div>

            <!-- BAGIAN 10: PERNYATAAN, TANDA TANGAN PELAMAR & STATUS HRD -->
            <div class="drh-card">
                <div class="drh-card-header">
                    <h4 class="drh-card-title"><i class="fa-solid fa-signature"></i> 10. PERNYATAAN &amp; TANDA TANGAN PELAMAR</h4>
                </div>
                <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-left:4px solid var(--kh-hijau); padding:10px 14px; border-radius:6px; font-weight:700; color:#065f46; margin-bottom:14px; line-height:1.5;">
                    "KETERANGAN DIATAS SAYA BERIKAN DENGAN SEBENAR-BENARNYA DAN DAPAT DIPERTANGGUNGJAWABKAN. DENGAN INI SAYA MENYATAKAN BERSEDIA DITEMPATKAN PADA UNIT/JABATAN MANAPUN SESUAI DENGAN PENDIDIKAN DAN STANDAR KOMPETENSI YANG SAYA MILIKI."
                </div>

                <div class="form-grid-2">
                    <div class="sig-pad-wrap">
                        <div style="font-weight:700; color:var(--kh-hijau); margin-bottom:6px;">
                            TANDA TANGAN DIGITAL PELAMAR (Gunakan Mouse / Layar Sentuh)
                        </div>
                        <canvas id="sig-canvas" width="420" height="130"></canvas>
                        <input type="hidden" name="ttd_base64" id="ttd_base64" value="<?= htmlspecialchars($edit_data['ttd_base64'] ?? '') ?>">
                        <div style="margin-top:6px; display:flex; justify-content:center; gap:10px; align-items:center;">
                            <button type="button" class="btn-sm" style="background:#e2e8f0; color:#334155;" onclick="clearSignature()">
                                <i class="fa-solid fa-eraser"></i> Bersihkan Tanda Tangan
                            </button>
                            <span style="font-size:11px; color:#64748b;">Tanggal TTD:</span>
                            <input type="date" name="tgl_ttd" value="<?= htmlspecialchars($edit_data['tgl_ttd'] ?? date('Y-m-d')) ?>" style="width:140px;">
                        </div>
                    </div>

                    <div>
                        <?php if ($mode !== 'pelamar'): ?>
                        <div style="background:#fff7ed; border:1px solid #fed7aa; border-radius:8px; padding:14px;">
                            <div style="font-weight:800; color:var(--kh-oranye-dark); margin-bottom:10px; text-transform:uppercase;">
                                <i class="fa-solid fa-user-shield"></i> Panel Evaluasi &amp; Status Seleksi HRD
                            </div>
                            <div class="form-grid-2">
                                <div class="form-field">
                                    <label>Tanggal Melamar</label>
                                    <input type="date" name="tgl_melamar" value="<?= htmlspecialchars($edit_data['tgl_melamar'] ?? date('Y-m-d')) ?>">
                                </div>
                                <div class="form-field">
                                    <label>Status Seleksi Saat Ini</label>
                                    <select name="status_seleksi">
                                        <?php foreach ($daftar_status_seleksi as $st_o): ?>
                                            <option value="<?= htmlspecialchars($st_o) ?>" <?= ($edit_data['status_seleksi'] ?? 'Baru') === $st_o ? 'selected' : '' ?>><?= htmlspecialchars($st_o) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-field">
                                <label>Catatan Interview / Evaluasi HRD</label>
                                <textarea name="catatan_hrd" rows="3" placeholder="Catatan hasil screening, psikotes, interview HRD/User..."><?= htmlspecialchars($edit_data['catatan_hrd'] ?? '') ?></textarea>
                            </div>
                        </div>
                        <?php else: ?>
                            <input type="hidden" name="tgl_melamar" value="<?= date('Y-m-d') ?>">
                            <input type="hidden" name="status_seleksi" value="Baru">
                        <?php endif; ?>

                        <div style="margin-top:16px; display:flex; gap:10px; justify-content:flex-end;">
                            <?php if ($mode !== 'pelamar'): ?>
                                <a href="?tab=dashboard" class="btn-oranye" style="background:#64748b;">Batal</a>
                            <?php endif; ?>
                            <button type="submit" class="btn-hijau" style="padding:12px 24px; font-size:13px;">
                                <i class="fa-solid fa-floppy-disk"></i> SIMPAN DAFTAR RIWAYAT HIDUP PELAMAR
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- MODAL UPDATE STATUS SELEKSI HRD -->
<div class="modal-overlay" id="modal-status">
    <div class="modal-box">
        <div class="modal-head">
            <span><i class="fa-solid fa-user-check"></i> Update Status Seleksi Pelamar</span>
            <button type="button" onclick="closeStatusModal()" style="background:none; border:none; color:#fff; font-size:16px; cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body">
            <form method="POST">
                <input type="hidden" name="post_action" value="update_status">
                <input type="hidden" name="id_pelamar" id="mod_id_pelamar" value="">
                <div class="form-field">
                    <label>Nama Pelamar</label>
                    <input type="text" id="mod_nama_pelamar" readonly style="background:#f1f5f9; font-weight:700;">
                </div>
                <div class="form-field">
                    <label>Tahap / Status Seleksi</label>
                    <select name="status_seleksi" id="mod_status_seleksi">
                        <?php foreach ($daftar_status_seleksi as $st_m): ?>
                            <option value="<?= htmlspecialchars($st_m) ?>"><?= htmlspecialchars($st_m) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label>Catatan HRD / Hasil Interview &amp; Tes</label>
                    <textarea name="catatan_hrd" id="mod_catatan_hrd" rows="4" placeholder="Tuliskan hasil penilaian interview, nilai tes, rekomendasi gaji, atau jadwal MCU..."></textarea>
                </div>
                <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:14px;">
                    <button type="button" class="btn-sm" style="background:#e2e8f0; color:#334155; padding:8px 14px;" onclick="closeStatusModal()">Batal</button>
                    <button type="submit" class="btn-hijau"><i class="fa-solid fa-check"></i> Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div style="text-align:center; font-size:11px; color:#64748b; margin-top:24px;">
    &copy; 2026 <b>RS KARTIKA HUSADA JATIASIH - SISTEM REKRUITMEN HRD</b>. All Rights Reserved.
</div>

<script>
    function addRowKeluarga(tbodyId, prefix) {
        var tbody = document.getElementById(tbodyId);
        var tr = document.createElement('tr');
        tr.innerHTML = '<td><input type="text" name="' + prefix + '_nama[]" placeholder="Nama anggota keluarga"></td>' +
                       '<td><input type="text" name="' + prefix + '_tgl_lahir[]" placeholder="dd-mm-yyyy"></td>' +
                       '<td><input type="text" name="' + prefix + '_pekerjaan[]" placeholder="Pekerjaan"></td>' +
                       '<td><input type="text" name="' + prefix + '_hubungan[]" placeholder="Hubungan"></td>' +
                       '<td><input type="text" name="' + prefix + '_keterangan[]" placeholder="Keterangan"></td>';
        tbody.appendChild(tr);
    }

    function addRowTraining() {
        var tbody = document.getElementById('tbody-tr');
        var tr = document.createElement('tr');
        tr.innerHTML = '<td><input type="text" name="tr_nama[]" placeholder="Nama pelatihan/sertifikat"></td>' +
                       '<td><input type="text" name="tr_tanggal[]" placeholder="Tgl/Bln/Thn"></td>' +
                       '<td><input type="text" name="tr_masa_berlaku[]" placeholder="s/d Tanggal / Seumur Hidup"></td>';
        tbody.appendChild(tr);
    }

    function openStatusModal(id, nama, status, catatan) {
        document.getElementById('mod_id_pelamar').value = id;
        document.getElementById('mod_nama_pelamar').value = nama;
        document.getElementById('mod_status_seleksi').value = status;
        document.getElementById('mod_catatan_hrd').value = catatan;
        document.getElementById('modal-status').classList.add('show');
    }

    function closeStatusModal() {
        document.getElementById('modal-status').classList.remove('show');
    }

    // Canvas Tanda Tangan Digital Pelamar
    (function() {
        var canvas = document.getElementById('sig-canvas');
        if (!canvas) return;
        var ctx = canvas.getContext('2d');
        var drawing = false;
        var hasDrawn = false;
        var hiddenInput = document.getElementById('ttd_base64');

        ctx.strokeStyle = '#0f172a';
        ctx.lineWidth = 2.2;
        ctx.lineCap = 'round';

        // Muat tanda tangan lama jika sedang mode edit
        if (hiddenInput.value && hiddenInput.value.indexOf('data:image') === 0) {
            var img = new Image();
            img.onload = function() {
                ctx.drawImage(img, 0, 0);
            };
            img.src = hiddenInput.value;
        }

        function getPos(e) {
            var rect = canvas.getBoundingClientRect();
            var clientX = e.touches ? e.touches[0].clientX : e.clientX;
            var clientY = e.touches ? e.touches[0].clientY : e.clientY;
            return {
                x: (clientX - rect.left) * (canvas.width / rect.width),
                y: (clientY - rect.top) * (canvas.height / rect.height)
            };
        }

        function startDraw(e) {
            drawing = true;
            hasDrawn = true;
            var pos = getPos(e);
            ctx.beginPath();
            ctx.moveTo(pos.x, pos.y);
            if (e.cancelable) e.preventDefault();
        }

        function moveDraw(e) {
            if (!drawing) return;
            var pos = getPos(e);
            ctx.lineTo(pos.x, pos.y);
            ctx.stroke();
            if (e.cancelable) e.preventDefault();
        }

        function endDraw() {
            if (drawing) {
                drawing = false;
                if (hasDrawn) {
                    hiddenInput.value = canvas.toDataURL('image/png');
                }
            }
        }

        canvas.addEventListener('mousedown', startDraw);
        canvas.addEventListener('mousemove', moveDraw);
        window.addEventListener('mouseup', endDraw);
        canvas.addEventListener('touchstart', startDraw, {passive: false});
        canvas.addEventListener('touchmove', moveDraw, {passive: false});
        window.addEventListener('touchend', endDraw);

        window.clearSignature = function() {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            hiddenInput.value = '';
            hasDrawn = false;
        };
    })();
</script>
</body>
</html>
