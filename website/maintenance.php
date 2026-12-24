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
    <style>
      * { box-sizing: border-box; margin: 0; padding: 0; }
      html, body {
        min-height: 100%;
        background: #07080b;
        color: #f3f5f8;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Inter", system-ui, sans-serif;
        -webkit-font-smoothing: antialiased;
      }
      body {
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 28px 18px;
        background:
          radial-gradient(640px 380px at 50% 0%, <?= $scene === 'emergency' ? 'rgba(255, 69, 58, 0.14)' : 'rgba(255, 159, 10, 0.12)' ?>, transparent 70%),
          #07080b;
      }
      .card {
        width: 100%;
        max-width: 540px;
        border-radius: 26px;
        border: 1px solid rgba(255, 255, 255, 0.1);
        background: rgba(14, 16, 22, 0.9);
        padding: 36px 28px 30px;
        text-align: center;
        box-shadow: 0 24px 70px rgba(0, 0, 0, 0.55);
      }
      .badge {
        display: inline-block;
        padding: 4px 12px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.08em;
        color: <?= $scene === 'emergency' ? '#ff8b84' : '#ffbe55' ?>;
        background: <?= $scene === 'emergency' ? 'rgba(255, 69, 58, 0.15)' : 'rgba(255, 159, 10, 0.14)' ?>;
        border: 1px solid <?= $scene === 'emergency' ? 'rgba(255, 69, 58, 0.36)' : 'rgba(255, 159, 10, 0.34)' ?>;
        margin-bottom: 14px;
      }
      .art {
        width: 230px;
        height: 230px;
        object-fit: contain;
        margin: 0 auto 14px;
        display: block;
        border-radius: 20px;
      }
      h1 {
        font-size: clamp(22px, 4vw, 28px);
        font-weight: 700;
        letter-spacing: -0.02em;
        margin-bottom: 10px;
      }
      p {
        font-size: 15px;
        line-height: 1.55;
        color: #98a0b0;
        max-width: 44ch;
        margin: 0 auto 16px;
      }
      .eta {
        display: inline-block;
        margin-bottom: 22px;
        padding: 5px 14px;
        border-radius: 999px;
        font-size: 12.5px;
        font-weight: 600;
        color: #72b8ff;
        background: rgba(10, 132, 255, 0.14);
        border: 1px solid rgba(10, 132, 255, 0.28);
      }
      .actions {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 10px;
        margin-top: 8px;
      }
      .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 11px 18px;
        border-radius: 999px;
        font-size: 14px;
        font-weight: 600;
        text-decoration: none;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.06);
        color: #f3f5f8;
      }
      .btn-primary {
        background: #0a84ff;
        border-color: #0a84ff;
        color: #ffffff;
      }
      .btn:hover { filter: brightness(1.08); }
      .foot {
        margin-top: 22px;
        font-size: 12px;
        color: #636b7b;
      }
      .foot a { color: #98a0b0; text-decoration: none; }
    </style>
  </head>
  <body>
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
