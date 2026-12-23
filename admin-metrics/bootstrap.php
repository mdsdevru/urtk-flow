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
