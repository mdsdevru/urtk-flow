<?php
declare(strict_types=1);

http_response_code(503);
header('Retry-After: 900');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/html; charset=utf-8');

$allowed = ['repair', 'overload', 'update', 'emergency', 'migration'];
$scene = 'repair';
$title = 'Технические работы';
$message = 'Спарк подкручивает гайки на сервере — скоро вернёмся в строй.';
$eta = '';

$statePath = dirname(__DIR__) . '/private/maintenance_state.json';
if (is_file($statePath) && is_readable($statePath)) {
    $raw = @file_get_contents($statePath);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data)) {
        $candScene = strtolower(trim((string)($data['scene'] ?? 'repair')));
        if (in_array($candScene, $allowed, true)) {
            $scene = $candScene;
        }
        if (!empty($data['title'])) {
            $title = (string)$data['title'];
        }
        if (!empty($data['message'])) {
            $message = (string)$data['message'];
        }
        if (!empty($data['eta'])) {
            $eta = (string)$data['eta'];
        }
    }
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$badge = $scene === 'emergency' ? 'АВАРИЙНЫЙ РЕЖИМ' : 'ТЕХНИЧЕСКИЕ РАБОТЫ';
?>
<!doctype html>
<html lang="ru">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="robots" content="noindex, nofollow" />
    <meta name="theme-color" content="#07080b" />
    <title><?= $h($title) ?> · URTK Flow</title>
    <link rel="icon" href="/favicon.ico" sizes="any" />
    <link rel="stylesheet" href="/assets/spark/status-page.css?v=1" />
  </head>
  <body class="page-maint<?= $scene === 'emergency' ? ' is-emergency' : '' ?>">
    <main class="card">
      <div class="badge"><?= $h($badge) ?></div>
      <img src="/assets/spark/spark-<?= $h($scene) ?>.webp" alt="Спарк" class="art" width="230" height="230" />
      <h1><?= $h($title) ?></h1>
      <p><?= $h($message) ?></p>
      <?php if ($eta !== ''): ?>
        <div class="eta">Ориентировочно: <?= $h($eta) ?></div>
      <?php endif; ?>
      <div class="actions">
        <a href="/" class="btn btn-primary">Обновить страницу</a>
        <a href="/app/" class="btn">Кэш расписания (PWA)</a>
        <a href="https://akademiks.urtt.ru" target="_blank" rel="noopener noreferrer" class="btn">Открыть Академикс</a>
      </div>
      <div class="foot">URTK Flow · <a href="https://mdsdev.ru/">mdsdev</a> · <a href="https://t.me/r1verspace">@r1verspace</a></div>
    </main>
  </body>
</html>
