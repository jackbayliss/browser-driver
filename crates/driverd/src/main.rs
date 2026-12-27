//! The driver daemon: one Chrome, served to clients in any language over local TCP.
//!
//! Protocol v0: newline-delimited JSON. Each request is `{"id": 1, "cmd": "goto", "page": "p1", ...}`
//! and gets exactly one reply, `{"id": 1, "ok": true, "value": ...}` or `{"id": 1, "ok": false, "error": "..."}`.
//! A reply to a page's command also carries `"reports": [...]`: the strings the page has passed to
//! `__driverReport()` since its last reply, when there are any.
//! On start the daemon prints `listening 127.0.0.1:<port> driverd/<version>` on stdout. It exits when stdin closes,
//! so it never outlives the process that started it.
//!
//! `driverd serve [address]` instead starts a Chrome for each driverd that asks for one with `--url` or
//! BROWSER_DRIVER_URL, so that Chrome can run in a container of its own.

use std::collections::HashMap;
use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use anyhow::{Context as _, Result, bail};
use driver_core::{Browser, ClickOptions, DragTarget, LaunchOptions, Page, Step};
use serde_json::{Map, Value, json};
use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};
use tokio::net::{TcpListener, TcpStream};

/// The driver's version, shared by every crate in the workspace.
const VERSION: &str = env!("CARGO_PKG_VERSION");

#[tokio::main]
async fn main() -> Result<()> {
    if std::env::args().any(|arg| arg == "--version") {
        println!("driverd {VERSION}");
        return Ok(());
    }

    // `driverd serve` is what the Docker image runs.
    if std::env::args().nth(1).as_deref() == Some("serve") {
        let address = std::env::args().nth(2).unwrap_or_else(|| "127.0.0.1:9222".into());
        let listener = TcpListener::bind(&address).await.with_context(|| format!("could not listen on {address}"))?;
        println!("Ready for tests on {}", listener.local_addr()?);

        return driver_core::serve(listener, LaunchOptions::default().executable).await;
    }

    let browser = Arc::new(Browser::launch(options_from_args()?).await?);
    let listener = TcpListener::bind("127.0.0.1:0").await?;

    let mut stdout = tokio::io::stdout();
    stdout.write_all(format!("listening {} driverd/{VERSION}\n", listener.local_addr()?).as_bytes()).await?;
    stdout.flush().await?;

    let watchdog = Arc::clone(&browser);
    tokio::spawn(async move {
        let mut sink = Vec::new();
        let _ = tokio::io::stdin().read_to_end(&mut sink).await;
        let _ = watchdog.close().await;
        std::process::exit(0);
    });

    loop {
        let (stream, _) = listener.accept().await?;
        stream.set_nodelay(true)?;
        tokio::spawn(serve(Arc::clone(&browser), stream));
    }
}

fn options_from_args() -> Result<LaunchOptions> {
    let mut options = LaunchOptions::default();
    let mut args = std::env::args().skip(1);

    while let Some(arg) = args.next() {
        let mut value = || args.next().with_context(|| format!("{arg} needs a value"));

        match arg.as_str() {
            "--headed" => options.headless = false,
            "--url" => options.url = Some(value()?),
            "--chrome" => options.executable = PathBuf::from(value()?),
            "--pool" => options.pool_size = value()?.parse()?,
            "--animation-speed" => options.animation_speed = value()?.parse()?,
            "--window" => options.args.push(format!("--window-size={}", value()?)),
            "--chrome-arg" => options.args.push(value()?),
            _ => bail!("unknown option {arg}"),
        }
    }

    Ok(options)
}

/// Serves one client. Requests on a connection run in order; pages it opened are recycled when it goes.
async fn serve(browser: Arc<Browser>, stream: TcpStream) {
    let (reader, mut writer) = stream.into_split();
    let mut lines = BufReader::new(reader).lines();
    let mut pages: HashMap<String, Page> = HashMap::new();
    let mut next_page = 0u64;

    while let Ok(Some(line)) = lines.next_line().await {
        let (id, page, reply) = match serde_json::from_str::<Map<String, Value>>(&line) {
            Ok(request) => {
                let id = request.get("id").cloned().unwrap_or(Value::Null);
                let page = request.get("page").and_then(Value::as_str).map(str::to_owned);
                (id, page, handle(&browser, &mut pages, &mut next_page, request).await)
            }
            Err(error) => (Value::Null, None, Err(error.into())),
        };

        let mut response = match reply {
            Ok(value) => json!({ "id": id, "ok": true, "value": value }),
            Err(error) => json!({ "id": id, "ok": false, "error": format!("{error:#}") }),
        };

        // What the page reported since the last reply rides along with this one.
        if let Some(reports) = page.and_then(|page| pages.get(&page)).map(Page::take_reports).filter(|reports| !reports.is_empty()) {
            response["reports"] = json!(reports);
        }

        let mut bytes = response.to_string().into_bytes();
        bytes.push(b'\n');

        if writer.write_all(&bytes).await.is_err() {
            break;
        }
    }

    for (_, page) in pages.drain() {
        browser.release(page);
    }
}

async fn handle(browser: &Browser, pages: &mut HashMap<String, Page>, next_page: &mut u64, request: Map<String, Value>) -> Result<Value> {
    let cmd = request.get("cmd").and_then(Value::as_str).context("missing cmd")?;
    let string = |key: &str| request.get(key).and_then(Value::as_str).with_context(|| format!("{cmd} needs \"{key}\""));

    match cmd {
        "ping" => return Ok(json!("pong")),
        "newPage" => {
            let mut page = browser.new_page().await?;

            if let Some(ms) = request.get("timeout").and_then(Value::as_u64) {
                page.set_timeout(Duration::from_millis(ms));
            }

            *next_page += 1;
            let name = format!("p{next_page}");
            pages.insert(name.clone(), page);

            return Ok(json!(name));
        }
        _ => {}
    }

    let name = string("page")?;

    match cmd {
        "release" => {
            let page = pages.remove(name).with_context(|| format!("no page {name}"))?;

            // A popup is closed before answering, as the page that opened it is hidden until then.
            if page.is_popup() {
                page.close().await?;
            } else {
                browser.release(page);
            }
            return Ok(Value::Null);
        }
        "close" => {
            pages.remove(name).with_context(|| format!("no page {name}"))?.close().await?;
            return Ok(Value::Null);
        }
        "popup" => {
            let opener = pages.get_mut(name).with_context(|| format!("no page {name}"))?;

            if let Some(ms) = request.get("timeout").and_then(Value::as_u64) {
                opener.set_timeout(Duration::from_millis(ms));
            }

            let popup = browser.popup(opener).await?;
            *next_page += 1;
            let name = format!("p{next_page}");
            pages.insert(name.clone(), popup);

            return Ok(json!(name));
        }
        _ => {}
    }

    let page = pages.get_mut(name).with_context(|| format!("no page {name}"))?;

    // A client can wait longer or shorter than it asked to when it opened the page.
    if let Some(ms) = request.get("timeout").and_then(Value::as_u64) {
        page.set_timeout(Duration::from_millis(ms));
    }

    // Set by every command, so a recycled page never keeps the last client's.
    page.set_load_timeout(request.get("loadTimeout").and_then(Value::as_u64).map(Duration::from_millis));

    let page = &*page;

    // Only for whoever is watching: nothing in a test needs it.
    if browser.is_headed() && WATCHED.contains(&cmd) {
        tokio::time::sleep(WATCHING_PAUSE).await;
    }

    page.unless_crashed(act(page, cmd, &request)).await
}

/// The commands that a person watching sees happen, and how long they get to follow each one.
const WATCHED: &[&str] = &["goto", "back", "forward", "click", "drag", "fill", "keys", "batch"];
const WATCHING_PAUSE: Duration = Duration::from_millis(300);

/// Runs a command on the page it's for.
async fn act(page: &Page, cmd: &str, request: &Map<String, Value>) -> Result<Value> {
    let string = |key: &str| request.get(key).and_then(Value::as_str).with_context(|| format!("{cmd} needs \"{key}\""));

    // Commands that act on elements run in the main frame, or in the child frame named by id.
    let frame = request.get("frame").and_then(Value::as_str);

    Ok(match cmd {
        "goto" => page.goto(string("url")?).await.map(|_| Value::Null)?,
        "back" => page.back().await.map(|_| Value::Null)?,
        "forward" => page.forward().await.map(|_| Value::Null)?,
        "click" => {
            let options: ClickOptions = serde_json::from_value(Value::Object(request.clone()))?;
            page.click_in(frame, string("selector")?, &options).await.map(|_| Value::Null)?
        }
        "point" => match page.point_in(frame, string("selector")?).await? {
            Some((x, y)) => json!({ "x": x, "y": y }),
            None => Value::Null,
        },
        "drag" => {
            let target = match (request.get("target").and_then(Value::as_str), request.get("offset").and_then(Value::as_array)) {
                (Some(target), _) => DragTarget::Element(target.to_owned()),
                (None, Some(offset)) => DragTarget::Offset(
                    offset.first().and_then(Value::as_f64).unwrap_or_default(),
                    offset.get(1).and_then(Value::as_f64).unwrap_or_default(),
                ),
                _ => bail!("drag needs \"target\" or \"offset\""),
            };

            let modifiers = request.get("modifiers").and_then(Value::as_u64).unwrap_or_default() as u32;
            let (x, y) = page.drag_in(frame, string("selector")?, &target, modifiers).await?;

            json!({ "x": x, "y": y })
        }
        "fill" => page.fill_in(frame, string("selector")?, string("text")?).await.map(|_| Value::Null)?,
        "keys" => {
            let keys: Vec<driver_core::Keys> = serde_json::from_value(request.get("keys").cloned().unwrap_or_default())?;
            page.keys_in(frame, string("selector")?, &keys).await.map(|_| Value::Null)?
        }
        "run" => {
            let args = request.get("args").cloned().unwrap_or_else(|| json!([]));
            let read_only = request.get("readOnly").and_then(Value::as_bool).unwrap_or(true);
            page.run_in(frame, string("function")?, args, read_only).await?
        }
        "contentFrame" => json!(page.content_frame(frame, string("selector")?).await?),
        "setFiles" => {
            let files: Vec<String> = serde_json::from_value(request.get("files").cloned().unwrap_or_default())?;
            page.set_files(frame, string("selector")?, &files).await.map(|_| Value::Null)?
        }
        "grantPermissions" => {
            let permissions: Vec<String> = serde_json::from_value(request.get("permissions").cloned().unwrap_or_default())?;
            page.grant_permissions(&permissions, request.get("origin").and_then(Value::as_str)).await.map(|_| Value::Null)?
        }
        "batch" => {
            let steps: Vec<Step> = serde_json::from_value(request.get("steps").cloned().unwrap_or_default())?;
            page.batch(&steps).await.map(|_| Value::Null)?
        }
        "evaluate" => page.evaluate_in(frame, string("expression")?).await?,
        "dialog" => page.dialog().unwrap_or(Value::Null),
        "handleDialog" => {
            let accept = request.get("accept").and_then(Value::as_bool).unwrap_or(true);
            page.handle_dialog(accept, request.get("text").and_then(Value::as_str)).await.map(|_| Value::Null)?
        }
        "logs" => json!(page.take_logs()),
        "cdp" => page.cdp(string("method")?, request.get("params").cloned().unwrap_or_else(|| json!({}))).await?,
        "url" => json!(page.url().await?),
        "cookies" => json!(page.cookies().await?),
        "screenshot" => {
            let path = PathBuf::from(string("path")?);

            if let Some(parent) = path.parent() {
                std::fs::create_dir_all(parent)?;
            }

            std::fs::write(&path, page.screenshot().await?)?;
            json!(path)
        }
        _ => bail!("unknown command {cmd}"),
    })
}
