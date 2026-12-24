import { useEffect, useMemo, useRef, useState, type MouseEvent } from "react";
import { invoke } from "@tauri-apps/api/core";
import { listen } from "@tauri-apps/api/event";
import { getCurrentWindow } from "@tauri-apps/api/window";
import {
  AlertCircle,
  Calendar,
  Check,
  Clock,
  MessageSquareText,
  Pin,
  RefreshCw,
} from "lucide-react";
import { AppSettings, ServiceStatus, SyncPayload } from "../types";
import { sparkArtForScene } from "./MaintenanceOverlay";
import {
  computeBellStatus,
  formatDateRu,
  getEkbNow,
  pickUpcomingDayIdx,
  shortWeekday,
} from "../utils/schedule";

interface WidgetViewProps {
  previewData?: SyncPayload | null;
  previewSettings?: AppSettings;
  isPreview?: boolean;
}

export function WidgetView({
  previewData,
  previewSettings,
  isPreview = false,
}: WidgetViewProps) {
  const [liveData, setLiveData] = useState<SyncPayload | null>(null);
  const [maintStatus, setMaintStatus] = useState<ServiceStatus | null>(null);
  const [now, setNow] = useState(() => getEkbNow());
  const [weekDayIdx, setWeekDayIdx] = useState(0);
  const [refreshing, setRefreshing] = useState(false);
  const [refreshNotice, setRefreshNotice] = useState<{
    kind: "loading" | "updated" | "same" | "error";
    text: string;
  } | null>(null);
  const noticeTimerRef = useRef<number | null>(null);

  const showNotice = (
    kind: "loading" | "updated" | "same" | "error",
    text: string,
    autoHideMs = 4500
  ) => {
    if (noticeTimerRef.current !== null) {
      window.clearTimeout(noticeTimerRef.current);
      noticeTimerRef.current = null;
    }
    setRefreshNotice({ kind, text });
    if (autoHideMs > 0) {
      noticeTimerRef.current = window.setTimeout(() => {
        setRefreshNotice(null);
        noticeTimerRef.current = null;
      }, autoHideMs);
    }
  };

  const load = async () => {
    try {
      const payload = await invoke<SyncPayload>("get_cached_data");
      setLiveData(payload);
    } catch {
      // ignore empty cache
    }
  };

  const handleManualRefresh = async () => {
    if (refreshing || isPreview) return;
    const prevScheduleSig = JSON.stringify(liveData?.schedule ?? []);
    const prevConsultSig = JSON.stringify(liveData?.consultations ?? []);

    setRefreshing(true);
    showNotice("loading", "Обновление расписания...", 0);

    try {
      const payload = await invoke<SyncPayload>("sync_all", { groupOverride: null });
      setLiveData(payload);
      setNow(getEkbNow());

      const nextScheduleSig = JSON.stringify(payload.schedule ?? []);
      const nextConsultSig = JSON.stringify(payload.consultations ?? []);
      const timeSuffix = payload.lastSyncedAt ? ` · ${payload.lastSyncedAt}` : "";

      if (prevScheduleSig !== nextScheduleSig) {
        showNotice("updated", `Расписание обновлено${timeSuffix}`);
      } else if (prevConsultSig !== nextConsultSig) {
        showNotice("updated", `Консультации обновлены${timeSuffix}`);
      } else {
        showNotice("same", `Расписание актуально${timeSuffix}`);
      }
    } catch {
      showNotice("error", "Не удалось обновить расписание", 5500);
    } finally {
      setRefreshing(false);
    }
  };

  useEffect(() => {
    const t = setInterval(() => setNow(getEkbNow()), 20_000);
    if (isPreview) return () => clearInterval(t);

    let cancelled = false;
    load();
    const checkMaint = async () => {
      try {
        const st = await invoke<ServiceStatus>("get_service_status");
        if (!cancelled) setMaintStatus(st);
      } catch {
        // ignore offline
      }
    };
    checkMaint();
    let unlisten: (() => void) | undefined;
    listen<SyncPayload>("urtk-state-updated", (event) => {
      if (!cancelled) setLiveData(event.payload);
    }).then((fn) => {
      if (cancelled) {
        fn();
      } else {
        unlisten = fn;
      }
    });

    const r = setInterval(load, 60_000);
    const m = setInterval(checkMaint, 45_000);
    return () => {
      cancelled = true;
      clearInterval(t);
      clearInterval(r);
      clearInterval(m);
      if (noticeTimerRef.current !== null) {
        window.clearTimeout(noticeTimerRef.current);
      }
      if (unlisten) unlisten();
    };
  }, [isPreview]);

  const data = isPreview ? (previewData ?? null) : liveData;
  const effectiveSettings = isPreview
    ? (previewSettings ?? data?.settings)
    : data?.settings;

  const isLight = effectiveSettings?.theme === "light";
  const cfg = effectiveSettings?.widget;
  const opacity = Math.min(0.92, Math.max(0.55, cfg?.opacity ?? 0.72));
  const showNowNext = cfg?.showNowNext ?? true;
  const showBellTimer = cfg?.showBellTimer ?? true;
  const showTomorrow = cfg?.showTomorrowSchedule ?? true;
  const showWeek = cfg?.showWeekSchedule ?? false;
  const showConsultations = cfg?.showConsultations ?? true;

  const myConsultations = useMemo(() => {
    return (data?.consultations ?? []).filter(
      (c) => (c.isMyTeacher || c.isPinned) && c.slots.length > 0
    );
  }, [data]);

  const isTeacherMode = effectiveSettings?.role === "teacher";
  const activeTargetName = isTeacherMode
    ? effectiveSettings?.selectedTeacher ?? ""
    : effectiveSettings?.selectedGroup ?? "";

  const bellStatus = useMemo(() => {
    return computeBellStatus(
      now,
      data?.schedule ?? [],
      data?.bellsMonday ?? [],
      data?.bellsRegular ?? [],
      activeTargetName
    );
  }, [now, data?.schedule, data?.bellsMonday, data?.bellsRegular, activeTargetName]);

  const scheduleDays = data?.schedule ?? [];
  const nextDay = useMemo(() => {
    if (scheduleDays.length === 0) return undefined;
    return scheduleDays[pickUpcomingDayIdx(scheduleDays, now)] ?? scheduleDays[0];
  }, [scheduleDays, now]);

  const isNextDayToday = nextDay?.date === formatDateRu(now);
  const selectedWeekDay = scheduleDays[Math.min(weekDayIdx, Math.max(0, scheduleDays.length - 1))];
  const noBlocksEnabled =
    !showNowNext && !showBellTimer && !showTomorrow && !showWeek && !showConsultations;

  const handleDrag = (e: MouseEvent<HTMLDivElement>) => {
    if (isPreview || e.button !== 0) return;
    const target = e.target as HTMLElement;
    if (target.closest("button, a")) return;
    getCurrentWindow().startDragging();
  };

  const bgGradient = isLight
    ? `linear-gradient(155deg, rgba(255, 255, 255, ${opacity}) 0%, rgba(240, 244, 252, ${Math.max(0.45, opacity - 0.1)}) 100%)`
    : `linear-gradient(155deg, rgba(28, 32, 42, ${opacity}) 0%, rgba(16, 18, 25, ${Math.min(0.94, opacity + 0.08)}) 100%)`;

  return (
    <div
      onMouseDown={handleDrag}
      className={`${isLight ? "theme-light" : "theme-dark"} w-full h-full p-4 rounded-[24px] flex flex-col gap-3 overflow-hidden group`}
      style={{
        background: bgGradient,
        backgroundClip: "padding-box",
        color: "var(--text-primary)",
        backdropFilter: "blur(34px) saturate(190%)",
        WebkitBackdropFilter: "blur(34px) saturate(190%)",
        border: isLight
          ? "1px solid rgba(255,255,255,0.75)"
          : "1px solid rgba(255,255,255,0.22)",
        boxShadow: isPreview
          ? isLight
            ? "inset 0 1px 0 rgba(255,255,255,0.95), inset 0 -1px 0 rgba(15,23,42,0.06), 0 16px 36px rgba(15,23,42,0.14)"
            : "inset 0 1px 0 rgba(255,255,255,0.36), inset 0 -1px 0 rgba(255,255,255,0.06), 0 18px 40px rgba(0,0,0,0.42)"
          : isLight
          ? "inset 0 1px 0 rgba(255,255,255,0.95), inset 0 -1px 0 rgba(15,23,42,0.08)"
          : "inset 0 1px 0 rgba(255,255,255,0.38), inset 0 -1px 0 rgba(255,255,255,0.08)",
      }}
    >
      {/* Minimal Apple Widget Header */}
      <div className="flex items-center justify-between shrink-0 cursor-move">
        <div className="flex items-center gap-2 min-w-0">
          <button
            type="button"
            disabled={isPreview}
            onClick={() => {
              if (!isPreview) invoke("open_main_window").catch(() => {});
            }}
            title={isPreview ? undefined : "Открыть главное окно URTK Flow"}
            className={`text-[13px] font-semibold tracking-[-0.01em] truncate transition ${
              isPreview ? "" : "hover:opacity-75 cursor-pointer"
            }`}
          >
            {activeTargetName || "URTK Flow"}
          </button>
          <span
            className="text-[11.5px] capitalize shrink-0"
            style={{ color: "var(--text-secondary)" }}
          >
            {now.toLocaleDateString("ru-RU", { weekday: "short", day: "numeric", month: "short" })}
          </span>
        </div>

        <div className="flex items-center gap-1.5 shrink-0">
          <span
            className="text-[12px] font-medium tabular"
            style={{ color: "var(--text-secondary)" }}
          >
            {now.toLocaleTimeString("ru-RU", { hour: "2-digit", minute: "2-digit" })}
          </span>
          {!isPreview && (
            <button
              onClick={handleManualRefresh}
              disabled={refreshing}
              title={refreshing ? "Обновление..." : "Обновить расписание"}
              className="w-6 h-6 rounded-full flex items-center justify-center lg-hover opacity-75 hover:opacity-100 transition cursor-pointer disabled:cursor-wait"
              style={{ color: "var(--text-secondary)" }}
            >
              <RefreshCw className={`w-3 h-3 ${refreshing ? "animate-spin" : ""}`} />
            </button>
          )}
        </div>
      </div>

      {maintStatus?.maintenance && maintStatus.targets?.flowApps !== false && !isPreview && (
        <div
          className="rounded-xl px-2.5 py-2 flex items-center gap-2 shrink-0"
          style={{
            background: "rgba(255, 159, 10, 0.14)",
            border: "1px solid rgba(255, 159, 10, 0.36)",
          }}
        >
          <img
            src={sparkArtForScene(maintStatus.scene)}
            alt="Спарк"
            className="w-8 h-8 rounded-lg object-cover shrink-0"
            style={{ background: "#07080b" }}
          />
          <div className="min-w-0 flex-1">
            <div className="text-[11px] font-semibold truncate" style={{ color: "#f3f5f8" }}>
              {maintStatus.title || "Технические работы"}
            </div>
            <div className="text-[10px] truncate" style={{ color: "#ffbe55" }}>
              {maintStatus.eta ? `ETA: ${maintStatus.eta}` : "Показан кэш"}
            </div>
          </div>
          <button
            type="button"
            onClick={() =>
              invoke("open_external_url", { url: "https://akademiks.urtt.ru" }).catch(() => {})
            }
            className="px-2 py-1 rounded-full text-[10px] font-semibold cursor-pointer shrink-0"
            style={{ background: "#0a84ff", color: "#ffffff" }}
          >
            Академикс
          </button>
        </div>
      )}

      {refreshNotice && !isPreview && (
        <div
          className="rounded-xl px-2.5 py-1.5 text-[11px] font-medium flex items-center gap-1.5 shrink-0"
          style={
            refreshNotice.kind === "updated"
              ? {
                  background: "rgba(48, 209, 88, 0.16)",
                  border: "1px solid rgba(48, 209, 88, 0.35)",
                  color: "var(--green)",
                }
              : refreshNotice.kind === "same"
              ? {
                  background: "var(--accent-soft)",
                  border: "1px solid rgba(10, 132, 255, 0.3)",
                  color: "var(--accent-text)",
                }
              : refreshNotice.kind === "error"
              ? {
                  background: "rgba(255, 69, 58, 0.16)",
                  border: "1px solid rgba(255, 69, 58, 0.35)",
                  color: "var(--red)",
                }
              : {
                  background: "var(--row-bg)",
                  border: "1px solid var(--border-subtle)",
                  color: "var(--text-secondary)",
                }
          }
        >
          {refreshNotice.kind === "loading" ? (
            <RefreshCw className="w-3 h-3 shrink-0 animate-spin" />
          ) : refreshNotice.kind === "error" ? (
            <AlertCircle className="w-3 h-3 shrink-0" />
          ) : (
            <Check className="w-3 h-3 shrink-0" />
          )}
          <span className="truncate">{refreshNotice.text}</span>
        </div>
      )}

      {/* Content Modules */}
      <div className="flex-1 overflow-y-auto space-y-2.5 pr-0.5">
        {noBlocksEnabled && (
          <div
            className="rounded-2xl p-4 text-center text-xs"
            style={{ background: "var(--row-bg)", color: "var(--text-secondary)" }}
          >
            Включите нужные блоки в конструкторе виджета
          </div>
        )}

        {showNowNext && bellStatus.active && (bellStatus.currentSubject || bellStatus.nextSubject) && (
          <div
            className="rounded-2xl px-3 py-2.5 space-y-1.5"
            style={{
              background: "var(--row-bg)",
              border: "1px solid var(--border-subtle)",
            }}
          >
            <div className="flex items-center justify-between gap-2 text-[11.5px]">
              <span className="font-semibold" style={{ color: "var(--accent-text)" }}>
                {bellStatus.currentSubject ? "Сейчас" : "Далее"}
              </span>
              <span className="tabular font-medium" style={{ color: "var(--text-secondary)" }}>
                {bellStatus.text}
              </span>
            </div>
            <div className="flex items-center justify-between gap-2">
              <span className="text-[12px] font-medium truncate">
                {bellStatus.currentSubject || bellStatus.nextSubject}
              </span>
              {(bellStatus.currentRoom || bellStatus.nextRoom) && (
                <span className="text-[11.5px] font-semibold tabular shrink-0" style={{ color: "var(--text-secondary)" }}>
                  ауд. {bellStatus.currentRoom || bellStatus.nextRoom}
                </span>
              )}
            </div>
            {bellStatus.progressPercent !== null && (
              <div
                className="h-1 rounded-full overflow-hidden"
                style={{ background: "var(--border-subtle)" }}
              >
                <div
                  className="h-full rounded-full transition-all"
                  style={{
                    width: `${bellStatus.progressPercent}%`,
                    background: "var(--green)",
                  }}
                />
              </div>
            )}
            {bellStatus.subText && (
              <div className="text-[11.5px] truncate" style={{ color: "var(--text-secondary)" }}>
                {bellStatus.subText}
              </div>
            )}
          </div>
        )}

        {showBellTimer && (
          <div
            className="rounded-2xl px-3 py-2 flex items-center justify-between gap-2"
            style={{
              background: "var(--row-bg)",
              border: "1px solid var(--border-subtle)",
            }}
          >
            <div className="flex items-center gap-2">
              <Clock className="w-3.5 h-3.5" style={{ color: "var(--accent)" }} />
              <span className="text-[11.5px] font-medium" style={{ color: "var(--text-secondary)" }}>
                Звонок
              </span>
            </div>
            <span
              className="text-[11.5px] font-semibold tabular"
              style={{ color: bellStatus.active ? "var(--green)" : "var(--text-secondary)" }}
            >
              {bellStatus.text}
            </span>
          </div>
        )}

        {showTomorrow && (
          <div
            className="rounded-2xl p-3 space-y-2"
            style={{
              background: "var(--row-bg)",
              border: "1px solid var(--border-subtle)",
            }}
          >
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-1.5 text-[11.5px] font-semibold">
                <Calendar className="w-3.5 h-3.5" style={{ color: "var(--accent)" }} />
                <span>
                  {nextDay
                    ? `${nextDay.weekday}, ${nextDay.date.slice(0, 5)}`
                    : "Ближайший учебный день"}
                </span>
              </div>
              {nextDay && (
                <span className="text-[11.5px] tabular" style={{ color: "var(--text-tertiary)" }}>
                  {nextDay.lessons.length} пар
                </span>
              )}
            </div>

            {nextDay && nextDay.lessons.length > 0 ? (
              <div className="divide-y" style={{ borderColor: "var(--border-subtle)" }}>
                {nextDay.lessons.map((l, idx) => {
                  const isRunning =
                    isNextDayToday && bellStatus.activePairNumber === l.pairNumber;
                  return (
                    <div
                      key={idx}
                      className="flex items-center justify-between gap-2 py-1.5 px-1.5 first:pt-0.5 last:pb-0.5 rounded-lg"
                      style={{
                        borderColor: "var(--border-subtle)",
                        background: isRunning ? "rgba(48, 209, 88, 0.12)" : "transparent",
                      }}
                    >
                      <div className="flex items-center gap-2 min-w-0">
                        <span
                          className="w-5 h-5 rounded-md text-[11.5px] font-semibold tabular flex items-center justify-center shrink-0"
                          style={{
                            background: isRunning
                              ? "rgba(48, 209, 88, 0.22)"
                              : "var(--accent-soft)",
                            color: isRunning ? "var(--green)" : "var(--accent-text)",
                          }}
                        >
                          {l.pairNumber}
                        </span>
                        <div className="min-w-0">
                          <div className="text-[11.5px] font-medium truncate">{l.subject}</div>
                          <div
                            className="text-[11.5px] tabular truncate"
                            style={{ color: "var(--text-secondary)" }}
                          >
                            {l.timeStart}–{l.timeEnd}
                            {isTeacherMode
                              ? l.groupName
                                ? ` · ${l.groupName}`
                                : ""
                              : l.teacher
                              ? ` · ${l.teacher}`
                              : ""}
                          </div>
                        </div>
                      </div>
                      <span
                        className="text-[11.5px] font-medium tabular shrink-0 px-1.5 py-0.5 rounded-md"
                        style={{ color: "var(--text-secondary)" }}
                      >
                        {l.room || "—"}
                      </span>
                    </div>
                  );
                })}
              </div>
            ) : (
              <p className="text-[11.5px]" style={{ color: "var(--text-secondary)" }}>
                {isTeacherMode
                  ? "Выберите преподавателя в Настройках"
                  : "Выберите группу в Настройках"}
              </p>
            )}
          </div>
        )}

        {showWeek && (
          <div
            className="rounded-2xl p-3 space-y-2"
            style={{
              background: "var(--row-bg)",
              border: "1px solid var(--border-subtle)",
            }}
          >
            <div className="flex items-center justify-between gap-2">
              <span className="text-[11.5px] font-semibold shrink-0">Неделя</span>
              <div className="flex gap-1 overflow-x-auto">
                {scheduleDays.map((d, i) => (
                  <button
                    key={d.date + i}
                    onClick={() => setWeekDayIdx(i)}
                    className={`px-2 py-0.5 rounded-full text-[11px] font-medium tabular shrink-0 transition cursor-pointer ${
                      weekDayIdx === i ? "lg-accent-pill" : ""
                    }`}
                    style={
                      weekDayIdx === i
                        ? undefined
                        : { background: "var(--pill-bg)", color: "var(--text-secondary)" }
                    }
                  >
                    {shortWeekday(d.weekday)} {d.date.slice(0, 5)}
                  </button>
                ))}
              </div>
            </div>

            {selectedWeekDay && selectedWeekDay.lessons.length > 0 ? (
              <div className="divide-y" style={{ borderColor: "var(--border-subtle)" }}>
                {selectedWeekDay.lessons.map((l, idx) => (
                  <div
                    key={idx}
                    className="flex items-center justify-between gap-2 text-[11.5px] py-1.5 px-1 first:pt-0.5 last:pb-0.5"
                    style={{ borderColor: "var(--border-subtle)" }}
                  >
                    <span className="truncate">
                      <span className="tabular opacity-60 mr-1.5">{l.pairNumber}.</span>
                      {l.subject}
                    </span>
                    <span
                      className="text-[11.5px] tabular shrink-0"
                      style={{ color: "var(--text-secondary)" }}
                    >
                      {l.room || "—"}
                    </span>
                  </div>
                ))}
              </div>
            ) : (
              <p className="text-[11.5px]" style={{ color: "var(--text-secondary)" }}>
                Нет пар на выбранный день
              </p>
            )}
          </div>
        )}

        {showConsultations && (
          <div
            className="rounded-2xl p-3 space-y-2"
            style={{
              background: "var(--row-bg)",
              border: "1px solid var(--border-subtle)",
            }}
          >
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-1.5 text-[11.5px] font-semibold">
                <MessageSquareText className="w-3.5 h-3.5" style={{ color: "var(--green)" }} />
                <span>Консультации</span>
              </div>
              <span className="text-[11.5px] tabular" style={{ color: "var(--text-tertiary)" }}>
                {myConsultations.length}
              </span>
            </div>

            {myConsultations.length > 0 ? (
              <div className="divide-y" style={{ borderColor: "var(--border-subtle)" }}>
                {myConsultations.slice(0, 5).map((c) => (
                  <div
                    key={c.teacherName}
                    className="py-1.5 first:pt-0.5 last:pb-0.5 space-y-1"
                    style={{ borderColor: "var(--border-subtle)" }}
                  >
                    <div className="flex items-center gap-1.5 text-[11.5px] font-medium truncate">
                      {c.isPinned && (
                        <Pin className="w-2.5 h-2.5 shrink-0" style={{ color: "var(--amber)" }} />
                      )}
                      <span className="truncate">{c.teacherName}</span>
                    </div>
                    {c.slots.map((s, i) => {
                      const isOnline = /^https?:\/\//i.test(s.location);
                      return (
                        <div
                          key={i}
                          className="flex items-center justify-between gap-2 text-[11.5px] tabular"
                          style={{ color: "var(--text-secondary)" }}
                        >
                          <span>
                            {shortWeekday(s.weekday)} {s.date.slice(0, 5)} · {s.time}
                          </span>
                          {isOnline && !isPreview ? (
                            <button
                              type="button"
                              onClick={() => invoke("open_external_url", { url: s.location }).catch(() => {})}
                              className="font-semibold hover:underline cursor-pointer shrink-0"
                              style={{ color: "var(--accent-text)" }}
                            >
                              Онлайн ↗
                            </button>
                          ) : (
                            <span className="font-semibold shrink-0" style={{ color: "var(--accent-text)" }}>
                              {isOnline ? "Онлайн" : s.location}
                            </span>
                          )}
                        </div>
                      );
                    })}
                  </div>
                ))}
              </div>
            ) : (
              <p className="text-[11.5px]" style={{ color: "var(--text-secondary)" }}>
                Закрепите преподавателей или выберите группу
              </p>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
