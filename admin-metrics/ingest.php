<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

metrics_send_security_headers(true);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$contentLen = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLen > 4096) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload Too Large'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cfg = metrics_load_config();
$expectedSecret = (string)($cfg['ingest_secret'] ?? '');
$providedSecret = trim((string)($_SERVER['HTTP_X_INGEST_SECRET'] ?? ''));
if (strlen($expectedSecret) < 32 || strlen($providedSecret) < 32 || !hash_equals($expectedSecret, $providedSecret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || $raw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty body'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strlen($raw) > 4096) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload Too Large'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON'], JSON_UNESCAPED_UNICODE);
    exit;
}

$installId = strtolower(trim((string)($data['installId'] ?? '')));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $installId)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid installId'], JSON_UNESCAPED_UNICODE);
    exit;
}

$platform = strtolower(trim((string)($data['platform'] ?? '')));
if (!in_array($platform, ['windows', 'android', 'pwa'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid platform'], JSON_UNESCAPED_UNICODE);
    exit;
}

$appVersion = trim((string)($data['appVersion'] ?? ''));
if (!preg_match('/^[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{1,3}(?:-[a-zA-Z0-9.]{1,16})?$/', $appVersion)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid appVersion'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cleanText = static function ($val, int $maxChars): string {
    $s = trim((string)$val);
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim($s);
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $maxChars, 'UTF-8');
    }
    return substr($s, 0, $maxChars);
};

$osInfo = $cleanText($data['osInfo'] ?? 'Unknown', 64);
if ($osInfo === '') {
    $osInfo = 'Unknown';
}

$roleRaw = strtolower(trim((string)($data['role'] ?? 'student')));
$role = $roleRaw === 'teacher' ? 'teacher' : 'student';

// Never store teacher ФИО in telemetry — selectedGroup is recorded for student role only.
$selectedGroup = $role === 'teacher' ? '' : $cleanText($data['selectedGroup'] ?? '', 24);

$themeRaw = strtolower(trim((string)($data['theme'] ?? 'dark')));
$theme = $themeRaw === 'light' ? 'light' : 'dark';

$widgetEnabled = !empty($data['widgetEnabled']) ? 1 : 0;
$autostart = !empty($data['autostart']) ? 1 : 0;
$silentUpdate = !empty($data['silentUpdate']) ? 1 : 0;

$eventRaw = strtolower(trim((string)($data['event'] ?? 'heartbeat')));
$allowedEvents = ['app_start', 'heartbeat', 'sync', 'update_ready', 'pwa_open'];
$event = in_array($eventRaw, $allowedEvents, true) ? $eventRaw : 'heartbeat';

$clientIpCandidate = trim((string)($_SERVER['HTTP_X_CLIENT_IP'] ?? ''));
$remoteIp = filter_var($clientIpCandidate, FILTER_VALIDATE_IP) !== false
    ? $clientIpCandidate
    : trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
$hmacSecret = (string)($cfg['hmac_secret'] ?? 'fallback');
$ipHash = hash_hmac('sha256', $remoteIp, $hmacSecret);
$uaRaw = (string)($_SERVER['HTTP_X_FORWARDED_USER_AGENT'] ?? $_SERVER['HTTP_USER_AGENT'] ?? '');
$uaHash = substr(hash('sha256', $uaRaw), 0, 24);

try {
    $pdo = metrics_db();

    $nowTs = time();
    $rlStmt = $pdo->prepare('SELECT window_start, hits FROM rate_limits WHERE ip_hash = :ip');
    $rlStmt->execute([':ip' => $ipHash]);
    $rl = $rlStmt->fetch();

    if ($rl && ($nowTs - (int)$rl['window_start']) < 60) {
        if ((int)$rl['hits'] >= 30) {
            http_response_code(429);
            header('Retry-After: 30');
            echo json_encode(['ok' => false, 'error' => 'Rate limit exceeded'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE ip_hash = :ip')->execute([':ip' => $ipHash]);
    } else {
        $pdo->prepare(
            'INSERT INTO rate_limits (ip_hash, window_start, hits) VALUES (:ip, :ws, 1)
             ON CONFLICT(ip_hash) DO UPDATE SET window_start = excluded.window_start, hits = 1'
        )->execute([':ip' => $ipHash, ':ws' => $nowTs]);
    }

    $ekbNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Yekaterinburg'));
    $dayStr = $ekbNow->format('Y-m-d');

    $pdo->beginTransaction();

    $pdo->prepare(
        'INSERT INTO devices (
            install_id, platform, app_version, os_info, role, selected_group, theme,
            widget_enabled, autostart, silent_update, first_seen, last_seen, ping_count, ip_hash, ua_hash
         ) VALUES (
            :id, :plat, :ver, :os, :role, :grp, :theme,
            :w, :auto, :sil, :first, :last, 1, :iph, :uah
         )
         ON CONFLICT(install_id) DO UPDATE SET
            platform = excluded.platform,
            app_version = excluded.app_version,
            os_info = excluded.os_info,
            role = excluded.role,
            selected_group = excluded.selected_group,
            theme = excluded.theme,
            widget_enabled = excluded.widget_enabled,
            autostart = excluded.autostart,
            silent_update = excluded.silent_update,
            last_seen = excluded.last_seen,
            ping_count = devices.ping_count + 1,
            ip_hash = excluded.ip_hash,
            ua_hash = excluded.ua_hash'
    )->execute([
        ':id' => $installId,
        ':plat' => $platform,
        ':ver' => $appVersion,
        ':os' => $osInfo,
        ':role' => $role,
        ':grp' => $selectedGroup,
        ':theme' => $theme,
        ':w' => $widgetEnabled,
        ':auto' => $autostart,
        ':sil' => $silentUpdate,
        ':first' => $nowTs,
        ':last' => $nowTs,
        ':iph' => $ipHash,
        ':uah' => $uaHash,
    ]);

    $pdo->prepare(
        'INSERT INTO daily_active (day, install_id, platform) VALUES (:day, :id, :plat)
         ON CONFLICT(day, install_id) DO UPDATE SET platform = excluded.platform'
    )->execute([
        ':day' => $dayStr,
        ':id' => $installId,
        ':plat' => $platform,
    ]);

    $pdo->prepare(
        'INSERT INTO events_log (ts, install_id, platform, app_version, event, selected_group)
         VALUES (:ts, :id, :plat, :ver, :ev, :grp)'
    )->execute([
        ':ts' => $nowTs,
        ':id' => $installId,
        ':plat' => $platform,
        ':ver' => $appVersion,
        ':ev' => $event,
        ':grp' => $selectedGroup,
    ]);

    if (random_int(1, 50) === 1) {
        $pdo->prepare('DELETE FROM events_log WHERE ts < :cutoff')->execute([':cutoff' => $nowTs - 90 * 86400]);
        $pdo->prepare('DELETE FROM rate_limits WHERE window_start < :cutoff')->execute([':cutoff' => $nowTs - 3600]);
    }

    $pdo->commit();
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Telemetry unavailable'], JSON_UNESCAPED_UNICODE);
}
