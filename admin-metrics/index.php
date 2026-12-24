<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

metrics_send_security_headers(false);
metrics_load_config();
metrics_start_session();

if (!metrics_is_authenticated()) {
    header('Location: /secure/metrics/login.php');
    exit;
}

$adminUser = (string)($_SESSION['auth_user'] ?? 'admin');
$csrfToken = metrics_csrf_token();
$cssVer = (int)(@filemtime(__DIR__ . '/metrics.css') ?: 2);
$jsVer = (int)(@filemtime(__DIR__ . '/metrics.js') ?: 2);
?>
<!doctype html>
<html lang="ru">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow" />
    <meta name="csrf-token" content="<?= metrics_h($csrfToken) ?>" />
    <title>URTK Flow · Метрика и устройства</title>
    <link rel="stylesheet" href="/secure/metrics/metrics.css?v=<?= $cssVer ?>" />
  </head>
  <body>
    <header class="topbar">
      <div class="topbar-inner">
        <div class="brand">
          <div class="brand-dot" aria-hidden="true"></div>
          <div>
            <div class="brand-title">URTK Flow Metrics</div>
            <div class="brand-sub" id="hdr-server-time">Синхронизация...</div>
          </div>
        </div>

        <div class="topbar-actions">
          <div class="range-pills" role="group" aria-label="Период">
            <button type="button" class="pill-btn" data-days="7">7д</button>
            <button type="button" class="pill-btn" data-days="14">14д</button>
            <button type="button" class="pill-btn active" data-days="30">30д</button>
            <button type="button" class="pill-btn" data-days="90">90д</button>
          </div>

          <button type="button" class="pill-maint" id="hdr-maint-pill" data-on="0">
            <span class="maint-dot" aria-hidden="true"></span>
            <span id="hdr-maint-label">Онлайн</span>
          </button>

          <button type="button" class="btn-secondary" id="btn-auto-refresh" data-on="1">
            Авто: 15с
          </button>
          <button type="button" class="btn-secondary" id="btn-refresh-all">
            Обновить
          </button>
          <a class="btn-secondary" id="btn-export-csv" href="/secure/metrics/api.php?action=export_csv&amp;platform=all">
            Экспорт CSV
          </a>

          <span class="user-chip"><?= metrics_h($adminUser) ?></span>

          <form method="post" action="/secure/metrics/logout.php" class="logout-form">
            <input type="hidden" name="csrf_token" value="<?= metrics_h($csrfToken) ?>" />
            <button type="submit" class="btn-danger">Выйти</button>
          </form>
        </div>
      </div>
    </header>

    <main class="container">
      <div class="alert-banner hidden" id="global-alert" role="alert"></div>

      <!-- KPI Overview Grid -->
      <section class="kpi-grid" aria-label="Ключевые метрики">
        <article class="card kpi-card">
          <div class="kpi-label">Всего устройств</div>
          <div class="kpi-val tabular" id="kpi-total">—</div>
          <div class="kpi-sub tabular" id="kpi-new-today">Сегодня новых: —</div>
        </article>
        <article class="card kpi-card">
          <div class="kpi-label">Онлайн сейчас (15 мин)</div>
          <div class="kpi-val kpi-green tabular" id="kpi-online">—</div>
          <div class="kpi-sub tabular" id="kpi-active-24h">За 24 часа: —</div>
        </article>
        <article class="card kpi-card">
          <div class="kpi-label">DAU / WAU / MAU</div>
          <div class="kpi-val tabular" id="kpi-dau">—</div>
          <div class="kpi-sub tabular" id="kpi-wau-mau">WAU: — · MAU: —</div>
        </article>
        <article class="card kpi-card">
          <div class="kpi-label">Retention 7 дней</div>
          <div class="kpi-val tabular" id="kpi-retention">—</div>
          <div class="kpi-sub tabular" id="kpi-new-7d">Новых за 7д: —</div>
        </article>
        <article class="card kpi-card">
          <div class="kpi-label">Всего пингов</div>
          <div class="kpi-val tabular" id="kpi-pings">—</div>
          <div class="kpi-sub" id="kpi-period-sub">Окно: 30 дней</div>
        </article>
      </section>

      <!-- Platform Split Cards -->
      <section class="platform-grid" aria-label="Платформы">
        <button type="button" class="card plat-card plat-win" data-pick-platform="windows">
          <div class="plat-head">
            <span class="plat-tag tag-windows">ПК · Windows</span>
            <span class="plat-online tabular" id="plat-win-online">Онлайн: 0</span>
          </div>
          <div class="plat-count tabular" id="plat-win-total">0</div>
          <div class="plat-meta tabular" id="plat-win-meta">DAU: 0 · WAU: 0 · Пингов: 0</div>
        </button>

        <button type="button" class="card plat-card plat-and" data-pick-platform="android">
          <div class="plat-head">
            <span class="plat-tag tag-android">Android APK</span>
            <span class="plat-online tabular" id="plat-and-online">Онлайн: 0</span>
          </div>
          <div class="plat-count tabular" id="plat-and-total">0</div>
          <div class="plat-meta tabular" id="plat-and-meta">DAU: 0 · WAU: 0 · Пингов: 0</div>
        </button>

        <button type="button" class="card plat-card plat-pwa" data-pick-platform="pwa">
          <div class="plat-head">
            <span class="plat-tag tag-pwa">PWA (iOS / Web)</span>
            <span class="plat-online tabular" id="plat-pwa-online">Онлайн: 0</span>
          </div>
          <div class="plat-count tabular" id="plat-pwa-total">0</div>
          <div class="plat-meta tabular" id="plat-pwa-meta">DAU: 0 · WAU: 0 · Пингов: 0</div>
        </button>
      </section>

      <!-- Spark Maintenance Mode Control Panel -->
      <section class="card panel maint-panel" id="maintenance-panel" aria-label="Управление экраном технических работ">
        <div class="panel-head panel-head-wrap">
          <div class="maint-head-left">
            <img src="/assets/spark/spark-base.webp" alt="Спарк" class="maint-head-avatar" width="44" height="44" />
            <div>
              <h2 class="panel-title">Спарк · Экран технических работ</h2>
              <p class="panel-sub" id="maint-status-sub">Все площадки работают в обычном режиме</p>
            </div>
          </div>

          <div class="maint-head-actions">
            <button type="button" class="btn-maint-toggle" id="btn-maint-toggle" data-on="0">
              Включить техработы
            </button>
            <button type="button" class="btn-secondary" id="btn-maint-save">
              Сохранить настройки
            </button>
          </div>
        </div>

        <div class="maint-grid">
          <div class="maint-controls">
            <div class="maint-field">
              <div class="maint-label-row">
                <span class="maint-label">Сцена Спарка</span>
              </div>
              <div class="maint-scenes" id="maint-scenes">
                <button type="button" class="scene-card active" data-mscene="repair">
                  <img src="/assets/spark/spark-repair.webp" alt="" width="56" height="56" />
                  <span>Ремонт</span>
                </button>
                <button type="button" class="scene-card" data-mscene="overload">
                  <img src="/assets/spark/spark-overload.webp" alt="" width="56" height="56" />
                  <span>Перегрузка</span>
                </button>
                <button type="button" class="scene-card" data-mscene="update">
                  <img src="/assets/spark/spark-update.webp" alt="" width="56" height="56" />
                  <span>Обновление</span>
                </button>
                <button type="button" class="scene-card" data-mscene="emergency">
                  <img src="/assets/spark/spark-emergency.webp" alt="" width="56" height="56" />
                  <span>Авария</span>
                </button>
                <button type="button" class="scene-card" data-mscene="migration">
                  <img src="/assets/spark/spark-migration.webp" alt="" width="56" height="56" />
                  <span>Переезд</span>
                </button>
              </div>
            </div>

            <div class="maint-field">
              <div class="maint-label-row">
                <span class="maint-label">Где показывать экран техработ</span>
                <button type="button" class="link-mini" id="btn-maint-all-targets">Выбрать все</button>
              </div>
              <div class="maint-targets">
                <label class="maint-chk"><input type="checkbox" id="m-tgt-flow-apps" checked /> <span>URTK Flow (ПК / Android / PWA)</span></label>
                <label class="maint-chk"><input type="checkbox" id="m-tgt-flow-site" checked /> <span>flow.mdsdev.ru (503)</span></label>
                <label class="maint-chk"><input type="checkbox" id="m-tgt-mdsdev-site" checked /> <span>mdsdev.ru (503)</span></label>
                <label class="maint-chk"><input type="checkbox" id="m-tgt-demo-site" checked /> <span>demo.mdsdev.ru (503)</span></label>
              </div>
            </div>

            <div class="maint-inputs-grid">
              <label class="maint-field">
                <span class="maint-label">Заголовок</span>
                <input type="text" id="m-title" class="ctrl-input" maxlength="90" value="Технические работы" />
              </label>
              <label class="maint-field">
                <span class="maint-label">ETA (необязательно)</span>
                <input type="text" id="m-eta" class="ctrl-input" maxlength="60" placeholder="Например: ~15 минут или до 14:30" />
              </label>
            </div>

            <label class="maint-field">
              <span class="maint-label">Сообщение для пользователей</span>
              <textarea id="m-message" class="ctrl-input maint-textarea" rows="2" maxlength="320">Спарк подкручивает гайки на сервере — скоро вернёмся в строй.</textarea>
            </label>

            <label class="maint-chk maint-chk-wide">
              <input type="checkbox" id="m-allow-cache" checked />
              <span>Разрешить просмотр сохранённого расписания (кэш) в URTK Flow + кнопка «Открыть Академикс»</span>
            </label>

            <div class="maint-sync-row" id="maint-sync-row">
              <span class="sync-pill" id="sync-mdsdev">mdsdev.ru: —</span>
              <span class="sync-pill" id="sync-flow">flow.mdsdev.ru: —</span>
              <span class="sync-pill" id="sync-demo">demo.mdsdev.ru: —</span>
            </div>
          </div>

          <div class="maint-preview-wrap">
            <div class="maint-label">Живой предпросмотр</div>
            <div class="maint-preview-card" id="maint-preview">
              <div class="mp-badge" id="mp-badge">ТЕХНИЧЕСКИЕ РАБОТЫ</div>
              <img id="mp-img" src="/assets/spark/spark-repair.webp" alt="Предпросмотр Спарка" class="mp-img" width="148" height="148" />
              <div class="mp-title" id="mp-title">Технические работы</div>
              <div class="mp-msg" id="mp-msg">Спарк подкручивает гайки на сервере — скоро вернёмся в строй.</div>
              <div class="mp-eta hidden" id="mp-eta"></div>
              <div class="mp-btns">
                <span class="mp-btn mp-btn-primary">Проверить снова</span>
                <span class="mp-btn" id="mp-btn-cache">Кэш расписания</span>
                <span class="mp-btn">Академикс</span>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- Daily Trend Chart -->
      <section class="card panel">
        <div class="panel-head">
          <div>
            <h2 class="panel-title">Активность устройств по дням (DAU)</h2>
            <p class="panel-sub" id="chart-hover-info">Наведите на столбец для детализации по платформам</p>
          </div>
          <div class="legend">
            <span class="leg-item"><i class="dot dot-win"></i>ПК</span>
            <span class="leg-item"><i class="dot dot-and"></i>Android</span>
            <span class="leg-item"><i class="dot dot-pwa"></i>PWA</span>
          </div>
        </div>
        <div class="chart-wrap" id="daily-chart-wrap"></div>
      </section>

      <!-- Secondary Analytics Grid -->
      <section class="analytics-grid">
        <article class="card panel">
          <div class="panel-head">
            <h2 class="panel-title">Версии приложений</h2>
          </div>
          <div class="bars-list" id="versions-list"></div>
        </article>

        <article class="card panel">
          <div class="panel-head">
            <h2 class="panel-title">ТОП групп (студенты)</h2>
          </div>
          <div class="bars-list" id="groups-list"></div>
        </article>

        <article class="card panel">
          <div class="panel-head">
            <h2 class="panel-title">Режимы, темы и опции ПК</h2>
          </div>
          <div class="bars-list" id="features-list"></div>
        </article>

        <article class="card panel">
          <div class="panel-head">
            <h2 class="panel-title">Инфраструктура и релизы</h2>
          </div>
          <div class="infra-list" id="infra-list"></div>
        </article>
      </section>

      <!-- Device Directory (PC / Android / PWA) -->
      <section class="card panel" id="devices-section">
        <div class="panel-head panel-head-wrap">
          <div>
            <h2 class="panel-title">Реестр устройств</h2>
            <p class="panel-sub">Списки установок программ для ПК, Android и PWA</p>
          </div>

          <div class="plat-tabs" role="tablist" aria-label="Фильтр платформы">
            <button type="button" class="tab-btn active" data-devplat="all">
              Все <span class="cnt-badge tabular" id="cnt-all">0</span>
            </button>
            <button type="button" class="tab-btn" data-devplat="windows">
              ПК (Windows) <span class="cnt-badge tabular" id="cnt-windows">0</span>
            </button>
            <button type="button" class="tab-btn" data-devplat="android">
              Android <span class="cnt-badge tabular" id="cnt-android">0</span>
            </button>
            <button type="button" class="tab-btn" data-devplat="pwa">
              PWA <span class="cnt-badge tabular" id="cnt-pwa">0</span>
            </button>
          </div>
        </div>

        <div class="filters-row">
          <input
            type="search"
            id="dev-search"
            class="ctrl-input"
            placeholder="Поиск по UUID, группе, ОС или версии..."
            autocomplete="off"
          />
          <select id="dev-status" class="ctrl-select" aria-label="Статус активности">
            <option value="all">Все статусы</option>
            <option value="online">Онлайн (15 мин)</option>
            <option value="active24h">Активны за 24ч</option>
            <option value="active7d">Активны за 7д</option>
            <option value="inactive">Неактивны &gt; 7д</option>
          </select>
          <select id="dev-sort" class="ctrl-select" aria-label="Сортировка">
            <option value="last_seen">Сначала свежие</option>
            <option value="first_seen">Сначала новые установки</option>
            <option value="pings">По количеству пингов</option>
            <option value="version">По версии</option>
          </select>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Install ID</th>
                <th>Платформа / ОС</th>
                <th>Версия</th>
                <th>Профиль / Группа</th>
                <th>Функции и тема</th>
                <th>Пинги</th>
                <th>Первое включение</th>
                <th>Последняя активность</th>
                <th></th>
              </tr>
            </thead>
            <tbody id="devices-tbody"></tbody>
          </table>
        </div>

        <div class="pager">
          <span class="pager-info tabular" id="pager-info">Показано 0 из 0</span>
          <div class="pager-btns">
            <button type="button" class="btn-secondary" id="btn-prev-page" disabled>Назад</button>
            <button type="button" class="btn-secondary" id="btn-next-page" disabled>Вперёд</button>
          </div>
        </div>
      </section>

      <!-- Recent Events Log -->
      <section class="card panel">
        <div class="panel-head">
          <h2 class="panel-title">Лента последних событий (30)</h2>
        </div>
        <div class="table-wrap">
          <table class="data-table compact-table">
            <thead>
              <tr>
                <th>Время (ЕКБ)</th>
                <th>Событие</th>
                <th>Платформа</th>
                <th>Версия</th>
                <th>Группа</th>
                <th>Install ID</th>
              </tr>
            </thead>
            <tbody id="events-tbody"></tbody>
          </table>
        </div>
      </section>
    </main>

    <!-- Custom Confirm Modal (no native confirm()) -->
    <div class="modal-backdrop hidden" id="delete-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
      <div class="modal-card">
        <h3 class="modal-title" id="modal-title">Удалить устройство из метрики?</h3>
        <p class="modal-text">
          Запись <code id="modal-install-id"></code> и её история пингов будут удалены из базы данных.
        </p>
        <div class="modal-actions">
          <button type="button" class="btn-secondary" id="modal-cancel">Отмена</button>
          <button type="button" class="btn-danger" id="modal-confirm">Удалить</button>
        </div>
      </div>
    </div>

    <div class="toast hidden" id="metrics-toast"></div>
    <script src="/secure/metrics/metrics.js?v=<?= $jsVer ?>"></script>
  </body>
</html>
