<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

metrics_send_security_headers(false);
$cfg = metrics_load_config();
metrics_start_session();

if (metrics_is_authenticated()) {
    header('Location: /secure/metrics/');
    exit;
}

$error = '';
$locked = false;
$lockMinutes = 0;

$pdo = metrics_db();
$ipHash = metrics_client_ip_hash($cfg);
$now = time();

$attStmt = $pdo->prepare('SELECT fails, locked_until FROM admin_login_attempts WHERE ip_hash = :ip');
$attStmt->execute([':ip' => $ipHash]);
$att = $attStmt->fetch();

if ($att && (int)$att['locked_until'] > $now) {
    $locked = true;
    $lockMinutes = (int)ceil(((int)$att['locked_until'] - $now) / 60);
    http_response_code(429);
    $error = "Слишком много неудачных попыток входа. Повторите через {$lockMinutes} мин.";
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    $user = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');

    if (!metrics_verify_csrf($csrf)) {
        http_response_code(403);
        $error = 'Ошибка проверки CSRF-токена. Обновите страницу и попробуйте снова.';
    } else {
        $expectedUser = (string)$cfg['admin_user'];
        $expectedHash = (string)$cfg['admin_password_hash'];
        $userMatch = hash_equals($expectedUser, $user);
        $passMatch = $pass !== '' && password_verify($pass, $expectedHash);

        if ($userMatch && $passMatch) {
            $pdo->prepare('DELETE FROM admin_login_attempts WHERE ip_hash = :ip')->execute([':ip' => $ipHash]);
            session_regenerate_id(true);
            $_SESSION['auth_ok'] = true;
            $_SESSION['auth_user'] = $expectedUser;
            $_SESSION['created_at'] = $now;
            $_SESSION['last_activity'] = $now;
            $_SESSION['last_regen'] = $now;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: /secure/metrics/');
            exit;
        }

        $fails = ($att ? (int)$att['fails'] : 0) + 1;
        $lockedUntil = $fails >= 5 ? ($now + 900) : 0;
        $pdo->prepare(
            'INSERT INTO admin_login_attempts (ip_hash, fails, last_fail, locked_until)
             VALUES (:ip, :f, :lf, :lu)
             ON CONFLICT(ip_hash) DO UPDATE SET
                fails = excluded.fails,
                last_fail = excluded.last_fail,
                locked_until = excluded.locked_until'
        )->execute([
            ':ip' => $ipHash,
            ':f' => $fails,
            ':lf' => $now,
            ':lu' => $lockedUntil,
        ]);

        if ($lockedUntil > 0) {
            $locked = true;
            http_response_code(429);
            $error = 'Превышен лимит попыток. Доступ заблокирован на 15 минут.';
        } else {
            http_response_code(401);
            $error = 'Неверный логин или пароль.';
        }
    }
}

$csrfToken = metrics_csrf_token();
$cssVer = (int)(@filemtime(__DIR__ . '/metrics.css') ?: 2);
?>
<!doctype html>
<html lang="ru">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow" />
    <title>Вход · URTK Flow Metrics</title>
    <link rel="stylesheet" href="/secure/metrics/metrics.css?v=<?= $cssVer ?>" />
  </head>
  <body class="login-body">
    <main class="login-wrap">
      <section class="login-card">
        <div class="login-badge">URTK FLOW · SECURE METRICS</div>
        <h1 class="login-title">Панель администратора</h1>
        <p class="login-sub">
          Изолированная система аналитики и реестра устройств ПК, Android и PWA.
        </p>

        <?php if ($error !== ''): ?>
          <div class="login-alert" role="alert"><?= metrics_h($error) ?></div>
        <?php endif; ?>

        <form method="post" action="/secure/metrics/login.php" class="login-form" autocomplete="on">
          <input type="hidden" name="csrf_token" value="<?= metrics_h($csrfToken) ?>" />

          <label class="field">
            <span class="field-lbl">Логин администратора</span>
            <input
              type="text"
              name="username"
              required
              autocomplete="username"
              autofocus
              <?= $locked ? 'disabled' : '' ?>
            />
          </label>

          <label class="field">
            <span class="field-lbl">Пароль</span>
            <input
              type="password"
              name="password"
              required
              autocomplete="current-password"
              <?= $locked ? 'disabled' : '' ?>
            />
          </label>

          <button type="submit" class="btn-primary btn-full" <?= $locked ? 'disabled' : '' ?>>
            Войти в систему метрики
          </button>
        </form>
      </section>
    </main>
  </body>
</html>
