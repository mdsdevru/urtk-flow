use crate::models::{ServiceStatus, ServiceStatusTargets};
use std::time::Duration;

pub const STATUS_ENDPOINTS: &[&str] = &[
    "https://mdsdev.ru/status.json",
    "https://flow.mdsdev.ru/app/status.php",
];

const MAX_STATUS_BYTES: usize = 16 * 1024;

pub fn sanitize_scene(raw: &str) -> String {
    match raw.trim().to_ascii_lowercase().as_str() {
        "repair" | "overload" | "update" | "emergency" | "migration" => {
            raw.trim().to_ascii_lowercase()
        }
        _ => "repair".to_string(),
    }
}

pub fn parse_service_status_json(raw: &str) -> Option<ServiceStatus> {
    if raw.len() > MAX_STATUS_BYTES {
        return None;
    }
    let mut parsed: ServiceStatus = serde_json::from_str(raw).ok()?;
    parsed.scene = sanitize_scene(&parsed.scene);
    parsed.title = parsed.title.trim().chars().take(90).collect();
    if parsed.title.is_empty() {
        parsed.title = "Технические работы".to_string();
    }
    parsed.message = parsed.message.trim().chars().take(320).collect();
    parsed.eta = parsed.eta.trim().chars().take(60).collect();
    parsed.is_outage = false;
    Some(parsed)
}

pub fn synthetic_outage_status() -> ServiceStatus {
    ServiceStatus {
        maintenance: true,
        scene: "emergency".to_string(),
        title: "Сервер временно недоступен".to_string(),
        message: "Спарк уже разбирается с поломкой — скоро вернёмся в строй.".to_string(),
        eta: String::new(),
        allow_cache: true,
        targets: ServiceStatusTargets::default(),
        updated_at: 0,
        is_outage: true,
    }
}

/// Fetches remote maintenance state over strict HTTPS without redirects.
/// - If endpoints return valid JSON -> returns parsed state.
/// - If all reachable endpoints return HTTP 5xx -> returns synthetic outage state.
/// - If device is simply offline (DNS/connect timeout) -> returns maintenance=false so cache works silently.
pub async fn fetch_service_status() -> ServiceStatus {
    let Ok(client) = reqwest::Client::builder()
        .https_only(true)
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(Duration::from_secs(4))
        .timeout(Duration::from_secs(6))
        .user_agent(format!("URTK-Flow/{} (status)", env!("CARGO_PKG_VERSION")))
        .build()
    else {
        return ServiceStatus::default();
    };

    let mut saw_server_error = false;
    for url in STATUS_ENDPOINTS {
        match client.get(*url).send().await {
            Ok(resp) => {
                let code = resp.status();
                if code.is_success() {
                    if let Ok(text) = resp.text().await {
                        if let Some(st) = parse_service_status_json(&text) {
                            return st;
                        }
                    }
                } else if code.is_server_error() {
                    saw_server_error = true;
                }
            }
            Err(_) => continue,
        }
    }

    if saw_server_error {
        synthetic_outage_status()
    } else {
        ServiceStatus::default()
    }
}
