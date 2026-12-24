import { ExternalLink, RefreshCw } from "lucide-react";
import sparkEmergency from "../assets/spark/spark-emergency.webp";
import sparkMigration from "../assets/spark/spark-migration.webp";
import sparkOverload from "../assets/spark/spark-overload.webp";
import sparkRepair from "../assets/spark/spark-repair.webp";
import sparkUpdate from "../assets/spark/spark-update.webp";
import type { ServiceStatus } from "../types";

export function sparkArtForScene(scene?: string): string {
  switch (scene) {
    case "overload":
      return sparkOverload;
    case "update":
      return sparkUpdate;
    case "emergency":
      return sparkEmergency;
    case "migration":
      return sparkMigration;
    default:
      return sparkRepair;
  }
}

interface MaintenanceOverlayProps {
  status: ServiceStatus;
  checking: boolean;
  isDesktop: boolean;
  onRetry: () => void;
  onOpenCache: () => void;
  onOpenAkademiks: () => void;
}

export function MaintenanceOverlay({
  status,
  checking,
  isDesktop,
  onRetry,
  onOpenCache,
  onOpenAkademiks,
}: MaintenanceOverlayProps) {
  const isEmergency = status.scene === "emergency";

  return (
    <div
      className={`fixed left-0 right-0 bottom-0 z-[90] flex items-center justify-center p-4 ${
        isDesktop ? "top-[42px]" : "top-0"
      }`}
      style={{
        background: "rgba(7, 8, 11, 0.96)",
        backdropFilter: "blur(20px)",
        WebkitBackdropFilter: "blur(20px)",
        paddingTop: isDesktop ? undefined : "max(20px, env(safe-area-inset-top))",
        paddingBottom: isDesktop ? undefined : "max(20px, env(safe-area-inset-bottom))",
      }}
      role="dialog"
      aria-modal="true"
    >
      <div
        className="w-full max-w-[460px] rounded-[26px] p-6 sm:p-7 text-center flex flex-col items-center gap-2.5"
        style={{
          background: "rgba(14, 16, 22, 0.94)",
          border: "1px solid rgba(255, 255, 255, 0.12)",
          boxShadow: "0 24px 64px rgba(0, 0, 0, 0.6)",
        }}
      >
        <span
          className="text-[10.5px] font-bold tracking-[0.08em] px-3 py-1 rounded-full"
          style={
            isEmergency
              ? {
                  color: "#ff8b84",
                  background: "rgba(255, 69, 58, 0.16)",
                  border: "1px solid rgba(255, 69, 58, 0.36)",
                }
              : {
                  color: "#ffbe55",
                  background: "rgba(255, 159, 10, 0.14)",
                  border: "1px solid rgba(255, 159, 10, 0.34)",
                }
          }
        >
          {isEmergency ? "АВАРИЙНЫЙ РЕЖИМ" : "ТЕХНИЧЕСКИЕ РАБОТЫ"}
        </span>

        <img
          src={sparkArtForScene(status.scene)}
          alt="Спарк"
          className="w-[188px] h-[188px] object-contain rounded-[18px] my-1 select-none"
          draggable={false}
        />

        <h2
          className="text-[22px] font-bold tracking-[-0.02em]"
          style={{ color: "#f3f5f8" }}
        >
          {status.title || "Технические работы"}
        </h2>

        <p
          className="text-[13.5px] leading-[1.55] max-w-[38ch]"
          style={{ color: "#98a0b0" }}
        >
          {status.message || "Спарк подкручивает гайки на сервере — скоро вернёмся в строй."}
        </p>

        {status.eta && (
          <span
            className="text-[12px] font-semibold px-3 py-1 rounded-full mt-0.5"
            style={{
              color: "#72b8ff",
              background: "rgba(10, 132, 255, 0.14)",
              border: "1px solid rgba(10, 132, 255, 0.28)",
            }}
          >
            Ориентировочно: {status.eta}
          </span>
        )}

        <div className="flex flex-wrap items-center justify-center gap-2 mt-3 w-full">
          <button
            type="button"
            onClick={onRetry}
            disabled={checking}
            className="px-4 py-2.5 rounded-full text-[13px] font-semibold flex items-center gap-1.5 cursor-pointer transition hover:brightness-110 disabled:opacity-65"
            style={{
              background: "#0a84ff",
              color: "#ffffff",
              border: "1px solid #0a84ff",
            }}
          >
            <RefreshCw className={`w-3.5 h-3.5 ${checking ? "animate-spin" : ""}`} />
            <span>{checking ? "Проверяем..." : "Проверить снова"}</span>
          </button>

          {status.allowCache && (
            <button
              type="button"
              onClick={onOpenCache}
              className="px-4 py-2.5 rounded-full text-[13px] font-semibold cursor-pointer transition hover:brightness-110"
              style={{
                background: "rgba(255, 255, 255, 0.06)",
                color: "#f3f5f8",
                border: "1px solid rgba(255, 255, 255, 0.14)",
              }}
            >
              Кэш расписания
            </button>
          )}

          <button
            type="button"
            onClick={onOpenAkademiks}
            className="px-4 py-2.5 rounded-full text-[13px] font-semibold flex items-center gap-1.5 cursor-pointer transition hover:brightness-110"
            style={{
              background: "rgba(255, 255, 255, 0.06)",
              color: "#f3f5f8",
              border: "1px solid rgba(255, 255, 255, 0.14)",
            }}
          >
            <span>Открыть Академикс</span>
            <ExternalLink className="w-3.5 h-3.5" />
          </button>
        </div>
      </div>
    </div>
  );
}

interface MaintenanceMiniBannerProps {
  status: ServiceStatus;
  onExpand: () => void;
  onOpenAkademiks: () => void;
}

export function MaintenanceMiniBanner({
  status,
  onExpand,
  onOpenAkademiks,
}: MaintenanceMiniBannerProps) {
  return (
    <div
      className="rounded-2xl px-3 py-2.5 flex items-center gap-2.5 mb-3"
      style={{
        background: "rgba(255, 159, 10, 0.12)",
        border: "1px solid rgba(255, 159, 10, 0.34)",
      }}
    >
      <img
        src={sparkArtForScene(status.scene)}
        alt="Спарк"
        className="w-9 h-9 rounded-xl object-cover shrink-0"
        style={{ background: "#07080b" }}
      />
      <div className="min-w-0 flex-1">
        <div className="text-[12.5px] font-semibold truncate" style={{ color: "#f3f5f8" }}>
          {status.title || "Технические работы"}
        </div>
        <div className="text-[11px]" style={{ color: "#b7c0d0" }}>
          Показан сохранённый кэш расписания
        </div>
      </div>
      <div className="flex items-center gap-1.5 shrink-0">
        <button
          type="button"
          onClick={onExpand}
          className="px-2.5 py-1 rounded-full text-[11px] font-semibold cursor-pointer"
          style={{
            background: "rgba(255, 255, 255, 0.08)",
            color: "#f3f5f8",
            border: "1px solid rgba(255, 255, 255, 0.16)",
          }}
        >
          Детали
        </button>
        <button
          type="button"
          onClick={onOpenAkademiks}
          className="px-2.5 py-1 rounded-full text-[11px] font-semibold cursor-pointer"
          style={{
            background: "#0a84ff",
            color: "#ffffff",
            border: "1px solid #0a84ff",
          }}
        >
          Академикс
        </button>
      </div>
    </div>
  );
}
