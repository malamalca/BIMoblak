#[cfg(windows)]
mod desktop;
mod folder;
#[cfg(windows)]
mod service;
mod storage;

use futures_util::{SinkExt, StreamExt};
use reqwest::{Url, blocking::Client, redirect::Policy};
use serde::{Deserialize, Serialize};
use std::{
    path::{Path, PathBuf},
    sync::Arc,
    time::Duration,
};
use tokio::{
    sync::{RwLock, watch},
    task::JoinSet,
    time::{sleep, timeout},
};
use tokio_tungstenite::{
    connect_async,
    tungstenite::{Message, client::IntoClientRequest},
};

#[derive(Clone, PartialEq, Deserialize, Serialize)]
struct Config {
    root: PathBuf,
    key: String,
    server: String,
}

#[derive(Clone, Copy, PartialEq)]
enum Status {
    Connecting,
    Online,
    Offline(u64),
    Error(&'static str),
}

// Each queued file operation holds a read lock until its blocking work has finished.
// The GUI can switch roots only when there is no outstanding file operation.
struct Live {
    root: Arc<RwLock<Option<PathBuf>>>,
    status: watch::Sender<Status>,
}

impl Live {
    fn new() -> Arc<Self> {
        Arc::new(Self {
            root: Arc::new(RwLock::new(None)),
            status: watch::channel(Status::Connecting).0,
        })
    }
}

// A UNC share itself is a valid company folder, even though its parent is None.
fn permitted_root(path: &std::path::Path) -> bool {
    #[cfg(windows)]
    {
        use std::path::{Component, Prefix};
        if let Some(Component::Prefix(prefix)) = path.components().next() {
            match prefix.kind() {
                Prefix::UNC(_, _) | Prefix::VerbatimUNC(_, _) => return true,
                Prefix::Disk(_) | Prefix::VerbatimDisk(_) => (),
                _ => return false,
            }
        }
    }
    path.is_absolute() && path.parent().is_some()
}

impl Config {
    fn read(file: &Path) -> Result<Self, &'static str> {
        let data = std::fs::read(file).map_err(|_| "Ne morem prebrati konfiguracije.")?;
        let mut cfg: Config =
            serde_json::from_slice(data.strip_prefix(&[239, 187, 191]).unwrap_or(&data))
                .map_err(|_| "Neveljavna konfiguracija JSON.")?;
        let url = Url::parse(&cfg.server).map_err(|_| "Preverite naslov portala.")?;
        if url.scheme() != "https"
            || url.host().is_none()
            || url.query().is_some()
            || url.fragment().is_some()
            || url.username() != ""
            || url.password().is_some()
            || !cfg.server.starts_with("https://")
        {
            return Err("Vnesite naslov HTTPS brez parametrov in prijavnih podatkov.");
        }
        cfg.server = cfg.server.trim_end_matches('/').to_owned();
        if cfg.key.len() != 134
            || !cfg
                .key
                .bytes()
                .all(|c| c.is_ascii_hexdigit() || c == b'.' || c == b'-')
        {
            return Err("Preverite ključ naprave.");
        }
        Ok(cfg)
    }

    fn checked_root(&self, file: &Path) -> Result<PathBuf, &'static str> {
        if !self.root.is_absolute() {
            return Err("Vnesite absolutno pot do mape.");
        }
        let root = std::fs::canonicalize(&self.root).map_err(|_| "Mapa ni dosegljiva.")?;
        let config_path =
            std::fs::canonicalize(file).map_err(|_| "Preverite pot do konfiguracije.")?;
        if !permitted_root(&root) || config_path.starts_with(&root) {
            return Err("Izberite podmapo in shranite ključ zunaj nje.");
        }
        folder::Folder::root(&root).map_err(|_| "Preverite pravice do mape.")?;
        Ok(root)
    }
}

fn config_file() -> Result<PathBuf, &'static str> {
    std::env::args_os()
        .nth(1)
        .map(PathBuf::from)
        .ok_or("Uporaba: bimoblak-connector connector.json")
}

#[cfg(all(test, windows))]
#[test]
fn share_roots() {
    use std::path::Path;
    for path in [
        r"\\SERVER\Projekti",
        r"\\?\UNC\SERVER\Projekti",
        r"D:\Projekti",
    ] {
        assert!(permitted_root(Path::new(path)));
    }
    assert!(!permitted_root(Path::new(r"D:\")));
}

async fn session(
    config: Arc<Config>,
    client: Client,
    live: &Live,
) -> Result<(), Box<dyn std::error::Error>> {
    let mut request =
        format!("wss://{}/connector/ws", &config.server[8..]).into_client_request()?;
    request
        .headers_mut()
        .insert("X-Connector-Key", config.key.parse()?);
    let (mut socket, _) = timeout(Duration::from_secs(20), connect_async(request)).await??;
    live.status.send_replace(Status::Online);
    eprintln!("BIMoblak Connector je povezan.");
    let mut tasks = JoinSet::new();
    loop {
        tokio::select! {
            message=timeout(Duration::from_secs(70),socket.next())=>{
                match message?.transpose()? {
                    Some(Message::Text(text))=>{
                        let cmd:storage::Command=serde_json::from_str(&text)?;
                        if tasks.len()>=4 {
                            let busy=serde_json::json!({"id":cmd.id,"error":"busy"});
                            socket.send(Message::Text(busy.to_string().into())).await?;
                            continue;
                        }
                        let root = live.root.clone().read_owned().await;
                        let endpoint = format!("{}/connector/transfer", config.server);
                        let client = client.clone();
                        tasks.spawn_blocking(move || {
                            let path = root.as_deref().expect("root validated before connecting");
                            let result = storage::execute(path, &client, &endpoint, &cmd);
                            storage::result(&cmd, result)
                        });
                    }
                    Some(Message::Ping(_))=>socket.flush().await?,
                    Some(Message::Close(_))|None=>return Ok(()),
                    _=>()
                }
            }
            Some(result)=tasks.join_next(), if !tasks.is_empty()=>{
                socket.send(Message::Text(result?.into())).await?;
            }
        }
    }
}

fn main() -> Result<(), &'static str> {
    #[cfg(windows)]
    if std::env::args_os().nth(1).is_none() {
        let exe = std::env::current_exe().map_err(|_| "Ne najdem programa.")?;
        // SAFETY: this affects only the current process.
        unsafe {
            windows_sys::Win32::System::Console::FreeConsole();
        }
        return desktop::start(exe.with_file_name("connector.json"), true);
    }
    let mode = std::env::args_os().nth(2);
    if mode.as_deref() == Some(std::ffi::OsStr::new("--check")) {
        let file = config_file()?;
        return Config::read(&file)?.checked_root(&file).map(|_| ());
    }
    #[cfg(windows)]
    if mode.as_deref() == Some(std::ffi::OsStr::new("--service")) {
        return service::start();
    }
    #[cfg(windows)]
    if matches!(
        mode.as_deref().and_then(|v| v.to_str()),
        Some("--background" | "--settings")
    ) {
        // SAFETY: this detaches only our own process from its console.
        unsafe {
            windows_sys::Win32::System::Console::FreeConsole();
        }
        return desktop::start(
            config_file()?,
            mode.as_deref() == Some(std::ffi::OsStr::new("--settings")),
        );
    }
    let (_stop, mut shutdown) = watch::channel(false);
    run(&mut shutdown)
}

fn run(shutdown: &mut watch::Receiver<bool>) -> Result<(), &'static str> {
    let file = config_file()?;
    connect(&file, Config::read(&file)?, Live::new(), shutdown)
}

fn connect(
    file: &Path,
    config: Config,
    live: Arc<Live>,
    shutdown: &mut watch::Receiver<bool>,
) -> Result<(), &'static str> {
    if live.root.blocking_read().is_none() {
        let path = config.checked_root(file)?;
        live.root.blocking_write().get_or_insert(path);
    }
    let client = Client::builder()
        .redirect(Policy::none())
        .https_only(true)
        .connect_timeout(Duration::from_secs(15))
        .timeout(Duration::from_secs(3600))
        .build()
        .map_err(|_| "Napaka odjemalca HTTPS.")?;
    let runtime = tokio::runtime::Runtime::new().map_err(|_| "Napaka ob zagonu.")?;
    runtime.block_on(async {
        tokio::select! {
            _ = shutdown.changed() => (),
            _ = reconnect(Arc::new(config), client, live) => (),
        }
    });
    runtime.shutdown_timeout(Duration::from_secs(5));
    Ok(())
}

async fn reconnect(config: Arc<Config>, client: Client, live: Arc<Live>) {
    let mut wait = 2;
    loop {
        let start = std::time::Instant::now();
        live.status.send_replace(Status::Connecting);
        let _ = session(config.clone(), client.clone(), &live).await;
        if start.elapsed().as_secs() > 60 {
            wait = 2;
        }
        live.status.send_replace(Status::Offline(wait));
        eprintln!(
            "Povezava ni na voljo. Preverite HTTPS, ključ in strežnik. Ponovni poskus čez {wait} s."
        );
        sleep(Duration::from_secs(wait)).await;
        wait = (wait * 2).min(60);
    }
}
