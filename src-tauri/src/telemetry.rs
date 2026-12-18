use crate::models::AppSettings;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{SystemTime, UNIX_EPOCH};

pub const TELEMETRY_ENDPOINT: &str = "https://flow.mdsdev.ru/app/telemetry.php";
static LAST_PING_UNIX: AtomicU64 = AtomicU64::new(0);

pub fn os_info_label() -> String {
    let os = match std::env::consts::OS {
        "windows" => "Windows",
        "android" => "Android",
        "macos" => "macOS",
        "linux" => "Linux",
        other => other,
    };
    let arch = match std::env::consts::ARCH {
        "x86_64" => "x64",
        "aarch64" => "ARM64",
        "arm" => "ARMv7",
        other => other,
    };
    format!("{os} {arch}")
}

fn current_platform_slug() -> &'static str {
    if cfg!(target_os = "android") {
        "android"
    } else {
        "windows"
    }
}

fn unix_now_secs() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

/// Sends an anonymous, opt-out usage/device ping to the URTK Flow metrics endpoint.
/// Never blocks UI and ignores offline/network failures silently.
pub async fn send_ping(install_id: String, settings: AppSettings, event: &'static str) {
    if !settings.telemetry_enabled || install_id.trim().is_empty() {
        return;
    }

    let now = unix_now_secs();
    if event != "app_start" {
        let prev = LAST_PING_UNIX.load(Ordering::Relaxed);
        if prev > 0 && now.saturating_sub(prev) < 300 {
            return;
        }
    }
    LAST_PING_UNIX.store(now, Ordering::Relaxed);

    let selected_group = if settings.role == "teacher" {
        String::new()
    } else {
        settings.selected_group.trim().chars().take(24).collect()
    };

    let payload = serde_json::json!({
        "installId": install_id.trim(),
        "platform": current_platform_slug(),
        "appVersion": env!("CARGO_PKG_VERSION"),
        "osInfo": os_info_label(),
        "role": if settings.role == "teacher" { "teacher" } else { "student" },
        "selectedGroup": selected_group,
        "theme": if settings.theme == "light" { "light" } else { "dark" },
        "widgetEnabled": settings.widget.enabled,
        "autostart": settings.autostart,
        "silentUpdate": settings.silent_auto_update,
        "event": event,
    });

    let Ok(client) = reqwest::Client::builder()
        .https_only(true)
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(std::time::Duration::from_secs(4))
        .timeout(std::time::Duration::from_secs(6))
        .user_agent(format!(
            "URTK-Flow/{} ({})",
            env!("CARGO_PKG_VERSION"),
            current_platform_slug()
        ))
        .build()
    else {
        return;
    };

    let _ = client
        .post(TELEMETRY_ENDPOINT)
        .json(&payload)
        .send()
        .await;
}
