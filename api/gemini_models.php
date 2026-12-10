<?php
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/koneksi.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['status_login']) || $_SESSION['status_login'] !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Sesi login tidak valid.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method tidak diizinkan.']);
    exit;
}

if (!csrf_verify($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Token keamanan tidak valid.']);
    exit;
}

$apiKey = trim((string)($_POST['api_key'] ?? ''));
if ($apiKey === '') {
    // fallback to DB/env
    $q = $koneksi->query("SELECT nilai FROM pengaturan_sistem WHERE kunci='gemini_api_key' LIMIT 1");
    if ($q && ($r = $q->fetch_assoc())) $apiKey = trim((string)$r['nilai']);
}
if ($apiKey === '') {
    $apiKey = trim((string)(getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '')));
}
if ($apiKey === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'API key belum diisi.']);
    exit;
}

$versions = ['v1beta', 'v1'];
$models = [];
$errors = [];

foreach ($versions as $ver) {
    $url = 'https://generativelanguage.googleapis.com/' . $ver . '/models?key=' . rawurlencode($apiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        $errors[] = $ver . ': ' . $curlErr;
        continue;
    }
    $decoded = json_decode($resp, true);
    if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
        $msg = $decoded['error']['message'] ?? ('HTTP ' . $httpCode);
        $errors[] = $ver . ': ' . $msg;
        continue;
    }
    foreach (($decoded['models'] ?? []) as $m) {
        $name = (string)($m['name'] ?? '');
        // name biasanya "models/gemini-2.5-flash"
        $id = preg_replace('#^models/#', '', $name);
        $methods = $m['supportedGenerationMethods'] ?? [];
        if (!is_array($methods)) $methods = [];
        // Hanya model yang mendukung generateContent (bisa dipakai untuk OCR/chat)
        if (!in_array('generateContent', $methods, true)) continue;
        $models[$id] = [
            'id' => $id,
            'displayName' => (string)($m['displayName'] ?? $id),
            'version' => $ver,
            'inputTokenLimit' => $m['inputTokenLimit'] ?? null,
            'outputTokenLimit' => $m['outputTokenLimit'] ?? null,
        ];
    }
}

if (empty($models)) {
    http_response_code(502);
    echo json_encode([
        'ok' => false,
        'error' => 'Gagal mengambil daftar model dari Gemini. ' . implode(' | ', $errors),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Urutkan: flash/pro terbaru dulu
$preferred = ['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-2.0-flash-lite', 'gemini-1.5-flash', 'gemini-1.5-flash-latest', 'gemini-1.5-pro'];
uksort($models, function($a, $b) use ($preferred) {
    $pa = 999; $pb = 999;
    foreach ($preferred as $i => $p) {
        if (strpos($a, $p) !== false) { $pa = $i; break; }
    }
    foreach ($preferred as $i => $p) {
        if (strpos($b, $p) !== false) { $pb = $i; break; }
    }
    if ($pa !== $pb) return $pa - $pb;
    return strcmp($a, $b);
});

echo json_encode([
    'ok' => true,
    'models' => array_values($models),
], JSON_UNESCAPED_UNICODE);