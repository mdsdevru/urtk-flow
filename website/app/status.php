<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Access-Control-Allow-Origin: *');

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$statePath = dirname(__DIR__, 2) . '/private/maintenance_state.json';
if (is_file($statePath) && is_readable($statePath)) {
    $raw = @file_get_contents($statePath);
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            echo json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

echo json_encode([
    'ok' => true,
    'maintenance' => false,
    'scene' => 'repair',
    'title' => 'Технические работы',
    'message' => 'Спарк подкручивает гайки на сервере — скоро вернёмся в строй.',
    'eta' => '',
    'allowCache' => true,
    'targets' => [
        'flowApps' => true,
        'flowSite' => true,
        'mdsdevSite' => true,
        'demoSite' => true,
    ],
    'updatedAt' => 0,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
