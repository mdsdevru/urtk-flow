(() => {
  "use strict";

  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  const csrfToken = csrfMeta ? csrfMeta.getAttribute("content") || "" : "";

  const state = {
    days: 30,
    platform: "all",
    q: "",
    status: "all",
    sort: "last_seen",
    page: 1,
    limit: 50,
    pages: 1,
    autoRefresh: true,
    pendingDeleteId: "",
  };

  let searchTimer = null;
  let toastTimer = null;
  let autoTimer = null;

  function showToast(msg) {
    const el = document.getElementById("metrics-toast");
    if (!el) return;
    el.textContent = msg;
    el.classList.remove("hidden");
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.add("hidden"), 2600);
  }

  function showAlert(msg) {
    const el = document.getElementById("global-alert");
    if (!el) return;
    if (!msg) {
      el.classList.add("hidden");
      el.textContent = "";
      return;
    }
    el.textContent = msg;
    el.classList.remove("hidden");
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function svgEl(tag, attrs) {
    const node = document.createElementNS("http://www.w3.org/2000/svg", tag);
    if (attrs) {
      for (const [k, v] of Object.entries(attrs)) {
        node.setAttribute(k, String(v));
      }
    }
    return node;
  }

  function formatInt(n) {
    return Number(n || 0).toLocaleString("ru-RU");
  }

  function formatBytes(bytes) {
    const b = Number(bytes || 0);
    if (b < 1024) return `${b} Б`;
    if (b < 1048576) return `${(b / 1024).toFixed(1)} КБ`;
    return `${(b / 1048576).toFixed(2)} МБ`;
  }

  function formatEkbDateTime(ts) {
    if (!ts) return "—";
    try {
      return new Intl.DateTimeFormat("ru-RU", {
        timeZone: "Asia/Yekaterinburg",
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
      }).format(new Date(ts * 1000));
    } catch {
      return String(ts);
    }
  }

  function formatRelative(ts, serverTs) {
    const diff = Math.max(0, (serverTs || Math.floor(Date.now() / 1000)) - Number(ts || 0));
    if (diff < 60) return "только что";
    if (diff < 3600) return `${Math.floor(diff / 60)} мин назад`;
    if (diff < 86400) return `${Math.floor(diff / 3600)} ч назад`;
    return `${Math.floor(diff / 86400)} дн назад`;
  }

  function platformLabel(p) {
    if (p === "windows") return "ПК · Windows";
    if (p === "android") return "Android";
    if (p === "pwa") return "PWA";
    return p || "—";
  }

  function platformTagClass(p) {
    if (p === "windows") return "badge-pill tag-windows";
    if (p === "android") return "badge-pill tag-android";
    if (p === "pwa") return "badge-pill tag-pwa";
    return "badge-pill tag-neutral";
  }

  async function apiFetch(url, options) {
    const resp = await fetch(url, {
      credentials: "same-origin",
      cache: "no-store",
      ...options,
    });
    if (resp.status === 401) {
      window.location.href = "/secure/metrics/login.php";
      throw new Error("Сессия истекла");
    }
    const json = await resp.json();
    if (!resp.ok || !json.ok) {
      throw new Error(json.error || `HTTP ${resp.status}`);
    }
    return json;
  }

  function renderDailyChart(series) {
    const wrap = document.getElementById("daily-chart-wrap");
    const hoverEl = document.getElementById("chart-hover-info");
    if (!wrap) return;
    wrap.textContent = "";

    if (!series || !series.length) {
      wrap.appendChild(el("div", "panel-sub", "Пока нет суточной статистики"));
      return;
    }

    const w = 960;
    const h = 190;
    const padL = 34;
    const padR = 12;
    const padT = 14;
    const padB = 24;
    const plotW = w - padL - padR;
    const plotH = h - padT - padB;
    const maxVal = Math.max(1, ...series.map((d) => Number(d.total || 0)));

    const svg = svgEl("svg", {
      class: "chart-svg",
      viewBox: `0 0 ${w} ${h}`,
      preserveAspectRatio: "none",
    });

    for (let step = 0; step <= 4; step++) {
      const y = padT + (plotH * step) / 4;
      svg.appendChild(svgEl("line", { x1: padL, y1: y, x2: w - padR, y2: y, class: "chart-axis" }));
      const labelVal = Math.round(maxVal * (1 - step / 4));
      const txt = svgEl("text", { x: 4, y: y + 4, class: "chart-lbl tabular" });
      txt.textContent = String(labelVal);
      svg.appendChild(txt);
    }

    const colW = plotW / series.length;
    const barW = Math.max(4, Math.min(24, colW * 0.65));

    series.forEach((item, idx) => {
      const x = padL + idx * colW + (colW - barW) / 2;
      const win = Number(item.windows || 0);
      const and = Number(item.android || 0);
      const pwa = Number(item.pwa || 0);

      let curBottom = padT + plotH;
      const segments = [
        { val: win, cls: "bar-win" },
        { val: and, cls: "bar-and" },
        { val: pwa, cls: "bar-pwa" },
      ];

      segments.forEach((seg) => {
        if (seg.val <= 0) return;
        const bh = Math.max(2, (seg.val / maxVal) * plotH);
        curBottom -= bh;
        svg.appendChild(
          svgEl("rect", {
            x,
            y: curBottom,
            width: barW,
            height: bh,
            rx: 2,
            class: seg.cls,
          })
        );
      });

      const hit = svgEl("rect", {
        x: padL + idx * colW,
        y: padT,
        width: colW,
        height: plotH,
        class: "bar-hit",
      });
      hit.addEventListener("mouseenter", () => {
        if (hoverEl) {
          hoverEl.textContent = `${item.day}: всего ${item.total} (ПК: ${win}, Android: ${and}, PWA: ${pwa})`;
        }
      });
      svg.appendChild(hit);

      const stride = series.length > 35 ? 7 : series.length > 16 ? 3 : 1;
      if (idx % stride === 0 || idx === series.length - 1) {
        const lbl = svgEl("text", {
          x: padL + idx * colW + colW / 2,
          y: h - 6,
          "text-anchor": "middle",
          class: "chart-lbl tabular",
        });
        lbl.textContent = String(item.day || "").slice(5).replace("-", ".");
        svg.appendChild(lbl);
      }
    });

    wrap.appendChild(svg);
  }

  function renderBars(containerId, items, fillClass) {
    const box = document.getElementById(containerId);
    if (!box) return;
    box.textContent = "";

    if (!items || !items.length) {
      box.appendChild(el("div", "panel-sub", "Нет данных"));
      return;
    }

    const maxVal = Math.max(1, ...items.map((x) => Number(x.count || 0)));
    items.forEach((item) => {
      const row = el("div", "bar-row");
      const top = el("div", "bar-row-top");
      top.appendChild(el("span", "", item.label));
      top.appendChild(el("span", "tabular", formatInt(item.count)));
      row.appendChild(top);

      const pct = Math.max(2, Math.round((Number(item.count || 0) / maxVal) * 100));
      const barSvg = svgEl("svg", {
        class: "bar-svg",
        viewBox: "0 0 100 6",
        preserveAspectRatio: "none",
      });
      barSvg.appendChild(svgEl("rect", { x: 0, y: 0, width: 100, height: 6, rx: 3, class: "bar-track" }));
      barSvg.appendChild(
        svgEl("rect", {
          x: 0,
          y: 0,
          width: pct,
          height: 6,
          rx: 3,
          class: item.fillClass || fillClass || "bar-fill-accent",
        })
      );
      row.appendChild(barSvg);
      box.appendChild(row);
    });
  }

  function renderInfra(infra) {
    const box = document.getElementById("infra-list");
    if (!box) return;
    box.textContent = "";

    const fmtManifest = (m) => {
      if (!m) return "Не найден";
      const mb = m.sizeBytes > 0 ? ` · ${(m.sizeBytes / 1048576).toFixed(1)} МБ` : "";
      const sig = m.signedV2 ? " · Ed25519 V2" : "";
      return `v${m.version}${mb}${sig}`;
    };

    const rows = [
      ["Время сервера (ЕКБ)", infra?.ekbTime || "—"],
      ["Windows latest.json", fmtManifest(infra?.windowsLatest)],
      ["Android latest-android.json", fmtManifest(infra?.androidLatest)],
      ["Web Push подписчиков", formatInt(infra?.pushSubscribers || 0)],
      ["Размер SQLite метрики", formatBytes(infra?.dbSizeBytes || 0)],
      ["PHP / SQLite", `${infra?.phpVersion || "—"} / ${infra?.sqliteVersion || "—"}`],
    ];

    rows.forEach(([k, v]) => {
      const row = el("div", "infra-row");
      row.appendChild(el("span", "infra-k", k));
      row.appendChild(el("span", "infra-v tabular", v));
      box.appendChild(row);
    });
  }

  function renderOverview(data) {
    const k = data.kpi || {};
    const setText = (id, val) => {
      const node = document.getElementById(id);
      if (node) node.textContent = val;
    };

    setText("hdr-server-time", `Обновлено: ${data.infra?.ekbTime || "—"} (ЕКБ)`);
    setText("kpi-total", formatInt(k.totalDevices));
    setText("kpi-new-today", `Сегодня новых: ${formatInt(k.newToday)}`);
    setText("kpi-online", formatInt(k.online15m));
    setText("kpi-active-24h", `За 24 часа: ${formatInt(k.active24h)}`);
    setText("kpi-dau", formatInt(k.dau));
    setText("kpi-wau-mau", `WAU: ${formatInt(k.wau)} · MAU: ${formatInt(k.mau)}`);
    setText("kpi-retention", k.retention7d === null || k.retention7d === undefined ? "—" : `${k.retention7d}%`);
    setText("kpi-new-7d", `Новых за 7д: ${formatInt(k.new7d)}`);
    setText("kpi-pings", formatInt(k.totalPings));
    setText("kpi-period-sub", `Окно графика: ${data.days} дн.`);

    const p = data.platforms || {};
    const w = p.windows || {};
    const a = p.android || {};
    const pw = p.pwa || {};

    setText("plat-win-online", `Онлайн: ${formatInt(w.online15m)}`);
    setText("plat-win-total", formatInt(w.total));
    setText("plat-win-meta", `DAU: ${formatInt(w.dau)} · WAU: ${formatInt(w.wau)} · Пингов: ${formatInt(w.pings)}`);

    setText("plat-and-online", `Онлайн: ${formatInt(a.online15m)}`);
    setText("plat-and-total", formatInt(a.total));
    setText("plat-and-meta", `DAU: ${formatInt(a.dau)} · WAU: ${formatInt(a.wau)} · Пингов: ${formatInt(a.pings)}`);

    setText("plat-pwa-online", `Онлайн: ${formatInt(pw.online15m)}`);
    setText("plat-pwa-total", formatInt(pw.total));
    setText("plat-pwa-meta", `DAU: ${formatInt(pw.dau)} · WAU: ${formatInt(pw.wau)} · Пингов: ${formatInt(pw.pings)}`);

    renderDailyChart(data.dailySeries || []);

    const versionBars = (data.versions || []).map((v) => ({
      label: `${platformLabel(v.platform)} · v${v.app_version}`,
      count: v.cnt,
      fillClass:
        v.platform === "windows"
          ? "bar-fill-accent"
          : v.platform === "android"
          ? "bar-fill-green"
          : "bar-fill-purple",
    }));
    renderBars("versions-list", versionBars, "bar-fill-accent");

    const groupBars = (data.topGroups || []).map((g) => ({
      label: g.selected_group,
      count: g.cnt,
      fillClass: "bar-fill-accent",
    }));
    renderBars("groups-list", groupBars, "bar-fill-accent");

    const roles = data.roles || {};
    const themes = data.themes || {};
    const wf = data.windowsFeatures || {};
    const featItems = [
      { label: "Роль: Студент", count: roles.student || 0, fillClass: "bar-fill-accent" },
      { label: "Роль: Преподаватель", count: roles.teacher || 0, fillClass: "bar-fill-purple" },
      { label: "Тема: Тёмное стекло", count: themes.dark || 0, fillClass: "bar-fill-accent" },
      { label: "Тема: Светлое стекло", count: themes.light || 0, fillClass: "bar-fill-amber" },
      { label: `ПК: Виджет рабочего стола (из ${wf.total || 0})`, count: wf.widgetEnabled || 0, fillClass: "bar-fill-green" },
      { label: `ПК: Автозапуск (из ${wf.total || 0})`, count: wf.autostart || 0, fillClass: "bar-fill-green" },
      { label: `ПК: Тихая предзагрузка (из ${wf.total || 0})`, count: wf.silentUpdate || 0, fillClass: "bar-fill-green" },
    ];
    renderBars("features-list", featItems, "bar-fill-accent");

    renderInfra(data.infra || {});

    const evBody = document.getElementById("events-tbody");
    if (evBody) {
      evBody.textContent = "";
      const events = data.recentEvents || [];
      if (!events.length) {
        const tr = el("tr");
        const td = el("td", "panel-sub", "Событий пока нет");
        td.colSpan = 6;
        tr.appendChild(td);
        evBody.appendChild(tr);
      } else {
        events.forEach((ev) => {
          const tr = el("tr");
          tr.appendChild(el("td", "tabular", formatEkbDateTime(ev.ts)));
          tr.appendChild(el("td", "", ev.event));
          const tdPlat = el("td");
          tdPlat.appendChild(el("span", platformTagClass(ev.platform), platformLabel(ev.platform)));
          tr.appendChild(tdPlat);
          tr.appendChild(el("td", "tabular", `v${ev.app_version}`));
          tr.appendChild(el("td", "", ev.selected_group || "—"));
          tr.appendChild(el("td", "tabular", `${String(ev.install_id || "").slice(0, 8)}…`));
          evBody.appendChild(tr);
        });
      }
    }
  }

  function renderDevices(data) {
    const counts = data.platformCounts || {};
    const setText = (id, val) => {
      const node = document.getElementById(id);
      if (node) node.textContent = val;
    };
    setText("cnt-all", formatInt(counts.all));
    setText("cnt-windows", formatInt(counts.windows));
    setText("cnt-android", formatInt(counts.android));
    setText("cnt-pwa", formatInt(counts.pwa));

    state.page = Number(data.page || 1);
    state.pages = Number(data.pages || 1);

    const tbody = document.getElementById("devices-tbody");
    if (!tbody) return;
    tbody.textContent = "";

    const list = data.devices || [];
    if (!list.length) {
      const tr = el("tr");
      const td = el("td", "panel-sub", "Устройств по выбранному фильтру пока нет");
      td.colSpan = 9;
      tr.appendChild(td);
      tbody.appendChild(tr);
    } else {
      const serverTs = Number(data.serverTs || Math.floor(Date.now() / 1000));
      list.forEach((d) => {
        const tr = el("tr");

        const tdId = el("td");
        const uuidBtn = el("button", "uuid-btn", `${String(d.install_id).slice(0, 8)}…`);
        uuidBtn.type = "button";
        uuidBtn.title = d.install_id;
        uuidBtn.addEventListener("click", () => {
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(d.install_id).then(() => showToast("UUID скопирован"));
          } else {
            showToast(d.install_id);
          }
        });
        tdId.appendChild(uuidBtn);
        tr.appendChild(tdId);

        const tdPlat = el("td");
        tdPlat.appendChild(el("span", platformTagClass(d.platform), platformLabel(d.platform)));
        tdPlat.appendChild(el("div", "cell-sub", d.os_info || "—"));
        tr.appendChild(tdPlat);

        tr.appendChild(el("td", "tabular cell-main", `v${d.app_version}`));

        const tdGrp = el("td");
        const roleLabel = d.role === "teacher" ? "Преподаватель" : "Студент";
        tdGrp.appendChild(el("div", "cell-main", d.role === "teacher" ? "Преподаватель" : d.selected_group || "Не выбрана"));
        tdGrp.appendChild(el("div", "cell-sub", roleLabel));
        tr.appendChild(tdGrp);

        const tdFeat = el("td");
        const wrap = el("div", "badges-wrap");
        wrap.appendChild(el("span", "badge-pill tag-neutral", d.theme === "light" ? "Светлая" : "Тёмная"));
        if (d.platform === "windows") {
          if (Number(d.widget_enabled)) wrap.appendChild(el("span", "badge-pill tag-android", "Виджет"));
          if (Number(d.autostart)) wrap.appendChild(el("span", "badge-pill tag-windows", "Автозапуск"));
          if (Number(d.silent_update)) wrap.appendChild(el("span", "badge-pill tag-amber", "Тихое обн."));
        }
        tdFeat.appendChild(wrap);
        tr.appendChild(tdFeat);

        tr.appendChild(el("td", "tabular cell-main", formatInt(d.ping_count)));
        tr.appendChild(el("td", "tabular", formatEkbDateTime(d.first_seen)));

        const tdLast = el("td");
        const age = serverTs - Number(d.last_seen || 0);
        const dotCls = age <= 900 ? "online-dot on" : age <= 86400 ? "online-dot recent" : "online-dot idle";
        const topLine = el("div", "tabular");
        topLine.appendChild(el("span", dotCls));
        topLine.appendChild(document.createTextNode(formatRelative(d.last_seen, serverTs)));
        tdLast.appendChild(topLine);
        tdLast.appendChild(el("div", "cell-sub tabular", formatEkbDateTime(d.last_seen)));
        tr.appendChild(tdLast);

        const tdAct = el("td");
        const delBtn = el("button", "btn-icon-del", "Удалить");
        delBtn.type = "button";
        delBtn.addEventListener("click", () => openDeleteModal(d.install_id));
        tdAct.appendChild(delBtn);
        tr.appendChild(tdAct);

        tbody.appendChild(tr);
      });
    }

    const fromIdx = list.length ? (state.page - 1) * state.limit + 1 : 0;
    const toIdx = list.length ? fromIdx + list.length - 1 : 0;
    setText("pager-info", `Показано ${fromIdx}–${toIdx} из ${formatInt(data.total)} (стр. ${state.page}/${state.pages})`);

    const prevBtn = document.getElementById("btn-prev-page");
    const nextBtn = document.getElementById("btn-next-page");
    if (prevBtn) prevBtn.disabled = state.page <= 1;
    if (nextBtn) nextBtn.disabled = state.page >= state.pages;
  }

  function updateExportHref() {
    const link = document.getElementById("btn-export-csv");
    if (!link) return;
    const params = new URLSearchParams({
      action: "export_csv",
      platform: state.platform,
      q: state.q,
      status: state.status,
      sort: state.sort,
    });
    link.setAttribute("href", `/secure/metrics/api.php?${params.toString()}`);
  }

  async function loadOverview() {
    const data = await apiFetch(`/secure/metrics/api.php?action=overview&days=${state.days}`);
    renderOverview(data);
  }

  async function loadDevices() {
    updateExportHref();
    const params = new URLSearchParams({
      action: "devices",
      platform: state.platform,
      q: state.q,
      status: state.status,
      sort: state.sort,
      page: String(state.page),
      limit: String(state.limit),
    });
    const data = await apiFetch(`/secure/metrics/api.php?${params.toString()}`);
    renderDevices(data);
  }

  async function refreshAll() {
    try {
      showAlert("");
      await Promise.all([loadOverview(), loadDevices()]);
    } catch (err) {
      showAlert(err.message || "Не удалось загрузить метрику");
    }
  }

  function setPlatformFilter(nextPlatform) {
    state.platform = nextPlatform;
    state.page = 1;
    document.querySelectorAll("[data-devplat]").forEach((btn) => {
      btn.classList.toggle("active", btn.getAttribute("data-devplat") === nextPlatform);
    });
    loadDevices().catch((e) => showAlert(e.message));
  }

  function openDeleteModal(installId) {
    state.pendingDeleteId = installId;
    const idEl = document.getElementById("modal-install-id");
    if (idEl) idEl.textContent = installId;
    document.getElementById("delete-modal")?.classList.remove("hidden");
  }

  function closeDeleteModal() {
    state.pendingDeleteId = "";
    document.getElementById("delete-modal")?.classList.add("hidden");
  }

  async function confirmDelete() {
    if (!state.pendingDeleteId) return;
    const id = state.pendingDeleteId;
    closeDeleteModal();
    try {
      await apiFetch("/secure/metrics/api.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": csrfToken,
        },
        body: JSON.stringify({ action: "delete_device", installId: id }),
      });
      showToast("Устройство удалено");
      await refreshAll();
    } catch (e) {
      showAlert(e.message || "Ошибка удаления");
    }
  }

  function resetAutoRefresh() {
    if (autoTimer) clearInterval(autoTimer);
    if (state.autoRefresh) {
      autoTimer = setInterval(refreshAll, 15000);
    }
  }

  // Bind UI events
  document.querySelectorAll("[data-days]").forEach((btn) => {
    btn.addEventListener("click", () => {
      state.days = Number(btn.getAttribute("data-days")) || 30;
      document.querySelectorAll("[data-days]").forEach((b) => b.classList.toggle("active", b === btn));
      loadOverview().catch((e) => showAlert(e.message));
    });
  });

  document.querySelectorAll("[data-pick-platform]").forEach((card) => {
    card.addEventListener("click", () => {
      const p = card.getAttribute("data-pick-platform") || "all";
      setPlatformFilter(p);
      document.getElementById("devices-section")?.scrollIntoView({ behavior: "smooth", block: "start" });
    });
  });

  document.querySelectorAll("[data-devplat]").forEach((btn) => {
    btn.addEventListener("click", () => setPlatformFilter(btn.getAttribute("data-devplat") || "all"));
  });

  document.getElementById("dev-search")?.addEventListener("input", (e) => {
    state.q = e.target.value.trim();
    state.page = 1;
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(() => loadDevices().catch((err) => showAlert(err.message)), 220);
  });

  document.getElementById("dev-status")?.addEventListener("change", (e) => {
    state.status = e.target.value;
    state.page = 1;
    loadDevices().catch((err) => showAlert(err.message));
  });

  document.getElementById("dev-sort")?.addEventListener("change", (e) => {
    state.sort = e.target.value;
    state.page = 1;
    loadDevices().catch((err) => showAlert(err.message));
  });

  document.getElementById("btn-prev-page")?.addEventListener("click", () => {
    if (state.page > 1) {
      state.page -= 1;
      loadDevices().catch((err) => showAlert(err.message));
    }
  });

  document.getElementById("btn-next-page")?.addEventListener("click", () => {
    if (state.page < state.pages) {
      state.page += 1;
      loadDevices().catch((err) => showAlert(err.message));
    }
  });

  document.getElementById("btn-refresh-all")?.addEventListener("click", () => refreshAll());

  document.getElementById("btn-auto-refresh")?.addEventListener("click", (e) => {
    state.autoRefresh = !state.autoRefresh;
    e.currentTarget.setAttribute("data-on", state.autoRefresh ? "1" : "0");
    e.currentTarget.textContent = state.autoRefresh ? "Авто: 15с" : "Авто: выкл";
    resetAutoRefresh();
  });

  document.getElementById("modal-cancel")?.addEventListener("click", closeDeleteModal);
  document.getElementById("modal-confirm")?.addEventListener("click", confirmDelete);

  refreshAll();
  resetAutoRefresh();
})();
