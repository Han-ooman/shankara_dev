<?php
require_once __DIR__ . '/../includes/session_db.php'; // sesi via DB (Vercel-safe)
session_start();
if (!isset($_SESSION['status_login']) || $_SESSION['status_login'] !== true) {
    header("Location: ../login.php");
    exit();
}
include __DIR__ . "/../includes/cek_sesi.php";
include __DIR__ . "/../includes/koneksi.php";
require_once __DIR__ . '/../includes/transaksi_filter.php';

// Filter kolom aktif dari halaman transaksi (f0..f6) — hasil cetak = baris di layar
$filters = transaksi_get_filters();
$rows    = transaksi_list($koneksi, $filters);
$labels  = transaksi_filter_labels($filters);
$has_filter = transaksi_filter_active($filters);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <link rel="icon" type="image/png" href="../assets/images/favicon/favicon.png">
    <title>Laporan Transaksi - Shankara Dev</title>
    <style>
        @page { size: A4 landscape; margin: 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f4f7f5; padding: 10px 0; margin: 0; color: #111; }

        .no-print-btn { text-align: center; margin-bottom: 15px; }
        .btn-print { background-color: #1e3a8a; color: #fff; border: none; padding: 10px 24px; font-size: 14px; font-weight: 600; border-radius: 6px; cursor: pointer; }
        .btn-back { background-color: #64748b; color: #fff; border: none; padding: 10px 24px; font-size: 14px; font-weight: 600; border-radius: 6px; cursor: pointer; margin-left: 8px; text-decoration: none; display: inline-block; }

        .sheet { background: #fff; border: 2px solid #1e3a8a; border-radius: 12px; padding: 20px 24px; margin: 0 auto; max-width: 297mm; }
        .sheet-title { text-align: center; font-size: 16px; font-weight: 800; letter-spacing: 0.5px; color: #1e3a8a; text-transform: uppercase; margin-bottom: 4px; border-bottom: 3px double #1e3a8a; padding-bottom: 8px; }
        .sheet-sub { text-align: center; font-size: 11px; color: #475569; margin-bottom: 12px; }

        .filter-summary { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; padding: 8px 10px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; font-size: 11px; }
        .filter-summary .fchip { background: #fff; border: 1px solid #bfdbfe; border-radius: 20px; padding: 3px 10px; }

        table.data-table { width: 100%; border-collapse: collapse; font-size: 10.5px; }
        .data-table th, .data-table td { border: 1px solid #1e3a8a; padding: 5px 6px; text-align: left; vertical-align: middle; }
        .data-table th { background: #eff6ff; color: #1e3a8a; font-weight: 700; text-align: center; }
        .data-table .center { text-align: center; }
        .data-table .small { font-size: 9.5px; }

        .footer-note { margin-top: 12px; font-size: 10px; color: #475569; text-align: right; }

        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            html, body { background: #fff; padding: 0 !important; margin: 0 !important; }
            .sheet { box-shadow: none; border: 2px solid #1e3a8a; }
            .no-print-btn { display: none; }
        }
    </style>
</head>
<body>

<div class="no-print-btn">
    <button onclick="window.print()" class="btn-print">Cetak / Simpan PDF</button>
    <a href="../transaksi.php" class="btn-back">Kembali</a>
</div>

<div class="sheet">
    <div class="sheet-title">Laporan Transaksi</div>
    <div class="sheet-sub">Shankara Dev &bull; Dicetak <?= date('d/m/Y H:i') ?> &bull; <?= count($rows) ?> transaksi</div>

    <?php if ($has_filter): ?>
    <div class="filter-summary"><strong style="margin-right:2px;">Filter:</strong>
        <?php foreach ($labels as $label): ?>
            <span class="fchip"><?= htmlspecialchars($label) ?></span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <table class="data-table">
        <thead>
            <tr>
                <th style="width:28px;">No</th>
                <th style="width:90px;">Tgl Booking</th>
                <th>Nama Konsumen</th>
                <th style="width:170px;">Cluster</th>
                <th style="width:85px;">Unit Rumah</th>
                <th style="width:120px;">Skema Bayar</th>
                <th style="width:140px;">Status Konsumen</th>
                <th style="width:90px;">Tgl Akad</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr><td colspan="8" class="center" style="padding:18px; color:#64748b;">Tidak ada transaksi yang cocok dengan filter.</td></tr>
        <?php else: $no = 1; foreach ($rows as $rw): ?>
            <tr>
                <td class="center"><?= $no++ ?></td>
                <td class="center"><?= htmlspecialchars($rw['tgl_booking']) ?></td>
                <td><strong><?= htmlspecialchars($rw['nama_konsumen']) ?></strong></td>
                <td class="small"><?= htmlspecialchars($rw['cluster']) ?></td>
                <td class="center"><?= htmlspecialchars($rw['unit']) ?></td>
                <td class="center"><?= htmlspecialchars($rw['skema_bayar']) ?></td>
                <td class="center"><strong><?= htmlspecialchars($rw['status_konsumen']) ?></strong></td>
                <td class="center"><?= htmlspecialchars($rw['tgl_akad']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>

    <div class="footer-note">Dicetak oleh: <?= htmlspecialchars($_SESSION['username'] ?? '-') ?> &bull; Dokumen dihasilkan otomatis oleh Sistem Database Shankara Dev.</div>
</div>

<script>
    window.onload = function () { setTimeout(function () { window.print(); }, 400); };
</script>
</body>
</html>
