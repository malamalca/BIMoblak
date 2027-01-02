use crate::folder::Folder;
use reqwest::blocking::{Body, Client};
use serde::Deserialize;
use serde_json::{Value, json};
use std::{
    fs::Metadata,
    io::{self, ErrorKind, Read},
    path::Path,
    time::UNIX_EPOCH,
};

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Command {
    pub id: String,
    op: String,
    path: String,
    #[serde(default)]
    destination: String,
    #[serde(default)]
    folders_only: bool,
    #[serde(default)]
    size: u64,
    mtime: Option<u64>,
    #[serde(default)]
    parents: bool,
    #[serde(default)]
    replace: bool,
}

fn valid(name: &str) -> bool {
    let stem = name
        .split('.')
        .next()
        .unwrap_or("")
        .trim_end()
        .to_ascii_uppercase();
    let reserved = matches!(
        stem.as_str(),
        "CON" | "PRN" | "AUX" | "NUL" | "CONIN$" | "CONOUT$"
    ) || ["COM", "LPT"].iter().any(|prefix| {
        stem.strip_prefix(prefix)
            .is_some_and(|s| s.chars().count() == 1 && "0123456789¹²³".contains(s))
    });
    !reserved
        && !name.is_empty()
        && name.len() <= 255
        && name.trim() == name
        && !name.starts_with(['.', '#', '@', '~'])
        && !name.ends_with('.')
        && !name
            .chars()
            .any(|c| c.is_control() || r#"\/"<>:|?*"#.contains(c))
}

fn components(path: &str) -> io::Result<Vec<&str>> {
    let mut parts = path.split('/');
    if parts.next() != Some("") || parts.next() != Some("Projekti") {
        return Err(ErrorKind::InvalidInput.into());
    }
    let names: Vec<_> = parts.collect();
    if names.len() > 128 || !names.iter().all(|s| valid(s)) {
        return Err(ErrorKind::InvalidInput.into());
    }
    Ok(names)
}

fn staging(parts: &[&str]) -> bool {
    matches!(parts,[..,"_CDE_STORAGE","_STAGING",id,_] if id.len()==32 && id.bytes().all(|b|b.is_ascii_digit() || (b'a'..=b'f').contains(&b)))
}

fn timestamp(t: std::time::SystemTime) -> io::Result<u64> {
    Ok(t.duration_since(UNIX_EPOCH)
        .map_err(io::Error::other)?
        .as_secs())
}

fn check(meta: &Metadata, cmd: &Command) -> io::Result<()> {
    if !meta.is_file()
        || meta.len() != cmd.size
        || cmd.size == 0
        || cmd
            .mtime
            .is_some_and(|t| meta.modified().and_then(timestamp).ok() != Some(t))
    {
        return Err(ErrorKind::InvalidData.into());
    }
    Ok(())
}

pub fn execute(root: &Path, http: &Client, endpoint: &str, cmd: &Command) -> io::Result<Value> {
    if cmd.id.len() != 64 || !cmd.id.bytes().all(|b| b.is_ascii_hexdigit()) {
        return Err(ErrorKind::InvalidInput.into());
    }
    let parts = components(&cmd.path)?;
    // An unavailable share must never be reported as a deleted project.
    let base = Folder::root(root).map_err(io::Error::other)?;
    if cmd.op == "list" {
        let folder = base.walk(&parts, false)?;
        let mut items = Vec::new();
        for name in folder.names()? {
            if !valid(&name) {
                continue;
            }
            // A vanished entry invalidates this listing, not the parent directory.
            let meta = folder.metadata(&name).map_err(io::Error::other)?;
            if cmd.folders_only && !meta.is_dir() {
                continue;
            }
            let time = meta.modified()?;
            #[cfg(unix)]
            let time = time.into_std();
            items.push(json!({"name":name,"folder":meta.is_dir(),"size":meta.len(),"mtime":timestamp(time)?}));
        }
        return Ok(json!({"items":items}));
    }
    let (name, parents) = parts.split_last().ok_or(ErrorKind::InvalidInput)?;
    if cmd.op == "mkdirs" {
        base.walk(&parts, true)?;
        return Ok(json!({}));
    }
    if cmd.op == "discard" {
        if !staging(&parts) {
            return Err(ErrorKind::InvalidInput.into());
        }
        let (stage, ancestors) = parents.split_last().unwrap();
        let parent = base.walk(ancestors, false)?;
        {
            let folder = Folder::root(root)?.walk(parents, false)?;
            if folder.names()? == [*name] && folder.metadata(name)?.is_file() {
                folder.unlink(name)?
            }
        }
        parent.remove_empty(stage)?;
        return Ok(json!({}));
    }
    let folder = base.walk(parents, cmd.op == "upload" && cmd.parents)?;
    match cmd.op.as_str() {
        "mkdir" => folder.mkdir(name)?,
        "rmdir" => folder.remove_empty(name)?,
        "metadata" => {
            let m = folder.read(name)?.metadata()?;
            if !m.is_file() || m.len() == 0 {
                return Err(ErrorKind::InvalidData.into());
            }
            return Ok(json!({"size":m.len(),"mtime":timestamp(m.modified()?)?}));
        }
        "move" => {
            let dest = components(&cmd.destination)?;
            if dest.is_empty() || cmd.mtime.is_none() {
                return Err(ErrorKind::InvalidInput.into());
            }
            let target = Folder::root(root)?.walk(&dest, true)?;
            check(&folder.read(name)?.metadata()?, cmd)?;
            folder.publish(name, &target, name, false)?;
        }
        "download" => {
            let file = folder.read(name)?;
            let before = file.metadata()?;
            check(&before, cmd)?;
            let response = http
                .put(endpoint)
                .header("X-Connector-Key", &cmd.id)
                .body(Body::sized(file.take(cmd.size), cmd.size))
                .send()
                .map_err(io::Error::other)?;
            if response.status() != 204 {
                return Err(ErrorKind::ConnectionAborted.into());
            }
            let after = folder.read(name)?.metadata()?;
            check(&after, cmd)?;
            if before.modified()? != after.modified()? {
                return Err(ErrorKind::InvalidData.into());
            }
        }
        "upload" => {
            if cmd.size == 0 {
                return Err(ErrorKind::InvalidInput.into());
            }
            if !cmd.replace && folder.metadata(name).is_ok() {
                return Err(ErrorKind::AlreadyExists.into());
            }
            let nonce = getrandom::u64().map_err(|_| ErrorKind::Other)?;
            let temporary = format!(".bimoblak-{nonce:016x}.part");
            let mut file = folder.create(&temporary)?;
            let mut save = move || -> io::Result<()> {
                let response = http
                    .get(endpoint)
                    .header("X-Connector-Key", &cmd.id)
                    .send()
                    .map_err(io::Error::other)?;
                if response.status() != 200 || response.content_length() != Some(cmd.size) {
                    return Err(ErrorKind::ConnectionAborted.into());
                }
                let written = io::copy(&mut response.take(cmd.size), &mut file)?;
                if written != cmd.size {
                    return Err(ErrorKind::UnexpectedEof.into());
                }
                file.sync_all()
            };
            let result = save();
            drop(save);
            let result =
                result.and_then(|_| folder.publish(&temporary, &folder, name, cmd.replace));
            if result.is_err() {
                let _ = folder.unlink(&temporary);
            }
            result?;
        }
        _ => return Err(ErrorKind::InvalidInput.into()),
    }
    Ok(json!({}))
}

pub fn result(cmd: &Command, data: io::Result<Value>) -> String {
    let mut result = match data {
        Ok(mut data) => {
            data["ok"] = json!(true);
            data
        }
        Err(e)
            if e.kind() == ErrorKind::NotFound
                && matches!(cmd.op.as_str(), "rmdir" | "discard") =>
        {
            json!({"ok":true})
        }
        Err(e) => json!({"error":match e.kind(){
            ErrorKind::AlreadyExists=>"exists",
            ErrorKind::NotFound=>"missing",
            ErrorKind::InvalidData=>"changed",
            _=>"failed"
        }}),
    };
    result["id"] = json!(cmd.id);
    result.to_string()
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn path_boundaries() {
        assert!(components("/Projekti/2026/Načrt 100% #1 & č.pdf").is_ok());
        for p in [
            "/Projekti/../z",
            "/Projekti/C:stream",
            "/Projekti/CON.pdf",
            "/Projekti/LPT1",
            "/Projekti/a\\b",
            "/Projekti/a.",
            "/Projekti//b",
            "/ProjektiX",
            "//server/share",
            "/Projekti/.x",
        ] {
            assert!(components(p).is_err(), "{p}");
        }
        assert!(!staging(&["01_WIP", "x", "y", "z"]));
        assert!(staging(&[
            "_CDE_STORAGE",
            "_STAGING",
            "0123456789abcdef0123456789abcdef",
            "a.pdf"
        ]));
    }
    #[test]
    fn collision_keeps_both_files() {
        let dir = tempfile::tempdir().unwrap();
        let root = Folder::root(dir.path()).unwrap();
        std::fs::write(dir.path().join("a"), b"first").unwrap();
        std::fs::write(dir.path().join("b"), b"second").unwrap();
        assert_eq!(
            root.publish("a", &root, "b", false).unwrap_err().kind(),
            ErrorKind::AlreadyExists
        );
        assert_eq!(std::fs::read(dir.path().join("b")).unwrap(), b"second");
        assert_eq!(std::fs::read(dir.path().join("a")).unwrap(), b"first");
    }
}
