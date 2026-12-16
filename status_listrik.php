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

// Proteksi CSRF global untuk semua aksi POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_verify()) {
    http_response_code(403);
    die("Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.");
}

// Mencegah browser caching halaman ini agar data selalu refresh dari server
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: Wed, 11 Jan 1984 05:00:00 GMT");

// Auto-create table jika belum ada (jalan sekali di pertama kali akses)
sdb_query($koneksi, "CREATE TABLE IF NOT EXISTS data_status_listrik (
    id_status SERIAL PRIMARY KEY,
    id_rumah INT NOT NULL,
    status_listrik VARCHAR(30) DEFAULT 'Belum Terpasang',
    tanggal_survey DATE NULL,
    tanggal_pasang DATE NULL,
    daya_listrik VARCHAR(20) NULL,
    nomor_meter VARCHAR(50) NULL,
    catatan TEXT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// --- DATABASE SETUP: Tabel status_listrik ---
// Jalankan query ini sekali di database (sudah termasuk di create_schema.sql update)
// CREATE TABLE IF NOT EXISTS data_status_listrik (
//     id_status INT PRIMARY KEY AUTO_INCREMENT,
//     id_rumah INT NOT NULL,
//     status_listrik ENUM('Belum Terpasang','Menunggu Survey','Proses Pemasangan','Terpasang','Batal') DEFAULT 'Belum Terpasang',
//     tanggal_survey DATE NULL,
//     tanggal_pasang DATE NULL,
//     daya_listrik VARCHAR(20) NULL COMMENT 'Contoh: 900VA, 1300VA, 2200VA',
//     nomor_meter VARCHAR(50) NULL,
//     catatan TEXT NULL,
//     updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
//     FOREIGN KEY (id_rumah) REFERENCES rumah(id_rumah) ON DELETE CASCADE
// ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

// 1. LOGIKA UPDATE SINGLE STATUS
if (isset($_POST['simpan_status'])) {
    $id_rumah = intval($_POST['id_rumah']);
    $status = sdb_real_escape_string($koneksi, $_POST['status_listrik']);
    $tgl_survey = !empty($_POST['tanggal_survey']) ? "'" . sdb_real_escape_string($koneksi, $_POST['tanggal_survey']) . "'" : 'NULL';
    $tgl_pasang = !empty($_POST['tanggal_pasang']) ? "'" . sdb_real_escape_string($koneksi, $_POST['tanggal_pasang']) . "'" : 'NULL';
    $daya = sdb_real_escape_string($koneksi, $_POST['daya_listrik'] ?? '');
    $nomor_meter = sdb_real_escape_string($koneksi, $_POST['nomor_meter'] ?? '');
    $catatan = sdb_real_escape_string($koneksi, $_POST['catatan'] ?? '');

    // Ensure table exists
    sdb_query($koneksi, "CREATE TABLE IF NOT EXISTS data_status_listrik (
        id_status SERIAL PRIMARY KEY,
        id_rumah INT NOT NULL,
        status_listrik VARCHAR(30) DEFAULT 'Belum Terpasang',
        tanggal_survey DATE NULL,
        tanggal_pasang DATE NULL,
        daya_listrik VARCHAR(20) NULL,
        nomor_meter VARCHAR(50) NULL,
        catatan TEXT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $cek = sdb_query($koneksi, "SELECT * FROM data_status_listrik WHERE id_rumah = '$id_rumah'");
    if (sdb_num_rows($cek) > 0) {
        $query = "UPDATE data_status_listrik SET 
                    status_listrik='$status', 
                    tanggal_survey=$tgl_survey, 
                    tanggal_pasang=$tgl_pasang, 
                    daya_listrik='$daya', 
                    nomor_meter='$nomor_meter', 
                    catatan='$catatan' 
                  WHERE id_rumah='$id_rumah'";
    } else {
        $query = "INSERT INTO data_status_listrik (id_rumah, status_listrik, tanggal_survey, tanggal_pasang, daya_listrik, nomor_meter, catatan) 
                  VALUES ('$id_rumah', '$status', $tgl_survey, $tgl_pasang, '$daya', '$nomor_meter', '$catatan')";
    }
    $ok = sdb_query($koneksi, $query);
    if (!$ok) {
        $_SESSION['flash_error'] = 'Gagal menyimpan status listrik: ' . sdb_error($koneksi);
    } else {
        $_SESSION['flash_success'] = 'Status listrik berhasil disimpan!';
    }
    session_write_close();
    header("Location: status_listrik.php");
    exit();
}

// 2. LOGIKA UPDATE MASSAL (BULK EDIT)
if (isset($_POST['simpan_massal'])) {
    if (!empty($_POST['id_rumah_selected']) && is_array($_POST['id_rumah_selected'])) {
        $status = sdb_real_escape_string($koneksi, $_POST['massal_status']);
        $tgl_survey = !empty($_POST['massal_tgl_survey']) ? "'" . sdb_real_escape_string($koneksi, $_POST['massal_tgl_survey']) . "'" : 'NULL';
        $tgl_pasang = !empty($_POST['massal_tgl_pasang']) ? "'" . sdb_real_escape_string($koneksi, $_POST['massal_tgl_pasang']) . "'" : 'NULL';
        $daya = sdb_real_escape_string($koneksi, $_POST['massal_daya'] ?? '');
        $catatan = sdb_real_escape_string($koneksi, $_POST['massal_catatan'] ?? '');

        foreach ($_POST['id_rumah_selected'] as $id_rumah_raw) {
            $id_rumah = intval($id_rumah_raw);
            // Ensure table exists
            sdb_query($koneksi, "CREATE TABLE IF NOT EXISTS data_status_listrik (
                id_status SERIAL PRIMARY KEY,
                id_rumah INT NOT NULL,
                status_listrik VARCHAR(30) DEFAULT 'Belum Terpasang',
                tanggal_survey DATE NULL,
                tanggal_pasang DATE NULL,
                daya_listrik VARCHAR(20) NULL,
                nomor_meter VARCHAR(50) NULL,
                catatan TEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
            $cek = sdb_query($koneksi, "SELECT * FROM data_status_listrik WHERE id_rumah = '$id_rumah'");
            if (sdb_num_rows($cek) > 0) {
                $query = "UPDATE data_status_listrik SET 
                            status_listrik='$status', 
                            tanggal_survey=$tgl_survey, 
                            tanggal_pasang=$tgl_pasang, 
                            daya_listrik='$daya', 
                            catatan='$catatan' 
                          WHERE id_rumah='$id_rumah'";
            } else {
                $query = "INSERT INTO data_status_listrik (id_rumah, status_listrik, tanggal_survey, tanggal_pasang, daya_listrik, catatan) 
                          VALUES ('$id_rumah', '$status', $tgl_survey, $tgl_pasang, '$daya', '$catatan')";
            }
            sdb_query($koneksi, $query);
        }
        $_SESSION['flash_success'] = 'Status listrik massal berhasil diupdate!';
    } else {
        $_SESSION['flash_error'] = 'Tidak ada unit yang dipilih!';
    }
    session_write_close();
    header("Location: status_listrik.php");
    exit();
}

// --- FILTERS ---
$filter_keyword = isset($_GET['keyword']) ? sdb_real_escape_string($koneksi, $_GET['keyword']) : '';
$filter_cluster = isset($_GET['cluster']) ? sdb_real_escape_string($koneksi, $_GET['cluster']) : '';
$filter_status  = isset($_GET['status']) ? sdb_real_escape_string($koneksi, $_GET['status']) : '';
$filter_tipe    = isset($_GET['tipe']) ? sdb_real_escape_string($koneksi, $_GET['tipe']) : '';

// --- DATA UNITS DENGAN STATUS LISTRIK ---
$queryUnits = "SELECT r.*, c.cluster_name 
               FROM data_rumah r 
               LEFT JOIN data_cluster c ON r.id_cluster = c.id_cluster 
               WHERE 1=1";

if (!empty($filter_keyword)) {
    $queryUnits .= " AND (r.no_blok LIKE '%$filter_keyword%' 
                       OR r.tipe_rumah LIKE '%$filter_keyword%' 
                       OR r.no_shm LIKE '%$filter_keyword%' 
                       OR c.cluster_name LIKE '%$filter_keyword%')";
}
if (!empty($filter_cluster)) {
    $queryUnits .= " AND r.id_cluster = '$filter_cluster'";
}
if (!empty($filter_status)) {
    $queryUnits .= " AND (SELECT status_listrik FROM data_status_listrik WHERE id_rumah = r.id_rumah LIMIT 1) = '$filter_status'";
}
if (!empty($filter_tipe)) {
    $queryUnits .= " AND r.tipe_rumah = '$filter_tipe'";
}
$queryUnits .= " ORDER BY c.cluster_name ASC, r.no_blok ASC";

$resultUnits = sdb_query($koneksi, $queryUnits);

// Ambil data cluster untuk filter dropdown
$clusters = sdb_query($koneksi, "SELECT id_cluster, cluster_name FROM data_cluster ORDER BY cluster_name ASC");
$tipeRumah = sdb_query($koneksi, "SELECT DISTINCT tipe_rumah FROM data_rumah ORDER BY tipe_rumah ASC");

// Status options untuk dropdown
$statusOptions = ['Belum Terpasang', 'Menunggu Survey', 'Proses Pemasangan', 'Terpasang', 'Batal'];

// Badge mapping
$statusBadgeMap = [
    'Belum Terpasang'    => 'bg-secondary',
    'Menunggu Survey'    => 'bg-info text-dark',
    'Proses Pemasangan'  => 'bg-warning text-dark',
    'Terpasang'          => 'bg-success',
    'Batal'              => 'bg-danger',
];

$statusIconMap = [
    'Belum Terpasang'    => 'bi-lightning-charge',
    'Menunggu Survey'    => 'bi-clock-history',
    'Proses Pemasangan'  => 'bi-gear-wide-connected',
    'Terpasang'          => 'bi-lightning-fill',
    'Batal'              => 'bi-x-circle',
];

// Helper: get status for a unit
function getStatusListrik($koneksi, $id_rumah) {
    $q = sdb_query($koneksi, "SELECT status_listrik, tanggal_survey, tanggal_pasang, daya_listrik, nomor_meter, catatan 
                              FROM data_status_listrik WHERE id_rumah = " . intval($id_rumah) . " LIMIT 1");
    if ($q && sdb_num_rows($q) > 0) {
        return sdb_fetch_assoc($q);
    }
    return ['status_listrik' => 'Belum Terpasang'];
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <?php include "pwa_head.php"; ?>
    <link rel="icon" type="image/png" href="assets/images/favicon/favicon.png">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__.'/assets/css/style.css') ?>">
    <title>Status Pemasangan Listrik - Shankara Dev</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        :root {
            --primary-blue: #1e3a8a;
            --primary-blue-light: #3b82f6;
        }

        .filter-input {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 30px;
            font-size: 0.875rem;
            padding: 8px 16px;
            transition: all 0.2s ease;
        }
        .filter-input:focus {
            background-color: #fff;
            border-color: var(--primary-blue);
            box-shadow: 0 0 0 3px rgba(30, 58, 138, 0.1);
        }
        .form-check-input:checked {
            background-color: var(--primary-blue);
            border-color: var(--primary-blue);
        }
        .content-card {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05), 0 1px 2px rgba(0,0,0,0.03);
            border: 1px solid #e2e8f0;
        }
        .table th { font-weight: 600; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.3px; }
        .badge-status { font-size: 0.75rem; padding: 0.35em 0.65em; }
        
        /* ANIMASI LISTRIK */
        .electric-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            font-size: 1rem;
            transition: all 0.3s ease;
        }
        .electric-icon.animated {
            animation: electricPulse 1.5s infinite ease-in-out;
        }
        @keyframes electricPulse {
            0%, 100% { transform: scale(1); box-shadow: 0 0 0 rgba(30, 58, 138, 0.4); }
            50% { transform: scale(1.15); box-shadow: 0 0 12px rgba(30, 58, 138, 0.6); }
        }
        .electric-icon.spark {
            animation: electricSpark 0.8s infinite alternate;
        }
        @keyframes electricSpark {
            0% { transform: rotate(-15deg) scale(1); }
            100% { transform: rotate(15deg) scale(1.1); }
        }
        .electric-icon.zap {
            animation: electricZap 2s infinite;
        }
        @keyframes electricZap {
            0%, 90%, 100% { opacity: 1; transform: scale(1) rotate(0deg); }
            92% { opacity: 0.7; transform: scale(1.2) rotate(-5deg); }
            94% { opacity: 1; transform: scale(1) rotate(5deg); }
            96% { opacity: 0.8; transform: scale(1.1) rotate(-3deg); }
            98% { opacity: 1; transform: scale(1) rotate(0deg); }
        }
        .electric-icon.bolt {
            animation: electricBolt 1.2s infinite ease-in-out;
        }
        @keyframes electricBolt {
            0%, 100% { transform: translateY(0) scale(1); }
            50% { transform: translateY(-3px) scale(1.1); }
        }
        .electric-icon.glow {
            animation: electricGlow 2s infinite ease-in-out;
        }
        @keyframes electricGlow {
            0%, 100% { box-shadow: 0 0 5px currentColor; }
            50% { box-shadow: 0 0 20px currentColor, 0 0 30px currentColor; }
        }

        /* Status-specific animations */
        .status-Terpasang .electric-icon { animation: electricGlow 2s infinite ease-in-out; color: #22c55e; background: rgba(34, 197, 94, 0.15); }
        .status-Proses-Pemasangan .electric-icon { animation: electricZap 1.5s infinite; color: #f59e0b; background: rgba(245, 158, 11, 0.15); }
        'Menunggu Survey' .electric-icon { animation: electricBolt 2s infinite; color: #3b82f6; background: rgba(59, 130, 246, 0.15); }
        .status-Belum-Terpasang .electric-icon { animation: none; color: #94a3b8; background: rgba(148, 163, 184, 0.15); opacity: 0.6; }
        .status-Batal .electric-icon { animation: none; color: #ef4444; background: rgba(239, 68, 68, 0.15); opacity: 0.7; }

        /* Animation on hover for table row */
        tbody tr:hover .electric-icon {
            transform: scale(1.2);
        }

        .modal-content { border-radius: 16px; }
        .modal-header { border-bottom: 1px solid #e2e8f0; }
        .btn-filter-pill { border-radius: 30px; padding: 8px 20px; }
        .dropdown-menu { border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 10px 25px rgba(0,0,0,0.08); }
        .dropdown-item { padding: 0.5rem 1rem; font-size: 0.875rem; }
        .dropdown-item:hover { background: #f1f5f9; }
    </style>
</head>
<body>
    <?php include "sidebar.php"; ?>
    <div class="main-content">
        <div class="container-xxl px-4 py-3">
        <header class="topbar mb-4">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="flex-shrink-1 min-width-0">
                    <h1 class="h5 mb-1 fw-bold text-dark" style="max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">Status Pemasangan Listrik</h1>
                    <p class="text-muted small mb-0">Kelola status pemasangan listrik PLN per unit rumah</p>
                </div>
                <button class="btn btn-primary rounded-pill px-3 flex-shrink-0" data-bs-toggle="modal" data-bs-target="#modalBulkEdit" type="button">
                    <i class="bi bi-lightning-charge me-1"></i> Edit Massal
                </button>
            </div>
        </header>

        <!-- FLASH MESSAGES -->
        <?php if (!empty($_SESSION['flash_success'])): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-4 mb-3" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i><?= $_SESSION['flash_success'] ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['flash_success']);
        endif; ?>
        <?php if (!empty($_SESSION['flash_error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-4 mb-3" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $_SESSION['flash_error'] ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['flash_error']);
        endif; ?>

        <div class="content-card mb-4">
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Cari (Blok, Tipe, SHM, Cluster)</label>
                            <input type="text" name="keyword" class="form-control filter-input" placeholder="Kata kunci..." value="<?= htmlspecialchars($filter_keyword) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Cluster</label>
                            <select name="cluster" class="form-select filter-input">
                                <option value="">Semua Cluster</option>
                                <?php if ($clusters && sdb_num_rows($clusters) > 0): ?>
                                    <?php while ($c = sdb_fetch_assoc($clusters)): ?>
                                        <option value="<?= $c['id_cluster'] ?>" <?= $filter_cluster == $c['id_cluster'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($c['cluster_name']) ?>
                                        </option>
                                    <?php endwhile; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Status Listrik</label>
                            <select name="status" class="form-select filter-input">
                                <option value="">Semua Status</option>
                                <?php foreach ($statusOptions as $opt): ?>
                                    <option value="<?= htmlspecialchars($opt) ?>" <?= $filter_status === $opt ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($opt) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Tipe Rumah</label>
                            <select name="tipe" class="form-select filter-input">
                                <option value="">Semua Tipe</option>
                                <?php if ($tipeRumah && sdb_num_rows($tipeRumah) > 0): ?>
                                    <?php while ($t = sdb_fetch_assoc($tipeRumah)): ?>
                                        <option value="<?= htmlspecialchars($t['tipe_rumah']) ?>" <?= $filter_tipe === $t['tipe_rumah'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($t['tipe_rumah']) ?>
                                        </option>
                                    <?php endwhile; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn btn-filter-pill w-100 d-flex align-items-center justify-content-center gap-2">
                                <i class="bi bi-funnel-fill"></i> Filter
                            </button>
                            <?php if (!empty($filter_keyword) || !empty($filter_cluster) || !empty($filter_status) || !empty($filter_tipe)): ?>
                                <a href="status_listrik.php" class="btn btn-outline-secondary d-flex align-items-center justify-content-center rounded-circle w-100" title="Reset Filter">
                                    <i class="bi bi-arrow-counterclockwise"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <div class="content-card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="listrikTable" style="font-size: 0.88rem;">
                        <thead>
                            <tr class="text-muted">
                                <th style="width: 40px;"><input type="checkbox" id="selectAllUnits" class="form-check-input"></th>
                                <th>Cluster</th>
                                <th>No. Blok</th>
                                <th>Tipe Rumah</th>
                                <th>Status Listrik</th>
                                <th>Tgl. Survey</th>
                                <th>Tgl. Pasang</th>
                                <th>Daya</th>
                                <th>No. Meter</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($resultUnits && sdb_num_rows($resultUnits) > 0): ?>
                                <?php while ($row = sdb_fetch_assoc($resultUnits)): ?>
                                    <?php 
                                        $statusData = getStatusListrik($koneksi, $row['id_rumah']);
                                        $status = $statusData['status_listrik'];
                                        $badgeClass = $statusBadgeMap[$status] ?? 'bg-secondary';
                                        $iconClass = $statusIconMap[$status] ?? 'bi-lightning-charge';
                                        $statusClass = 'status-' . str_replace(' ', '-', $status);
                                    ?>
                                    <tr class="<?= $statusClass ?>">
                                        <td class="text-center">
                                            <input type="checkbox" name="id_rumah_selected[]" value="<?= $row['id_rumah'] ?>" class="form-check-input unit-checkbox">
                                        </td>
                                        <td class="fw-bold text-dark"><?= htmlspecialchars($row['cluster_name'] ?? 'SHANKARA RESIDENCE') ?></td>
                                        <td><span class="badge bg-dark">Blok <?= htmlspecialchars($row['no_blok']) ?></span></td>
                                        <td><?= htmlspecialchars($row['tipe_rumah']) ?></td>
                                        <td>
                                            <span class="badge <?= $badgeClass ?> badge-status px-3 py-2 d-inline-flex align-items-center gap-1">
                                                <i class="bi <?= $iconClass ?> electric-icon animated"></i>
                                                <?= htmlspecialchars($status) ?>
                                            </span>
                                        </td>
                                        <td><?= !empty($statusData['tanggal_survey']) ? date('d/m/Y', strtotime($statusData['tanggal_survey'])) : '<span class="text-muted small">-</span>' ?></td>
                                        <td><?= !empty($statusData['tanggal_pasang']) ? date('d/m/Y', strtotime($statusData['tanggal_pasang'])) : '<span class="text-muted small">-</span>' ?></td>
                                        <td><?= !empty($statusData['daya_listrik']) ? htmlspecialchars($statusData['daya_listrik']) : '<span class="text-muted small">-</span>' ?></td>
                                        <td><?= !empty($statusData['nomor_meter']) ? '<span class="fw-monospace text-primary">' . htmlspecialchars($statusData['nomor_meter']) . '</span>' : '<span class="text-muted small">-</span>' ?></td>
                                        <td class="text-center">
                                            <button class="btn btn-sm btn-link text-primary p-0 me-2" data-bs-toggle="modal" data-bs-target="#modalEditListrik<?= $row['id_rumah'] ?>" title="Edit Status">
                                                <i class="bi bi-lightning-charge fs-6"></i>
                                            </button>
                                            <button class="btn btn-sm btn-link text-info p-0" data-bs-toggle="modal" data-bs-target="#modalDetailListrik<?= $row['id_rumah'] ?>" title="Detail">
                                                <i class="bi bi-info-circle fs-6"></i>
                                            </button>
                                        </td>
                                    </tr>

                                    <!-- MODAL EDIT STATUS LISTRIK -->
                                    <div class="modal fade" id="modalEditListrik<?= $row['id_rumah'] ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-dialog-centered text-start">
                                            <div class="modal-content border-0 rounded-4 shadow">
                                                <div class="modal-header border-0 pb-0 bg-primary text-white rounded-top-4">
                                                    <h5 class="modal-title fw-bold"><i class="bi bi-lightning-charge me-2"></i>Edit Status Listrik</h5>
                                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                                </div>
                                                <form action="status_listrik.php" method="POST">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="id_rumah" value="<?= $row['id_rumah'] ?>">
                                                    <div class="modal-body py-3">
                                                        <div class="row g-3">
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Cluster / Blok</label>
                                                                <input type="text" class="form-control form-control-sm" value="<?= htmlspecialchars(($row['cluster_name'] ?? 'SHANKARA RESIDENCE') . ' - Blok ' . $row['no_blok']) ?>" readonly style="background:#f8fafc;">
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Tipe Rumah</label>
                                                                <input type="text" class="form-control form-control-sm" value="<?= htmlspecialchars($row['tipe_rumah']) ?>" readonly style="background:#f8fafc;">
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Status Listrik <span class="text-danger">*</span></label>
                                                                <select name="status_listrik" class="form-select form-control-sm" required>
                                                                    <?php foreach ($statusOptions as $opt): ?>
                                                                        <option value="<?= htmlspecialchars($opt) ?>" <?= $status === $opt ? 'selected' : '' ?>>
                                                                            <?= htmlspecialchars($opt) ?>
                                                                        </option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Daya Listrik</label>
                                                                <select name="daya_listrik" class="form-select form-control-sm">
                                                                    <option value="">Pilih Daya</option>
                                                                    <option value="450VA" <?= ($statusData['daya_listrik'] ?? '') === '450VA' ? 'selected' : '' ?>>450 VA</option>
                                                                    <option value="900VA" <?= ($statusData['daya_listrik'] ?? '') === '900VA' ? 'selected' : '' ?>>900 VA</option>
                                                                    <option value="1300VA" <?= ($statusData['daya_listrik'] ?? '') === '1300VA' ? 'selected' : '' ?>>1300 VA</option>
                                                                    <option value="2200VA" <?= ($statusData['daya_listrik'] ?? '') === '2200VA' ? 'selected' : '' ?>>2200 VA</option>
                                                                    <option value="3500VA" <?= ($statusData['daya_listrik'] ?? '') === '3500VA' ? 'selected' : '' ?>>3500 VA</option>
                                                                    <option value="4400VA" <?= ($statusData['daya_listrik'] ?? '') === '4400VA' ? 'selected' : '' ?>>4400 VA</option>
                                                                    <option value="5500VA" <?= ($statusData['daya_listrik'] ?? '') === '5500VA' ? 'selected' : '' ?>>5500 VA</option>
                                                                    <option value="Custom" <?= !in_array($statusData['daya_listrik'] ?? '', ['450VA','900VA','1300VA','2200VA','3500VA','4400VA','5500VA','']) ? 'selected' : '' ?>>Custom</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Tanggal Survey</label>
                                                                <input type="date" name="tanggal_survey" class="form-control form-control-sm" value="<?= $statusData['tanggal_survey'] ?? '' ?>">
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Tanggal Pasang</label>
                                                                <input type="date" name="tanggal_pasang" class="form-control form-control-sm" value="<?= $statusData['tanggal_pasang'] ?? '' ?>">
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label small fw-semibold">Nomor Meter</label>
                                                                <input type="text" name="nomor_meter" class="form-control form-control-sm" placeholder="Contoh: 123456789012" value="<?= htmlspecialchars($statusData['nomor_meter'] ?? '') ?>">
                                                            </div>
                                                            <div class="col-12">
                                                                <label class="form-label small fw-semibold">Catatan</label>
                                                                <textarea name="catatan" class="form-control form-control-sm" rows="2" placeholder="Catatan tambahan..."><?= htmlspecialchars($statusData['catatan'] ?? '') ?></textarea>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer border-0 pt-0">
                                                        <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                                                        <button type="submit" name="simpan_status" class="btn btn-primary btn-sm rounded-pill px-4">
                                                            <i class="bi bi-save me-1"></i> Simpan
                                                        </button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- MODAL DETAIL STATUS LISTRIK -->
                                    <div class="modal fade" id="modalDetailListrik<?= $row['id_rumah'] ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog modal-dialog-centered modal-sm text-start">
                                            <div class="modal-content border-0 rounded-4 shadow">
                                                <div class="modal-header border-0 pb-0 bg-info text-white rounded-top-4">
                                                    <h5 class="modal-title fw-bold"><i class="bi bi-info-circle me-2"></i>Detail Status Listrik</h5>
                                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                                </div>
                                                <div class="modal-body py-3">
                                                    <dl class="row mb-0 small">
                                                        <dt class="col-sm-4 text-muted">Cluster / Blok</dt>
                                                        <dd class="col-sm-8 fw-semibold"><?= htmlspecialchars(($row['cluster_name'] ?? 'SHANKARA RESIDENCE') . ' - Blok ' . $row['no_blok']) ?></dd>
                                                        <dt class="col-sm-4 text-muted">Tipe Rumah</dt>
                                                        <dd class="col-sm-8"><?= htmlspecialchars($row['tipe_rumah']) ?></dd>
                                                        <dt class="col-sm-4 text-muted">Status Listrik</dt>
                                                        <dd class="col-sm-8">
                                                            <span class="badge <?= $badgeClass ?> px-3 py-2 d-inline-flex align-items-center gap-1">
                                                                <i class="bi <?= $iconClass ?> electric-icon animated"></i>
                                                                <?= htmlspecialchars($status) ?>
                                                            </span>
                                                        </dd>
                                                        <dt class="col-sm-4 text-muted">Tgl. Survey</dt>
                                                        <dd class="col-sm-8"><?= !empty($statusData['tanggal_survey']) ? date('d/m/Y', strtotime($statusData['tanggal_survey'])) : '-' ?></dd>
                                                        <dt class="col-sm-4 text-muted">Tgl. Pasang</dt>
                                                        <dd class="col-sm-8"><?= !empty($statusData['tanggal_pasang']) ? date('d/m/Y', strtotime($statusData['tanggal_pasang'])) : '-' ?></dd>
                                                        <dt class="col-sm-4 text-muted">Daya Listrik</dt>
                                                        <dd class="col-sm-8"><?= !empty($statusData['daya_listrik']) ? htmlspecialchars($statusData['daya_listrik']) : '-' ?></dd>
                                                        <dt class="col-sm-4 text-muted">No. Meter</dt>
                                                        <dd class="col-sm-8 fw-monospace"><?= !empty($statusData['nomor_meter']) ? htmlspecialchars($statusData['nomor_meter']) : '-' ?></dd>
                                                        <dt class="col-sm-4 text-muted">Catatan</dt>
                                                        <dd class="col-sm-8"><?= !empty($statusData['catatan']) ? htmlspecialchars($statusData['catatan']) : '-' ?></dd>
                                                    </dl>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="10" class="text-center py-5">
                                        <i class="bi bi-lightning-charge text-muted" style="font-size: 3rem;"></i>
                                        <p class="text-muted mt-2">Tidak ada data unit ditemukan.</p>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL BULK EDIT -->
    <div class="modal fade" id="modalBulkEdit" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered text-start">
            <div class="modal-content border-0 rounded-4 shadow">
                <div class="modal-header border-0 pb-0 bg-warning text-dark rounded-top-4">
                    <h5 class="modal-title fw-bold"><i class="bi bi-lightning-charge me-2"></i>Edit Massal Status Listrik</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="status_listrik.php" method="POST">
                    <?= csrf_field() ?>
                    <div class="modal-body py-3">
                        <div class="alert alert-info small mb-3">
                            <i class="bi bi-info-circle me-1"></i> Perubahan akan diterapkan ke <strong id="bulkCount">0</strong> unit yang dipilih (checkbox di kolom pertama).
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Status Listrik <span class="text-danger">*</span></label>
                                <select name="massal_status" class="form-select form-control-sm" required>
                                    <?php foreach ($statusOptions as $opt): ?>
                                        <option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Daya Listrik</label>
                                <select name="massal_daya" class="form-select form-control-sm">
                                    <option value="">Pilih Daya</option>
                                    <option value="900VA">900 VA</option>
                                    <option value="1300VA">1300 VA</option>
                                    <option value="2200VA">2200 VA</option>
                                    <option value="3500VA">3500 VA</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Tanggal Survey</label>
                                <input type="date" name="massal_tgl_survey" class="form-control form-control-sm">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Tanggal Pasang</label>
                                <input type="date" name="massal_tgl_pasang" class="form-control form-control-sm">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Catatan</label>
                                <textarea name="massal_catatan" class="form-control form-control-sm" rows="2" placeholder="Catatan untuk semua unit yang dipilih..."></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" name="simpan_massal" class="btn btn-warning btn-sm rounded-pill px-4 text-dark">
                            <i class="bi bi-lightning-charge me-1"></i> Terapkan ke Semua Terpilih
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Checkbox select all
        const selectAll = document.getElementById('selectAllUnits');
        const checkboxes = document.querySelectorAll('.unit-checkbox');
        const bulkCount = document.getElementById('bulkCount');
        const bulkForm = document.querySelector('#modalBulkEdit form');

        function updateBulkCount() {
            const checked = document.querySelectorAll('.unit-checkbox:checked').length;
            if (bulkCount) bulkCount.textContent = checked;
        }

        function syncBulkSelection() {
            if (!bulkForm) return;
            // Remove old injected hidden inputs
            bulkForm.querySelectorAll('input[name="id_rumah_selected[]"].injected').forEach(el => el.remove());
            document.querySelectorAll('.unit-checkbox:checked').forEach(cb => {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'id_rumah_selected[]';
                inp.value = cb.value;
                inp.className = 'injected';
                bulkForm.appendChild(inp);
            });
        }

        if (selectAll) {
            selectAll.addEventListener('change', function() {
                checkboxes.forEach(cb => cb.checked = this.checked);
                updateBulkCount();
            });
        }
        checkboxes.forEach(cb => cb.addEventListener('change', updateBulkCount));

        // Inject selected IDs before bulk submit
        if (bulkForm) {
            bulkForm.addEventListener('submit', function(e) {
                syncBulkSelection();
                const count = bulkForm.querySelectorAll('input[name="id_rumah_selected[]"].injected').length;
                if (count === 0) {
                    e.preventDefault();
                    alert('Pilih minimal 1 unit (centang checkbox di tabel) sebelum edit massal.');
                }
            });
        }

        // Initialize bulk count on load
        updateBulkCount();

        // Add hover effect to electric icons in table
        document.querySelectorAll('.electric-icon').forEach(icon => {
            icon.addEventListener('mouseenter', function() {
                this.style.transform = 'scale(1.3)';
            });
            icon.addEventListener('mouseleave', function() {
                this.style.transform = '';
            });
        });
    </script>
</body>
</html>