<?php
/* Monitoring penggunaan oksigen dari tindakan rawat jalan dan rawat inap. */
$host = "192.168.10.29";
$user = "root";
$pass = "1nternet";
$db   = "rskhj";

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die("Koneksi gagal: " . htmlspecialchars($conn->connect_error, ENT_QUOTES, 'UTF-8'));
}
$conn->set_charset('utf8mb4');

$default_awal = date('Y-m-01');
$default_akhir = date('Y-m-d');
$tgl_awal = $_GET['tgl_awal'] ?? $default_awal;
$tgl_akhir = $_GET['tgl_akhir'] ?? $default_akhir;
$action = $_GET['action'] ?? '';

// Validasi format date dari form agar query selalu menerima tanggal YYYY-MM-DD.
$normalize_date = static function ($tanggal, $fallback) {
    if (!is_string($tanggal)) return $fallback;
    $parsed = DateTime::createFromFormat('!Y-m-d', $tanggal);
    return ($parsed && $parsed->format('Y-m-d') === $tanggal) ? $tanggal : $fallback;
};
$tgl_awal = $normalize_date($tgl_awal, $default_awal);
$tgl_akhir = $normalize_date($tgl_akhir, $default_akhir);
if ($tgl_awal > $tgl_akhir) {
    [$tgl_awal, $tgl_akhir] = [$tgl_akhir, $tgl_awal];
}

// Master tindakan rawat jalan dan rawat inap terpisah di database Khanza.
// UNION menggabungkan catatan identik lintas tabel petugas, tetapi pemakaian pada
// tanggal atau jam berbeda tetap menjadi baris terpisah.
$sql = "SELECT tindakan.no_rawat, tindakan.tgl_perawatan, tindakan.jam_rawat,
               tindakan.kd_jenis_prw, tindakan.nm_perawatan, p.no_rkm_medis, p.nm_pasien,
               r.status_lanjut, pj.png_jawab,
               (SELECT GROUP_CONCAT(DISTINCT b.nm_bangsal ORDER BY b.nm_bangsal SEPARATOR ', ')
                  FROM kamar_inap ki
                  JOIN kamar k ON ki.kd_kamar = k.kd_kamar
                  JOIN bangsal b ON k.kd_bangsal = b.kd_bangsal
                 WHERE ki.no_rawat = r.no_rawat
                   AND tindakan.tgl_perawatan BETWEEN ki.tgl_masuk AND
                       IF(ki.tgl_keluar = '0000-00-00', CURDATE(), ki.tgl_keluar)) AS ruangan
        FROM (
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_jl_dr x JOIN jns_perawatan jp ON jp.kd_jenis_prw = x.kd_jenis_prw
            UNION
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_jl_pr x JOIN jns_perawatan jp ON jp.kd_jenis_prw = x.kd_jenis_prw
            UNION
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_jl_drpr x JOIN jns_perawatan jp ON jp.kd_jenis_prw = x.kd_jenis_prw
            UNION
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_inap_dr x JOIN jns_perawatan_inap jp ON jp.kd_jenis_prw = x.kd_jenis_prw
            UNION
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_inap_pr x JOIN jns_perawatan_inap jp ON jp.kd_jenis_prw = x.kd_jenis_prw
            UNION
            SELECT x.no_rawat, x.tgl_perawatan, x.jam_rawat, x.kd_jenis_prw, jp.nm_perawatan
              FROM rawat_inap_drpr x JOIN jns_perawatan_inap jp ON jp.kd_jenis_prw = x.kd_jenis_prw
        ) tindakan
        JOIN reg_periksa r ON r.no_rawat = tindakan.no_rawat
        JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
        LEFT JOIN penjab pj ON pj.kd_pj = r.kd_pj
        WHERE tindakan.tgl_perawatan >= ?
          AND tindakan.tgl_perawatan < DATE_ADD(?, INTERVAL 1 DAY)
          AND LOWER(tindakan.nm_perawatan) LIKE '%oksigen%'
        ORDER BY tindakan.tgl_perawatan DESC, tindakan.jam_rawat DESC, p.nm_pasien";

$stmt = $conn->prepare($sql);
$stmt->bind_param('ss', $tgl_awal, $tgl_akhir);
$stmt->execute();
$result = $stmt->get_result();

if ($action === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename=Monitoring_Penggunaan_Oksigen_' . date('Ymd') . '.xls');
}
function h($value) {
    return htmlspecialchars((string)($value ?? '-'), ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Monitoring Penggunaan Oksigen</title>
    <style>
        body { font: 13px Arial, sans-serif; margin: 0; padding: 20px; background: #f3f6f8; color: #263238; }
        .wrap { max-width: 1500px; margin: auto; }
        .header { background: #087f8c; color: white; padding: 18px 22px; border-radius: 8px 8px 0 0; }
        .header h2 { margin: 0 0 6px; }
        .filters { background: white; border: 1px solid #dce3e7; padding: 14px; margin-bottom: 14px; }
        input, button, .export { padding: 7px 10px; }
        button { border: 0; border-radius: 4px; background: #087f8c; color: white; cursor: pointer; }
        .export { display: inline-block; margin-left: 8px; color: white; background: #388e3c; border-radius: 4px; text-decoration: none; }
        .summary { margin: 10px 0; color: #455a64; }
        .table-wrap { overflow-x: auto; background: white; }
        table { width: 100%; border-collapse: collapse; background: white; }
        th { background: #e0f2f1; color: #004d40; text-align: left; }
        th, td { border: 1px solid #dce3e7; padding: 8px; }
        tbody tr:nth-child(even) { background: #f8fbfc; }
        .mono { font-family: Consolas, monospace; white-space: nowrap; }
        @media print { body { padding: 0; background: white; } .filters { display: none; } }
    </style>
</head>
<body>
<div class="wrap">
    <div class="header">
        <h2>Monitoring Penggunaan Oksigen</h2>
        <div>Periode <?=h($tgl_awal)?> s/d <?=h($tgl_akhir)?> · hanya tindakan dengan nama mengandung “oksigen”.</div>
    </div>

    <?php if ($action !== 'excel'): ?>
    <div class="filters">
        <form method="get">
            <label>Periode tindakan:
                <input type="date" name="tgl_awal" value="<?=h($tgl_awal)?>">
                s/d
                <input type="date" name="tgl_akhir" value="<?=h($tgl_akhir)?>">
            </label>
            <button type="submit">Tampilkan</button>
            <a class="export" style="background:#607d8b" href="monitoring_oksigen.php">Reset</a>
            <a class="export" href="?action=excel&amp;tgl_awal=<?=rawurlencode($tgl_awal)?>&amp;tgl_akhir=<?=rawurlencode($tgl_akhir)?>">Export Excel</a>
        </form>
    </div>
    <?php endif; ?>

    <div class="summary">Jumlah transaksi: <strong><?=$result->num_rows?></strong></div>
    <div class="table-wrap">
        <table>
            <thead><tr>
                <th>No</th><th>No. Rawat</th><th>No. RM</th><th>Nama Pasien</th>
                <th>Kode Tindakan</th><th>Perawatan/Tindakan</th><th>Tanggal</th><th>Jam</th>
                <th>Jenis Bayar</th><th>Ruangan</th><th>Status</th>
            </tr></thead>
            <tbody>
            <?php $no = 1; while ($row = $result->fetch_assoc()): ?>
                <tr>
                    <td><?=$no++?></td>
                    <td class="mono"> <?= $action === 'excel' ? "'" : '' ?><?=h($row['no_rawat'])?></td>
                    <td class="mono"> <?= $action === 'excel' ? "'" : '' ?><?=h($row['no_rkm_medis'])?></td>
                    <td><?=h($row['nm_pasien'])?></td>
                    <td class="mono"><?=h($row['kd_jenis_prw'])?></td>
                    <td><?=h($row['nm_perawatan'])?></td>
                    <td><?=h(date('d/m/Y', strtotime($row['tgl_perawatan'])))?></td>
                    <td><?=h($row['jam_rawat'])?></td>
                    <td><?=h($row['png_jawab'])?></td>
                    <td><?=h($row['ruangan'] ?: '-')?></td>
                    <td><?=h($row['status_lanjut'])?></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
<?php
$stmt->close();
$conn->close();
?>
