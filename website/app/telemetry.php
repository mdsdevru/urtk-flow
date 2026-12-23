<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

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

$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false) {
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

function urtk_resolve_private_dir(): string
{
    $envDir = getenv('URTK_PRIVATE_DIR');
    if (is_string($envDir) && $envDir !== '') {
        return rtrim($envDir, "/\\");
    }
    $cur = __DIR__;
    for ($i = 0; $i < 6; $i++) {
        $next = dirname($cur);
        if ($next === $cur) {
            break;
        }
        $candidate = rtrim($next, "/\\") . '/private';
        if (is_file($candidate . '/metrics_config.php') && is_readable($candidate . '/metrics_config.php')) {
            return $candidate;
        }
        $cur = $next;
    }
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $info = @posix_getpwuid(@posix_geteuid());
        if (is_array($info) && !empty($info['dir']) && is_string($info['dir']) && is_dir($info['dir'])) {
            $candidate = rtrim($info['dir'], "/\\") . '/private';
            if (is_dir($candidate) || @mkdir($candidate, 0700, true)) {
                return $candidate;
            }
        }
    }
    $home = getenv('HOME');
    if (is_string($home) && $home !== '' && is_dir($home)) {
        $candidate = rtrim($home, "/\\") . '/private';
        if (is_dir($candidate) || @mkdir($candidate, 0700, true)) {
            return $candidate;
        }
    }
    return dirname(__DIR__, 2) . '/private';
}

$privateDir = urtk_resolve_private_dir();
if (!is_dir($privateDir)) {
    @mkdir($privateDir, 0700, true);
}

// Isolated multi-UID hosting (e.g. Beget): forward validated telemetry to metrics ingest endpoint
$forwardPath = $privateDir . '/metrics_forward.php';
if (is_file($forwardPath) && is_readable($forwardPath) && function_exists('curl_init')) {
    $fwdCfg = @include $forwardPath;
    $ingestUrl = is_array($fwdCfg) ? trim((string)($fwdCfg['ingest_url'] ?? '')) : '';
    $ingestSecret = is_array($fwdCfg) ? trim((string)($fwdCfg['ingest_secret'] ?? '')) : '';
    if ($ingestUrl !== '' && strlen($ingestSecret) >= 32) {
        $clientIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $clientUa = str_replace(["\r", "\n"], ' ', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $ch = curl_init($ingestUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Ingest-Secret: ' . $ingestSecret,
                'X-Client-IP: ' . $clientIp,
                'X-Forwarded-User-Agent: ' . $clientUa,
            ],
        ]);
        $respBody = curl_exec($ch);
        $respCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($respBody === false || $respCode === 0) {
            http_response_code(502);
            echo json_encode(['ok' => false, 'error' => 'Telemetry forward failed'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code($respCode >= 100 ? $respCode : 502);
        echo is_string($respBody) && $respBody !== '' ? $respBody : json_encode(['ok' => $respCode >= 200 && $respCode < 300]);
        exit;
    }
}

$configPath = $privateDir . '/metrics_config.php';
$hmacSecret = '';
if (is_file($configPath) && is_readable($configPath)) {
    $cfg = @include $configPath;
    if (is_array($cfg) && !empty($cfg['hmac_secret'])) {
        $hmacSecret = (string)$cfg['hmac_secret'];
    }
}
if ($hmacSecret === '') {
    $secretFile = $privateDir . '/.telemetry_hmac_key';
    if (is_file($secretFile) && is_readable($secretFile)) {
        $hmacSecret = trim((string)file_get_contents($secretFile));
    } else {
        $hmacSecret = bin2hex(random_bytes(32));
        @file_put_contents($secretFile, $hmacSecret . "\n", LOCK_EX);
        @chmod($secretFile, 0600);
    }
}

$remoteIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
$ipHash = hash_hmac('sha256', $remoteIp, $hmacSecret);
$uaRaw = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
$uaHash = substr(hash('sha256', $uaRaw), 0, 24);

$dbPath = $privateDir . '/urtk_metrics.sqlite';

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL;');
    $pdo->exec('PRAGMA synchronous=NORMAL;');
    $pdo->exec('PRAGMA busy_timeout=5000;');

    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS devices (
    install_id TEXT PRIMARY KEY,
    platform TEXT NOT NULL,
    app_version TEXT NOT NULL,
    os_info TEXT NOT NULL,
    role TEXT NOT NULL,
    selected_group TEXT NOT NULL,
    theme TEXT NOT NULL,
    widget_enabled INTEGER NOT NULL DEFAULT 0,
    autostart INTEGER NOT NULL DEFAULT 0,
    silent_update INTEGER NOT NULL DEFAULT 0,
    first_seen INTEGER NOT NULL,
    last_seen INTEGER NOT NULL,
    ping_count INTEGER NOT NULL DEFAULT 1,
    ip_hash TEXT NOT NULL,
    ua_hash TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_devices_platform_last ON devices(platform, last_seen);
CREATE INDEX IF NOT EXISTS idx_devices_last_seen ON devices(last_seen);
CREATE TABLE IF NOT EXISTS daily_active (
    day TEXT NOT NULL,
    install_id TEXT NOT NULL,
    platform TEXT NOT NULL,
    PRIMARY KEY (day, install_id)
);
CREATE INDEX IF NOT EXISTS idx_daily_active_day ON daily_active(day);
CREATE TABLE IF NOT EXISTS events_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ts INTEGER NOT NULL,
    install_id TEXT NOT NULL,
    platform TEXT NOT NULL,
    app_version TEXT NOT NULL,
    event TEXT NOT NULL,
    selected_group TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_events_ts ON events_log(ts DESC);
CREATE TABLE IF NOT EXISTS rate_limits (
    ip_hash TEXT PRIMARY KEY,
    window_start INTEGER NOT NULL,
    hits INTEGER NOT NULL
);
SQL
    );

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

    $devStmt = $pdo->prepare(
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
    );
    $devStmt->execute([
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
