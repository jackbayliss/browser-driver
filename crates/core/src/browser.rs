use std::path::PathBuf;
use std::process::Stdio;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use anyhow::{Context as _, Result, bail};
use serde_json::json;
use tokio::io::{AsyncBufReadExt, BufReader};
use tokio::process::{Child, Command};
use tokio::sync::{Mutex, mpsc};
use tokio::task::JoinHandle;
use tokio::time::timeout;

use crate::Page;
use crate::connection::Connection;

/// Flags that switch off Chrome work a test never needs.
const QUIET_FLAGS: &[&str] = &[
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
    "--metrics-recording-only",
    "--mute-audio",
    "--password-store=basic",
    "--use-mock-keychain",
];

#[derive(Clone, Debug)]
pub struct LaunchOptions {
    pub executable: PathBuf,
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
            headless: true,
            args: vec!["--window-size=1920,1080".into()],
            pool_size: 2,
            animation_speed: 1.0,
        }
    }
}

fn default_chrome() -> PathBuf {
    PathBuf::from(if cfg!(windows) {
        r"C:\Program Files\Google\Chrome\Application\chrome.exe"
    } else if cfg!(target_os = "macos") {
        "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
    } else {
        "google-chrome"
    })
}

pub struct Browser {
    connection: Connection,
    child: Mutex<Child>,
    profile: PathBuf,
    pool: Pool,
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
        let nanos = SystemTime::now().duration_since(UNIX_EPOCH)?.as_nanos();
        let profile = std::env::temp_dir().join(format!("browser-driver-{}-{nanos}", std::process::id()));

        let mut command = Command::new(&options.executable);
        command
            .arg("--remote-debugging-port=0")
            .arg(format!("--user-data-dir={}", profile.display()))
            .args(QUIET_FLAGS);

        if options.headless {
            command.args(["--headless=new", "--disable-gpu", "--hide-scrollbars"]);
        }

        let mut child = command
            .args(&options.args)
            .arg("about:blank")
            .stdout(Stdio::null())
            .stderr(Stdio::piped())
            .kill_on_drop(true)
            .spawn()
            .with_context(|| format!("failed to start Chrome at {}", options.executable.display()))?;

        let mut lines = BufReader::new(child.stderr.take().expect("stderr is piped")).lines();

        let ws_url = timeout(Duration::from_secs(30), async {
            while let Some(line) = lines.next_line().await? {
                if let Some(url) = line.strip_prefix("DevTools listening on ") {
                    return Ok(url.trim().to_owned());
                }
            }

            bail!("Chrome exited before DevTools was ready")
        })
        .await
        .context("timed out waiting for Chrome to start")??;

        // Keep draining stderr so Chrome never blocks on a full pipe.
        tokio::spawn(async move { while let Ok(Some(_)) = lines.next_line().await {} });

        let connection = Connection::connect(&ws_url).await?;
        let pool = Pool::warm(&connection, options.pool_size, options.animation_speed);

        Ok(Self { connection, child: Mutex::new(child), profile, pool, animation_speed: options.animation_speed })
    }

    /// A page in its own isolated browser context, with no cookies or storage shared with any other.
    /// Comes from the pool when one is ready, so it's usually instant.
    pub async fn new_page(&self) -> Result<Page> {
        match self.pool.ready.lock().await.try_recv() {
            Ok(page) => Ok(page),
            Err(_) => Page::create(self.connection.clone(), self.animation_speed).await,
        }
    }

    /// Hands a finished page back. It's reset in the background (cookies and storage cleared,
    /// left on about:blank) and reused, keeping its warm renderer process and HTTP cache.
    pub fn release(&self, page: Page) {
        let sender = self.pool.sender.clone();

        tokio::spawn(async move {
            match page.reset().await {
                Ok(()) => drop(sender.send(page)),
                Err(_) => drop(page.close().await),
            }
        });
    }

    pub async fn close(&self) -> Result<()> {
        self.pool.warmers.iter().for_each(JoinHandle::abort);

        let _ = self.connection.call(None, "Browser.close", json!({})).await;
        let _ = timeout(Duration::from_secs(5), self.child.lock().await.wait()).await;
        let _ = std::fs::remove_dir_all(&self.profile);

        Ok(())
    }
}
