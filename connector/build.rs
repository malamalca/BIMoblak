fn main() {
    #[cfg(windows)]
    {
        println!("cargo:rerun-if-changed=desktop.rc");
        println!("cargo:rerun-if-changed=desktop.manifest");
        println!("cargo:rerun-if-changed=../webroot/favicon.ico");
        embed_resource::compile_for_everything("desktop.rc", embed_resource::NONE)
            .manifest_required()
            .expect("Windows dialog resources");
    }
}
