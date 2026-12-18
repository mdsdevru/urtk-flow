use crate::models::{AppSettings, SyncPayload};
use rusqlite::{params, Connection};
use std::path::PathBuf;

pub struct Database {
    path: PathBuf,
}

impl Database {
    pub fn new(app_dir: PathBuf) -> Result<Self, String> {
        std::fs::create_dir_all(&app_dir).map_err(|e| e.to_string())?;
        let path = app_dir.join("urtk_flow.db");
        let db = Self { path };
        db.init()?;
        Ok(db)
    }

    fn conn(&self) -> Result<Connection, String> {
        let conn = Connection::open(&self.path).map_err(|e| e.to_string())?;
        let _ = conn.busy_timeout(std::time::Duration::from_secs(5));
        Ok(conn)
    }

    fn init(&self) -> Result<(), String> {
        let conn = self.conn()?;
        conn.execute_batch(
            "PRAGMA journal_mode=WAL;
             PRAGMA synchronous=NORMAL;
             CREATE TABLE IF NOT EXISTS kv_store (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );",
        )
        .map_err(|e| e.to_string())?;
        Ok(())
    }

    pub fn load_settings(&self) -> AppSettings {
        if let Ok(conn) = self.conn() {
            if let Ok(json) = conn.query_row(
                "SELECT value FROM kv_store WHERE key = 'settings'",
                [],
                |row| row.get::<_, String>(0),
            ) {
                if let Ok(settings) = serde_json::from_str::<AppSettings>(&json) {
                    return settings;
                }
            }
        }
        AppSettings::default()
    }

    pub fn save_settings(&self, settings: &AppSettings) -> Result<(), String> {
        let conn = self.conn()?;
        let json = serde_json::to_string(settings).map_err(|e| e.to_string())?;
        let now = chrono::Local::now().to_rfc3339();
        conn.execute(
            "INSERT INTO kv_store (key, value, updated_at) VALUES ('settings', ?1, ?2)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
            params![json, now],
        )
        .map_err(|e| e.to_string())?;
        Ok(())
    }

    pub fn load_cached_payload(&self) -> Option<SyncPayload> {
        let conn = self.conn().ok()?;
        let json = conn
            .query_row(
                "SELECT value FROM kv_store WHERE key = 'last_sync'",
                [],
                |row| row.get::<_, String>(0),
            )
            .ok()?;
        serde_json::from_str::<SyncPayload>(&json).ok()
    }

    pub fn save_cached_payload(&self, payload: &SyncPayload) -> Result<(), String> {
        let conn = self.conn()?;
        let json = serde_json::to_string(payload).map_err(|e| e.to_string())?;
        let now = chrono::Local::now().to_rfc3339();
        conn.execute(
            "INSERT INTO kv_store (key, value, updated_at) VALUES ('last_sync', ?1, ?2)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
            params![json, now],
        )
        .map_err(|e| e.to_string())?;
        Ok(())
    }

    pub fn get_kv(&self, key: &str) -> Option<String> {
        let conn = self.conn().ok()?;
        conn.query_row(
            "SELECT value FROM kv_store WHERE key = ?1",
            params![key],
            |row| row.get::<_, String>(0),
        )
        .ok()
    }

    pub fn set_kv(&self, key: &str, value: &str) -> Result<(), String> {
        let conn = self.conn()?;
        let now = chrono::Local::now().to_rfc3339();
        conn.execute(
            "INSERT INTO kv_store (key, value, updated_at) VALUES (?1, ?2, ?3)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
            params![key, value, now],
        )
        .map_err(|e| e.to_string())?;
        Ok(())
    }

    pub fn get_or_create_install_id(&self) -> String {
        if let Some(existing) = self.get_kv("install_id") {
            let trimmed = existing.trim();
            if is_valid_uuid_v4(trimmed) {
                return trimmed.to_ascii_lowercase();
            }
        }
        let id = generate_uuid_v4();
        let _ = self.set_kv("install_id", &id);
        id
    }
}

fn is_valid_uuid_v4(s: &str) -> bool {
    let bytes = s.as_bytes();
    if bytes.len() != 36 {
        return false;
    }
    for (i, &b) in bytes.iter().enumerate() {
        if matches!(i, 8 | 13 | 18 | 23) {
            if b != b'-' {
                return false;
            }
        } else if !b.is_ascii_hexdigit() {
            return false;
        }
    }
    bytes[14] == b'4' && matches!(bytes[19] | 0x20, b'8' | b'9' | b'a' | b'b')
}

fn generate_uuid_v4() -> String {
    let mut b = [0u8; 16];
    let _ = getrandom::getrandom(&mut b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    format!(
        "{:02x}{:02x}{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}{:02x}{:02x}{:02x}{:02x}",
        b[0], b[1], b[2], b[3], b[4], b[5], b[6], b[7], b[8], b[9], b[10], b[11], b[12], b[13], b[14], b[15]
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn wal_and_stable_uuid_v4_install_id() {
        let mut nonce = [0u8; 6];
        getrandom::getrandom(&mut nonce).unwrap();
        let dir = std::env::temp_dir().join(format!("urtk-db-test-{}", hex::encode(nonce)));
        let db = Database::new(dir.clone()).unwrap();
        let id1 = db.get_or_create_install_id();
        let id2 = db.get_or_create_install_id();
        assert_eq!(id1, id2);
        assert!(is_valid_uuid_v4(&id1));
        let _ = std::fs::remove_dir_all(&dir);
    }
}
