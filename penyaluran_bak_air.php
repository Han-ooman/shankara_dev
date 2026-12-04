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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_verify()) {
    http_response_code(403);
    die("Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.");
}

function pba_redirect($params = []) {
    $qs = http_build_query($params);
    header("Location: penyaluran_bak_air.php" . ($qs ? "?$qs" : ""));
    exit();
}

function pba_col_exists($koneksi, $table, $col) {
    static $cache = [];
    $key = $table . '.' . $col;
    if (isset($cache[$key])) return $cache[$key];
    $r = sdb_query($koneksi, "SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='" . sdb_real_escape_string($koneksi, $table) . "' AND column_name='" . sdb_real_escape_string($koneksi, $col) . "' LIMIT 1");
    $cache[$key] = $r && sdb_num_rows($r) > 0;
    return $cache[$key];
}

function pba_status_norm($s) {
    $s = trim((string)$s);
    $allowed = ['Belum', 'Proses', 'Selesai'];
    return in_array($s, $allowed, true) ? $s : 'Belum';
}

$allowedFilter = ['k','f_status','f_cluster','f_kode'];
$keep = [];
foreach ($allowedFilter as $k) {
    if (isset($_POST[$k]) && $_POST[$k] !== '') $keep[$k] = $_POST[$k];
}

if (isset($_POST['simpan_penyaluran'])) {
    $id = intval($_POST['id_penyaluran'] ?? 0);
    $kode = trim((string)($_POST['kode_bak'] ?? ''));
    $id_konsumen = intval($_POST['id_konsumen'] ?? 0);
    $id_rumah = intval($_POST['id_rumah'] ?? 0);
    $status = pba_status_norm($_POST['status_penyaluran'] ?? 'Belum');
    $tgl_jadwal = trim((string)($_POST['tanggal_jadwal'] ?? ''));
    $tgl_selesai = trim((string)($_POST['tanggal_selesai'] ?? ''));
    $volume = intval($_POST['volume_liter'] ?? 0);
    $ket = trim((string)($_POST['keterangan'] ?? ''));

    if ($kode === '') {
        $keep['gagal'] = 'Kode bak air wajib diisi.';
        pba_redirect($keep);
    }

    $kode_e = sdb_real_escape_string($koneksi, $kode);
    $ket_e = sdb_real_escape_string($koneksi, $ket);
    $status_e = sdb_real_escape_string($koneksi, $status);
    $id_konsumen_sql = $id_konsumen > 0 ? $id_konsumen : "NULL";
    $id_rumah_sql = $id_rumah > 0 ? $id_rumah : "NULL";
    $tgl_jadwal_sql = ($tgl_jadwal !== '') ? "'" . sdb_real_escape_string($koneksi, $tgl_jadwal) . "'" : "NULL";
    $tgl_selesai_sql = ($tgl_selesai !== '') ? "'" . sdb_real_escape_string($koneksi, $tgl_selesai) . "'" : "NULL";
    $volume_sql = $volume > 0 ? $volume : "NULL";

    if ($id > 0) {
        $ok = sdb_query($koneksi, "UPDATE data_penyaluran_bak_air SET
            kode_bak='$kode_e', id_konsumen=$id_konsumen_sql, id_rumah=$id_rumah_sql, status_penyaluran='$status_e',
            tanggal_jadwal=$tgl_jadwal_sql, tanggal_selesai=$tgl_selesai_sql, volume_liter=$volume_sql, keterangan='$ket_e',
            updated_at=CURRENT_TIMESTAMP
            WHERE id_penyaluran=$id");
        $msg = $ok ? 'Data penyaluran berhasil diperbarui.' : ('Gagal memperbarui: ' . sdb_error($koneksi));
    } else {
        $ok = sdb_query($koneksi, "INSERT INTO data_penyaluran_bak_air
            (kode_bak, id_konsumen, id_rumah, status_penyaluran, tanggal_jadwal, tanggal_selesai, volume_liter, keterangan)
            VALUES ('$kode_e', $id_konsumen_sql, $id_rumah_sql, '$status_e', $tgl_jadwal_sql, $tgl_selesai_sql, $volume_sql, '$ket_e')");
        $msg = $ok ? 'Data penyaluran berhasil ditambahkan.' : ('Gagal menambah: ' . sdb_error($koneksi));
    }
    $keep[$ok ? 's' : 'gagal'] = $msg;
    pba_redirect($keep);
}

if (isset($_POST['hapus_penyaluran'])) {
    $id = intval($_POST['id_penyaluran'] ?? 0);
    if ($id > 0) {
        $ok = sdb_query($koneksi, "DELETE FROM data_penyaluran_bak_air WHERE id_penyaluran=$id");
        $keep[$ok ? 's' : 'gagal'] = $ok ? 'Data penyaluran dihapus.' : ('Gagal menghapus: ' . sdb_error($koneksi));
    }
    pba_redirect($keep);
}

if (isset($_POST['ubah_status_cepat'])) {
    $id = intval($_POST['id_penyaluran'] ?? 0);
    $status = pba_status_norm($_POST['status_penyaluran'] ?? 'Belum');
    if ($id > 0) {
        $status_e = sdb_real_escape_string($koneksi, $status);
        $tgl_selesai_sql = ($status === 'Selesai') ? "COALESCE(tanggal_selesai, CURRENT_DATE)" : "tanggal_selesai";
        $ok = sdb_query($koneksi, "UPDATE data_penyaluran_bak_air SET status_penyaluran='$status_e', tanggal_selesai=$tgl_selesai_sql, updated_at=CURRENT_TIMESTAMP WHERE id_penyaluran=$id");
        $keep[$ok ? 's' : 'gagal'] = $ok ? 'Status penyaluran diperbarui.' : ('Gagal memperbarui status: ' . sdb_error($koneksi));
    }
    pba_redirect($keep);
}

$keyword = trim((string)($_GET['k'] ?? ''));
$f_status = pba_status_norm($_GET['f_status'] ?? '');
if (!isset($_GET['f_status']) || $_GET['f_status'] === '') $f_status = '';
$f_cluster = trim((string)($_GET['f_cluster'] ?? ''));
$f_kode = trim((string)($_GET['f_kode'] ?? ''));

$where = "1=1";
if ($keyword !== '') {
    $k_e = sdb_real_escape_string($koneksi, $keyword);
    $where .= " AND (p.kode_bak ILIKE '%$k_e%' OR COALESCE(k.name_lengkap,'') ILIKE '%$k_e%' OR COALESCE(r.no_blok,'') ILIKE '%$k_e%' OR COALESCE(c.cluster_name,'') ILIKE '%$k_e%')";
}
if ($f_status !== '') $where .= " AND p.status_penyaluran = '" . sdb_real_escape_string($koneksi, $f_status) . "'";
if ($f_cluster !== '') $where .= " AND COALESCE(c.cluster_name,'') = '" . sdb_real_escape_string($koneksi, $f_cluster) . "'";
if ($f_kode !== '') $where .= " AND p.kode_bak ILIKE '%" . sdb_real_escape_string($koneksi, $f_kode) . "%'";

$stats = ['total'=>0,'belum'=>0,'proses'=>0,'selesai'=>0];
$rstat = sdb_query($koneksi, "SELECT
    COUNT(*) total,
    SUM(CASE WHEN p.status_penyaluran='Belum' THEN 1 ELSE 0 END) belum,
    SUM(CASE WHEN p.status_penyaluran='Proses' THEN 1 ELSE 0 END) proses,
    SUM(CASE WHEN p.status_penyaluran='Selesai' THEN 1 ELSE 0 END) selesai
    FROM data_penyaluran_bak_air p
    LEFT JOIN data_konsumen k ON k.id_konsumen=p.id_konsumen
    LEFT JOIN data_rumah r ON r.id_rumah=p.id_rumah
    LEFT JOIN data_cluster c ON c.id_cluster=r.id_cluster
    WHERE $where");
if ($rstat && $row = sdb_fetch_assoc($rstat)) {
    foreach ($stats as $k => $_) $stats[$k] = intval($row[$k] ?? 0);
}

$clusters = [];
$rc = sdb_query($koneksi, "SELECT DISTINCT cluster_name FROM data_cluster WHERE cluster_name IS NOT NULL AND cluster_name <> '' ORDER BY cluster_name");
while ($rc && $x = sdb_fetch_assoc($rc)) $clusters[] = $x['cluster_name'];

$konsumens = [];
$has_no_wa = pba_col_exists($koneksi, 'konsumen', 'no_whatsapp');
$wa_sel = $has_no_wa ? "k.no_whatsapp" : "NULL AS no_whatsapp";
$rk = sdb_query($koneksi, "SELECT k.id_konsumen, k.name_lengkap, $wa_sel FROM data_konsumen k ORDER BY k.name_lengkap");
while ($rk && $x = sdb_fetch_assoc($rk)) $konsumens[] = $x;

$rumahs = [];
$rr = sdb_query($koneksi, "SELECT r.id_rumah, r.no_blok, r.tipe_rumah, c.cluster_name FROM data_rumah r LEFT JOIN data_cluster c ON c.id_cluster=r.id_cluster ORDER BY c.cluster_name, r.no_blok");
while ($rr && $x = sdb_fetch_assoc($rr)) $rumahs[] = $x;

$rows = [];
$q = sdb_query($koneksi, "SELECT p.*, k.name_lengkap, k.no_whatsapp, r.no_blok, r.tipe_rumah, c.cluster_name
    FROM data_penyaluran_bak_air p
    LEFT JOIN data_konsumen k ON k.id_konsumen=p.id_konsumen
    LEFT JOIN data_rumah r ON r.id_rumah=p.id_rumah
    LEFT JOIN data_cluster c ON c.id_cluster=r.id_cluster
    WHERE $where
    ORDER BY CASE p.status_penyaluran WHEN 'Proses' THEN 1 WHEN 'Belum' THEN 2 WHEN 'Selesai' THEN 3 ELSE 4 END, p.updated_at DESC, p.id_penyaluran DESC");
while ($q && $x = sdb_fetch_assoc($q)) $rows[] = $x;

$nextKode = 'BAK-' . str_pad((string)(intval($stats['total']) + 1), 3, '0', STR_PAD_LEFT);
$activePage = 'penyaluran_bak_air.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Penyaluran Bak Air - Shankara Dev</title>
    <?php include "pwa_head.php"; ?>
    <link rel="icon" type="image/png" href="assets/images/favicon/favicon.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__.'/assets/css/style.css') ?>">
    <style>
        .filter-input{background:#f8fafc;border:1px solid #e2e8f0;border-radius:30px;font-size:.875rem;padding:8px 16px}
        .filter-input:focus{background:#fff;border-color:var(--primary-blue);box-shadow:0 0 0 3px rgba(30,58,138,.1)}
        .stat-card.is-active{border-color:var(--primary-blue);box-shadow:0 0 0 2px rgba(30,58,138,.15)}
        .tank-wrap{width:74px;height:74px;position:relative;flex:0 0 74px}
        .tank-svg{width:74px;height:74px;display:block}
        .tank-body{fill:#e2e8f0;stroke:#94a3b8;stroke-width:2}
        .tank-water{transition:y .5s ease,height .5s ease,fill .4s ease}
        .tank-pipe{stroke:#64748b;stroke-width:3;stroke-linecap:round;fill:none}
        .tank-flow{stroke:#38bdf8;stroke-width:3;stroke-linecap:round;stroke-dasharray:6 8;fill:none;opacity:0}
        .status-belum .tank-water{fill:#cbd5e1}
        .status-proses .tank-water{fill:#38bdf8}
        .status-selesai .tank-water{fill:#22c55e}
        .status-proses .tank-flow{opacity:1;animation:flow 1s linear infinite}
        .status-proses .tank-wave{animation:wave 1.6s ease-in-out infinite;transform-origin:center}
        .status-proses .drop{opacity:1;animation:drop 1.2s ease-in infinite}
        .status-selesai .tank-check{opacity:1;transform:scale(1)}
        .drop{opacity:0;fill:#38bdf8}
        .tank-check{opacity:0;transform:scale(.5);transform-origin:37px 40px;transition:all .25s ease}
        @keyframes flow{to{stroke-dashoffset:-28}}
        @keyframes wave{0%,100%{transform:translateX(0)}50%{transform:translateX(2px)}}
        @keyframes drop{0%{transform:translateY(0);opacity:0}20%{opacity:1}100%{transform:translateY(10px);opacity:0}}
        .status-pill{font-size:.75rem;padding:.45rem .7rem;border-radius:999px;font-weight:600}
        .code-badge{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe}
        .table td,.table th{vertical-align:middle}
    </style>
</head>
<body>
<button class="sidebar-toggle-btn" id="sidebarToggleBtn" aria-label="Buka menu" onclick="document.body.classList.toggle('sidebar-open')"><i class="bi bi-list"></i></button>
<div class="app-overlay" onclick="document.body.classList.remove('sidebar-open')"></div>
<div class="app-layout">
    <?php include "sidebar.php"; ?>
    <main class="main-wrapper">
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <div>
                <h4 class="fw-bold mb-1">Penyaluran Bak Air</h4>
                <p class="text-muted small mb-0">Kelola penyaluran bak air ke konsumen: belum, sedang proses, atau selesai.</p>
            </div>
            <button class="btn btn-primary rounded-pill px-4" data-bs-toggle="modal" data-bs-target="#modalForm" onclick="pbaTambah()"><i class="bi bi-plus-lg me-1"></i>Tambah Penyaluran</button>
        </div>

        <?php if (isset($_GET['s'])): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-4 small"><i class="bi bi-check-circle me-1"></i><?= htmlspecialchars($_GET['s']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>
        <?php if (isset($_GET['gagal'])): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-4 small"><i class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars($_GET['gagal']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>

        <div class="row g-3 mb-4">
            <?php
            $cards = [
                ['label'=>'Total Bak Air','val'=>$stats['total'],'icon'=>'bi-droplet','bg'=>'linear-gradient(135deg,#1e3a8a,#2563eb)','f'=>''],
                ['label'=>'Belum Disalurkan','val'=>$stats['belum'],'icon'=>'bi-slash-circle','bg'=>'linear-gradient(135deg,#64748b,#94a3b8)','f'=>'Belum'],
                ['label'=>'Sedang Proses','val'=>$stats['proses'],'icon'=>'bi-water','bg'=>'linear-gradient(135deg,#0284c7,#38bdf8)','f'=>'Proses'],
                ['label'=>'Selesai','val'=>$stats['selesai'],'icon'=>'bi-check-circle','bg'=>'linear-gradient(135deg,#15803d,#22c55e)','f'=>'Selesai'],
            ];
            foreach ($cards as $c):
                $href = 'penyaluran_bak_air.php' . ($c['f'] ? '?f_status=' . urlencode($c['f']) : '');
                $active = ($f_status === $c['f']) ? 'is-active' : '';
            ?>
            <div class="col-6 col-xl-3">
                <a href="<?= $href ?>" class="text-decoration-none stat-card d-flex align-items-center gap-3 <?= $active ?>">
                    <div class="stat-icon text-white" style="background:<?= $c['bg'] ?>;"><i class="bi <?= $c['icon'] ?>"></i></div>
                    <div><div class="fs-4 fw-bold"><?= $c['val'] ?></div><div class="text-muted small fw-medium"><?= $c['label'] ?></div></div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="content-card">
            <form method="GET" action="penyaluran_bak_air.php" class="row g-2 mb-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label small text-muted mb-1">Cari</label>
                    <div class="position-relative">
                        <i class="bi bi-search position-absolute text-muted" style="left:14px;top:50%;transform:translateY(-50%)"></i>
                        <input type="text" name="k" class="form-control filter-input ps-5" placeholder="Kode bak / konsumen / blok / cluster..." value="<?= htmlspecialchars($keyword) ?>">
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Status</label>
                    <select name="f_status" class="form-select filter-input">
                        <option value="">Semua Status</option>
                        <?php foreach (['Belum','Proses','Selesai'] as $s): ?>
                        <option value="<?= $s ?>" <?= $f_status===$s?'selected':'' ?>><?= $s ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Cluster</label>
                    <select name="f_cluster" class="form-select filter-input">
                        <option value="">Semua Cluster</option>
                        <?php foreach ($clusters as $cl): ?>
                        <option value="<?= htmlspecialchars($cl) ?>" <?= $f_cluster===$cl?'selected':'' ?>><?= htmlspecialchars($cl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Kode Bak</label>
                    <input type="text" name="f_kode" class="form-control filter-input" placeholder="BAK-..." value="<?= htmlspecialchars($f_kode) ?>">
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button class="btn btn-primary rounded-pill w-100" type="submit"><i class="bi bi-funnel me-1"></i>Filter</button>
                    <a href="penyaluran_bak_air.php" class="btn btn-outline-secondary rounded-pill" title="Reset"><i class="bi bi-arrow-counterclockwise"></i></a>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr class="text-muted">
                        <th style="width:56px">No</th>
                        <th>Bak Air</th>
                        <th>Konsumen / Unit</th>
                        <th>Jadwal</th>
                        <th>Volume</th>
                        <th>Status Penyaluran</th>
                        <th style="width:190px">Aksi</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$rows): ?>
                        <tr><td colspan="7" class="text-center py-5 text-muted"><i class="bi bi-droplet fs-1 d-block mb-2 opacity-25"></i>Belum ada data penyaluran bak air.</td></tr>
                    <?php else: $no=1; foreach ($rows as $r):
                        $st = pba_status_norm($r['status_penyaluran'] ?? 'Belum');
                        $cls = $st==='Belum'?'status-belum':($st==='Proses'?'status-proses':'status-selesai');
                        $pill = $st==='Belum'?'bg-secondary-subtle text-secondary':($st==='Proses'?'bg-info-subtle text-info-emphasis':'bg-success-subtle text-success');
                        $levelY = $st==='Belum'?34:($st==='Proses'?24:16);
                        $levelH = $st==='Belum'?8:($st==='Proses'?18:26);
                        $unitTxt = trim(($r['cluster_name'] ?? '-') . ' - Blok ' . ($r['no_blok'] ?? '-') . ' (Tipe ' . ($r['tipe_rumah'] ?? '-') . ')');
                        $jadwal = !empty($r['tanggal_jadwal']) ? date('d/m/Y', strtotime($r['tanggal_jadwal'])) : '-';
                        $selesai = !empty($r['tanggal_selesai']) ? date('d/m/Y', strtotime($r['tanggal_selesai'])) : '-';
                    ?>
                        <tr>
                            <td class="fw-semibold text-muted"><?= $no++ ?></td>
                            <td>
                                <div class="d-flex align-items-center gap-3">
                                    <div class="tank-wrap <?= $cls ?>" title="<?= htmlspecialchars($st) ?>">
                                        <svg class="tank-svg" viewBox="0 0 74 74" aria-hidden="true">
                                            <path class="tank-pipe" d="M52 44 L66 44 L66 58" />
                                            <path class="tank-flow" d="M52 44 L66 44 L66 58" />
                                            <circle class="drop" cx="66" cy="60" r="2.2" />
                                            <rect class="tank-body" x="10" y="12" rx="7" ry="7" width="42" height="44" />
                                            <rect class="tank-water tank-wave" x="12" y="<?= $levelY ?>" width="38" height="<?= $levelH ?>" rx="4" />
                                            <g class="tank-check">
                                                <circle cx="31" cy="34" r="10" fill="rgba(255,255,255,.9)" />
                                                <path d="M26 34 l3 3 7-7" fill="none" stroke="#16a34a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                                            </g>
                                        </svg>
                                    </div>
                                    <div>
                                        <div><span class="badge code-badge rounded-pill px-3 py-2"><?= htmlspecialchars($r['kode_bak'] ?: '-') ?></span></div>
                                        <div class="small text-muted mt-1">ID #<?= (int)$r['id_penyaluran'] ?></div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark"><?= htmlspecialchars($r['name_lengkap'] ?: 'Belum ditentukan') ?></div>
                                <div class="small text-muted"><?= htmlspecialchars($unitTxt) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars($r['no_whatsapp'] ?? '-') ?></div>
                            </td>
                            <td class="small">
                                <div><span class="text-muted">Jadwal:</span> <span class="fw-semibold"><?= $jadwal ?></span></div>
                                <div><span class="text-muted">Selesai:</span> <?= $selesai ?></div>
                            </td>
                            <td><?= $r['volume_liter'] ? number_format((int)$r['volume_liter'],0,',','.') . ' L' : '-' ?></td>
                            <td>
                                <span class="status-pill <?= $pill ?>">
                                    <?php if ($st==='Belum'): ?><i class="bi bi-slash-circle me-1"></i>Belum Disalurkan
                                    <?php elseif ($st==='Proses'): ?><i class="bi bi-water me-1"></i>Sedang Mengalir
                                    <?php else: ?><i class="bi bi-check-circle-fill me-1"></i>Selesai / Hijau
                                    <?php endif; ?>
                                </span>
                                <?php if (!empty($r['keterangan'])): ?><div class="small text-muted mt-1"><?= htmlspecialchars($r['keterangan']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex gap-1 flex-wrap">
                                    <form method="POST" class="m-0">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="ubah_status_cepat" value="1">
                                        <input type="hidden" name="id_penyaluran" value="<?= (int)$r['id_penyaluran'] ?>">
                                        <?php foreach ($allowedFilter as $fk): if (isset($_GET[$fk]) && $_GET[$fk]!==''): ?><input type="hidden" name="<?= htmlspecialchars($fk) ?>" value="<?= htmlspecialchars($_GET[$fk]) ?>"><?php endif; endforeach; ?>
                                        <?php if ($st!=='Proses'): ?><button name="status_penyaluran" value="Proses" class="btn btn-sm btn-outline-info rounded-pill" title="Set Proses"><i class="bi bi-water"></i></button><?php endif; ?>
                                        <?php if ($st!=='Selesai'): ?><button name="status_penyaluran" value="Selesai" class="btn btn-sm btn-outline-success rounded-pill" title="Set Selesai"><i class="bi bi-check2"></i></button><?php endif; ?>
                                        <?php if ($st!=='Belum'): ?><button name="status_penyaluran" value="Belum" class="btn btn-sm btn-outline-secondary rounded-pill" title="Set Belum"><i class="bi bi-slash-circle"></i></button><?php endif; ?>
                                    </form>
                                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" onclick='pbaEdit(<?= json_encode($r, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'><i class="bi bi-pencil"></i></button>
                                    <form method="POST" class="m-0" onsubmit="return confirm('Hapus data penyaluran ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="hapus_penyaluran" value="1">
                                        <input type="hidden" name="id_penyaluran" value="<?= (int)$r['id_penyaluran'] ?>">
                                        <?php foreach ($allowedFilter as $fk): if (isset($_GET[$fk]) && $_GET[$fk]!==''): ?><input type="hidden" name="<?= htmlspecialchars($fk) ?>" value="<?= htmlspecialchars($_GET[$fk]) ?>"><?php endif; endforeach; ?>
                                        <button class="btn btn-sm btn-outline-danger rounded-pill"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</div>

<div class="modal fade" id="modalForm" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content rounded-4 border-0 shadow">
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="simpan_penyaluran" value="1">
        <input type="hidden" name="id_penyaluran" id="f_id" value="">
        <?php foreach ($allowedFilter as $fk): if (isset($_GET[$fk]) && $_GET[$fk]!==''): ?><input type="hidden" name="<?= htmlspecialchars($fk) ?>" value="<?= htmlspecialchars($_GET[$fk]) ?>"><?php endif; endforeach; ?>
        <div class="modal-header">
          <h5 class="modal-title fw-bold" id="modalTitle">Tambah Penyaluran Bak Air</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Kode / No. Bak Air <span class="text-danger">*</span></label>
              <input type="text" name="kode_bak" id="f_kode" class="form-control" required placeholder="BAK-001">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Status Penyaluran</label>
              <select name="status_penyaluran" id="f_status" class="form-select">
                <option value="Belum">Belum Disalurkan</option>
                <option value="Proses">Sedang Proses (Mengalir)</option>
                <option value="Selesai">Selesai (Hijau)</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Volume (Liter)</label>
              <input type="number" min="0" name="volume_liter" id="f_volume" class="form-control" placeholder="contoh: 5000">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Konsumen</label>
              <select name="id_konsumen" id="f_konsumen" class="form-select">
                <option value="">-- Pilih Konsumen --</option>
                <?php foreach ($konsumens as $k): ?>
                  <option value="<?= (int)$k['id_konsumen'] ?>"><?= htmlspecialchars($k['name_lengkap']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Unit Rumah</label>
              <select name="id_rumah" id="f_rumah" class="form-select">
                <option value="">-- Pilih Unit --</option>
                <?php foreach ($rumahs as $rm): ?>
                  <option value="<?= (int)$rm['id_rumah'] ?>"><?= htmlspecialchars(($rm['cluster_name']?:'-') . ' - Blok ' . ($rm['no_blok']?:'-') . ' (Tipe ' . ($rm['tipe_rumah']?:'-') . ')') ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Tanggal Jadwal</label>
              <input type="date" name="tanggal_jadwal" id="f_jadwal" class="form-control">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Tanggal Selesai</label>
              <input type="date" name="tanggal_selesai" id="f_selesai" class="form-control">
            </div>
            <div class="col-12">
              <label class="form-label small fw-semibold">Keterangan</label>
              <textarea name="keterangan" id="f_ket" class="form-control" rows="2" placeholder="Catatan penyaluran..."></textarea>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const nextKode = <?= json_encode($nextKode) ?>;
function pbaTambah(){
  document.getElementById('modalTitle').textContent='Tambah Penyaluran Bak Air';
  document.getElementById('f_id').value='';
  document.getElementById('f_kode').value=nextKode;
  document.getElementById('f_status').value='Belum';
  document.getElementById('f_volume').value='';
  document.getElementById('f_konsumen').value='';
  document.getElementById('f_rumah').value='';
  document.getElementById('f_jadwal').value='';
  document.getElementById('f_selesai').value='';
  document.getElementById('f_ket').value='';
}
function pbaEdit(r){
  document.getElementById('modalTitle').textContent='Edit Penyaluran Bak Air';
  document.getElementById('f_id').value=r.id_penyaluran||'';
  document.getElementById('f_kode').value=r.kode_bak||'';
  document.getElementById('f_status').value=r.status_penyaluran||'Belum';
  document.getElementById('f_volume').value=r.volume_liter||'';
  document.getElementById('f_konsumen').value=r.id_konsumen||'';
  document.getElementById('f_rumah').value=r.id_rumah||'';
  document.getElementById('f_jadwal').value=r.tanggal_jadwal||'';
  document.getElementById('f_selesai').value=r.tanggal_selesai||'';
  document.getElementById('f_ket').value=r.keterangan||'';
  new bootstrap.Modal(document.getElementById('modalForm')).show();
}
</script>
<script src="assets/js/app.js"></script>
</body>
</html>
