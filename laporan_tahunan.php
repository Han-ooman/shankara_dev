<?php
require_once __DIR__ . '/includes/security.php';
session_start();
if (!isset($_SESSION['status_login']) || $_SESSION['status_login'] !== true) {
    header("Location: login.php");
    exit();
}
include "includes/cek_sesi.php";
include "includes/koneksi.php";
require_once __DIR__ . '/includes/role_access.php';
role_guard();

// Proteksi CSRF global
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_verify()) {
    http_response_code(403);
    die("Token keamanan tidak valid.");
}

// Ambil tahun terpilih (default tahun berjalan)
$current_year = (int)date('Y');
$selected_year = isset($_GET['tahun']) ? intval($_GET['tahun']) : $current_year;
if ($selected_year < 2020 || $selected_year > 2050) $selected_year = $current_year;

// Daftar tahun yang tersedia untuk filter (dari data aktual + tahun berjalan & tahun depan)
$years_set = [$current_year, $current_year + 1, $selected_year];

// Ambil tahun dari data aktual transaksi & pembayaran (portable: ekstrak di PHP)
$qy1 = sdb_query($koneksi, "SELECT tgl_booking FROM data_transaksi WHERE tgl_booking IS NOT NULL");
if ($qy1) { while ($r = sdb_fetch_assoc($qy1)) { $v = (int)date('Y', strtotime($r['tgl_booking'])); if ($v >= 2020) $years_set[] = $v; } }
$qy2 = sdb_query($koneksi, "SELECT tgl_bayar FROM data_pembayaran WHERE tgl_bayar IS NOT NULL");
if ($qy2) { while ($r = sdb_fetch_assoc($qy2)) { $v = (int)date('Y', strtotime($r['tgl_bayar'])); if ($v >= 2020) $years_set[] = $v; } }

$years_list = array_values(array_unique(array_filter($years_set, function($v){ return $v >= 2020 && $v <= 2050; })));
rsort($years_list);
if (empty($years_list)) $years_list = [$current_year];

// Rentang tanggal tahun terpilih (portable untuk MySQL & PostgreSQL)
$start_date = $selected_year . '-01-01';
$end_date   = ($selected_year + 1) . '-01-01';

// Query Statistik Tahunan
// 1. Total Unit Terjual pada tahun tersebut
$q_terjual = sdb_query($koneksi, "SELECT COUNT(*) as jml FROM data_transaksi WHERE tgl_booking >= '$start_date' AND tgl_booking < '$end_date'");
$tot_unit_terjual = ($q_terjual && $r = sdb_fetch_assoc($q_terjual)) ? intval($r['jml'] ?? 0) : 0;

// 2. Total Omset Pembayaran pada tahun tersebut
$q_omset = sdb_query($koneksi, "SELECT SUM(jumlah_bayar) as total FROM data_pembayaran WHERE tgl_bayar >= '$start_date' AND tgl_bayar < '$end_date'");
$tot_omset = ($q_omset && $r = sdb_fetch_assoc($q_omset)) ? floatval($r['total'] ?? 0) : 0;

// 3. Konsumen Bertransaksi pada tahun tersebut (unik per id_konsumen berdasarkan tgl_booking)
$q_konsumen = sdb_query($koneksi, "SELECT COUNT(DISTINCT id_konsumen) as jml FROM data_transaksi WHERE tgl_booking >= '$start_date' AND tgl_booking < '$end_date' AND id_konsumen IS NOT NULL");
$tot_konsumen = ($q_konsumen && $r = sdb_fetch_assoc($q_konsumen)) ? intval($r['jml'] ?? 0) : 0;

// 4. Data per Bulan (Jan - Des) untuk Chart & Tabel Bulanan
$monthly_omset = array_fill(1, 12, 0.0);
$monthly_units = array_fill(1, 12, 0);

// Ambil pembayaran dan agregasi per bulan di PHP (portable)
$q_bayar = sdb_query($koneksi, "SELECT tgl_bayar, jumlah_bayar FROM data_pembayaran WHERE tgl_bayar >= '$start_date' AND tgl_bayar < '$end_date'");
if ($q_bayar) {
    while ($row = sdb_fetch_assoc($q_bayar)) {
        $tgl = $row['tgl_bayar'] ?? '';
        if ($tgl) {
            $m = (int)date('n', strtotime($tgl));
            if ($m >= 1 && $m <= 12) $monthly_omset[$m] += floatval($row['jumlah_bayar'] ?? 0);
        }
    }
}

// Ambil transaksi dan agregasi per bulan di PHP (portable)
$q_trx = sdb_query($koneksi, "SELECT tgl_booking FROM data_transaksi WHERE tgl_booking >= '$start_date' AND tgl_booking < '$end_date'");
if ($q_trx) {
    while ($row = sdb_fetch_assoc($q_trx)) {
        $tgl = $row['tgl_booking'] ?? '';
        if ($tgl) {
            $m = (int)date('n', strtotime($tgl));
            if ($m >= 1 && $m <= 12) $monthly_units[$m] += 1;
        }
    }
}

$nama_bulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

// 5. Rekap per Cluster pada Tahun Terpilih
$q_cluster_rekap = sdb_query($koneksi, "SELECT c.cluster_name, 
    COUNT(t.id_transaksi) as jml_trx, 
    SUM(COALESCE(t.harga_deal, r.harga_jual, 0)) as total_nilai 
    FROM data_cluster c 
    LEFT JOIN data_rumah r ON c.id_cluster = r.id_cluster 
    LEFT JOIN data_transaksi t ON r.id_rumah = t.id_rumah AND t.tgl_booking >= '$start_date' AND t.tgl_booking < '$end_date'
    GROUP BY c.id_cluster, c.cluster_name
    ORDER BY c.cluster_name ASC");

// Kumpulkan cluster yang punya transaksi di tahun terpilih (tahun kosong => tabel kosong)
$cluster_rows = [];
$cluster_query_ok = false;
if ($q_cluster_rekap) {
    $cluster_query_ok = true;
    while ($cr = sdb_fetch_assoc($q_cluster_rekap)) {
        if (intval($cr['jml_trx'] ?? 0) > 0) {
            $cluster_rows[] = $cr;
        }
    }
}

// Apakah ada data sama sekali di tahun terpilih?
$has_data = ($tot_omset > 0 || $tot_unit_terjual > 0 || $tot_konsumen > 0);

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <?php include "pwa_head.php"; ?>
    <link rel="icon" type="image/png" href="assets/images/favicon/favicon.png">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__.'/assets/css/style.css') ?>">
    <title>Rekap Tahunan <?= $selected_year ?> - Shankara Dev</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --primary-blue: #1e3a8a;
            --primary-blue-light: #3b82f6;
        }
        .content-card {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            border: 1px solid #e2e8f0;
        }
        .stat-card {
            border-radius: 16px;
            border: none;
            transition: transform 0.2s ease;
        }
        .stat-card:hover {
            transform: translateY(-3px);
        }
        .filter-pill {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 50rem;
            padding: 6px 16px;
            font-size: 0.875rem;
        }
        @media print {
            .no-print { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; }
            .content-card { border: none !important; box-shadow: none !important; }
        }
    </style>
</head>
<body>
    <?php include "sidebar.php"; ?>
    <div class="main-content">
        <div class="container-xxl px-4 py-3">
            
            <!-- HEADER & FILTER -->
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
                <div>
                    <h1 class="h4 mb-1 fw-bold text-dark"><i class="bi bi-calendar3-range text-primary me-2"></i>Rekap Tahunan (<?= $selected_year ?>)</h1>
                    <p class="text-muted small mb-0">Ringkasan performa penjualan, omset pembayaran, dan statistik operasional tahun <?= $selected_year ?></p>
                </div>
                <div class="d-flex align-items-center gap-2 no-print">
                    <form method="GET" class="d-flex align-items-center gap-2">
                        <select name="tahun" class="form-select filter-pill fw-semibold" onchange="this.form.submit()">
                            <?php foreach ($years_list as $y): ?>
                                <option value="<?= $y ?>" <?= $selected_year == $y ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <button onclick="window.print()" class="btn btn-outline-secondary rounded-pill px-3 py-1.5 small fw-semibold">
                        <i class="bi bi-printer me-1"></i> Cetak / PDF
                    </button>
                </div>
            </div>

            <?php if (!$has_data): ?>
            <div class="alert alert-info border-0 shadow-sm rounded-4 mb-4 no-print" role="alert">
                <i class="bi bi-info-circle me-2"></i>
                <strong>Belum ada data untuk tahun <?= $selected_year ?>.</strong>
                Data tahun <?= $selected_year ?> masih kosong dan akan terisi otomatis dari transaksi/pembayaran bertanggal 1 Januari – 31 Desember <?= $selected_year ?>.
            </div>
            <?php endif; ?>

            <!-- STAT CARDS -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card stat-card shadow-sm p-4 bg-white border-start border-4 border-primary">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <span class="text-muted small fw-semibold text-uppercase">Total Omset Masuk</span>
                                <h3 class="fw-bold mb-0 text-dark mt-1">Rp <?= number_format($tot_omset, 0, ',', '.') ?></h3>
                                <small class="text-success"><i class="bi bi-arrow-up-short"></i> Akumulasi tahun <?= $selected_year ?></small>
                            </div>
                            <div class="rounded-circle p-3 bg-primary bg-opacity-10 text-primary fs-4">
                                <i class="bi bi-cash-stack"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card stat-card shadow-sm p-4 bg-white border-start border-4 border-success">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <span class="text-muted small fw-semibold text-uppercase">Unit Terjual / Booking</span>
                                <h3 class="fw-bold mb-0 text-dark mt-1"><?= $tot_unit_terjual ?> <span class="fs-6 fw-normal text-muted">Unit</span></h3>
                                <small class="text-success"><i class="bi bi-house-check"></i> Transaksi sah tahun <?= $selected_year ?></small>
                            </div>
                            <div class="rounded-circle p-3 bg-success bg-opacity-10 text-success fs-4">
                                <i class="bi bi-houses"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card stat-card shadow-sm p-4 bg-white border-start border-4 border-warning">
                        <div class="d-flex align-items-center justify-content-between">
                            <div>
                                <span class="text-muted small fw-semibold text-uppercase">Konsumen Bertransaksi</span>
                                <h3 class="fw-bold mb-0 text-dark mt-1"><?= $tot_konsumen ?> <span class="fs-6 fw-normal text-muted">Orang</span></h3>
                                <small class="text-muted"><i class="bi bi-people"></i> Konsumen unik tahun <?= $selected_year ?></small>
                            </div>
                            <div class="rounded-circle p-3 bg-warning bg-opacity-10 text-warning fs-4">
                                <i class="bi bi-people-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CHARTS SECTION -->
            <div class="row g-4 mb-4">
                <div class="col-lg-8">
                    <div class="content-card p-4 h-100">
                        <h5 class="fw-bold mb-3 text-dark"><i class="bi bi-bar-chart-line text-primary me-2"></i>Grafik Omset Bulanan (<?= $selected_year ?>)</h5>
                        <div style="height: 320px;">
                            <canvas id="omsetChart"></canvas>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="content-card p-4 h-100">
                        <h5 class="fw-bold mb-3 text-dark"><i class="bi bi-pie-chart text-primary me-2"></i>Unit Terjual per Bulan</h5>
                        <div style="height: 320px;">
                            <canvas id="unitChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TABEL REKAP BULANAN -->
            <div class="content-card p-4 mb-4">
                <h5 class="fw-bold mb-3 text-dark"><i class="bi bi-table text-primary me-2"></i>Detail Rekap Bulanan <?= $selected_year ?></h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" style="font-size: 0.9rem;">
                        <thead class="table-light text-muted">
                            <tr>
                                <th>Bulan</th>
                                <th class="text-center">Unit Terjual</th>
                                <th class="text-end">Omset Pembayaran (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $sum_u = 0; $sum_o = 0;
                            foreach ($nama_bulan as $num => $bname): 
                                $u = $monthly_units[$num];
                                $o = $monthly_omset[$num];
                                $sum_u += $u;
                                $sum_o += $o;
                            ?>
                            <tr>
                                <td class="fw-semibold"><?= $bname ?></td>
                                <td class="text-center"><?= $u > 0 ? '<span class="badge bg-success bg-opacity-10 text-success px-3 py-1">'.$u.' Unit</span>' : '<span class="text-muted">-</span>' ?></td>
                                <td class="text-end fw-semibold"><?= $o > 0 ? 'Rp ' . number_format($o, 0, ',', '.') : '<span class="text-muted">-</span>' ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td>TOTAL TAHUN <?= $selected_year ?></td>
                                <td class="text-center text-success"><?= $sum_u ?> Unit</td>
                                <td class="text-end text-primary">Rp <?= number_format($sum_o, 0, ',', '.') ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- TABEL REKAP PER CLUSTER -->
            <div class="content-card p-4">
                <h5 class="fw-bold mb-3 text-dark"><i class="bi bi-geo-alt text-primary me-2"></i>Performa Penjualan per Cluster (<?= $selected_year ?>)</h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" style="font-size: 0.9rem;">
                        <thead class="table-light text-muted">
                            <tr>
                                <th>Nama Cluster</th>
                                <th class="text-center">Jumlah Transaksi</th>
                                <th class="text-end">Total Nilai Penjualan (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($cluster_rows)): ?>
                                <?php foreach ($cluster_rows as $cr): ?>
                                <tr>
                                    <td class="fw-semibold text-dark"><?= htmlspecialchars($cr['cluster_name']) ?></td>
                                    <td class="text-center"><span class="badge bg-primary bg-opacity-10 text-primary px-3 py-1"><?= intval($cr['jml_trx']) ?> Unit</span></td>
                                    <td class="text-end fw-semibold">Rp <?= number_format(floatval($cr['total_nilai'] ?? 0), 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php elseif (!$cluster_query_ok): ?>
                                <tr>
                                    <td colspan="3" class="text-center py-4 text-danger">Gagal memuat data cluster: <?= htmlspecialchars(sdb_error($koneksi)) ?></td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="3" class="text-center py-4 text-muted">Belum ada data cluster untuk tahun <?= $selected_year ?>.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Data Bulanan dari PHP
        const monthlyOmset = <?= json_encode(array_values($monthly_omset)) ?>;
        const monthlyUnits = <?= json_encode(array_values($monthly_units)) ?>;
        const labelBulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];

        // Chart Omset Bulanan
        const ctxOmset = document.getElementById('omsetChart').getContext('2d');
        new Chart(ctxOmset, {
            type: 'bar',
            data: {
                labels: labelBulan,
                datasets: [{
                    label: 'Omset (Rp)',
                    data: monthlyOmset,
                    backgroundColor: 'rgba(30, 58, 138, 0.8)',
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                if (value >= 1000000) {
                                    return 'Rp ' + (value / 1000000).toFixed(0) + ' Jt';
                                }
                                return 'Rp ' + value;
                            }
                        }
                    }
                }
            }
        });

        // Chart Unit Bulanan
        const ctxUnit = document.getElementById('unitChart').getContext('2d');
        new Chart(ctxUnit, {
            type: 'line',
            data: {
                labels: labelBulan,
                datasets: [{
                    label: 'Unit Terjual',
                    data: monthlyUnits,
                    borderColor: '#22c55e',
                    backgroundColor: 'rgba(34, 197, 94, 0.1)',
                    fill: true,
                    tension: 0.3,
                    pointRadius: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 1 }
                    }
                }
            }
        });
    </script>
</body>
</html>
