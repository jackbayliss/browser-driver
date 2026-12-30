use std::path::{Path, PathBuf};
use std::process::Stdio;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use anyhow::{Context as _, Result, bail};
use serde_json::json;
use tokio::io::{AsyncBufReadExt, BufReader};
use tokio::net::TcpStream;
use tokio::process::{Child, Command};
use tokio::sync::{Mutex, mpsc};
use tokio::task::JoinHandle;
use tokio::time::timeout;

use crate::Page;
use crate::connection::Connection;
use crate::remote::Remote;

/// How long Chrome has to start. It's usually well under a second, but the first start on a cold
/// machine reads all of Chrome from disk, and a busy Windows runner has taken over 30 seconds. One
/// that can't start exits, which is noticed at once, so only a frozen one waits this long.
const START_LIMIT: Duration = Duration::from_secs(120);

/// Flags that switch off Chrome work a test never needs.
const QUIET_FLAGS: &[&str] = &[
    // As Playwright does. The sandbox can't start as root, nor on Ubuntu 23.10+ for any Chrome
    // outside /opt/google/chrome (Chrome for Testing, setup-chrome), and tests load their own app.
    "--no-sandbox",
    "--no-first-run",
    "--no-default-browser-check",
    "--disable-extensions",
    "--disable-background-networking",
    "--disable-background-timer-throttling",
    "--disable-backgrounding-occluded-windows",
    "--disable-renderer-backgrounding",
    "--disable-component-update",
    "--disable-default-apps",
    "--disable-sync",
    "--disable-search-engine-choice-screen",
    // History moves load the page again rather than restoring a cached one, so they behave the
    // same every time and never bring back a document from the previous test.
    "--disable-back-forward-cache",
    // Every frame of a page shares its renderer, so cross-origin iframes (a payment form, an embed)
    // can be reached through the page's own session, and pages build faster with fewer processes.
    "--disable-site-isolation-trials",
    "--disable-features=IsolateOrigins,site-per-process",
    "--metrics-recording-only",
    "--mute-audio",
    "--password-store=basic",
    "--use-mock-keychain",
];

#[derive(Clone, Debug)]
pub struct LaunchOptions {
    pub executable: PathBuf,
    /// Where to have Chrome started instead, as `serve` does, rather than on this machine.
    pub url: Option<String>,
    pub headless: bool,
    pub args: Vec<String>,
    /// How many pages to build at launch. Building one costs well over 100 ms (a new context
    /// means a new renderer process), so tests take them pre-made and hand them back to reuse.
    pub pool_size: usize,
    /// How fast CSS animations and transitions play. Above 1.0 they finish sooner but still fire
    /// transitionend and animationend, so code waiting on them keeps working.
    pub animation_speed: f64,
}

impl Default for LaunchOptions {
    fn default() -> Self {
        Self {
            executable: std::env::var_os("DRIVER_CHROME").map(PathBuf::from).unwrap_or_else(default_chrome),
            url: std::env::var("BROWSER_DRIVER_URL").ok().filter(|url| !url.is_empty()),
            headless: true,
            args: vec!["--window-size=1920,1080".into()],
            pool_size: 2,
            animation_speed: 1.0,
        }
    }
}

/// The Chrome to launch when none is given: CHROME_PATH, as setup-chrome and Puppeteer set it,
/// then the usual install locations, then Chrome or Chromium on the PATH.
fn default_chrome() -> PathBuf {
    let installed = || -> Vec<PathBuf> {
        if cfg!(windows) {
            ["PROGRAMFILES", "PROGRAMFILES(X86)", "LOCALAPPDATA"]
                .iter()
                .filter_map(std::env::var_os)
                .map(|root| PathBuf::from(root).join(r"Google\Chrome\Application\chrome.exe"))
                .collect()
        } else if cfg!(target_os = "macos") {
            vec![
                "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome".into(),
                "/Applications/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing".into(),
                "/Applications/Chromium.app/Contents/MacOS/Chromium".into(),
            ]
        } else {
            ["google-chrome", "google-chrome-stable", "chrome", "chromium", "chromium-browser"]
                .iter()
                .flat_map(|name| {
                    std::env::split_paths(&std::env::var_os("PATH").unwrap_or_default()).map(move |dir| dir.join(name)).collect::<Vec<_>>()
                })
                .collect()
        }
    };

    std::env::var_os("CHROME_PATH")
        .map(PathBuf::from)
        .filter(|path| path.is_file())
        .or_else(|| installed().into_iter().find(|path| path.is_file()))
        .unwrap_or_else(|| PathBuf::from(if cfg!(windows) { "chrome.exe" } else { "google-chrome" }))
}

/// Chrome's flags: ours, then the caller's. Chrome reads only the last --disable-features, so
/// every one given is merged into a single flag, keeping ours alongside the caller's.
fn chrome_arguments(options: &LaunchOptions) -> Vec<String> {
    let headless: &[&str] = if options.headless { &["--headless=new", "--disable-gpu", "--hide-scrollbars"] } else { &[] };
    let mut disabled = Vec::new();
    let mut arguments = Vec::new();

    for argument in QUIET_FLAGS.iter().chain(headless).map(|flag| flag.to_string()).chain(options.args.iter().cloned()) {
        match argument.strip_prefix("--disable-features=") {
            Some(features) => disabled.extend(features.split(',').filter(|f| !f.is_empty()).map(str::to_owned)),
            None => arguments.push(argument),
        }
    }

    disabled.dedup();
    arguments.push(format!("--disable-features={}", disabled.join(",")));

    arguments
}

/// A running Chrome, with a profile of its own.
pub(crate) struct Chrome {
    child: Child,
    pub profile: PathBuf,
    /// Its DevTools websocket.
    pub url: String,
}

impl Chrome {
    pub async fn start(executable: &Path, args: &[String]) -> Result<Self> {
        // One process can start several at once, and some clocks are too coarse to tell them apart.
        static STARTED: AtomicU64 = AtomicU64::new(0);

        let nanos = SystemTime::now().duration_since(UNIX_EPOCH)?.as_nanos();
        let started = STARTED.fetch_add(1, Ordering::Relaxed);
        let profile = std::env::temp_dir().join(format!("browser-driver-{}-{nanos}-{started}", std::process::id()));

        let mut command = Command::new(executable);
        command.arg("--remote-debugging-port=0").arg(format!("--user-data-dir={}", profile.display())).args(args);

        // On Linux, Chrome takes its language from the environment and ignores --lang.
        if let Some(language) = args.iter().rev().find_map(|arg| arg.strip_prefix("--lang=")) {
            command.env("LANGUAGE", language.replace('-', "_"));
        }

        let mut child =
            command.arg("about:blank").stdout(Stdio::null()).stderr(Stdio::piped()).kill_on_drop(true).spawn().with_context(|| {
                format!(
                    "could not start Chrome at {}. Install Google Chrome or Chromium, or set BROWSER_DRIVER_CHROME to the browser to run",
                    executable.display()
                )
            })?;

        let mut lines = BufReader::new(child.stderr.take().expect("stderr is piped")).lines();

        let url = timeout(START_LIMIT, async {
            let mut said = Vec::new();

            while let Some(line) = lines.next_line().await? {
                if let Some(url) = line.strip_prefix("DevTools listening on ") {
                    return Ok(url.trim().to_owned());
                }

                said.push(line);
            }

            // Chrome's own last words say why, such as a missing library.
            let reason = said[said.len().saturating_sub(10)..].join("\n");

            if reason.contains("$DISPLAY") {
                bail!(
                    "Chrome has no screen to show its window on. In Docker, the browser image has one that you can watch: https://github.com/jackbayliss/browser-driver#docker\n{reason}"
                );
            }

            bail!("Chrome exited before DevTools was ready:\n{reason}")
        })
        .await
        .context("timed out waiting for Chrome to start")??;

        // Keep draining stderr so Chrome never blocks on a full pipe.
        tokio::spawn(async move { while let Ok(Some(_)) = lines.next_line().await {} });

        Ok(Self { child, profile, url })
    }

    /// The host and port of its DevTools websocket.
    pub fn address(&self) -> Result<&str> {
        self.url
            .strip_prefix("ws://")
            .and_then(|rest| rest.split('/').next())
            .with_context(|| format!("unexpected DevTools URL {}", self.url))
    }

    /// Gives Chrome a moment to close, once it's been asked to.
    pub async fn stop(&mut self) {
        let _ = timeout(Duration::from_secs(5), self.child.wait()).await;
        self.kill().await;
    }

    pub async fn kill(&mut self) {
        let _ = self.child.kill().await;
        let _ = std::fs::remove_dir_all(&self.profile);
    }
}

pub struct Browser {
    connection: Connection,
    /// Chrome's process, unless it's running somewhere else.
    chrome: Mutex<Option<Chrome>>,
    pool: Pool,
    headless: bool,
    animation_speed: f64,
}

/// Pages ready to hand out: built at launch, then recycled. Building a page means a new browser
/// context and a new renderer process; resetting one that's finished with costs a fraction of that.
struct Pool {
    sender: mpsc::UnboundedSender<Page>,
    ready: Mutex<mpsc::UnboundedReceiver<Page>>,
    warmers: Vec<JoinHandle<()>>,
}

impl Pool {
    fn warm(connection: &Connection, size: usize, animation_speed: f64) -> Self {
        let (sender, ready) = mpsc::unbounded_channel();

        let warmers = (0..size)
            .map(|_| {
                let (connection, sender) = (connection.clone(), sender.clone());

                tokio::spawn(async move {
                    if let Ok(page) = Page::create(connection, animation_speed).await {
                        let _ = sender.send(page);
                    }
                })
            })
            .collect();

        Self { sender, ready: Mutex::new(ready), warmers }
    }
}

impl Browser {
    pub async fn launch(options: LaunchOptions) -> Result<Self> {
        let args = chrome_arguments(&options);

        let (chrome, connection) = match &options.url {
            Some(url) => {
                let (remote, stream, devtools) = Remote::launch(url, &args).await?;

                (None, Connection::connect(stream, &devtools, Some(remote)).await?)
            }
            None => {
                let chrome = Chrome::start(&options.executable, &args).await?;
                let stream = TcpStream::connect(chrome.address()?).await?;
                stream.set_nodelay(true)?;

                let connection = Connection::connect(stream, &chrome.url, None).await?;

                (Some(chrome), connection)
            }
        };

        let pool = Pool::warm(&connection, options.pool_size, options.animation_speed);

        Ok(Self { connection, chrome: Mutex::new(chrome), pool, headless: options.headless, animation_speed: options.animation_speed })
    }

    /// A page in its own isolated browser context, with no cookies or storage shared with any other.
    /// Comes from the pool when one is ready, so it's usually instant.
    pub async fn new_page(&self) -> Result<Page> {
        let page = match self.ready_page().await {
            Some(page) => page,
            None => Page::create(self.connection.clone(), self.animation_speed).await?,
        };

        // Each page has its own window, and the last test's would be left on top of this one's.
        if !self.headless {
            page.bring_to_front().await?;
        }

        Ok(page)
    }

    /// Waits for a window or tab that the page opened, to drive it too.
    pub async fn popup(&self, opener: &Page) -> Result<Page> {
        opener.popup(self.animation_speed).await
    }

    /// Whether Chrome's window is showing, for a person to watch.
    pub fn is_headed(&self) -> bool {
        !self.headless
    }

    /// A page from the pool, passing over any that crashed while it waited there.
    async fn ready_page(&self) -> Option<Page> {
        let mut ready = self.pool.ready.lock().await;

        while let Ok(page) = ready.try_recv() {
            if !page.has_crashed() {
                return Some(page);
            }

            drop(page.close().await);
        }

        None
    }

    /// Hands a finished page back. It's reset in the background (cookies and storage cleared,
    /// left on about:blank) and reused, keeping its warm renderer process and HTTP cache.
    pub fn release(&self, page: Page) {
        let sender = self.pool.sender.clone();

        tokio::spawn(async move {
            if page.is_popup() {
                return drop(page.close().await);
            }

            match page.unless_crashed(page.reset()).await {
                Ok(()) => drop(sender.send(page)),
                Err(_) => drop(page.close().await),
            }
        });
    }

    pub async fn close(&self) -> Result<()> {
        self.pool.warmers.iter().for_each(JoinHandle::abort);

        let _ = self.connection.call(None, "Browser.close", json!({})).await;

        if let Some(chrome) = self.chrome.lock().await.as_mut() {
            chrome.stop().await;
        }

        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn merges_every_disable_features_flag_into_one() {
        let options = LaunchOptions { args: vec!["--disable-features=Translate".into(), "--lang=nl".into()], ..LaunchOptions::default() };
        let arguments = chrome_arguments(&options);
        let disabled: Vec<_> = arguments.iter().filter(|a| a.starts_with("--disable-features=")).collect();

        assert_eq!(disabled, ["--disable-features=IsolateOrigins,site-per-process,Translate"]);
        assert!(arguments.contains(&"--lang=nl".to_owned()));
    }
}
