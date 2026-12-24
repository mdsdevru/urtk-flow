<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && basename(__FILE__) === basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}

function metrics_send_security_headers(bool $isJson = false): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    if ($isJson) {
        header('Content-Type: application/json; charset=utf-8');
    } else {
        header('Content-Type: text/html; charset=utf-8');
    }
}

function metrics_account_home(): ?string
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $info = @posix_getpwuid(@posix_geteuid());
        if (is_array($info) && !empty($info['dir']) && is_string($info['dir']) && is_dir($info['dir'])) {
            return rtrim($info['dir'], "/\\");
        }
    }
    $home = getenv('HOME');
    if (is_string($home) && $home !== '' && is_dir($home)) {
        return rtrim($home, "/\\");
    }
    return null;
}

function metrics_private_dir(): string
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
    $home = metrics_account_home();
    if ($home !== null) {
        $candidate = $home . '/private';
        if (is_dir($candidate) || @mkdir($candidate, 0700, true)) {
            return $candidate;
        }
    }
    return dirname(__DIR__, 2) . '/private';
}

function metrics_load_config(): array
{
    $path = metrics_private_dir() . '/metrics_config.php';
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(503);
        exit('Metrics configuration not initialized');
    }
    $cfg = include $path;
    if (!is_array($cfg) || empty($cfg['admin_user']) || empty($cfg['admin_password_hash'])) {
        http_response_code(503);
        exit('Metrics configuration invalid');
    }
    return $cfg;
}

function metrics_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dir = metrics_private_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $dbPath = $dir . '/urtk_metrics.sqlite';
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
CREATE TABLE IF NOT EXISTS admin_login_attempts (
    ip_hash TEXT PRIMARY KEY,
    fails INTEGER NOT NULL DEFAULT 0,
    last_fail INTEGER NOT NULL DEFAULT 0,
    locked_until INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS maintenance_state (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    enabled INTEGER NOT NULL DEFAULT 0,
    scene TEXT NOT NULL DEFAULT 'repair',
    title TEXT NOT NULL DEFAULT 'Технические работы',
    message TEXT NOT NULL DEFAULT 'Спарк подкручивает гайки на сервере — скоро вернёмся в строй.',
    eta TEXT NOT NULL DEFAULT '',
    allow_cache INTEGER NOT NULL DEFAULT 1,
    targets_json TEXT NOT NULL DEFAULT '{"flowApps":true,"flowSite":true,"mdsdevSite":true,"demoSite":true}',
    updated_at INTEGER NOT NULL DEFAULT 0,
    updated_by TEXT NOT NULL DEFAULT ''
);
SQL
    );

    return $pdo;
}

function metrics_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $sessDir = metrics_private_dir() . '/sessions_metrics';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;

    session_name($isHttps ? '__Secure-urtk_metrics' : 'urtk_metrics');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/secure/metrics/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '43200');
    session_start();

    $now = time();
    if (!empty($_SESSION['auth_ok'])) {
        $lastActive = (int)($_SESSION['last_activity'] ?? 0);
        $created = (int)($_SESSION['created_at'] ?? 0);
        $regen = (int)($_SESSION['last_regen'] ?? 0);
        if (($lastActive > 0 && ($now - $lastActive) > 1800) || ($created > 0 && ($now - $created) > 43200)) {
            metrics_destroy_session();
            session_start();
        } else {
            $_SESSION['last_activity'] = $now;
            if ($regen === 0 || ($now - $regen) > 900) {
                session_regenerate_id(true);
                $_SESSION['last_regen'] = $now;
            }
        }
    }
}

function metrics_destroy_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'] ?? '/secure/metrics/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool)($params['secure'] ?? true),
                'httponly' => true,
                'samesite' => 'Strict',
            ]
        );
    }
    session_destroy();
}

function metrics_is_authenticated(): bool
{
    return !empty($_SESSION['auth_ok']) && !empty($_SESSION['auth_user']);
}

function metrics_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function metrics_verify_csrf(?string $candidate): bool
{
    $stored = $_SESSION['csrf_token'] ?? '';
    return is_string($stored) && $stored !== '' && is_string($candidate) && hash_equals($stored, $candidate);
}

function metrics_client_ip_hash(array $cfg): string
{
    $secret = (string)($cfg['hmac_secret'] ?? 'fallback');
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return hash_hmac('sha256', $ip, $secret);
}

function metrics_h(string $val): string
{
    return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function metrics_maintenance_presets(): array
{
    return [
        'repair' => [
            'label' => 'Ремонт',
            'title' => 'Технические работы',
            'message' => 'Спарк подкручивает гайки на сервере — скоро вернёмся в строй.',
        ],
        'overload' => [
            'label' => 'Перегрузка',
            'title' => 'Серверы немного устали',
            'message' => 'Слишком много запросов одновременно — Спарк уже разгружает очередь.',
        ],
        'update' => [
            'label' => 'Обновление',
            'title' => 'Выкатываем обновление',
            'message' => 'Устанавливаем свежую версию — скоро станет ещё быстрее и удобнее.',
        ],
        'emergency' => [
            'label' => 'Авария',
            'title' => 'Аварийный ремонт',
            'message' => 'Сработала тревога — Спарк уже на месте и срочно чинит поломку.',
        ],
        'migration' => [
            'label' => 'Переезд',
            'title' => 'Переезжаем на новый сервер',
            'message' => 'Аккуратно перевозим данные на новую площадку — ничего не потеряется.',
        ],
    ];
}

function metrics_clean_text(string $val, int $maxChars): string
{
    $s = trim($val);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim($s);
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $maxChars, 'UTF-8');
    }
    return substr($s, 0, $maxChars);
}

function metrics_get_maintenance(PDO $pdo): array
{
    $presets = metrics_maintenance_presets();
    $default = [
        'ok' => true,
        'maintenance' => false,
        'scene' => 'repair',
        'title' => $presets['repair']['title'],
        'message' => $presets['repair']['message'],
        'eta' => '',
        'allowCache' => true,
        'targets' => [
            'flowApps' => true,
            'flowSite' => true,
            'mdsdevSite' => true,
            'demoSite' => true,
        ],
        'updatedAt' => 0,
        'updatedBy' => '',
    ];

    $row = $pdo->query('SELECT * FROM maintenance_state WHERE id = 1')->fetch();
    if (!is_array($row)) {
        return $default;
    }

    $scene = (string)($row['scene'] ?? 'repair');
    if (!isset($presets[$scene])) {
        $scene = 'repair';
    }
    $targetsRaw = json_decode((string)($row['targets_json'] ?? '{}'), true);
    if (!is_array($targetsRaw)) {
        $targetsRaw = [];
    }

    return [
        'ok' => true,
        'maintenance' => !empty($row['enabled']),
        'scene' => $scene,
        'title' => (string)($row['title'] ?? $presets[$scene]['title']),
        'message' => (string)($row['message'] ?? $presets[$scene]['message']),
        'eta' => (string)($row['eta'] ?? ''),
        'allowCache' => !empty($row['allow_cache']),
        'targets' => [
            'flowApps' => array_key_exists('flowApps', $targetsRaw) ? !empty($targetsRaw['flowApps']) : true,
            'flowSite' => array_key_exists('flowSite', $targetsRaw) ? !empty($targetsRaw['flowSite']) : true,
            'mdsdevSite' => array_key_exists('mdsdevSite', $targetsRaw) ? !empty($targetsRaw['mdsdevSite']) : true,
            'demoSite' => array_key_exists('demoSite', $targetsRaw) ? !empty($targetsRaw['demoSite']) : true,
        ],
        'updatedAt' => (int)($row['updated_at'] ?? 0),
        'updatedBy' => (string)($row['updated_by'] ?? ''),
    ];
}

function metrics_write_atomic(string $path, string $content): bool
{
    $dir = dirname($path);
    $tmp = @tempnam($dir, '.tmp_');
    if ($tmp === false) {
        return false;
    }
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function metrics_post_signed_json(string $url, string $secret, string $payload): array
{
    if (!function_exists('curl_init') || strlen($secret) < 32 || !str_starts_with($url, 'https://')) {
        return ['ok' => false, 'code' => 0, 'error' => 'Not configured'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'X-Ingest-Secret: ' . $secret,
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code === 0) {
        return ['ok' => false, 'code' => 0, 'error' => $err !== '' ? $err : 'Network error'];
    }
    return ['ok' => $code >= 200 && $code < 300, 'code' => $code, 'error' => $code >= 300 ? ('HTTP ' . $code) : ''];
}

function metrics_publish_maintenance(array $state, array $cfg): array
{
    $publicState = [
        'ok' => true,
        'maintenance' => !empty($state['maintenance']),
        'scene' => (string)($state['scene'] ?? 'repair'),
        'title' => (string)($state['title'] ?? 'Технические работы'),
        'message' => (string)($state['message'] ?? ''),
        'eta' => (string)($state['eta'] ?? ''),
        'allowCache' => !empty($state['allowCache']),
        'targets' => [
            'flowApps' => !empty($state['targets']['flowApps']),
            'flowSite' => !empty($state['targets']['flowSite']),
            'mdsdevSite' => !empty($state['targets']['mdsdevSite']),
            'demoSite' => !empty($state['targets']['demoSite']),
        ],
        'updatedAt' => (int)($state['updatedAt'] ?? time()),
    ];
    $json = json_encode($publicState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

    $publicRoot = dirname(__DIR__, 2); // mdsdev.ru/public_html
    $statusOk = metrics_write_atomic($publicRoot . '/status.json', $json);

    $flagPath = $publicRoot . '/.maintenance_on';
    $flagWanted = !empty($publicState['maintenance']) && !empty($publicState['targets']['mdsdevSite']);
    $flagOk = true;
    if ($flagWanted) {
        $flagOk = metrics_write_atomic($flagPath, (string)$publicState['updatedAt']);
    } elseif (is_file($flagPath)) {
        $flagOk = @unlink($flagPath);
    }

    $secret = (string)($cfg['ingest_secret'] ?? '');
    return [
        'mdsdev' => [
            'ok' => $statusOk && $flagOk,
            'code' => ($statusOk && $flagOk) ? 200 : 500,
            'error' => ($statusOk && $flagOk) ? '' : 'Write failed',
        ],
        'flow' => metrics_post_signed_json('https://flow.mdsdev.ru/app/maintenance_sync.php', $secret, $json),
        'demo' => metrics_post_signed_json('https://demo.mdsdev.ru/maintenance_sync.php', $secret, $json),
    ];
}
