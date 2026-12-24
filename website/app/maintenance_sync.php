<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$privateDir = dirname(__DIR__, 2) . '/private';
$cfgPath = $privateDir . '/metrics_forward.php';
$expectedSecret = '';
if (is_file($cfgPath) && is_readable($cfgPath)) {
    $cfg = @include $cfgPath;
    if (is_array($cfg)) {
        $expectedSecret = trim((string)($cfg['ingest_secret'] ?? ''));
    }
}

$provided = trim((string)($_SERVER['HTTP_X_INGEST_SECRET'] ?? ''));
if (strlen($expectedSecret) < 32 || strlen($provided) < 32 || !hash_equals($expectedSecret, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 8193);
if (!is_string($raw) || $raw === '' || strlen($raw) > 8192) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid body'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON'], JSON_UNESCAPED_UNICODE);
    exit;
}

$allowedScenes = ['repair', 'overload', 'update', 'emergency', 'migration'];
$scene = strtolower(trim((string)($data['scene'] ?? 'repair')));
if (!in_array($scene, $allowedScenes, true)) {
    $scene = 'repair';
}

$targetsRaw = is_array($data['targets'] ?? null) ? $data['targets'] : [];
$clean = [
    'ok' => true,
    'maintenance' => !empty($data['maintenance']),
    'scene' => $scene,
    'title' => mb_substr(trim((string)($data['title'] ?? 'Технические работы')), 0, 90, 'UTF-8'),
    'message' => mb_substr(trim((string)($data['message'] ?? '')), 0, 320, 'UTF-8'),
    'eta' => mb_substr(trim((string)($data['eta'] ?? '')), 0, 60, 'UTF-8'),
    'allowCache' => array_key_exists('allowCache', $data) ? !empty($data['allowCache']) : true,
    'targets' => [
        'flowApps' => !empty($targetsRaw['flowApps']),
        'flowSite' => !empty($targetsRaw['flowSite']),
        'mdsdevSite' => !empty($targetsRaw['mdsdevSite']),
        'demoSite' => !empty($targetsRaw['demoSite']),
    ],
    'updatedAt' => (int)($data['updatedAt'] ?? time()),
];

if (!is_dir($privateDir)) {
    @mkdir($privateDir, 0755, true);
}

$statePath = $privateDir . '/maintenance_state.json';
$tmp = @tempnam($privateDir, '.m_');
if ($tmp === false || @file_put_contents($tmp, json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", LOCK_EX) === false) {
    if ($tmp !== false) @unlink($tmp);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to write state'], JSON_UNESCAPED_UNICODE);
    exit;
}
@chmod($tmp, 0644);
@rename($tmp, $statePath);

$flagPath = dirname(__DIR__) . '/.maintenance_on';
if ($clean['maintenance'] && $clean['targets']['flowSite']) {
    @file_put_contents($flagPath, (string)$clean['updatedAt'], LOCK_EX);
    @chmod($flagPath, 0644);
} elseif (is_file($flagPath)) {
    @unlink($flagPath);
}

echo json_encode(['ok' => true, 'maintenance' => $clean['maintenance'], 'scene' => $clean['scene']], JSON_UNESCAPED_UNICODE);
