<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$hospital = rme_hospital_info();
$namaInstansi = $hospital['nama_instansi'];
$logoUri = $hospital['logo_data_uri'];
$loggedUser = (string)($_SESSION['rskhj_username'] ?? '');

function rskhj_resolve_module(?string $path): ?string
{
    if (!is_string($path) || trim($path) === '') {
        return null;
    }
    $raw = trim($path);
    $query = '';
    $qPos = strpos($raw, '?');
    if ($qPos !== false) {
        $query = substr($raw, $qPos);
        $raw   = substr($raw, 0, $qPos);
    }
    $clean = ltrim(str_replace('\\', '/', $raw), './');
    if ($clean === '' || strpos($clean, '..') !== false) {
        return null;
    }
    $full = __DIR__ . '/' . $clean;
    if (is_file($full)) {
        return './' . $clean . $query;
    }
    if (is_dir($full) && is_file($full . '/index.php')) {
        return './' . rtrim($clean, '/') . '/index.php' . $query;
    }
    return null;
}

$menuItems = [
    [
        'label' => 'Dashboard',
        'icon'  => 'bi-grid-1x2-fill',
        'file'  => 'index.php',
        'is_dashboard' => true,
    ],
    [
        'label' => 'Front Office',
        'icon'  => 'bi-person-badge',
        'children' => [
            [
                'label' => 'CSI',
                'card_title' => 'CSI',
                'icon'  => 'bi-emoji-smile',
                'file'  => 'csi.php',
                'desc'  => 'Responden Pelayanan Rawat Jalan',
            ],
            [
                'label' => 'CSI Ranap',
                'card_title' => 'CSI Ranap',
                'icon'  => 'bi-clipboard2-heart',
                'file'  => 'csiranap.php',
                'desc'  => 'Responden Pelayanan Rawat Inap',
            ],
            [
                'label' => 'Referensi Mobile JKN',
                'card_title' => 'Referensi Mobile JKN',
                'icon'  => 'bi-phone',
                'file'  => 'referensi_mjkn.php',
                'desc'  => 'Referensi Pendaftaran & Trend Mobile JKN',
            ],
            [
                'label' => 'Booking Registrasi',
                'card_title' => 'Booking Registrasi',
                'icon'  => 'bi-calendar2-check',
                'file'  => 'booking.php',
                'desc'  => 'Monitoring Booking Registrasi & Surat Kontrol',
            ],
            [
                'label' => 'Kunjungan Pasien Rajal',
                'card_title' => 'Kunjungan Pasien Rajal',
                'icon'  => 'bi-people',
                'file'  => 'kunjungan_rajal.php',
                'desc'  => 'Rekap Kunjungan Rawat Jalan (Pasien Baru & Lama)',
            ],
            [
                'label' => 'Kunjungan Pasien Ranap',
                'card_title' => 'Kunjungan Pasien Ranap',
                'icon'  => 'bi-hospital',
                'file'  => 'kunjungan_ranap.php',
                'desc'  => 'Rekap Kunjungan Rawat Inap (Pasien Baru & Lama)',
            ],
        ],
    ],
    [
        'label' => 'Kasir',
        'icon'  => 'bi-cash-coin',
        'children' => [
            [
                'label' => 'Pendapatan Obat Umum & Asuransi',
                'card_title' => 'Pendapatan Obat Umum & Asuransi',
                'icon'  => 'bi-cash-stack',
                'file'  => 'pendapatan_obat_kasir.php',
                'desc'  => 'Rekapan Pendapatan Obat Pasien Umum (Tunai / Bank) & Asuransi Per Shift',
            ],
            [
                'label' => 'Surat-Surat',
                'icon'  => 'bi-envelope-paper',
                'children' => [
                    [
                        'label' => 'Surat Sakit',
                        'card_title' => 'Surat Sakit',
                        'icon'  => 'bi-file-earmark-medical',
                        'file'  => 'surat_kasir.php?jenis=sakit',
                        'desc'  => 'Monitoring & Cetak Surat Keterangan Sakit Pasien',
                    ],
                    [
                        'label' => 'Surat Sehat',
                        'card_title' => 'Surat Sehat',
                        'icon'  => 'bi-file-earmark-check',
                        'file'  => 'surat_kasir.php?jenis=sehat',
                        'desc'  => 'Monitoring & Cetak Surat Keterangan Sehat Pasien',
                    ],
                    [
                        'label' => 'Surat Keterangan Dirawat',
                        'card_title' => 'Surat Keterangan Dirawat',
                        'icon'  => 'bi-hospital',
                        'file'  => 'surat_kasir.php?jenis=dirawat',
                        'desc'  => 'Monitoring & Cetak Surat Keterangan Rawat Inap',
                    ],
                    [
                        'label' => 'SKL',
                        'card_title' => 'SKL (Surat Keterangan Lahir)',
                        'icon'  => 'bi-balloon-heart',
                        'file'  => 'surat_kasir.php?jenis=skl',
                        'desc'  => 'Monitoring & Cetak Surat Keterangan Lahir (SKL)',
                    ],
                ],
            ],
        ],
    ],
    [
        'label' => 'Poliklinik',
        'icon'  => 'bi-building-check',
        'children' => [
            [
                'label' => 'Sensus Rajal',
                'card_title' => 'Sensus Rajal',
                'icon'  => 'bi-clipboard2-data',
                'file'  => 'sensusrajal.php',
                'desc'  => 'Data Sensus Harian Rawat Jalan',
            ],
            [
                'label' => 'Kunjungan Rajal',
                'card_title' => 'Kunjungan Rajal',
                'icon'  => 'bi-building-check',
                'file'  => 'kunjunganpoli.php',
                'desc'  => 'Monitoring Kunjungan Poliklinik & Referensi Mobile JKN',
            ],
            [
                'label' => 'Monitoring SKDP',
                'card_title' => 'Monitoring SKDP',
                'icon'  => 'bi-file-earmark-check',
                'file'  => 'monitoringskdp.php',
                'desc'  => 'Monitoring SKDP & Kunjungan Pasien BPJS',
            ],
            [
                'label' => 'Indikator Mutu Poli',
                'card_title' => 'Indikator Mutu Poli',
                'icon'  => 'bi-stopwatch',
                'file'  => 'indikator_mutu_poli.php',
                'desc'  => 'Lama Pelayanan Poli (Registrasi s/d SOAP Dokter < 60 Menit)',
            ],
        ],
    ],
    [
        'label' => 'IGD',
        'icon'  => 'bi-heart-pulse',
        'file'  => 'rekap_kunjunganigd.php',
        'desc'  => 'Monitoring Kunjungan Instalasi Gawat Darurat',
    ],
    [
        'label' => 'Ranap Lt2',
        'icon'  => 'bi-hospital',
        'file'  => 'rmeperawat.php?kd_bangsal=lt2',
        'desc'  => 'Monitoring RME Perawat Rawat Inap Lantai 2',
    ],
    [
        'label' => 'Ranap Lt3 VIP',
        'icon'  => 'bi-hospital',
        'file'  => 'rmeperawat.php?kd_bangsal=lt3_vip',
        'desc'  => 'Monitoring RME Perawat Rawat Inap Lantai 3 VIP',
    ],
    [
        'label' => 'OK',
        'icon'  => 'bi-clipboard2-pulse',
        'file'  => 'ok.php',
        'desc'  => 'Monitoring Kamar Operasi (OK)',
    ],
    [
        'label' => 'VK',
        'icon'  => 'bi-person-heart',
        'file'  => 'vk.php',
        'desc'  => 'Monitoring Ruang Bersalin & Kebidanan (VK)',
    ],
    [
        'label' => 'ICU',
        'icon'  => 'bi-activity',
        'file'  => 'rmeperawat.php?kd_bangsal=icu',
        'desc'  => 'Monitoring RME Perawat Intensive Care Unit (ICU)',
    ],
    [
        'label' => 'Perina',
        'icon'  => 'bi-heart',
        'file'  => 'rmeperawat.php?kd_bangsal=perina',
        'desc'  => 'Monitoring RME Perawat Perinatologi (Perina)',
    ],
    [
        'label' => 'GIZI',
        'icon'  => 'bi-cup-hot',
        'file'  => 'gizi.php',
        'desc'  => 'Monitoring Pelayanan & Asuhan Gizi',
    ],
    [
        'label' => 'Casemix',
        'icon'  => 'bi-file-earmark-medical',
        'children' => [
            [
                'label' => 'Rajal',
                'card_title' => 'Casemix Rajal',
                'icon'  => 'bi-file-earmark-medical',
                'file'  => 'rekap_berkasrmerajal.php',
                'desc'  => 'Monitoring Berkas Klaim BPJS Rawat Jalan',
            ],
            [
                'label' => 'Ranap',
                'card_title' => 'Casemix Ranap',
                'icon'  => 'bi-cash-stack',
                'file'  => 'rekap_berkasrme.php',
                'desc'  => 'Monitoring Berkas Klaim BPJS Rawat Inap',
            ],
        ],
    ],
    [
        'label' => 'LAB',
        'icon'  => 'bi-eyedropper',
        'file'  => 'kunjungan_lab.php',
        'desc'  => 'Monitoring Kunjungan & Pemeriksaan Laboratorium',
    ],
    [
        'label' => 'Radiologi',
        'icon'  => 'bi-radioactive',
        'file'  => 'kunjungan_radiologi.php',
        'desc'  => 'Rekapitulasi Kunjungan Pemeriksaan Radiologi',
    ],
    [
        'label' => 'RM',
        'icon'  => 'bi-folder-check',
        'children' => [
            [
                'label' => 'Monitoring Resume',
                'card_title' => 'RM - Monitoring Resume',
                'icon'  => 'bi-folder-check',
                'file'  => 'dashboard_resume.php',
                'desc'  => 'Dashboard Kelengkapan Resume & Rekam Medis',
            ],
            [
                'label' => 'Sensus Rajal',
                'card_title' => 'Sensus Rajal',
                'icon'  => 'bi-clipboard2-data',
                'file'  => 'kunjunganpoli.php',
                'desc'  => 'Data Sensus Harian & Kunjungan Poliklinik',
                'hide_card' => true,
            ],
        ],
    ],
    [
        'label' => 'Farmasi',
        'icon'  => 'bi-capsule',
        'children' => [
            [
                'label' => 'Rekap Obat Per Pasien Rajal',
                'card_title' => 'Rekap Obat Per Pasien Rajal',
                'icon'  => 'bi-capsule',
                'file'  => 'rekap_obat_rajal.php',
                'desc'  => 'Rekap Pemberian Obat Per Pasien Rajal, Dokter Peresep & Asal Poli',
            ],
            [
                'label' => 'Rekap Obat Per Pasien Ranap',
                'card_title' => 'Rekap Obat Per Pasien Ranap',
                'icon'  => 'bi-capsule-pill',
                'file'  => 'rekap_obat_ranap.php',
                'desc'  => 'Rekap Pemberian Obat Per Pasien Ranap, Dokter Peresep, Asal Poli & Bangsal',
            ],
            [
                'label' => 'Obat Fast Moving',
                'card_title' => 'Obat Fast Moving',
                'icon'  => 'bi-graph-up-arrow',
                'file'  => 'obat_fast_slow.php?kategori=fast',
                'desc'  => 'Monitoring Obat Sering Keluar (Fast Moving) & Top Pemakaian',
            ],
            [
                'label' => 'Obat Slow Moving',
                'card_title' => 'Obat Slow Moving',
                'icon'  => 'bi-hourglass-split',
                'file'  => 'obat_fast_slow.php?kategori=slow',
                'desc'  => 'Monitoring Obat Jarang Keluar & Tidak Bergerak (Slow Moving / Dead Stock)',
            ],
        ],
    ],
    [
        'label' => 'Logistik Farmasi',
        'icon'  => 'bi-boxes',
        'file'  => 'logistik_farmasi.php',
        'desc'  => 'Pengelolaan & Monitoring Logistik Farmasi',
    ],
    [
        'label' => 'Logistik Umum',
        'icon'  => 'bi-box-seam',
        'file'  => 'logistik_umum.php',
        'desc'  => 'Pengelolaan & Monitoring Logistik Umum',
    ],
];

$moduleCards = [];
foreach ($menuItems as $item) {
    if (!empty($item['is_dashboard'])) {
        continue;
    }
    if (!empty($item['children'])) {
        foreach ($item['children'] as $child) {
            if (!empty($child['children'])) {
                foreach ($child['children'] as $grand) {
                    if (!empty($grand['hide_card'])) {
                        continue;
                    }
                    $moduleCards[] = [
                        'title' => $grand['card_title'] ?? ($child['label'] . ' - ' . $grand['label']),
                        'group' => $item['label'] . ' / ' . $child['label'],
                        'icon'  => $grand['icon'] ?? ($child['icon'] ?? $item['icon']),
                        'file'  => $grand['file'] ?? '',
                        'url'   => rskhj_resolve_module($grand['file'] ?? null),
                        'desc'  => $grand['desc'] ?? '',
                    ];
                }
                continue;
            }
            if (!empty($child['hide_card'])) {
                continue;
            }
            $moduleCards[] = [
                'title' => $child['card_title'] ?? ($item['label'] . ' ' . $child['label']),
                'group' => $item['label'],
                'icon'  => $child['icon'] ?? $item['icon'],
                'file'  => $child['file'] ?? '',
                'url'   => rskhj_resolve_module($child['file'] ?? null),
                'desc'  => $child['desc'] ?? '',
            ];
        }
    } else {
        $moduleCards[] = [
            'title' => $item['label'],
            'group' => $item['label'],
            'icon'  => $item['icon'],
            'file'  => $item['file'] ?? '',
            'url'   => rskhj_resolve_module($item['file'] ?? null),
            'desc'  => $item['desc'] ?? '',
        ];
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Dashboard Monitoring RME - <?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?></title>

  <!-- Google Fonts: Plus Jakarta Sans -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">

  <!-- Third Party CSS -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/overlayscrollbars@2.11.0/styles/overlayscrollbars.min.css" crossorigin="anonymous" />
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous" />

  <!-- AdminLTE CSS -->
  <link rel="stylesheet" href="./assets/css/adminlte.min.css" />

  <style>
    :root {
      --rme-font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
      --kh-green: #0f6e3a;
      --kh-green-dark: #0a4f29;
      --kh-green-light: #16a34a;
      --kh-green-soft: #eaf7ef;
      --kh-orange: #f58220;
      --kh-orange-dark: #d96b0c;
      --kh-orange-soft: #fff4e8;
      --rme-bg: #f4f7f5;
      --rme-card-border: #e2e8f0;
      --rme-text-main: #0f172a;
      --rme-text-muted: #64748b;
    }

    body {
      font-family: var(--rme-font-family) !important;
      background-color: var(--rme-bg);
      color: var(--rme-text-main);
    }

    /* Top Navbar */
    .app-header.navbar {
      background: #ffffff !important;
      border-bottom: 2px solid #e6eee9;
      box-shadow: 0 2px 10px rgba(15, 110, 58, 0.04);
      min-height: 58px;
    }

    .nav-user-pill {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 5px 12px;
      border-radius: 999px;
      background: var(--kh-green-soft);
      color: var(--kh-green-dark);
      font-size: 0.8rem;
      font-weight: 600;
      border: 1px solid rgba(15, 110, 58, 0.14);
    }

    .nav-user-pill i {
      color: var(--kh-orange);
      font-size: 0.95rem;
    }

    .btn-kh-logout {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 15px;
      border-radius: 999px;
      font-size: 0.8rem;
      font-weight: 600;
      color: var(--kh-green);
      background: #ffffff;
      border: 1.5px solid var(--kh-green);
      text-decoration: none;
      transition: all 0.2s ease;
    }

    .btn-kh-logout:hover {
      background: var(--kh-orange);
      border-color: var(--kh-orange);
      color: #ffffff;
      box-shadow: 0 4px 12px rgba(245, 130, 32, 0.28);
    }

    /* Breadcrumb & Date */
    .breadcrumb-item a {
      color: var(--kh-green) !important;
      font-weight: 600;
    }

    .breadcrumb-item a:hover {
      color: var(--kh-orange) !important;
    }

    .header-date-wrap {
      display: flex;
      justify-content: flex-end;
      align-self: flex-end;
      margin-top: .45rem;
    }

    .rme-hero-date {
      display: inline-flex;
      align-items: center;
      gap: .6rem;
      position: relative;
      z-index: 1;
      padding: .55rem 1.05rem;
      border-radius: 10px;
      background: #ffffff;
      color: var(--kh-green-dark);
      font-size: 0.84rem;
      font-weight: 600;
      white-space: nowrap;
      border: 1px solid #e2ebe5;
      border-left: 3.5px solid var(--kh-orange);
      box-shadow: 0 2px 8px rgba(15, 23, 42, .06);
    }

    .rme-hero-date i {
      color: var(--kh-orange);
      font-size: 0.95rem;
    }

    /* Hero Banner */
    .rme-hero-card {
      background: linear-gradient(125deg, #0b512b 0%, #0f6e3a 52%, #15803d 100%);
      border: none;
      border-bottom: 4px solid var(--kh-orange);
      border-radius: 16px;
      box-shadow: 0 12px 28px -8px rgba(15, 110, 58, 0.32);
      position: relative;
      overflow: hidden;
    }

    .rme-hero-card::before {
      content: '';
      position: absolute;
      top: -65px;
      right: -45px;
      width: 260px;
      height: 260px;
      background: radial-gradient(circle, rgba(245, 130, 32, 0.34) 0%, rgba(245, 130, 32, 0.04) 70%, transparent 100%);
      border-radius: 50%;
      pointer-events: none;
    }

    .rme-hero-card::after {
      content: '';
      position: absolute;
      bottom: -95px;
      right: 160px;
      width: 220px;
      height: 220px;
      background: rgba(255, 255, 255, 0.06);
      border-radius: 50%;
      pointer-events: none;
    }

    .hero-badge {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      background: rgba(255, 255, 255, 0.15);
      border: 1px solid rgba(255, 255, 255, 0.22);
      color: #ffffff;
      backdrop-filter: blur(4px);
      font-size: 0.74rem;
      letter-spacing: 0.04em;
    }

    .hero-badge-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: var(--kh-orange);
      box-shadow: 0 0 0 3px rgba(245, 130, 32, 0.32);
    }

    /* Module Grid Cards */
    .rme-card-module {
      background: #ffffff;
      border: 1px solid #e5ece8;
      border-radius: 14px;
      padding: 1.25rem;
      transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      height: 100%;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.03);
      position: relative;
      overflow: hidden;
    }

    .rme-card-module::before {
      content: '';
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 3.5px;
      background: linear-gradient(90deg, var(--kh-green) 0%, var(--kh-green-light) 65%, var(--kh-orange) 100%);
    }

    .rme-card-module.is-dev-card::before {
      background: linear-gradient(90deg, #94a3b8 0%, #cbd5e1 100%);
    }

    .rme-card-module:hover {
      transform: translateY(-4px);
      box-shadow: 0 14px 26px -8px rgba(15, 110, 58, 0.14);
      border-color: rgba(245, 130, 32, 0.45);
    }

    .rme-card-top {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 8px;
      margin-bottom: 0.9rem;
    }

    .rme-icon-wrapper {
      width: 46px;
      height: 46px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.3rem;
      background-color: var(--kh-green-soft);
      color: var(--kh-green);
      transition: all 0.22s ease;
      flex-shrink: 0;
    }

    .rme-card-module:hover .rme-icon-wrapper {
      background-color: var(--kh-orange-soft);
      color: var(--kh-orange-dark);
    }

    .rme-card-module.is-dev-card .rme-icon-wrapper {
      background-color: #f1f5f9;
      color: #64748b;
    }

    .rme-card-tag {
      font-size: 0.68rem;
      font-weight: 600;
      padding: 3px 9px;
      border-radius: 999px;
      background: var(--kh-green-soft);
      color: var(--kh-green-dark);
      white-space: nowrap;
    }

    .rme-card-module.is-dev-card .rme-card-tag {
      background: var(--kh-orange-soft);
      color: var(--kh-orange-dark);
    }

    .rme-card-title {
      font-size: 1.02rem;
      font-weight: 700;
      color: var(--rme-text-main);
      margin-bottom: 0.3rem;
    }

    .rme-card-action {
      font-size: 0.83rem;
      font-weight: 700;
      color: var(--kh-green);
      display: inline-flex;
      align-items: center;
      gap: 0.38rem;
      text-decoration: none;
      margin-top: 1.05rem;
      padding-top: 0.75rem;
      border-top: 1px dashed #e6eee9;
      transition: color 0.2s ease;
    }

    .rme-card-action i {
      transition: transform 0.2s ease;
    }

    .rme-card-module:hover .rme-card-action:not(.is-dev) {
      color: var(--kh-orange-dark);
    }

    .rme-card-module:hover .rme-card-action:not(.is-dev) i {
      transform: translateX(4px);
    }

    .rme-card-action.is-dev {
      color: #64748b;
      font-weight: 600;
    }

    /* Sidebar Refinement - RS Kartika Husada Hijau & Oren */
    .app-sidebar {
      background: linear-gradient(180deg, #0b512b 0%, #0f6e3a 58%, #0b4d29 100%) !important;
      box-shadow: 2px 0 16px rgba(10, 79, 41, 0.16) !important;
    }

    .app-sidebar .sidebar-brand {
      height: auto !important;
      min-height: 68px;
      padding: 14px 16px !important;
      background: rgba(0, 0, 0, 0.12);
      border-bottom: 3px solid var(--kh-orange);
      justify-content: flex-start !important;
    }

    .app-sidebar .brand-link {
      display: flex !important;
      align-items: center !important;
      justify-content: flex-start !important;
      gap: 11px;
      width: 100%;
      padding: 0 !important;
      margin: 0 !important;
      text-decoration: none;
    }

    .brand-logo-wrap {
      width: 40px;
      height: 40px;
      flex: 0 0 40px;
      border-radius: 10px;
      background: #ffffff;
      padding: 4px;
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 3px 8px rgba(0, 0, 0, 0.2);
      border: 1.5px solid rgba(245, 130, 32, 0.55);
    }

    .brand-logo-wrap img {
      width: 100%;
      height: 100%;
      object-fit: contain;
      display: block;
      margin: 0 !important;
    }

    .brand-text-wrap {
      min-width: 0;
      display: flex;
      flex-direction: column;
      gap: 2px;
    }

    .brand-title {
      font-size: 0.96rem;
      font-weight: 700;
      color: #ffffff;
      line-height: 1.15;
      letter-spacing: 0.01em;
    }

    .brand-subtitle {
      font-size: 0.66rem;
      font-weight: 600;
      color: #ffd7b3;
      line-height: 1.2;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .sidebar-mini.sidebar-collapse .app-sidebar .brand-text-wrap {
      display: none;
    }

    .app-sidebar .sidebar-menu {
      padding: 4px 10px 18px;
    }

    .app-sidebar .nav-item {
      width: 100%;
    }

    .app-sidebar .nav-link {
      color: rgba(255, 255, 255, .9) !important;
      border-radius: 9px;
      margin: 2px 0 !important;
      padding: 9px 12px !important;
      width: 100%;
      border-left: 3px solid transparent;
      transition: all 0.18s ease;
    }

    .app-sidebar .nav-link .nav-icon {
      color: rgba(255, 255, 255, 0.85);
      transition: color 0.18s ease;
    }

    .app-sidebar .nav-link:hover {
      background-color: rgba(255, 255, 255, .13) !important;
      border-left-color: var(--kh-orange);
      color: #ffffff !important;
    }

    .app-sidebar .nav-link:hover .nav-icon {
      color: #ffd1a6;
    }

    .app-sidebar .nav-link.active {
      background-color: #ffffff !important;
      color: var(--kh-green-dark) !important;
      border-left: 3.5px solid var(--kh-orange);
      font-weight: 700;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
    }

    .app-sidebar .nav-link.active .nav-icon {
      color: var(--kh-orange) !important;
    }

    .app-sidebar .nav-treeview {
      padding-left: 4px;
    }

    .app-sidebar .nav-treeview .nav-link {
      padding: 7px 10px 7px 16px !important;
      font-size: 0.82rem;
      align-items: flex-start;
    }

    .app-sidebar .nav-treeview .nav-link p {
      white-space: normal !important;
      overflow: visible !important;
      text-overflow: unset !important;
      line-height: 1.3;
    }

    .app-sidebar .nav-treeview .nav-treeview .nav-link {
      padding: 6px 10px 6px 26px !important;
      font-size: 0.79rem;
    }

    .app-sidebar .nav-header {
      font-size: 0.67rem !important;
      letter-spacing: 0.12em;
      color: rgba(255, 215, 179, 0.9) !important;
      font-weight: 700;
      padding: 12px 10px 6px !important;
      margin: 0 !important;
    }

    /* Feature Modal */
    .feature-modal .modal-dialog { max-width: 420px; }
    .feature-modal .modal-content {
      border: 0;
      border-top: 4px solid var(--kh-orange);
      border-radius: 14px;
      box-shadow: 0 16px 40px rgba(0, 0, 0, .2);
      overflow: hidden;
    }
    .feature-modal .modal-body { padding: 24px 26px 20px; text-align: center; color: #183153; }
    .feature-modal-icon {
      width: 48px;
      height: 48px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border: 2px solid rgba(245, 130, 32, 0.45);
      border-radius: 50%;
      background: var(--kh-orange-soft);
      color: var(--kh-orange-dark);
      font-size: 22px;
      font-weight: 700;
      margin-bottom: 12px;
    }
    .feature-modal .modal-title { font-size: 16px; font-weight: 700; margin-bottom: 6px; color: var(--kh-green-dark); }
    .feature-modal-message { font-size: 13px; line-height: 1.55; margin-bottom: 16px; color: #475569; }
    .feature-modal .btn-understand {
      min-width: 110px;
      padding: 8px 20px;
      border: 0;
      border-radius: 8px;
      background: linear-gradient(135deg, var(--kh-green) 0%, var(--kh-green-light) 100%);
      color: #fff;
      font-size: 12.5px;
      font-weight: 700;
      box-shadow: 0 4px 12px rgba(15, 110, 58, .28);
      transition: all 0.2s ease;
    }
    .feature-modal .btn-understand:hover {
      background: linear-gradient(135deg, var(--kh-orange-dark) 0%, var(--kh-orange) 100%);
      color: #fff;
    }

    /* Footer */
    .app-footer {
      border-top: 2px solid #e6eee9 !important;
    }
  </style>
</head>

<body class="layout-fixed sidebar-expand-lg">
  <div class="app-wrapper">

    <!-- Navbar -->
    <nav class="app-header navbar navbar-expand">
      <div class="container-fluid">
        <ul class="navbar-nav">
          <li class="nav-item">
            <a class="nav-link text-secondary" data-lte-toggle="sidebar" href="#" role="button" aria-label="Toggle Menu">
              <i class="bi bi-list fs-5"></i>
            </a>
          </li>
        </ul>

        <ul class="navbar-nav ms-auto align-items-center gap-2">
          <?php if ($loggedUser !== ''): ?>
            <li class="nav-item d-none d-sm-inline-flex">
              <span class="nav-user-pill">
                <i class="bi bi-person-circle"></i>
                <span><?= htmlspecialchars($loggedUser, ENT_QUOTES, 'UTF-8') ?></span>
              </span>
            </li>
          <?php endif; ?>
          <li class="nav-item">
            <a class="btn-kh-logout" href="./logout.php">
              <i class="bi bi-box-arrow-right"></i> Keluar
            </a>
          </li>
        </ul>
      </div>
    </nav>

    <!-- Sidebar -->
    <aside class="app-sidebar shadow-sm" data-bs-theme="dark">
      <div class="sidebar-brand">
        <a href="./index.php" class="brand-link">
          <?php if ($logoUri !== ''): ?>
            <span class="brand-logo-wrap">
              <img src="<?= htmlspecialchars($logoUri, ENT_QUOTES, 'UTF-8') ?>" alt="Logo <?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?>" />
            </span>
          <?php endif; ?>
          <span class="brand-text-wrap">
            <span class="brand-title">Monitoring RME</span>
            <span class="brand-subtitle" title="<?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?></span>
          </span>
        </a>
      </div>

      <div class="sidebar-wrapper">
        <nav class="mt-1">
          <ul class="nav sidebar-menu flex-column" data-lte-toggle="treeview" role="navigation" id="navigation">
            <li class="nav-header text-uppercase">Menu Monitoring</li>

            <?php foreach ($menuItems as $item): ?>
              <?php if (!empty($item['children'])): ?>
                <li class="nav-item">
                  <a href="#" class="nav-link">
                    <i class="nav-icon bi <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                    <p>
                      <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                      <i class="nav-arrow bi bi-chevron-right ms-auto"></i>
                    </p>
                  </a>
                  <ul class="nav nav-treeview">
                    <?php foreach ($item['children'] as $child): ?>
                      <?php if (!empty($child['children'])): ?>
                        <li class="nav-item">
                          <a href="#" class="nav-link">
                            <i class="nav-icon bi <?= htmlspecialchars($child['icon'] ?? 'bi-folder', ENT_QUOTES, 'UTF-8') ?>" style="font-size: 0.85rem;"></i>
                            <p>
                              <?= htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8') ?>
                              <i class="nav-arrow bi bi-chevron-right ms-auto"></i>
                            </p>
                          </a>
                          <ul class="nav nav-treeview">
                            <?php foreach ($child['children'] as $grand): ?>
                              <?php
                                $grandUrl = rskhj_resolve_module($grand['file'] ?? null);
                                $grandFeature = $grand['card_title'] ?? ($child['label'] . ' - ' . $grand['label']);
                              ?>
                              <li class="nav-item">
                                <?php if ($grandUrl !== null): ?>
                                  <a href="<?= htmlspecialchars($grandUrl, ENT_QUOTES, 'UTF-8') ?>" class="nav-link">
                                    <i class="nav-icon bi bi-circle-fill" style="font-size: 0.38rem;"></i>
                                    <p><?= htmlspecialchars($grand['label'], ENT_QUOTES, 'UTF-8') ?></p>
                                  </a>
                                <?php else: ?>
                                  <a href="#" class="nav-link feature-in-development" data-feature="<?= htmlspecialchars($grandFeature, ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="nav-icon bi bi-circle-fill" style="font-size: 0.38rem;"></i>
                                    <p><?= htmlspecialchars($grand['label'], ENT_QUOTES, 'UTF-8') ?></p>
                                  </a>
                                <?php endif; ?>
                              </li>
                            <?php endforeach; ?>
                          </ul>
                        </li>
                      <?php else: ?>
                        <?php
                          $childUrl = rskhj_resolve_module($child['file'] ?? null);
                          $childFeature = $child['card_title'] ?? ($item['label'] . ' ' . $child['label']);
                        ?>
                        <li class="nav-item">
                          <?php if ($childUrl !== null): ?>
                            <a href="<?= htmlspecialchars($childUrl, ENT_QUOTES, 'UTF-8') ?>" class="nav-link">
                              <i class="nav-icon bi bi-circle-fill" style="font-size: 0.45rem;"></i>
                              <p><?= htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8') ?></p>
                            </a>
                          <?php else: ?>
                            <a href="#" class="nav-link feature-in-development" data-feature="<?= htmlspecialchars($childFeature, ENT_QUOTES, 'UTF-8') ?>">
                              <i class="nav-icon bi bi-circle-fill" style="font-size: 0.45rem;"></i>
                              <p><?= htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8') ?></p>
                            </a>
                          <?php endif; ?>
                        </li>
                      <?php endif; ?>
                    <?php endforeach; ?>
                  </ul>
                </li>
              <?php else: ?>
                <?php
                  $isDashboard = !empty($item['is_dashboard']);
                  $resolvedUrl = $isDashboard ? './index.php' : rskhj_resolve_module($item['file'] ?? null);
                ?>
                <li class="nav-item">
                  <?php if ($resolvedUrl !== null): ?>
                    <a href="<?= htmlspecialchars($resolvedUrl, ENT_QUOTES, 'UTF-8') ?>" class="nav-link<?= $isDashboard ? ' active' : '' ?>">
                      <i class="nav-icon bi <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                      <p><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></p>
                    </a>
                  <?php else: ?>
                    <a href="#" class="nav-link feature-in-development" data-feature="<?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>">
                      <i class="nav-icon bi <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                      <p><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></p>
                    </a>
                  <?php endif; ?>
                </li>
              <?php endif; ?>
            <?php endforeach; ?>

          </ul>
        </nav>
      </div>
    </aside>

    <!-- Main Content -->
    <main class="app-main py-4">

      <!-- Content Header -->
      <div class="app-content-header mb-3">
        <div class="container-fluid">
          <div class="row align-items-center">
            <div class="col-sm-6">
              <h4 class="fw-bold mb-0" style="color: var(--rme-text-main);">Dashboard Monitoring</h4>
              <p class="text-muted small mb-0">Overview keterisian dan kelengkapan rekam medis elektronik.</p>
            </div>
            <div class="col-sm-6 d-flex flex-column align-items-sm-end">
              <ol class="breadcrumb bg-transparent p-0 mb-0 small">
                <li class="breadcrumb-item"><a href="./index.php" class="text-decoration-none">Beranda</a></li>
                <li class="breadcrumb-item active" aria-current="page">Monitoring RME</li>
              </ol>
              <div class="header-date-wrap">
                <div class="rme-hero-date" aria-label="Tanggal hari ini">
                  <i class="bi bi-calendar3" aria-hidden="true"></i>
                  <span id="tanggal-hari-ini"></span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Main Body -->
      <div class="app-content">
        <div class="container-fluid">

          <!-- Hero Banner -->
          <div class="row g-3 mb-4">
            <div class="col-12">
              <div class="card rme-hero-card text-white">
                <div class="card-body p-4 d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                  <div style="position: relative; z-index: 1;">
                    <span class="badge hero-badge mb-2 fw-semibold px-3 py-2 rounded-pill">
                      <span class="hero-badge-dot" aria-hidden="true"></span>
                      <?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <h2 class="h3 fw-bold mb-1">Monitoring Rekam Medis Elektronik</h2>
                    <p class="mb-0" style="color: rgba(255,255,255,0.82);">Pantau kelengkapan berkas RME dan akses laporan rekapitulasi unit secara real-time.</p>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Module Grid Cards -->
          <div class="row g-3">
            <?php foreach ($moduleCards as $card): ?>
              <?php $cardUrl = $card['url']; ?>
              <div class="col-xl-3 col-lg-4 col-md-6">
                <?php if ($cardUrl !== null): ?>
                  <a href="<?= htmlspecialchars($cardUrl, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                    <div class="rme-card-module">
                      <div>
                        <div class="rme-card-top">
                          <div class="rme-icon-wrapper">
                            <i class="bi <?= htmlspecialchars($card['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                          </div>
                          <span class="rme-card-tag"><?= htmlspecialchars($card['group'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="rme-card-title"><?= htmlspecialchars($card['title'], ENT_QUOTES, 'UTF-8') ?></div>
                        <p class="text-muted small mb-0"><?= htmlspecialchars($card['desc'], ENT_QUOTES, 'UTF-8') ?></p>
                      </div>
                      <div class="rme-card-action">
                        Akses Modul <i class="bi bi-arrow-right"></i>
                      </div>
                    </div>
                  </a>
                <?php else: ?>
                  <a href="#" class="text-decoration-none feature-in-development" data-feature="<?= htmlspecialchars($card['title'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="rme-card-module is-dev-card">
                      <div>
                        <div class="rme-card-top">
                          <div class="rme-icon-wrapper">
                            <i class="bi <?= htmlspecialchars($card['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>
                          </div>
                          <span class="rme-card-tag">Segera Hadir</span>
                        </div>
                        <div class="rme-card-title"><?= htmlspecialchars($card['title'], ENT_QUOTES, 'UTF-8') ?></div>
                        <p class="text-muted small mb-0"><?= htmlspecialchars($card['desc'], ENT_QUOTES, 'UTF-8') ?></p>
                      </div>
                      <div class="rme-card-action is-dev">
                        Dalam Pengembangan <i class="bi bi-hourglass-split"></i>
                      </div>
                    </div>
                  </a>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>

        </div>
      </div>
    </main>

    <!-- Footer -->
    <footer class="app-footer bg-white border-top py-3 text-secondary small">
      <div class="container-fluid d-flex flex-column flex-sm-row justify-content-between align-items-center">
        <div>
          <strong>Copyright &copy; <?= date('Y') ?> <a href="#" class="text-decoration-none text-success">Vidi Medika</a>.</strong> Hak Cipta Dilindungi.
        </div>
        <div class="text-muted">
          Sistem Informasi Monitoring Rekam Medis Elektronik
        </div>
      </div>
    </footer>

  </div>

  <!-- Modal Notifikasi Modul Belum Tersedia -->
  <div class="modal fade feature-modal" id="featureInDevelopmentModal" tabindex="-1" aria-labelledby="featureModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-body">
          <div class="feature-modal-icon" aria-hidden="true"><i class="bi bi-info-lg"></i></div>
          <h5 class="modal-title" id="featureModalTitle">Modul Masih Dalam Proses Pengembangan</h5>
          <p class="feature-modal-message">
            Modul <strong id="featureModalName"></strong> masih dalam proses pengembangan oleh Tim IT <strong><?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?></strong>.
          </p>
          <button type="button" class="btn btn-understand" data-bs-dismiss="modal">Mengerti</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Scripts -->
  <script src="https://cdn.jsdelivr.net/npm/overlayscrollbars@2.11.0/browser/overlayscrollbars.browser.es6.min.js" crossorigin="anonymous"></script>
  <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
  <script src="./assets/js/adminlte.min.js"></script>

  <script>
    const dateElement = document.getElementById('tanggal-hari-ini');
    if (dateElement) {
      const dateFormatter = new Intl.DateTimeFormat('id-ID', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
      });
      dateElement.textContent = dateFormatter.format(new Date());
    }

    document.addEventListener('DOMContentLoaded', function () {
      const featureModalElement = document.getElementById('featureInDevelopmentModal');
      const featureNameElement = document.getElementById('featureModalName');

      document.addEventListener('click', function (event) {
        const featureLink = event.target.closest('.feature-in-development');
        if (!featureLink) return;

        event.preventDefault();
        if (featureNameElement) {
          featureNameElement.textContent = featureLink.dataset.feature || 'ini';
        }
        if (featureModalElement && window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(featureModalElement).show();
        } else {
          alert('Modul ' + (featureLink.dataset.feature || '') + ' Masih Dalam Proses Pengembangan.');
        }
      });

      const sidebarWrapper = document.querySelector('.sidebar-wrapper');
      const isMobile = window.innerWidth <= 992;

      if (sidebarWrapper && typeof OverlayScrollbarsGlobal !== 'undefined' && OverlayScrollbarsGlobal.OverlayScrollbars !== undefined && !isMobile) {
        OverlayScrollbarsGlobal.OverlayScrollbars(sidebarWrapper, {
          scrollbars: {
            theme: 'os-theme-light',
            autoHide: 'leave',
            clickScroll: true,
          },
        });
      }
    });
  </script>
</body>
</html>
