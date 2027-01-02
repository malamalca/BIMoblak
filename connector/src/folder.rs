//! All calls below take a validated single component. Windows keeps parent
//! directories open without FILE_SHARE_DELETE, including for UNC shares.
//! Unix resolves paths relative to directory capabilities.
use std::{
    fs::{self, File},
    io::{self, ErrorKind},
    path::Path,
};

#[cfg(unix)]
use cap_std::{ambient_authority, fs::Dir};
#[cfg(windows)]
use std::{
    os::windows::{
        ffi::OsStrExt,
        fs::{MetadataExt, OpenOptionsExt},
    },
    path::PathBuf,
};

pub struct Folder {
    #[cfg(windows)]
    path: PathBuf,
    #[cfg(windows)]
    pins: Vec<File>,
    #[cfg(unix)]
    dir: Dir,
}

#[cfg(windows)]
fn safe(meta: &fs::Metadata) -> io::Result<()> {
    if meta.file_attributes() & 0x400 != 0 {
        return Err(ErrorKind::PermissionDenied.into());
    }
    Ok(())
}

#[cfg(windows)]
impl Folder {
    fn pin(path: PathBuf, mut pins: Vec<File>) -> io::Result<Self> {
        let handle = fs::OpenOptions::new()
            .read(true)
            .share_mode(3)
            .custom_flags(0x02000000 | 0x00200000) // BACKUP_SEMANTICS | OPEN_REPARSE_POINT
            .open(&path)?;
        let meta = handle.metadata()?;
        safe(&meta)?;
        if !meta.is_dir() {
            return Err(ErrorKind::NotADirectory.into());
        }
        pins.push(handle);
        Ok(Self { path, pins })
    }
    pub fn root(path: &Path) -> io::Result<Self> {
        Self::pin(path.to_owned(), vec![])
    }
    fn child(self, name: &str) -> io::Result<Self> {
        Self::pin(self.path.join(name), self.pins)
    }
    pub fn names(&self) -> io::Result<Vec<String>> {
        fs::read_dir(&self.path)?
            .map(|e| {
                e?.file_name()
                    .into_string()
                    .map_err(|_| ErrorKind::InvalidData.into())
            })
            .collect()
    }
    pub fn metadata(&self, name: &str) -> io::Result<fs::Metadata> {
        let meta = fs::symlink_metadata(self.path.join(name))?;
        safe(&meta)?;
        Ok(meta)
    }
    pub fn read(&self, name: &str) -> io::Result<File> {
        let f = fs::OpenOptions::new()
            .read(true)
            .custom_flags(0x00200000)
            .open(self.path.join(name))?;
        safe(&f.metadata()?)?;
        Ok(f)
    }
    pub fn create(&self, name: &str) -> io::Result<File> {
        File::create_new(self.path.join(name))
    }
    pub fn mkdir(&self, name: &str) -> io::Result<()> {
        fs::create_dir(self.path.join(name))
    }
    pub fn rmdir(&self, name: &str) -> io::Result<()> {
        fs::remove_dir(self.path.join(name))
    }
    pub fn unlink(&self, name: &str) -> io::Result<()> {
        fs::remove_file(self.path.join(name))
    }
    pub fn publish(&self, name: &str, to: &Self, target: &str, replace: bool) -> io::Result<()> {
        use windows_sys::Win32::Storage::FileSystem::{MOVEFILE_REPLACE_EXISTING, MoveFileExW};
        let wide = |p: PathBuf| p.as_os_str().encode_wide().chain([0]).collect::<Vec<_>>();
        let source = wide(self.path.join(name));
        let dest = wide(to.path.join(target));
        // SAFETY: NUL-terminated UTF-16 buffers stay alive for this call.
        let ok = unsafe {
            MoveFileExW(
                source.as_ptr(),
                dest.as_ptr(),
                if replace {
                    MOVEFILE_REPLACE_EXISTING
                } else {
                    0
                },
            )
        };
        if ok == 0 {
            return Err(io::Error::last_os_error());
        }
        Ok(())
    }
}

#[cfg(unix)]
impl Folder {
    pub fn root(path: &Path) -> io::Result<Self> {
        Ok(Self {
            dir: Dir::open_ambient_dir(path, ambient_authority())?,
        })
    }
    fn child(self, name: &str) -> io::Result<Self> {
        self.metadata(name)?;
        Ok(Self {
            dir: self.dir.open_dir(name)?,
        })
    }
    pub fn names(&self) -> io::Result<Vec<String>> {
        self.dir
            .entries()?
            .map(|e| {
                e?.file_name()
                    .into_string()
                    .map_err(|_| ErrorKind::InvalidData.into())
            })
            .collect()
    }
    pub fn metadata(&self, name: &str) -> io::Result<cap_std::fs::Metadata> {
        let meta = self.dir.symlink_metadata(name)?;
        if !meta.is_file() && !meta.is_dir() {
            return Err(ErrorKind::PermissionDenied.into());
        }
        Ok(meta)
    }
    pub fn read(&self, name: &str) -> io::Result<File> {
        self.metadata(name)?;
        Ok(self.dir.open(name)?.into_std())
    }
    pub fn create(&self, name: &str) -> io::Result<File> {
        Ok(self
            .dir
            .open_with(
                name,
                cap_std::fs::OpenOptions::new().write(true).create_new(true),
            )?
            .into_std())
    }
    pub fn mkdir(&self, name: &str) -> io::Result<()> {
        self.dir.create_dir(name)
    }
    pub fn rmdir(&self, name: &str) -> io::Result<()> {
        self.dir.remove_dir(name)
    }
    pub fn unlink(&self, name: &str) -> io::Result<()> {
        self.dir.remove_file(name)
    }
    pub fn publish(&self, name: &str, to: &Self, target: &str, replace: bool) -> io::Result<()> {
        if replace {
            return self.dir.rename(name, &to.dir, target);
        }
        self.dir.hard_link(name, &to.dir, target)?;
        self.unlink(name)
    }
}

impl Folder {
    pub fn walk(mut self, names: &[&str], create: bool) -> io::Result<Self> {
        for name in names {
            if create {
                match self.mkdir(name) {
                    Err(e) if e.kind() == ErrorKind::AlreadyExists => (),
                    other => other?,
                }
            }
            self = self.child(name)?;
        }
        Ok(self)
    }
    pub fn remove_empty(&self, name: &str) -> io::Result<()> {
        match self.rmdir(name) {
            Err(e) if matches!(e.kind(), ErrorKind::DirectoryNotEmpty | ErrorKind::NotFound) => {
                Ok(())
            }
            other => other,
        }
    }
}
