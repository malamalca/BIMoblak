use std::{ffi::OsString, time::Duration};
use windows_service::{
    define_windows_service,
    service::{
        ServiceControl, ServiceControlAccept, ServiceExitCode, ServiceState, ServiceStatus,
        ServiceType,
    },
    service_control_handler::{self, ServiceControlHandlerResult},
    service_dispatcher,
};

const NAME: &str = "BIMoblakConnector";
define_windows_service!(start_service, service_main);

pub fn start() -> Result<(), &'static str> {
    service_dispatcher::start(NAME, start_service)
        .map_err(|_| "Storitev zaženite prek upravitelja storitev Windows.")
}

fn service_main(_: Vec<OsString>) {
    let (stop, mut shutdown) = tokio::sync::watch::channel(false);
    let Ok(handle) = service_control_handler::register(NAME, move |event| {
        match event {
            ServiceControl::Stop => {
                let _ = stop.send(true);
            }
            ServiceControl::Interrogate => (),
            _ => return ServiceControlHandlerResult::NotImplemented,
        }
        ServiceControlHandlerResult::NoError
    }) else {
        return;
    };
    let status = |state, code| {
        handle.set_service_status(ServiceStatus {
            service_type: ServiceType::OWN_PROCESS,
            current_state: state,
            controls_accepted: if state == ServiceState::Running {
                ServiceControlAccept::STOP
            } else {
                ServiceControlAccept::empty()
            },
            exit_code: ServiceExitCode::Win32(code),
            checkpoint: 0,
            wait_hint: Duration::default(),
            process_id: None,
        })
    };
    if status(ServiceState::Running, 0).is_err() {
        return;
    }
    // Networking can still be starting when Windows starts this service.
    while !*shutdown.borrow() {
        if super::run(&mut shutdown).is_ok() {
            break;
        }
        for _ in 0..15 {
            if *shutdown.borrow() {
                break;
            }
            std::thread::sleep(Duration::from_secs(1));
        }
    }
    let _ = status(ServiceState::Stopped, 0);
}
