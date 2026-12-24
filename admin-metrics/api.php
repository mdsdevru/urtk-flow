<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$cfg = metrics_load_config();
metrics_start_session();

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'overview');
$isExport = $action === 'export_csv';

metrics_send_security_headers(!$isExport);

if (!metrics_is_authenticated()) {
    if ($isExport) {
        header('Content-Type: text/plain; charset=utf-8');
    }
    http_response_code(401);
    echo $isExport ? 'Unauthorized' : json_encode(['ok' => false, 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = metrics_db();
$ekbTz = new DateTimeZone('Asia/Yekaterinburg');
$nowEkb = new DateTimeImmutable('now', $ekbTz);
$nowTs = time();

function csv_safe_cell(string $value): string
{
    if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function read_latest_manifest(array $candidates, ?string $fallbackUrl = null): ?array
{
    $decode = static function (string $raw): ?array {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        return [
            'version' => (string)($decoded['version'] ?? ''),
            'publishedAt' => (string)($decoded['publishedAt'] ?? ''),
            'sizeBytes' => (int)($decoded['sizeBytes'] ?? 0),
            'signedV2' => !empty($decoded['signatureV2']),
        ];
    };

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $raw = @file_get_contents($path);
            if (is_string($raw) && $raw !== '') {
                $parsed = $decode($raw);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }
    }

    if ($fallbackUrl !== null && function_exists('curl_init') && str_starts_with($fallbackUrl, 'https://')) {
        $ch = curl_init($fallbackUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 300 && is_string($raw) && $raw !== '') {
            return $decode($raw);
        }
    }

    return null;
}

function count_push_subscribers(): int
{
    $candidates = [];
    $home = metrics_account_home();
    if ($home !== null) {
        $candidates[] = $home . '/flow.mdsdev.ru/public_html/app/.cache/push_subs.json';
        $candidates[] = $home . '/domains/flow.mdsdev.ru/public_html/app/.cache/push_subs.json';
        $candidates[] = $home . '/www/flow.mdsdev.ru/app/.cache/push_subs.json';
        $candidates[] = $home . '/domains/mdsdev.ru/public_html/flow/app/.cache/push_subs.json';
    }
    $candidates[] = dirname(__DIR__, 4) . '/flow.mdsdev.ru/public_html/app/.cache/push_subs.json';
    $candidates[] = dirname(__DIR__, 3) . '/flow.mdsdev.ru/app/.cache/push_subs.json';
    $candidates[] = dirname(__DIR__, 2) . '/flow.mdsdev.ru/app/.cache/push_subs.json';
    $candidates[] = dirname(__DIR__, 2) . '/flow/app/.cache/push_subs.json';

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $raw = @file_get_contents($path);
            if (is_string($raw)) {
                $arr = json_decode($raw, true);
                if (is_array($arr)) {
                    return count($arr);
                }
            }
        }
    }

    $globDirs = [];
    if ($home !== null) {
        $globDirs[] = $home . '/flow.mdsdev.ru/public_html/app/.cache/push_subs_*.json';
        $globDirs[] = $home . '/domains/flow.mdsdev.ru/public_html/app/.cache/push_subs_*.json';
        $globDirs[] = $home . '/www/flow.mdsdev.ru/app/.cache/push_subs_*.json';
    }
    $total = 0;
    foreach ($globDirs as $pattern) {
        $files = glob($pattern);
        if (is_array($files) && count($files) > 0) {
            $total += count($files);
        }
    }
    return $total;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ($action === 'overview' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $jsonProbe = file_get_contents('php://input', false, null, 0, 8192);
        $decodedProbe = is_string($jsonProbe) ? json_decode($jsonProbe, true) : null;
        if (is_array($decodedProbe) && !empty($decodedProbe['action'])) {
            $action = (string)$decodedProbe['action'];
        }
    }

    if ($action === 'delete_device') {
        $raw = file_get_contents('php://input', false, null, 0, 2048);
        $body = is_string($raw) ? json_decode($raw, true) : null;
        $headerCsrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $bodyCsrf = is_array($body) ? (string)($body['csrfToken'] ?? '') : '';
        $csrf = $headerCsrf !== '' ? $headerCsrf : $bodyCsrf;

        if (!metrics_verify_csrf($csrf)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $installId = strtolower(trim((string)($body['installId'] ?? '')));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $installId)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid installId'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM events_log WHERE install_id = :id')->execute([':id' => $installId]);
        $pdo->prepare('DELETE FROM daily_active WHERE install_id = :id')->execute([':id' => $installId]);
        $del = $pdo->prepare('DELETE FROM devices WHERE install_id = :id');
        $del->execute([':id' => $installId]);
        $pdo->commit();

        echo json_encode(['ok' => true, 'deleted' => $del->rowCount()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'set_maintenance') {
        $raw = file_get_contents('php://input', false, null, 0, 8192);
        $body = is_string($raw) ? json_decode($raw, true) : null;
        $headerCsrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $bodyCsrf = is_array($body) ? (string)($body['csrfToken'] ?? '') : '';
        $csrf = $headerCsrf !== '' ? $headerCsrf : $bodyCsrf;

        if (!metrics_verify_csrf($csrf)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!is_array($body)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid JSON'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $presets = metrics_maintenance_presets();
        $enabled = !empty($body['maintenance']) ? 1 : 0;
        $scene = strtolower(trim((string)($body['scene'] ?? 'repair')));
        if (!isset($presets[$scene])) {
            $scene = 'repair';
        }
        $title = metrics_clean_text((string)($body['title'] ?? ''), 90);
        if ($title === '') {
            $title = $presets[$scene]['title'];
        }
        $message = metrics_clean_text((string)($body['message'] ?? ''), 320);
        if ($message === '') {
            $message = $presets[$scene]['message'];
        }
        $eta = metrics_clean_text((string)($body['eta'] ?? ''), 60);
        $allowCache = !empty($body['allowCache']) ? 1 : 0;

        $tRaw = is_array($body['targets'] ?? null) ? $body['targets'] : [];
        $targets = [
            'flowApps' => array_key_exists('flowApps', $tRaw) ? !empty($tRaw['flowApps']) : true,
            'flowSite' => array_key_exists('flowSite', $tRaw) ? !empty($tRaw['flowSite']) : true,
            'mdsdevSite' => array_key_exists('mdsdevSite', $tRaw) ? !empty($tRaw['mdsdevSite']) : true,
            'demoSite' => array_key_exists('demoSite', $tRaw) ? !empty($tRaw['demoSite']) : true,
        ];
        $updatedBy = metrics_clean_text((string)($_SESSION['auth_user'] ?? 'admin'), 40);

        $stmt = $pdo->prepare(
            'INSERT INTO maintenance_state (id, enabled, scene, title, message, eta, allow_cache, targets_json, updated_at, updated_by)
             VALUES (1, :en, :sc, :ti, :ms, :et, :ac, :tg, :ua, :ub)
             ON CONFLICT(id) DO UPDATE SET
               enabled = excluded.enabled,
               scene = excluded.scene,
               title = excluded.title,
               message = excluded.message,
               eta = excluded.eta,
               allow_cache = excluded.allow_cache,
               targets_json = excluded.targets_json,
               updated_at = excluded.updated_at,
               updated_by = excluded.updated_by'
        );
        $stmt->execute([
            ':en' => $enabled,
            ':sc' => $scene,
            ':ti' => $title,
            ':ms' => $message,
            ':et' => $eta,
            ':ac' => $allowCache,
            ':tg' => json_encode($targets, JSON_UNESCAPED_UNICODE),
            ':ua' => $nowTs,
            ':ub' => $updatedBy,
        ]);

        $state = metrics_get_maintenance($pdo);
        $sync = metrics_publish_maintenance($state, $cfg);

        echo json_encode([
            'ok' => true,
            'state' => $state,
            'presets' => $presets,
            'sync' => $sync,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'maintenance') {
    echo json_encode([
        'ok' => true,
        'state' => metrics_get_maintenance($pdo),
        'presets' => metrics_maintenance_presets(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'overview') {
    $daysParam = max(7, min(90, (int)($_GET['days'] ?? 30)));

    $todayStr = $nowEkb->format('Y-m-d');
    $todayStartTs = $nowEkb->setTime(0, 0, 0)->getTimestamp();
    $onlineCutoff = $nowTs - 900;      // 15 minutes
    $dayCutoff = $nowTs - 86400;       // 24 hours
    $wauCutoff = $nowTs - 7 * 86400;   // 7 days
    $mauCutoff = $nowTs - 30 * 86400;  // 30 days

    $kpiRow = $pdo->query(
        "SELECT
            COUNT(*) AS total_devices,
            COALESCE(SUM(CASE WHEN last_seen >= {$onlineCutoff} THEN 1 ELSE 0 END), 0) AS online_15m,
            COALESCE(SUM(CASE WHEN last_seen >= {$dayCutoff} THEN 1 ELSE 0 END), 0) AS active_24h,
            COALESCE(SUM(CASE WHEN last_seen >= {$wauCutoff} THEN 1 ELSE 0 END), 0) AS wau,
            COALESCE(SUM(CASE WHEN last_seen >= {$mauCutoff} THEN 1 ELSE 0 END), 0) AS mau,
            COALESCE(SUM(CASE WHEN first_seen >= {$todayStartTs} THEN 1 ELSE 0 END), 0) AS new_today,
            COALESCE(SUM(CASE WHEN first_seen >= {$wauCutoff} THEN 1 ELSE 0 END), 0) AS new_7d,
            COALESCE(SUM(ping_count), 0) AS total_pings
         FROM devices"
    )->fetch() ?: [];

    $dauStmt = $pdo->prepare('SELECT COUNT(*) FROM daily_active WHERE day = :d');
    $dauStmt->execute([':d' => $todayStr]);
    $dauToday = (int)$dauStmt->fetchColumn();

    $retRow = $pdo->query(
        "SELECT
            COUNT(*) AS cohort,
            COALESCE(SUM(CASE WHEN last_seen >= {$wauCutoff} THEN 1 ELSE 0 END), 0) AS retained
         FROM devices
         WHERE first_seen < {$wauCutoff} AND first_seen >= {$mauCutoff}"
    )->fetch() ?: ['cohort' => 0, 'retained' => 0];
    $retention7d = ((int)$retRow['cohort']) > 0
        ? round(((int)$retRow['retained'] / (int)$retRow['cohort']) * 100, 1)
        : null;

    $platRows = $pdo->query(
        "SELECT
            platform,
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN last_seen >= {$onlineCutoff} THEN 1 ELSE 0 END), 0) AS online_15m,
            COALESCE(SUM(CASE WHEN last_seen >= {$wauCutoff} THEN 1 ELSE 0 END), 0) AS wau,
            COALESCE(SUM(CASE WHEN last_seen >= {$mauCutoff} THEN 1 ELSE 0 END), 0) AS mau,
            COALESCE(SUM(ping_count), 0) AS pings
         FROM devices
         GROUP BY platform"
    )->fetchAll();

    $dauByPlatStmt = $pdo->prepare('SELECT platform, COUNT(*) AS dau FROM daily_active WHERE day = :d GROUP BY platform');
    $dauByPlatStmt->execute([':d' => $todayStr]);
    $dauByPlat = [];
    foreach ($dauByPlatStmt->fetchAll() as $r) {
        $dauByPlat[(string)$r['platform']] = (int)$r['dau'];
    }

    $platforms = [];
    foreach (['windows', 'android', 'pwa'] as $p) {
        $platforms[$p] = [
            'total' => 0,
            'online15m' => 0,
            'dau' => $dauByPlat[$p] ?? 0,
            'wau' => 0,
            'mau' => 0,
            'pings' => 0,
        ];
    }
    foreach ($platRows as $r) {
        $p = (string)$r['platform'];
        if (isset($platforms[$p])) {
            $platforms[$p]['total'] = (int)$r['total'];
            $platforms[$p]['online15m'] = (int)$r['online_15m'];
            $platforms[$p]['wau'] = (int)$r['wau'];
            $platforms[$p]['mau'] = (int)$r['mau'];
            $platforms[$p]['pings'] = (int)$r['pings'];
        }
    }

    // Daily activity series over the requested day window
    $startDay = $nowEkb->modify('-' . ($daysParam - 1) . ' days')->format('Y-m-d');
    $dailyStmt = $pdo->prepare(
        'SELECT day, platform, COUNT(*) AS cnt
         FROM daily_active
         WHERE day >= :sd
         GROUP BY day, platform
         ORDER BY day ASC'
    );
    $dailyStmt->execute([':sd' => $startDay]);
    $dailyMap = [];
    foreach ($dailyStmt->fetchAll() as $r) {
        $d = (string)$r['day'];
        $p = (string)$r['platform'];
        if (!isset($dailyMap[$d])) {
            $dailyMap[$d] = ['windows' => 0, 'android' => 0, 'pwa' => 0];
        }
        if (isset($dailyMap[$d][$p])) {
            $dailyMap[$d][$p] = (int)$r['cnt'];
        }
    }

    $dailySeries = [];
    for ($i = $daysParam - 1; $i >= 0; $i--) {
        $d = $nowEkb->modify("-{$i} days")->format('Y-m-d');
        $w = $dailyMap[$d]['windows'] ?? 0;
        $a = $dailyMap[$d]['android'] ?? 0;
        $pw = $dailyMap[$d]['pwa'] ?? 0;
        $dailySeries[] = [
            'day' => $d,
            'windows' => $w,
            'android' => $a,
            'pwa' => $pw,
            'total' => $w + $a + $pw,
        ];
    }

    $versions = $pdo->query(
        'SELECT platform, app_version, COUNT(*) AS cnt
         FROM devices
         GROUP BY platform, app_version
         ORDER BY cnt DESC, app_version DESC
         LIMIT 20'
    )->fetchAll();

    $roles = ['student' => 0, 'teacher' => 0];
    foreach ($pdo->query('SELECT role, COUNT(*) AS cnt FROM devices GROUP BY role')->fetchAll() as $r) {
        $k = (string)$r['role'];
        if (isset($roles[$k])) {
            $roles[$k] = (int)$r['cnt'];
        }
    }

    $themes = ['dark' => 0, 'light' => 0];
    foreach ($pdo->query('SELECT theme, COUNT(*) AS cnt FROM devices GROUP BY theme')->fetchAll() as $r) {
        $k = (string)$r['theme'];
        if (isset($themes[$k])) {
            $themes[$k] = (int)$r['cnt'];
        }
    }

    $winFeatures = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN widget_enabled = 1 THEN 1 ELSE 0 END), 0) AS widget_enabled,
            COALESCE(SUM(CASE WHEN autostart = 1 THEN 1 ELSE 0 END), 0) AS autostart,
            COALESCE(SUM(CASE WHEN silent_update = 1 THEN 1 ELSE 0 END), 0) AS silent_update
         FROM devices
         WHERE platform = 'windows'"
    )->fetch() ?: ['total' => 0, 'widget_enabled' => 0, 'autostart' => 0, 'silent_update' => 0];

    $topGroups = $pdo->query(
        "SELECT selected_group, COUNT(*) AS cnt
         FROM devices
         WHERE role = 'student' AND selected_group != ''
         GROUP BY selected_group
         ORDER BY cnt DESC, selected_group ASC
         LIMIT 15"
    )->fetchAll();

    $recentEvents = $pdo->query(
        'SELECT ts, install_id, platform, app_version, event, selected_group
         FROM events_log
         ORDER BY ts DESC, id DESC
         LIMIT 30'
    )->fetchAll();

    $dbFile = metrics_private_dir() . '/urtk_metrics.sqlite';
    $home = metrics_account_home();
    $winManifestCandidates = [];
    $andManifestCandidates = [];
    if ($home !== null) {
        $winManifestCandidates[] = $home . '/update.flow.mdsdev.ru/public_html/latest.json';
        $winManifestCandidates[] = $home . '/flow.mdsdev.ru/public_html/updates/latest.json';
        $winManifestCandidates[] = $home . '/domains/update.flow.mdsdev.ru/public_html/latest.json';
        $winManifestCandidates[] = $home . '/domains/flow.mdsdev.ru/public_html/updates/latest.json';
        $winManifestCandidates[] = $home . '/www/update.flow.mdsdev.ru/latest.json';
        $winManifestCandidates[] = $home . '/www/flow.mdsdev.ru/updates/latest.json';
        $andManifestCandidates[] = $home . '/update.flow.mdsdev.ru/public_html/latest-android.json';
        $andManifestCandidates[] = $home . '/flow.mdsdev.ru/public_html/updates/latest-android.json';
        $andManifestCandidates[] = $home . '/domains/update.flow.mdsdev.ru/public_html/latest-android.json';
        $andManifestCandidates[] = $home . '/domains/flow.mdsdev.ru/public_html/updates/latest-android.json';
        $andManifestCandidates[] = $home . '/www/update.flow.mdsdev.ru/latest-android.json';
        $andManifestCandidates[] = $home . '/www/flow.mdsdev.ru/updates/latest-android.json';
    }
    $winManifestCandidates[] = dirname(__DIR__, 4) . '/update.flow.mdsdev.ru/public_html/latest.json';
    $winManifestCandidates[] = dirname(__DIR__, 4) . '/flow.mdsdev.ru/public_html/updates/latest.json';
    $winManifestCandidates[] = dirname(__DIR__, 2) . '/flow/updates/latest.json';
    $andManifestCandidates[] = dirname(__DIR__, 4) . '/update.flow.mdsdev.ru/public_html/latest-android.json';
    $andManifestCandidates[] = dirname(__DIR__, 4) . '/flow.mdsdev.ru/public_html/updates/latest-android.json';
    $andManifestCandidates[] = dirname(__DIR__, 2) . '/flow/updates/latest-android.json';

    $infra = [
        'ekbTime' => $nowEkb->format('d.m.Y H:i:s'),
        'phpVersion' => PHP_VERSION,
        'sqliteVersion' => (string)$pdo->query('SELECT sqlite_version()')->fetchColumn(),
        'dbSizeBytes' => is_file($dbFile) ? (int)filesize($dbFile) : 0,
        'pushSubscribers' => count_push_subscribers(),
        'windowsLatest' => read_latest_manifest($winManifestCandidates, 'https://update.flow.mdsdev.ru/latest.json'),
        'androidLatest' => read_latest_manifest($andManifestCandidates, 'https://update.flow.mdsdev.ru/latest-android.json'),
    ];

    echo json_encode([
        'ok' => true,
        'days' => $daysParam,
        'serverTs' => $nowTs,
        'kpi' => [
            'totalDevices' => (int)($kpiRow['total_devices'] ?? 0),
            'online15m' => (int)($kpiRow['online_15m'] ?? 0),
            'active24h' => (int)($kpiRow['active_24h'] ?? 0),
            'dau' => $dauToday,
            'wau' => (int)($kpiRow['wau'] ?? 0),
            'mau' => (int)($kpiRow['mau'] ?? 0),
            'newToday' => (int)($kpiRow['new_today'] ?? 0),
            'new7d' => (int)($kpiRow['new_7d'] ?? 0),
            'retention7d' => $retention7d,
            'totalPings' => (int)($kpiRow['total_pings'] ?? 0),
        ],
        'platforms' => $platforms,
        'dailySeries' => $dailySeries,
        'versions' => $versions,
        'roles' => $roles,
        'themes' => $themes,
        'windowsFeatures' => [
            'total' => (int)$winFeatures['total'],
            'widgetEnabled' => (int)$winFeatures['widget_enabled'],
            'autostart' => (int)$winFeatures['autostart'],
            'silentUpdate' => (int)$winFeatures['silent_update'],
        ],
        'topGroups' => $topGroups,
        'recentEvents' => $recentEvents,
        'infra' => $infra,
        'maintenance' => metrics_get_maintenance($pdo),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'devices' || $action === 'export_csv') {
    $platform = strtolower(trim((string)($_GET['platform'] ?? 'all')));
    if (!in_array($platform, ['all', 'windows', 'android', 'pwa'], true)) {
        $platform = 'all';
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $status = strtolower(trim((string)($_GET['status'] ?? 'all')));
    $sort = strtolower(trim((string)($_GET['sort'] ?? 'last_seen')));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = max(10, min(100, (int)($_GET['limit'] ?? 50)));
    $offset = ($page - 1) * $limit;

    $where = [];
    $params = [];

    if ($platform !== 'all') {
        $where[] = 'platform = :plat';
        $params[':plat'] = $platform;
    }
    if ($q !== '') {
        $where[] = '(install_id LIKE :q OR selected_group LIKE :q OR os_info LIKE :q OR app_version LIKE :q)';
        $params[':q'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
    }

    if ($status === 'online') {
        $where[] = 'last_seen >= :st_cut';
        $params[':st_cut'] = $nowTs - 900;
    } elseif ($status === 'active24h') {
        $where[] = 'last_seen >= :st_cut';
        $params[':st_cut'] = $nowTs - 86400;
    } elseif ($status === 'active7d') {
        $where[] = 'last_seen >= :st_cut';
        $params[':st_cut'] = $nowTs - 7 * 86400;
    } elseif ($status === 'inactive') {
        $where[] = 'last_seen < :st_cut';
        $params[':st_cut'] = $nowTs - 7 * 86400;
    }

    $whereSql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where)) : '';

    $orderMap = [
        'last_seen' => 'last_seen DESC, ping_count DESC',
        'first_seen' => 'first_seen DESC',
        'pings' => 'ping_count DESC, last_seen DESC',
        'version' => 'app_version DESC, last_seen DESC',
    ];
    $orderSql = $orderMap[$sort] ?? $orderMap['last_seen'];

    if ($isExport) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="urtk_flow_devices_' . $platform . '_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            'install_id',
            'platform',
            'app_version',
            'os_info',
            'role',
            'selected_group',
            'theme',
            'widget_enabled',
            'autostart',
            'silent_update',
            'ping_count',
            'first_seen_ekb',
            'last_seen_ekb',
        ]);
        $stmt = $pdo->prepare(
            "SELECT install_id, platform, app_version, os_info, role, selected_group, theme,
                    widget_enabled, autostart, silent_update, ping_count, first_seen, last_seen
             FROM devices {$whereSql} ORDER BY {$orderSql} LIMIT 10000"
        );
        $stmt->execute($params);
        while ($row = $stmt->fetch()) {
            $fs = (new DateTimeImmutable('@' . (int)$row['first_seen']))->setTimezone($ekbTz)->format('d.m.Y H:i:s');
            $ls = (new DateTimeImmutable('@' . (int)$row['last_seen']))->setTimezone($ekbTz)->format('d.m.Y H:i:s');
            fputcsv($out, [
                csv_safe_cell((string)$row['install_id']),
                csv_safe_cell((string)$row['platform']),
                csv_safe_cell((string)$row['app_version']),
                csv_safe_cell((string)$row['os_info']),
                csv_safe_cell((string)$row['role']),
                csv_safe_cell((string)$row['selected_group']),
                csv_safe_cell((string)$row['theme']),
                (int)$row['widget_enabled'],
                (int)$row['autostart'],
                (int)$row['silent_update'],
                (int)$row['ping_count'],
                $fs,
                $ls,
            ]);
        }
        fclose($out);
        exit;
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM devices {$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $listStmt = $pdo->prepare(
        "SELECT install_id, platform, app_version, os_info, role, selected_group, theme,
                widget_enabled, autostart, silent_update, first_seen, last_seen, ping_count
         FROM devices {$whereSql}
         ORDER BY {$orderSql}
         LIMIT :lim OFFSET :off"
    );
    foreach ($params as $k => $v) {
        $listStmt->bindValue($k, $v);
    }
    $listStmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $listStmt->execute();

    $platCounts = ['all' => 0, 'windows' => 0, 'android' => 0, 'pwa' => 0];
    foreach ($pdo->query('SELECT platform, COUNT(*) AS cnt FROM devices GROUP BY platform')->fetchAll() as $r) {
        $p = (string)$r['platform'];
        $cnt = (int)$r['cnt'];
        $platCounts['all'] += $cnt;
        if (isset($platCounts[$p])) {
            $platCounts[$p] = $cnt;
        }
    }

    echo json_encode([
        'ok' => true,
        'serverTs' => $nowTs,
        'total' => $total,
        'page' => $page,
        'limit' => $limit,
        'pages' => max(1, (int)ceil($total / $limit)),
        'platformCounts' => $platCounts,
        'devices' => $listStmt->fetchAll(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Unsupported action'], JSON_UNESCAPED_UNICODE);
