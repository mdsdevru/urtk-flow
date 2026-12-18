#[cfg(target_os = "windows")]
const RUN_KEY_PATH: &str = r"Software\Microsoft\Windows\CurrentVersion\Run";
#[cfg(target_os = "windows")]
const APP_VALUE_NAME: &str = "URTK Flow";

pub fn launched_via_autostart() -> bool {
    std::env::args().any(|arg| arg == "--autostart")
}

#[cfg(any(test, target_os = "windows"))]
pub fn format_run_command(exe_path: &str) -> String {
    format!("\"{}\" --autostart", exe_path)
}

#[cfg(any(test, all(target_os = "windows", not(debug_assertions))))]
pub fn needs_path_update(existing_cmd: &str, current_exe: &str) -> bool {
    let existing = existing_cmd.trim();
    if existing.is_empty() {
        return false;
    }
    let expected = format_run_command(current_exe);
    !existing.eq_ignore_ascii_case(&expected)
}

#[cfg(target_os = "windows")]
pub fn ensure_current_exe_if_enabled() -> bool {
    use winreg::enums::HKEY_CURRENT_USER;
    use winreg::RegKey;

    let hkcu = RegKey::predef(HKEY_CURRENT_USER);
    let Ok(key) = hkcu.open_subkey(RUN_KEY_PATH) else {
        return false;
    };
    let val: Result<String, _> = key.get_value(APP_VALUE_NAME);
    let Ok(existing) = val else {
        return false;
    };
    if existing.trim().is_empty() {
        return false;
    }

    #[cfg(not(debug_assertions))]
    if let Ok(exe) = std::env::current_exe() {
        let exe_str = exe.to_string_lossy();
        if needs_path_update(&existing, &exe_str) {
            let _ = set_enabled(true);
        }
    }

    true
}

#[cfg(not(target_os = "windows"))]
#[allow(dead_code)]
pub fn ensure_current_exe_if_enabled() -> bool {
    false
}

#[cfg(target_os = "windows")]
pub fn is_enabled() -> bool {
    use winreg::enums::HKEY_CURRENT_USER;
    use winreg::RegKey;

    let hkcu = RegKey::predef(HKEY_CURRENT_USER);
    let Ok(key) = hkcu.open_subkey(RUN_KEY_PATH) else {
        return false;
    };
    let val: Result<String, _> = key.get_value(APP_VALUE_NAME);
    val.map(|s| !s.trim().is_empty()).unwrap_or(false)
}

#[cfg(not(target_os = "windows"))]
pub fn is_enabled() -> bool {
    false
}

#[cfg(target_os = "windows")]
pub fn set_enabled(enabled: bool) -> Result<bool, String> {
    use winreg::enums::HKEY_CURRENT_USER;
    use winreg::RegKey;

    let hkcu = RegKey::predef(HKEY_CURRENT_USER);
    let (key, _) = hkcu
        .create_subkey(RUN_KEY_PATH)
        .map_err(|e| format!("Не удалось открыть реестр автозагрузки: {e}"))?;

    if enabled {
        let exe = std::env::current_exe()
            .map_err(|e| format!("Не удалось определить путь к exe: {e}"))?;
        let exe_str = exe.to_string_lossy();
        let cmd = format_run_command(&exe_str);
        key.set_value(APP_VALUE_NAME, &cmd)
            .map_err(|e| format!("Не удалось записать автозагрузку: {e}"))?;
        Ok(true)
    } else {
        match key.delete_value(APP_VALUE_NAME) {
            Ok(()) => Ok(false),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(false),
            Err(e) => Err(format!("Не удалось удалить автозагрузку: {e}")),
        }
    }
}

#[cfg(not(target_os = "windows"))]
pub fn set_enabled(_enabled: bool) -> Result<bool, String> {
    Ok(false)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn formats_quoted_autostart_command() {
        let cmd = format_run_command(r"C:\Program Files\URTK Flow\urtk-flow.exe");
        assert_eq!(cmd, r#""C:\Program Files\URTK Flow\urtk-flow.exe" --autostart"#);
    }

    #[test]
    fn needs_path_update_detects_stale_program_files_path() {
        assert!(needs_path_update(
            r#""C:\Program Files\URTK Flow\urtk-flow.exe" --autostart"#,
            r"C:\Users\demo\AppData\Local\URTK Flow\urtk-flow.exe"
        ));
    }

    #[test]
    fn needs_path_update_ignores_matching_path_case_insensitively() {
        assert!(!needs_path_update(
            r#""c:\users\demo\appdata\local\URTK Flow\urtk-flow.exe" --autostart"#,
            r"C:\Users\demo\AppData\Local\URTK Flow\urtk-flow.exe"
        ));
        assert!(!needs_path_update(
            "   ",
            r"C:\Users\demo\AppData\Local\URTK Flow\urtk-flow.exe"
        ));
    }
}
