<?php
require_once __DIR__ . '/../includes/security.php'; // session handler + hardening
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

// Konfigurasi B.AI (OpenAI-compatible)
$apiKey = trim((string)(getenv('B_API_KEY') ?: ($_ENV['B_API_KEY'] ?? '')));
$baseUrl = trim((string)(getenv('B_API_BASE_URL') ?: ($_ENV['B_API_BASE_URL'] ?? 'https://api.b.ai/v1')));
$model = trim((string)(getenv('B_MODEL') ?: ($_ENV['B_MODEL'] ?? 'qwen3.8-flash')));
$cfgLocal = dirname(__DIR__) . '/config/local.php';
if (is_file($cfgLocal)) {
    include $cfgLocal;
    if ($apiKey === '' && isset($CONFIG_B_API_KEY)) $apiKey = trim((string)$CONFIG_B_API_KEY);
    if ($model === '' && isset($CONFIG_B_MODEL)) $model = trim((string)$CONFIG_B_MODEL);
    if ($baseUrl === '' && isset($CONFIG_B_API_BASE_URL)) $baseUrl = trim((string)$CONFIG_B_API_BASE_URL);
}
if ($apiKey === '') {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'B_API_KEY belum diatur di server (env Vercel / config/local.php). Daftar gratis di https://chat.b.ai.']);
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

$prompt = "Anda membaca foto KTP/identitas Indonesia. Ekstrak HANYA 3 field ini dan kembalikan JSON murni tanpa markdown: {\"nama_lengkap\":\"\",\"no_ktp\":\"\",\"pekerjaan\":\"\"}. "
    . "Aturan: no_ktp harus 16 digit angka (NIK) jika terlihat; jika tidak yakin kosongkan. "
    . "nama_lengkap adalah nama pemilik KTP. pekerjaan adalah pekerjaan pada KTP. "
    . "Jangan menebak data lain. Jangan menambah field lain.";

$base64Image = 'data:' . $mime . ';base64,' . base64_encode($bin);

$payload = [
    'model' => $model,
    'messages' => [
        [
            'role' => 'user',
            'content' => [
                [
                    'type' => 'text',
                    'text' => $prompt
                ],
                [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => $base64Image
                    ]
                ]
            ]
        ]
    ],
    'temperature' => 0.1,
    'response_format' => ['type' => 'json_object']
];

// Coba model fallback jika model utama gagal
// Daftar model vision gratis B.AI (urutan: utama -> alternatif).
$models = [$model];
foreach (['qwen3.8-flash', 'glm-5.3-flash', 'deepseek-v4-flash-vision-exp', 'hy3'] as $fallback) {
    if (!in_array($fallback, $models, true)) $models[] = $fallback;
}

$json = null;
$lastError = '';
$tried = [];
$url = rtrim($baseUrl, '/') . '/chat/completions';

foreach ($models as $tryModel) {
    $tried[] = $tryModel;
    $payload['model'] = $tryModel;
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 45,
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        $lastError = 'Gagal menghubungi B.AI API: ' . $curlErr;
        continue;
    }
    $decoded = json_decode($resp, true);
    if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded)) {
        $json = $decoded;
        break;
    }
    $msg = $decoded['error']['message'] ?? ('HTTP ' . $httpCode);
    $lastError = 'B.AI error (' . $tryModel . '): ' . $msg;
    if ($httpCode === 401 || $httpCode === 403) break; // API Key invalid
}

if (!is_array($json)) {
    http_response_code(502);
    echo json_encode([
        'ok' => false,
        'error' => $lastError ?: 'B.AI API tidak merespons.',
        'tried' => $tried,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$text = $json['choices'][0]['message']['content'] ?? '';
if (!is_string($text) || trim($text) === '') {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'B.AI API tidak mengembalikan hasil teks.']);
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
    echo json_encode(['ok' => false, 'error' => 'Hasil B.AI tidak bisa diparse sebagai JSON.', 'raw' => $text]);
    exit;
}

$nama = trim((string)($parsed['nama_lengkap'] ?? $parsed['nama'] ?? ''));
$nik = preg_replace('/\D+/', '', (string)($parsed['no_ktp'] ?? $parsed['nik'] ?? ''));
if (strlen($nik) > 16) $nik = substr($nik, 0, 16);
$pekerjaan = trim((string)($parsed['pekerjaan'] ?? ''));

echo json_encode([
    'ok' => true,
    'data' => [
        'nama_lengkap' => $nama,
        'no_ktp' => $nik,
        'pekerjaan' => $pekerjaan,
    ]
], JSON_UNESCAPED_UNICODE);
