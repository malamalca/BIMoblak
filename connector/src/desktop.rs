//! Windows interactive mode. Only the UI thread touches the dialog and tray.
//! Network I/O and validation of potentially slow UNC paths run on worker threads.
use crate::{Config, Live, Status, connect};
use std::{
    cell::{Cell, OnceCell, RefCell},
    ffi::OsStr,
    os::windows::ffi::OsStrExt,
    path::{Path, PathBuf},
    ptr::{null, null_mut},
    sync::Arc,
    thread::{self, JoinHandle},
    time::Duration,
};
use tokio::sync::watch;
use windows_sys::{
    Win32::{
        Foundation::{HWND, LPARAM, POINT, WPARAM},
        Graphics::Gdi::{
            BITMAPINFO, BITMAPINFOHEADER, COLOR_BTNFACE, CreateCompatibleDC, DIB_RGB_COLORS,
            DeleteDC, DeleteObject, GetDIBits, GetSysColorBrush, SetDIBits, SetTextColor,
        },
        Storage::FileSystem::ReplaceFileW,
        System::{Com::*, LibraryLoader::GetModuleHandleW},
        UI::{Input::KeyboardAndMouse::EnableWindow, Shell::*, WindowsAndMessaging::*},
    },
    core::w,
};

const STATUS: i32 = 101;
const SERVER: i32 = 102;
const ROOT: i32 = 103;
const BROWSE: i32 = 104;
const FEEDBACK: i32 = 105;
const TRAY: u32 = WM_APP + 1;
const SHOW: u32 = WM_APP + 2;
const TITLE: *const u16 = w!("BIMoblak Connector");
type Change = Result<Config, &'static str>;

fn wide(s: impl AsRef<OsStr>) -> Vec<u16> {
    s.as_ref().encode_wide().chain([0]).collect()
}

/// Preserve the original file's ACLs. The key never appears on the command line.
fn change_folder(file: &Path, current: &Config, path: PathBuf, live: &Live) -> Change {
    let candidate = Config {
        root: path,
        ..current.clone()
    };
    let canonical = candidate.checked_root(file)?;
    let mut temp =
        tempfile::NamedTempFile::new_in(file.parent().ok_or("Preverite pot do konfiguracije.")?)
            .map_err(|_| "Ni mogoče ustvariti začasne konfiguracije.")?;
    serde_json::to_writer_pretty(&mut temp, &candidate)
        .map_err(|_| "Zapis konfiguracije ni uspel.")?;
    temp.as_file()
        .sync_all()
        .map_err(|_| "Zapis konfiguracije ni uspel.")?;
    let temp = temp.into_temp_path();
    let mut root = live
        .root
        .try_write()
        .map_err(|_| "Prenos je v teku. Poskusite znova po koncu prenosa.")?;
    if &Config::read(file)? != current {
        return Err("Konfiguracija se je spremenila. Ponovno zaženite Connector.");
    }
    // SAFETY: both UTF-16 paths are terminated and live for the duration of the call.
    if unsafe {
        ReplaceFileW(
            wide(file).as_ptr(),
            wide(&temp).as_ptr(),
            null(),
            0,
            null(),
            null(),
        )
    } == 0
    {
        return Err("Shranjevanje ni uspelo. Preverite pravice do konfiguracije.");
    }
    *root = Some(canonical);
    Ok(candidate)
}

impl Status {
    fn label(self) -> String {
        match self {
            Self::Connecting => "Povezovanje …".into(),
            Self::Online => "Povezano s portalom".into(),
            Self::Offline(_) => "Brez povezave · poskušam znova".into(),
            Self::Error(error) => error.into(),
        }
    }

    fn color(self) -> u32 {
        // Win32 COLORREF uses BGR order.
        match self {
            Self::Online => 0x426807,
            Self::Connecting => 0x8b5f1f,
            _ => 0x2036ac,
        }
    }
}

struct Desktop {
    file: PathBuf,
    config: RefCell<Config>,
    live: Arc<Live>,
    rendered: Cell<Option<Status>>,
    saving: RefCell<Option<JoinHandle<Change>>>,
    taskbar_created: u32,
}

thread_local! {
    static DESKTOP: OnceCell<Desktop> = const { OnceCell::new() };
}

fn text(window: HWND, control: i32, value: &str) {
    // SAFETY: Win32 copies the string before returning.
    unsafe {
        SetDlgItemTextW(window, control, wide(value).as_ptr());
    }
}

fn input(window: HWND) -> String {
    let mut path = vec![0u16; 32768];
    // SAFETY: the length passed to Win32 includes room for the terminator.
    let len = unsafe { GetDlgItemTextW(window, ROOT, path.as_mut_ptr(), path.len() as i32) };
    String::from_utf16_lossy(&path[..len as usize])
}

/// Add a high-contrast status dot to a private 32px copy of the BIMoblak icon.
fn badge(status: Status) -> HICON {
    let color = match status {
        Status::Online => 0xff18ae73,
        Status::Connecting => 0xffffb429,
        _ => 0xffe04141,
    };
    // SAFETY: request a fixed 32x32 top-down BGRA buffer. GetIconInfo gives us
    // two private bitmaps. CreateIconIndirect copies them before we release both.
    unsafe {
        let icon = LoadImageW(
            GetModuleHandleW(null()),
            10 as _,
            IMAGE_ICON,
            32,
            32,
            LR_SHARED,
        );
        let mut data = ICONINFO::default();
        if icon.is_null() || GetIconInfo(icon, &mut data) == 0 {
            return null_mut();
        }
        let dc = CreateCompatibleDC(null_mut());
        let mut bitmap = BITMAPINFO {
            bmiHeader: BITMAPINFOHEADER {
                biSize: size_of::<BITMAPINFOHEADER>() as u32,
                biWidth: 32,
                biHeight: -32,
                biPlanes: 1,
                biBitCount: 32,
                ..Default::default()
            },
            ..Default::default()
        };
        let mut pixels = [0u32; 32 * 32];
        let mut result = null_mut();
        if !dc.is_null()
            && GetDIBits(
                dc,
                data.hbmColor,
                0,
                32,
                pixels.as_mut_ptr().cast(),
                &mut bitmap,
                DIB_RGB_COLORS,
            ) == 32
        {
            for y in 16..32i32 {
                for x in 16..32i32 {
                    let r = (x - 24).pow(2) + (y - 24).pow(2);
                    if r <= 58 {
                        pixels[(32 * y + x) as usize] = if r <= 32 { color } else { 0xffffffff };
                    }
                }
            }
            if SetDIBits(
                dc,
                data.hbmColor,
                0,
                32,
                pixels.as_ptr().cast(),
                &bitmap,
                DIB_RGB_COLORS,
            ) == 32
            {
                result = CreateIconIndirect(&data);
            }
        }
        DeleteDC(dc);
        DeleteObject(data.hbmColor);
        DeleteObject(data.hbmMask);
        result
    }
}

fn notify(window: HWND, action: u32, status: Status) -> bool {
    // SAFETY: resource 10 is the shared application icon. Shell copies the data.
    unsafe {
        let marked = if action == NIM_DELETE {
            null_mut()
        } else {
            badge(status)
        };
        let mut info = NOTIFYICONDATAW {
            cbSize: size_of::<NOTIFYICONDATAW>() as u32,
            hWnd: window,
            uID: 1,
            uFlags: NIF_ICON | NIF_MESSAGE | NIF_TIP,
            uCallbackMessage: TRAY,
            hIcon: if marked.is_null() {
                LoadIconW(GetModuleHandleW(null()), 10 as _)
            } else {
                marked
            },
            ..Default::default()
        };
        let label = format!("BIMoblak Connector · {}", status.label());
        for (out, ch) in info.szTip.iter_mut().take(127).zip(label.encode_utf16()) {
            *out = ch;
        }
        let ok = Shell_NotifyIconW(action, &info) != 0;
        if !marked.is_null() {
            DestroyIcon(marked);
        }
        ok
    }
}

fn show(window: HWND) {
    // SAFETY: called with the modeless dialog on the UI thread.
    unsafe {
        ShowWindow(window, SW_RESTORE);
        // A launcher may supply SW_HIDE for the first ShowWindow call.
        if IsWindowVisible(window) == 0 {
            ShowWindow(window, SW_SHOW);
        }
        SetForegroundWindow(window);
    }
}

fn browse(window: HWND) {
    // SAFETY: COM is initialized on the GUI thread. Shell owns no buffers after
    // SHBrowseForFolderW returns. Its returned PIDL is freed exactly once.
    unsafe {
        let mut name = [0u16; 260];
        let details = BROWSEINFOW {
            hwndOwner: window,
            pszDisplayName: name.as_mut_ptr(),
            lpszTitle: w!("Izberite mapo s projekti"),
            ulFlags: BIF_RETURNONLYFSDIRS | BIF_NEWDIALOGSTYLE | BIF_EDITBOX,
            ..Default::default()
        };
        let item = SHBrowseForFolderW(&details);
        if !item.is_null() {
            let mut path = vec![0; 32768];
            if SHGetPathFromIDListEx(item, path.as_mut_ptr(), path.len() as u32, 0) != 0 {
                SetDlgItemTextW(window, ROOT, path.as_ptr());
            }
            CoTaskMemFree(item.cast());
        }
    }
}

impl Desktop {
    fn update_controls(&self, window: HWND) {
        let busy = self.saving.borrow().is_some();
        let changed = Path::new(input(window).trim()) != self.config.borrow().root;
        // SAFETY: controls belong to the dialog for this message.
        unsafe {
            EnableWindow(GetDlgItem(window, IDOK), (!busy && changed).into());
            EnableWindow(GetDlgItem(window, BROWSE), (!busy).into());
            EnableWindow(GetDlgItem(window, ROOT), (!busy).into());
        }
    }

    fn refresh(&self, window: HWND) {
        let status = *self.live.status.borrow();
        if self.rendered.get() != Some(status) {
            let action = if self.rendered.get().is_none() {
                NIM_ADD
            } else {
                NIM_MODIFY
            };
            self.rendered
                .set(notify(window, action, status).then_some(status));
            text(window, STATUS, &status.label());
        }
        if self
            .saving
            .borrow()
            .as_ref()
            .is_some_and(|job| job.is_finished())
        {
            let job = self.saving.borrow_mut().take().unwrap();
            match job.join().unwrap_or(Err("Sprememba mape ni uspela.")) {
                Ok(updated) => {
                    let path = updated.root.to_string_lossy().into_owned();
                    self.config.replace(updated);
                    text(window, ROOT, &path);
                    text(
                        window,
                        FEEDBACK,
                        "Mapa je shranjena. Connector že uporablja novo pot.",
                    );
                }
                Err(reason) => text(window, FEEDBACK, reason),
            }
            self.update_controls(window);
        }
    }

    fn save(&self, window: HWND) {
        if self.saving.borrow().is_some() {
            return;
        }
        let current = self.config.borrow().clone();
        let value = input(window);
        let path = PathBuf::from(value.trim());
        if path == current.root {
            return;
        }
        if !path.is_absolute() {
            text(window, FEEDBACK, "Vnesite celotno pot do obstoječe mape.");
            return;
        }
        let prompt = format!(
            "Želite uporabljati mapo {}?\n\nConnector ne premakne datotek. Izberite mapo z istimi projekti, saj povezave v portalu ostanejo nespremenjene.",
            path.display()
        );
        // SAFETY: the dialog owns this modal prompt; no mutable borrow crosses it.
        if unsafe {
            MessageBoxW(
                window,
                wide(prompt).as_ptr(),
                TITLE,
                MB_YESNO | MB_DEFBUTTON2 | MB_ICONWARNING,
            )
        } != IDYES
        {
            return;
        }
        let file = self.file.clone();
        let live = self.live.clone();
        let job = thread::spawn(move || change_folder(&file, &current, path, &live));
        self.saving.replace(Some(job));
        self.update_controls(window);
        text(window, FEEDBACK, "Preverjam dostop do mape …");
    }

    fn menu(&self, window: HWND) {
        // SAFETY: the popup is owned and destroyed on this thread. TrackPopupMenu
        // returns a command ID so callbacks run after we release the menu.
        unsafe {
            let menu = CreatePopupMenu();
            if menu.is_null() {
                return;
            }
            let status = (*self.live.status.borrow()).label();
            AppendMenuW(menu, MF_GRAYED, 0, wide(status).as_ptr());
            AppendMenuW(menu, MF_SEPARATOR, 0, null());
            AppendMenuW(menu, MF_STRING, 1, w!("Odpri nastavitve"));
            AppendMenuW(menu, MF_STRING, 2, w!("Izhod"));
            let mut pt = POINT::default();
            GetCursorPos(&mut pt);
            SetForegroundWindow(window);
            let choice = TrackPopupMenu(
                menu,
                TPM_RETURNCMD | TPM_RIGHTBUTTON,
                pt.x,
                pt.y,
                0,
                window,
                null(),
            );
            DestroyMenu(menu);
            PostMessageW(window, WM_NULL, 0, 0);
            match choice {
                1 => show(window),
                2 if self.saving.borrow().is_none() => {
                    DestroyWindow(window);
                }
                2 => show(window),
                _ => (),
            }
        }
    }

    fn event(&self, window: HWND, msg: u32, wp: WPARAM, lp: LPARAM) -> isize {
        // SAFETY: the dialog manager supplies a valid HWND and parameters for the
        // specific message. No GDI object returned here is owned by the caller.
        unsafe {
            match msg {
                WM_INITDIALOG => {
                    let icon = LoadIconW(GetModuleHandleW(null()), 10 as _);
                    SendMessageW(window, WM_SETICON, ICON_SMALL as usize, icon as isize);
                    let config = self.config.borrow().clone();
                    text(window, SERVER, &config.server);
                    text(window, ROOT, &config.root.to_string_lossy());
                    self.update_controls(window);
                    self.refresh(window);
                    SetTimer(window, 1, 400, None);
                }
                WM_TIMER => self.refresh(window),
                WM_CTLCOLORSTATIC if lp as HWND == GetDlgItem(window, STATUS) => {
                    SetTextColor(wp as _, self.live.status.borrow().color());
                    return GetSysColorBrush(COLOR_BTNFACE) as isize;
                }
                WM_COMMAND => match (wp & 0xffff) as i32 {
                    IDOK => self.save(window),
                    IDCANCEL => {
                        ShowWindow(window, SW_HIDE);
                    }
                    BROWSE => browse(window),
                    ROOT if wp >> 16 == EN_CHANGE as usize => {
                        let changed = Path::new(input(window).trim()) != self.config.borrow().root;
                        text(
                            window,
                            FEEDBACK,
                            if changed {
                                "Sprememba še ni shranjena."
                            } else {
                                ""
                            },
                        );
                        self.update_controls(window);
                    }
                    _ => return 0,
                },
                WM_CLOSE => {
                    ShowWindow(window, SW_HIDE);
                }
                SHOW => show(window),
                TRAY => match lp as u32 {
                    WM_LBUTTONUP => show(window),
                    WM_RBUTTONUP => self.menu(window),
                    _ => return 0,
                },
                WM_DESTROY => {
                    KillTimer(window, 1);
                    notify(window, NIM_DELETE, Status::Connecting);
                    PostQuitMessage(0);
                }
                _ if msg == self.taskbar_created && msg != 0 => {
                    self.rendered.set(None);
                    self.refresh(window);
                }
                _ => return 0,
            }
        }
        1
    }
}

unsafe extern "system" fn dialog(window: HWND, msg: u32, wp: WPARAM, lp: LPARAM) -> isize {
    DESKTOP.with(|cell| cell.get().map_or(0, |ui| ui.event(window, msg, wp, lp)))
}

pub fn start(file: PathBuf, visible: bool) -> Result<(), &'static str> {
    // SAFETY: use only our own modeless dialog and its thread-local state.
    unsafe {
        let existing = FindWindowW(w!("#32770"), TITLE);
        if !existing.is_null() {
            PostMessageW(existing, SHOW, 0, 0);
            return Ok(());
        }
        let config = Config::read(&file).inspect_err(|reason| {
            MessageBoxW(null_mut(), wide(reason).as_ptr(), TITLE, MB_ICONERROR);
        })?;
        let live = Live::new();
        let ui = Desktop {
            file: file.clone(),
            config: RefCell::new(config.clone()),
            live: live.clone(),
            rendered: Cell::new(None),
            saving: RefCell::new(None),
            taskbar_created: RegisterWindowMessageW(w!("TaskbarCreated")),
        };
        DESKTOP
            .with(|cell| cell.set(ui))
            .map_err(|_| "Okno je že odprto.")?;
        let com = CoInitializeEx(null(), COINIT_APARTMENTTHREADED as u32);
        let window = CreateDialogParamW(
            GetModuleHandleW(null()),
            100 as _,
            null_mut(),
            Some(dialog),
            0,
        );
        if window.is_null() {
            return Err("Odpiranje nastavitev ni uspelo.");
        }
        if visible || DESKTOP.with(|cell| cell.get().is_some_and(|ui| ui.rendered.get().is_none()))
        {
            show(window);
        }
        let (stop, mut shutdown) = watch::channel(false);
        let worker = thread::spawn(move || {
            while !*shutdown.borrow() {
                match connect(&file, config.clone(), live.clone(), &mut shutdown) {
                    Ok(()) => break,
                    Err(error) => live.status.send_replace(Status::Error(error)),
                };
                for _ in 0..10 {
                    if *shutdown.borrow() {
                        return;
                    }
                    thread::sleep(Duration::from_millis(300));
                }
            }
        });
        let mut message = MSG::default();
        while GetMessageW(&mut message, null_mut(), 0, 0) > 0 {
            if IsDialogMessageW(window, &message) == 0 {
                TranslateMessage(&message);
                DispatchMessageW(&message);
            }
        }
        let _ = stop.send(true);
        let _ = worker.join();
        if com >= 0 {
            CoUninitialize();
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::fs;

    fn example() -> (tempfile::TempDir, PathBuf, Config) {
        let home = tempfile::tempdir().unwrap();
        let path = home.path().join("connector.json");
        let cfg = Config {
            root: home.path().join("before"),
            server: "https://portal.example.test".to_owned(),
            key: "a".repeat(134),
        };
        fs::create_dir(&cfg.root).unwrap();
        fs::write(&path, serde_json::to_vec(&cfg).unwrap()).unwrap();
        (home, path, cfg)
    }

    #[test]
    fn folder_change_survives_restart_without_moving_data() {
        let (home, path, cfg) = example();
        let live = Live::new();
        fs::write(cfg.root.join("A.ifc"), b"before").unwrap();
        let to = home.path().join("Načrti ŽŠ");
        fs::create_dir(&to).unwrap();
        let active = change_folder(&path, &cfg, to.clone(), &live).unwrap();
        let saved = Config::read(&path).unwrap();
        assert!(saved == active && saved.key == cfg.key && saved.server == cfg.server);
        assert_eq!(saved.root, to);
        assert_eq!(
            live.root.blocking_read().as_ref(),
            Some(&saved.checked_root(&path).unwrap())
        );
        assert!(cfg.root.join("A.ifc").exists());
        assert!(!saved.root.join("A.ifc").exists());
    }

    #[test]
    fn invalid_or_busy_change_leaves_configuration_untouched() {
        let (home, path, cfg) = example();
        let live = Live::new();
        let before = fs::read(&path).unwrap();
        for invalid in [
            home.path().to_owned(),
            home.path().join("missing"),
            PathBuf::from("relative"),
            path.clone(),
        ] {
            assert!(change_folder(&path, &cfg, invalid, &live).is_err());
        }
        let other = home.path().join("other");
        fs::create_dir(&other).unwrap();
        let transfer = live.root.blocking_read();
        assert!(change_folder(&path, &cfg, other.clone(), &live).is_err());
        drop(transfer);
        assert!(fs::read(&path).unwrap() == before);
        let mut stale = cfg.clone();
        stale.key = "b".repeat(134);
        assert!(change_folder(&path, &stale, other, &live).is_err());
        assert!(fs::read(&path).unwrap() == before);
    }

    #[test]
    #[ignore = "Requires an interactive Windows session with Explorer"]
    fn hidden_dialog_and_notification_icon() {
        let (_home, file, cfg) = example();
        let live = Live::new();
        let ui = Desktop {
            file,
            config: RefCell::new(cfg.clone()),
            live: live.clone(),
            rendered: Cell::new(None),
            saving: RefCell::new(None),
            taskbar_created: 0,
        };
        DESKTOP.with(|cell| assert!(cell.set(ui).is_ok()));
        // SAFETY: only our hidden test dialog is exercised on this thread.
        unsafe {
            let hwnd = CreateDialogParamW(
                GetModuleHandleW(null()),
                100 as _,
                null_mut(),
                Some(dialog),
                0,
            );
            assert!(!hwnd.is_null());
            assert!(!LoadIconW(GetModuleHandleW(null()), 10 as _).is_null());
            assert_eq!(input(hwnd), cfg.root.to_string_lossy());
            for state in [Status::Connecting, Status::Online, Status::Offline(2)] {
                let marked = badge(state);
                assert!(!marked.is_null());
                DestroyIcon(marked);
                live.status.send_replace(state);
                SendMessageW(hwnd, WM_TIMER, 1, 0);
                let mut buf = [0; 200];
                let len = GetDlgItemTextW(hwnd, STATUS, buf.as_mut_ptr(), 200);
                assert_eq!(
                    String::from_utf16_lossy(&buf[..len as usize]),
                    state.label()
                );
                assert!(DESKTOP.with(|cell| cell.get().unwrap().rendered.get() == Some(state)));
            }
            text(hwnd, ROOT, "invalid");
            SendMessageW(hwnd, WM_COMMAND, IDOK as usize, 0);
            assert!(GetWindowTextLengthW(GetDlgItem(hwnd, FEEDBACK)) > 0);
            assert_ne!(DestroyWindow(hwnd), 0);
        }
    }
}
