//! A 640x400 JPEG of a page (a 1280x800 window at half scale) with headless Chromium, whose only
//! network path is an egress proxy that checks every address.

use std::os::unix::fs::MetadataExt;
use std::path::{Path, PathBuf};

use laravel::prelude::*;
use laravel::process::Process;

use crate::config::services::Markly;
use crate::support::egress_proxy::EgressProxy;
use crate::support::fetch::Policy;

#[derive(Debug, thiserror::Error)]
#[error("screenshot failed: {0}")]
pub struct ScreenshotFailed(pub String);

const DEFAULT_CHROMIUM: [&str; 3] = ["/usr/bin/chromium", "/usr/bin/chromium-browser", "/usr/bin/google-chrome"];
// Image-heavy pages can pass 40 MB...
const MAX_BYTES: u64 = 64 * 1024 * 1024;
const MAX_SOCKETS: usize = 32;
// Background services Chromium would otherwise call home with...
const DISABLED_FEATURES: &str = "DnsOverHttps,HttpsUpgrades,HttpsFirstBalancedModeAutoEnable,MediaRouter,\
OptimizationHints,NetworkTimeServiceQuerying,PreconnectToSearch,LensOverlay,AutofillServerCommunication,Translate";

pub async fn capture(policy: &Policy, settings: &Markly, url: &str) -> Result<Vec<u8>, ScreenshotFailed> {
    let target = policy.check_url(url).map_err(|error| ScreenshotFailed(error.to_string()))?;
    let host = target.host_str().unwrap_or_default().to_owned();

    let chromium = chromium(settings)?;
    let as_root = std::fs::metadata("/proc/self").is_ok_and(|meta| meta.uid() == 0);
    if as_root && !settings.screenshot_allow_no_sandbox {
        return Err(ScreenshotFailed(
            "refusing to run Chromium as root without its sandbox; run the worker as another user, \
             or set SCREENSHOT_ALLOW_NO_SANDBOX=1 to accept the risk"
                .into(),
        ));
    }

    let dir = std::env::temp_dir().join(format!("markly-screenshot-{}", laravel::str::random(16)));
    std::fs::create_dir_all(&dir).map_err(|error| ScreenshotFailed(error.to_string()))?;
    let proxy = EgressProxy::start(policy.clone(), MAX_BYTES, MAX_SOCKETS)
        .await
        .map_err(|error| ScreenshotFailed(format!("egress proxy: {error}")))?;

    // Chromium writes settings under XDG_CONFIG_HOME and crashes when it can't...
    let run = Process::new(arguments(&chromium, &dir, proxy.port, as_root, target.as_str()))
        .timeout(30.seconds())
        .env("XDG_CONFIG_HOME", &dir)
        .env("XDG_CACHE_HOME", &dir)
        .run()
        .await;
    let jpeg = std::fs::read(dir.join("shot.jpeg"));
    let _ = std::fs::remove_dir_all(&dir);

    if proxy.was_blocked(&host) {
        return Err(ScreenshotFailed("the page itself is blocked by the egress policy".into()));
    }
    if proxy.exceeded() {
        return Err(ScreenshotFailed("the page exceeded the download budget".into()));
    }
    match run {
        Ok(result) if result.successful() => {}
        Ok(result) => return Err(ScreenshotFailed(format!("Chromium exited with {:?}", result.exit_code()))),
        Err(error) => return Err(ScreenshotFailed(error.to_string())),
    }

    match jpeg {
        Ok(jpeg) if jpeg.starts_with(&[0xFF, 0xD8, 0xFF]) => Ok(jpeg),
        _ => Err(ScreenshotFailed("Chromium wrote no screenshot".into())),
    }
}

/// CHROMIUM_PATH if set, else the first of the usual paths...
fn chromium(settings: &Markly) -> Result<PathBuf, ScreenshotFailed> {
    let configured = settings.chromium_path.as_deref().map(str::trim).filter(|path| !path.is_empty());
    let candidates = configured.map_or(DEFAULT_CHROMIUM.to_vec(), |path| vec![path]);

    candidates
        .into_iter()
        .map(PathBuf::from)
        .find(|path| std::fs::metadata(path).is_ok_and(|meta| meta.is_file() && meta.mode() & 0o111 != 0))
        .ok_or_else(|| ScreenshotFailed("Chromium not found, set CHROMIUM_PATH".into()))
}

fn arguments(chromium: &Path, dir: &Path, proxy_port: u16, as_root: bool, url: &str) -> Vec<String> {
    let mut args = vec![
        chromium.display().to_string(),
        "--headless".into(),
        format!("--user-data-dir={}", dir.join("profile").display()),
        // The .jpeg extension makes Chromium write a JPEG: no image crate needed...
        format!("--screenshot={}", dir.join("shot.jpeg").display()),
        "--window-size=1280,800".into(),
        "--force-device-scale-factor=0.5".into(),
        "--hide-scrollbars".into(),
        format!("--proxy-server=http://127.0.0.1:{proxy_port}"),
        // Chromium skips the proxy for loopback unless told not to...
        "--proxy-bypass-list=<-loopback>".into(),
        // QUIC and WebRTC would go around an HTTP proxy...
        "--disable-quic".into(),
        "--force-webrtc-ip-handling-policy=disable_non_proxied_udp".into(),
        "--webrtc-ip-handling-policy=disable_non_proxied_udp".into(),
        format!("--disable-features={DISABLED_FEATURES}"),
        "--disable-background-networking".into(),
        "--disable-sync".into(),
        "--disable-extensions".into(),
        "--disable-gpu".into(),
        "--disable-dev-shm-usage".into(),
        "--no-first-run".into(),
        "--no-default-browser-check".into(),
        "--no-pings".into(),
        "--mute-audio".into(),
        "--autoplay-policy=user-gesture-required".into(),
        "--lang=ko-KR".into(),
        "--js-flags=--max-old-space-size=256".into(),
    ];
    if as_root {
        args.push("--no-sandbox".into());
    }
    args.push(url.into());

    args
}
