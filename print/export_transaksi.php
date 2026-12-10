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

// Filter kolom aktif dari halaman transaksi (f0..f6) — hasil export = baris di layar
$filters = transaksi_get_filters();
$data    = transaksi_list($koneksi, $filters);

$nama_file = 'Data_Transaksi_' . date('Y-m-d_His') . '.xlsx';
$content   = transaksi_xlsx_content($data);

// Berkas Excel (.xlsx) asli yang diunduh browser
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nama_file . '"');
header('Content-Length: ' . strlen($content));
header('Cache-Control: max-age=0');

echo $content;
