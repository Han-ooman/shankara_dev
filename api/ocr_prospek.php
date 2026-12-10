<?php
require_once __DIR__ . '/../includes/security.php'; // session handler + hardening
require_once __DIR__ . '/../includes/koneksi.php'; // DB connection for settings
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['status_login']) || $_SESSION['status_login'] !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Sesi login tidak valid. Silakan refresh halaman lalu login ulang.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method tidak diizinkan.']);
    exit;
}

if (!csrf_verify($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Token keamanan tidak valid. Muat ulang halaman.']);
    exit;
}

/**
 * Ambil pengaturan Gemini dari database (pengaturan_sistem), fallback ke env vars.
 * Priority: DB > ENV > default
 */
function getGeminiConfig($koneksi): array {
    $apiKey = '';
    $model = '';

    // 1. Baca dari database (pengaturan_sistem)
    if ($koneksi instanceof sdb || ($koneksi !== null && method_exists($koneksi, 'query'))) {
        $q = $koneksi->query("SELECT kunci, nilai FROM pengaturan_sistem WHERE kunci IN ('gemini_api_key', 'gemini_model')");
        if ($q) {
            while ($r = $q->fetch_assoc()) {
                if ($r['kunci'] === 'gemini_api_key') $apiKey = trim((string)$r['nilai']);
                if ($r['kunci'] === 'gemini_model') $model = trim((string)$r['nilai']);
            }
        }
    }

    // 2. Fallback ke environment variables
    if ($apiKey === '') {
        $apiKey = trim((string)(getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '')));
    }
    if ($model === '') {
        $model = trim((string)(getenv('GEMINI_MODEL') ?: ($_ENV['GEMINI_MODEL'] ?? '')));
    }

    // 3. Fallback ke config/local.php (gitignored)
    $cfgLocal = dirname(__DIR__) . '/config/local.php';
    if (is_file($cfgLocal)) {
        include $cfgLocal;
        if ($apiKey === '' && isset($CONFIG_GEMINI_API_KEY)) $apiKey = trim((string)$CONFIG_GEMINI_API_KEY);
        if ($model === '' && isset($CONFIG_GEMINI_MODEL)) $model = trim((string)$CONFIG_GEMINI_MODEL);
    }

    // 4. Default model
    if ($model === '') $model = 'gemini-2.5-flash';

    return ['apiKey' => $apiKey, 'model' => $model];
}

$cfg = getGeminiConfig($koneksi);
$apiKey = $cfg['apiKey'];
$model = $cfg['model'];

if ($apiKey === '') {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'GEMINI_API_KEY belum diatur. Set via halaman Pengaturan > tab "Gemini AI OCR" atau env Vercel / config/local.php.']);
    exit;
}

if (!isset($_FILES['foto']) || !is_array($_FILES['foto'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Foto tidak ditemukan.']);
    exit;
}
$file = $_FILES['foto'];
if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Gagal membaca file foto (kode: ' . (int)$file['error'] . ').']);
    exit;
}
$tmp = $file['tmp_name'] ?? '';
$size = (int)($file['size'] ?? 0);
if ($tmp === '' || !is_uploaded_file($tmp)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'File upload tidak valid.']);
    exit;
}
if ($size <= 0 || $size > 6 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Ukuran foto maksimal 6 MB.']);
    exit;
}

$bin = file_get_contents($tmp);
if ($bin === false || $bin === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Isi foto kosong/tidak terbaca.']);
    exit;
}

$mime = 'image/jpeg';
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $det = finfo_file($finfo, $tmp);
        if (is_string($det) && $det !== '') $mime = $det;
        finfo_close($finfo);
    }
}
$allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];
if (!in_array($mime, $allowed, true)) {
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $map = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','heic'=>'image/heic','heif'=>'image/heif'];
    $mime = $map[$ext] ?? $mime;
}
if (!in_array($mime, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Format foto tidak didukung. Gunakan JPG/PNG/WEBP.']);
    exit;
}

$prompt = "Anda membaca foto KTP Indonesia. Ekstrak HANYA 3 field ini dan kembalikan JSON murni tanpa markdown: {\"nama_lengkap\":\"\",\"no_ktp\":\"\",\"pekerjaan\":\"\"}. "
    . "Panduan KTP Indonesia: "
    . "1. nama_lengkap = teks setelah label 'Nama' atau 'NAMA:' pada KTP. Nama selalu di bagian kanan atas, tepat setelah 'Nama :' atau 'NAMA :', sebelum 'Tempat, Tgl Lahir'. Ambil seluruh teks di baris tersebut. Jika labelnya hanya 'Nama' tanpa titik dua, ambil teks setelahnya. "
    . "2. no_ktp = NIK 16 digit angka (field 'NIK'); jika tidak yakin kosongkan. "
    . "3. pekerjaan = teks setelah label 'Pekerjaan' atau 'PEKERJAAN:' pada KTP. "
    . "4. Jika salah satu field tidak terbaca jelas, berikan STRING KOSONG ''. "
    . "5. Jangan menebak, jangan tambah field. Hanya 3 field: nama_lengkap, no_ktp, pekerjaan.";

// Fallback model chain (urutan: utama -> alternatif stabil)
// Jangan gunakan model deprecated (gemini-1.5-flash / gemini-1.5-pro) karena sudah tidak tersedia.
$models = [$model];
foreach (['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-2.0-flash-lite', 'gemini-2.5-flash-lite'] as $fallback) {
    if (!in_array($fallback, $models, true)) $models[] = $fallback;
}
$versions = ['v1beta', 'v1'];

$payload = [
    'contents' => [[
        'role' => 'user',
        'parts' => [
            ['text' => $prompt],
            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bin)]],
        ]
    ]],
    'generationConfig' => [
        'temperature' => 0.1,
        'responseMimeType' => 'application/json'
    ]
];

$json = null;
$lastError = '';
$tried = [];
$body = json_encode($payload, JSON_UNESCAPED_UNICODE);

foreach ($versions as $ver) {
    foreach ($models as $tryModel) {
        $tried[] = $ver . '/' . $tryModel;
        $url = 'https://generativelanguage.googleapis.com/' . $ver . '/models/' . rawurlencode($tryModel) . ':generateContent?key=' . rawurlencode($apiKey);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => 45,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            $lastError = 'Gagal menghubungi Gemini: ' . $curlErr;
            continue;
        }
        $decoded = json_decode($resp, true);
        if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded)) {
            $json = $decoded;
            break 2;
        }
        $msg = $decoded['error']['message'] ?? ('HTTP ' . $httpCode);
        $lastError = 'Gemini error (' . $ver . '/' . $tryModel . '): ' . $msg;
        // API key invalid / kuota habis: tidak perlu coba model lain
        if ($httpCode === 400 && stripos($msg, 'API key') !== false) break 2;
        if ($httpCode === 429) break 2;
    }
}

if (!is_array($json)) {
    http_response_code(502);
    echo json_encode([
        'ok' => false,
        'error' => $lastError ?: 'Gemini tidak merespons.',
        'tried' => $tried,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
if (!is_string($text) || trim($text) === '') {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Gemini tidak mengembalikan hasil teks.']);
    exit;
}

$clean = trim($text);
$clean = preg_replace('/^```(?:json)?\s*/i', '', $clean);
$clean = preg_replace('/\s*```$/', '', $clean);
$parsed = json_decode($clean, true);
if (!is_array($parsed)) {
    if (preg_match('/\{.*\}/s', $clean, $m)) {
        $parsed = json_decode($m[0], true);
    }
}
if (!is_array($parsed)) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Hasil Gemini tidak bisa diparse sebagai JSON.', 'raw' => $text]);
    exit;
}

$nama = trim((string)($parsed['nama_lengkap'] ?? $parsed['nama'] ?? $parsed['name'] ?? $parsed['nama_ktp'] ?? ''));
$nik = preg_replace('/\D+/', '', (string)($parsed['no_ktp'] ?? $parsed['nik'] ?? $parsed['NIK'] ?? ''));
if (strlen($nik) > 16) $nik = substr($nik, 0, 16);
$pekerjaan = trim((string)($parsed['pekerjaan'] ?? $parsed['PEKERJAAN'] ?? ''));

echo json_encode([
    'ok' => true,
    'data' => [
        'nama_lengkap' => $nama,
        'no_ktp' => $nik,
        'pekerjaan' => $pekerjaan,
    ]
], JSON_UNESCAPED_UNICODE);