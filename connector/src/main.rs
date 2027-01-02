mod folder;
#[cfg(windows)]
mod service;
mod storage;

use futures_util::{SinkExt, StreamExt};
use reqwest::{Url, blocking::Client, redirect::Policy};
use serde::Deserialize;
use std::{path::PathBuf, sync::Arc, time::Duration};
use tokio::{
    task::JoinSet,
    time::{sleep, timeout},
};
use tokio_tungstenite::{
    connect_async,
    tungstenite::{Message, client::IntoClientRequest},
};

#[derive(Deserialize)]
struct Config {
    root: PathBuf,
    key: String,
    server: String,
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
    fn load() -> Result<Self, &'static str> {
        let file = std::env::args_os()
            .nth(1)
            .ok_or("Uporaba: bimoblak-connector connector.json")?;
        let data = std::fs::read(&file).map_err(|_| "Ne morem prebrati konfiguracije.")?;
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
        if !cfg.root.is_absolute()
            || cfg.key.len() != 134
            || !cfg
                .key
                .bytes()
                .all(|c| c.is_ascii_hexdigit() || c == b'.' || c == b'-')
        {
            return Err("Preverite ključ in absolutno pot do mape.");
        }
        cfg.root = std::fs::canonicalize(&cfg.root).map_err(|_| "Mapa ni dosegljiva.")?;
        let config_path =
            std::fs::canonicalize(file).map_err(|_| "Preverite pot do konfiguracije.")?;
        if !permitted_root(&cfg.root) || config_path.starts_with(&cfg.root) {
            return Err("Izberite podmapo in shranite ključ zunaj nje.");
        }
        folder::Folder::root(&cfg.root).map_err(|_| "Preverite pravice do mape.")?;
        Ok(cfg)
    }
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

async fn session(config: Arc<Config>, client: Client) -> Result<(), Box<dyn std::error::Error>> {
    let mut request =
        format!("wss://{}/connector/ws", &config.server[8..]).into_client_request()?;
    request
        .headers_mut()
        .insert("X-Connector-Key", config.key.parse()?);
    let (mut socket, _) = timeout(Duration::from_secs(20), connect_async(request)).await??;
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
                        let config=config.clone();
                        let client=client.clone();
                        tasks.spawn_blocking(move ||{
                            let endpoint=format!("{}/connector/transfer",config.server);
                            let result=storage::execute(&config.root,&client,&endpoint,&cmd);
                            storage::result(&cmd,result)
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
    let mode = std::env::args_os().nth(2);
    if mode.as_deref() == Some(std::ffi::OsStr::new("--check")) {
        return Config::load().map(|_| ());
    }
    #[cfg(windows)]
    if mode.as_deref() == Some(std::ffi::OsStr::new("--service")) {
        return service::start();
    }
    let (_stop, mut shutdown) = tokio::sync::watch::channel(false);
    #[cfg(windows)]
    if mode.as_deref() == Some(std::ffi::OsStr::new("--background")) {
        // SAFETY: this detaches only our own process from its console.
        unsafe {
            windows_sys::Win32::System::Console::FreeConsole();
        }
        while run(&mut shutdown).is_err() {
            std::thread::sleep(Duration::from_secs(30));
        }
        return Ok(());
    }
    run(&mut shutdown)
}

fn run(shutdown: &mut tokio::sync::watch::Receiver<bool>) -> Result<(), &'static str> {
    let config = Arc::new(Config::load()?);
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
            _ = reconnect(config, client) => (),
        }
    });
    runtime.shutdown_timeout(Duration::from_secs(5));
    Ok(())
}

async fn reconnect(config: Arc<Config>, client: Client) {
    let mut wait = 2;
    loop {
        let start = std::time::Instant::now();
        let _ = session(config.clone(), client.clone()).await;
        if start.elapsed().as_secs() > 60 {
            wait = 2;
        }
        eprintln!(
            "Povezava ni na voljo. Preverite HTTPS, ključ in strežnik. Ponovni poskus čez {wait} s."
        );
        sleep(Duration::from_secs(wait)).await;
        wait = (wait * 2).min(60);
    }
}
