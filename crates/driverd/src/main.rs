//! The driver daemon: one Chrome, served to clients in any language over local TCP.
//!
//! Protocol v0: newline-delimited JSON. Each request is `{"id": 1, "cmd": "goto", "page": "p1", ...}`
//! and gets exactly one reply, `{"id": 1, "ok": true, "value": ...}` or `{"id": 1, "ok": false, "error": "..."}`.
//! On start the daemon prints `listening 127.0.0.1:<port>` on stdout. It exits when stdin closes,
//! so it never outlives the process that started it.

use std::collections::HashMap;
use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use anyhow::{Context as _, Result, bail};
use driver_core::{Browser, LaunchOptions, Page, Step};
use serde_json::{Map, Value, json};
use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};
use tokio::net::{TcpListener, TcpStream};

#[tokio::main]
async fn main() -> Result<()> {
    let browser = Arc::new(Browser::launch(options_from_args()?).await?);
    let listener = TcpListener::bind("127.0.0.1:0").await?;

    let mut stdout = tokio::io::stdout();
    stdout.write_all(format!("listening {}\n", listener.local_addr()?).as_bytes()).await?;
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
        let (id, reply) = match serde_json::from_str::<Map<String, Value>>(&line) {
            Ok(request) => {
                let id = request.get("id").cloned().unwrap_or(Value::Null);
                (id, handle(&browser, &mut pages, &mut next_page, request).await)
            }
            Err(error) => (Value::Null, Err(error.into())),
        };

        let response = match reply {
            Ok(value) => json!({ "id": id, "ok": true, "value": value }),
            Err(error) => json!({ "id": id, "ok": false, "error": format!("{error:#}") }),
        };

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
            browser.release(pages.remove(name).with_context(|| format!("no page {name}"))?);
            return Ok(Value::Null);
        }
        "close" => {
            pages.remove(name).with_context(|| format!("no page {name}"))?.close().await?;
            return Ok(Value::Null);
        }
        _ => {}
    }

    let page = pages.get(name).with_context(|| format!("no page {name}"))?;

    Ok(match cmd {
        "goto" => page.goto(string("url")?).await.map(|_| Value::Null)?,
        "back" => page.back().await.map(|_| Value::Null)?,
        "forward" => page.forward().await.map(|_| Value::Null)?,
        "click" => page.click(string("selector")?).await.map(|_| Value::Null)?,
        "fill" => page.fill(string("selector")?, string("text")?).await.map(|_| Value::Null)?,
        "keys" => {
            let keys: Vec<driver_core::Keys> = serde_json::from_value(request.get("keys").cloned().unwrap_or_default())?;
            page.keys(string("selector")?, &keys).await.map(|_| Value::Null)?
        }
        "run" => {
            let args = request.get("args").cloned().unwrap_or_else(|| json!([]));
            let read_only = request.get("readOnly").and_then(Value::as_bool).unwrap_or(true);
            page.run(string("function")?, args, read_only).await?
        }
        "batch" => {
            let steps: Vec<Step> = serde_json::from_value(request.get("steps").cloned().unwrap_or_default())?;
            page.batch(&steps).await.map(|_| Value::Null)?
        }
        "evaluate" => page.evaluate(string("expression")?).await?,
        "dialog" => page.dialog().unwrap_or(Value::Null),
        "handleDialog" => {
            let accept = request.get("accept").and_then(Value::as_bool).unwrap_or(true);
            page.handle_dialog(accept, request.get("text").and_then(Value::as_str)).await.map(|_| Value::Null)?
        }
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
