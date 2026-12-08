use std::collections::HashSet;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use anyhow::{Context as _, Result, anyhow, bail};
use serde::Serialize;
use serde_json::{Value, json};
use tokio::sync::{broadcast, watch};
use tokio::task::JoinHandle;
use tokio::time::timeout;

use crate::connection::Connection;

const RUNTIME: &str = include_str!("../../../runtime/runtime.js");

/// Errors that mean the page navigated underneath a command, rather than the command failing.
const NAVIGATION_ERRORS: &[&str] = &[
    "Execution context was destroyed",
    "Cannot find default execution context",
    "Inspected target navigated or closed",
    "driver runtime missing",
];

#[derive(Clone, Copy, Debug, Default)]
struct LoadState {
    loads: u64,
    loading: bool,
}

/// One step of a batch. A batch runs entirely inside the page in a single round trip.
#[derive(Clone, Debug, Serialize)]
#[serde(tag = "op", rename_all = "snake_case")]
pub enum Step {
    Click { selector: String },
    Fill { selector: String, text: String },
    ExpectText { selector: String, text: String },
    ExpectContains { selector: String, text: String },
    ExpectCount { selector: String, count: usize },
    ExpectVisible { selector: String },
    ExpectGone { selector: String },
}

impl Step {
    pub fn click(selector: impl Into<String>) -> Self {
        Self::Click { selector: selector.into() }
    }

    pub fn fill(selector: impl Into<String>, text: impl Into<String>) -> Self {
        Self::Fill { selector: selector.into(), text: text.into() }
    }

    pub fn expect_text(selector: impl Into<String>, text: impl Into<String>) -> Self {
        Self::ExpectText { selector: selector.into(), text: text.into() }
    }

    pub fn expect_contains(selector: impl Into<String>, text: impl Into<String>) -> Self {
        Self::ExpectContains { selector: selector.into(), text: text.into() }
    }

    pub fn expect_count(selector: impl Into<String>, count: usize) -> Self {
        Self::ExpectCount { selector: selector.into(), count }
    }

    pub fn expect_visible(selector: impl Into<String>) -> Self {
        Self::ExpectVisible { selector: selector.into() }
    }

    pub fn expect_gone(selector: impl Into<String>) -> Self {
        Self::ExpectGone { selector: selector.into() }
    }

    fn is_expectation(&self) -> bool {
        !matches!(self, Self::Click { .. } | Self::Fill { .. })
    }
}

pub struct Page {
    connection: Connection,
    session_id: Arc<str>,
    context_id: String,
    load: watch::Receiver<LoadState>,
    origins: Arc<Mutex<HashSet<String>>>,
    frozen: AtomicBool,
    listener: JoinHandle<()>,
    timeout_ms: u64,
}

impl Page {
    pub(crate) async fn create(connection: Connection, animation_speed: f64) -> Result<Self> {
        let context = connection.call(None, "Target.createBrowserContext", json!({ "disposeOnDetach": true })).await?;
        let context_id = context["browserContextId"].as_str().context("no browserContextId")?.to_owned();

        let target = connection
            .call(None, "Target.createTarget", json!({ "url": "about:blank", "browserContextId": context_id }))
            .await?;
        let target_id = target["targetId"].as_str().context("no targetId")?.to_owned();

        let attached = connection
            .call(None, "Target.attachToTarget", json!({ "targetId": target_id, "flatten": true }))
            .await?;
        let session_id: Arc<str> = attached["sessionId"].as_str().context("no sessionId")?.into();

        let (state, load) = watch::channel(LoadState::default());
        let origins = Arc::default();
        let listener = tokio::spawn(track_loads(connection.events(), session_id.clone(), target_id, state, Arc::clone(&origins)));

        let session = Some(&*session_id);
        tokio::try_join!(
            connection.call(session, "Page.enable", json!({})),
            connection.call(session, "Page.addScriptToEvaluateOnNewDocument", json!({ "source": RUNTIME })),
            connection.call(session, "Runtime.evaluate", json!({ "expression": RUNTIME })),
            connection.call(session, "Animation.enable", json!({})),
            connection.call(session, "Animation.setPlaybackRate", json!({ "playbackRate": animation_speed })),
        )?;

        Ok(Self { connection, session_id, context_id, load, origins, frozen: AtomicBool::new(false), listener, timeout_ms: 5_000 })
    }

    /// How long waits and expectations hold out before failing. Defaults to 5 seconds.
    pub fn set_timeout(&mut self, timeout: Duration) {
        self.timeout_ms = timeout.as_millis() as u64;
    }

    pub async fn goto(&self, url: &str) -> Result<()> {
        let before = self.load.borrow().loads;
        let mut load = self.load.clone();

        let navigate = self.call("Page.navigate", json!({ "url": url }));

        // A recycled page was frozen on its last document; thaw it in the same round trip as the navigation.
        let result = if self.frozen.swap(false, Ordering::Relaxed) {
            tokio::try_join!(self.call("Emulation.setScriptExecutionDisabled", json!({ "value": false })), navigate)?.1
        } else {
            navigate.await?
        };

        if let Some(error) = result.get("errorText").and_then(Value::as_str) {
            bail!("navigating to {url} failed: {error}");
        }

        timeout(self.timeout(), load.wait_for(|state| state.loads > before && !state.loading))
            .await
            .with_context(|| format!("timed out waiting for {url} to load"))??;

        Ok(())
    }

    /// Clicks with real, trusted mouse events once the element is visible, enabled, still and uncovered.
    pub async fn click(&self, selector: &str) -> Result<()> {
        let point = self.runtime("point", json!([selector, self.timeout_ms]), true).await?;
        let (x, y) = (&point["x"], &point["y"]);

        let moved = json!({ "type": "mouseMoved", "x": x, "y": y });
        let pressed = json!({ "type": "mousePressed", "x": x, "y": y, "button": "left", "clickCount": 1 });
        let released = json!({ "type": "mouseReleased", "x": x, "y": y, "button": "left", "clickCount": 1 });

        tokio::try_join!(
            self.call("Input.dispatchMouseEvent", moved),
            self.call("Input.dispatchMouseEvent", pressed),
            self.call("Input.dispatchMouseEvent", released),
        )?;

        Ok(())
    }

    /// Replaces the field's contents with trusted text input.
    pub async fn fill(&self, selector: &str, text: &str) -> Result<()> {
        self.runtime("focus", json!([selector, self.timeout_ms]), true).await?;

        if text.is_empty() {
            self.call("Input.dispatchKeyEvent", json!({ "type": "keyDown", "key": "Delete", "code": "Delete", "windowsVirtualKeyCode": 46 })).await?;
            self.call("Input.dispatchKeyEvent", json!({ "type": "keyUp", "key": "Delete", "code": "Delete", "windowsVirtualKeyCode": 46 })).await?;
        } else {
            self.call("Input.insertText", json!({ "text": text })).await?;
        }

        Ok(())
    }

    pub async fn expect_text(&self, selector: &str, text: &str) -> Result<()> {
        self.runtime("text", json!([selector, text, false, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_contains(&self, selector: &str, text: &str) -> Result<()> {
        self.runtime("text", json!([selector, text, true, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_count(&self, selector: &str, count: usize) -> Result<()> {
        self.runtime("count", json!([selector, count, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_visible(&self, selector: &str) -> Result<()> {
        self.runtime("visible", json!([selector, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_gone(&self, selector: &str) -> Result<()> {
        self.runtime("gone", json!([selector, self.timeout_ms]), true).await.map(drop)
    }

    /// Runs every step inside the page in one round trip. Clicks and fills are synthetic events.
    ///
    /// A batch of expectations only is retried if a navigation lands mid-batch. A batch with
    /// actions that ends by submitting a form or following a link destroys its own page as it
    /// finishes; that navigation counts as success, and the next command waits for the new page.
    pub async fn batch(&self, steps: &[Step]) -> Result<()> {
        let read_only = steps.iter().all(Step::is_expectation);

        match self.runtime("batch", json!([steps, self.timeout_ms]), read_only).await {
            Err(error) if !read_only && is_navigation(&error.to_string()) => self.settle().await,
            result => result.map(drop),
        }
    }

    /// Every cookie the page can see, across all origins, as CDP returns them.
    pub async fn cookies(&self) -> Result<Vec<Value>> {
        let result = self.call("Network.getAllCookies", json!({})).await?;

        Ok(result["cookies"].as_array().cloned().unwrap_or_default())
    }

    /// Evaluates a JavaScript expression and returns its value, awaiting it if it's a promise.
    pub async fn evaluate(&self, expression: &str) -> Result<Value> {
        let result = self
            .call("Runtime.evaluate", json!({ "expression": expression, "awaitPromise": true, "returnByValue": true }))
            .await?;

        match result.get("exceptionDetails") {
            Some(details) => Err(anyhow!(describe_exception(details))),
            None => Ok(result.pointer("/result/value").cloned().unwrap_or(Value::Null)),
        }
    }

    /// Leaves the page as good as new for the next test, which starts with goto(): the old
    /// document is frozen (no scripts, no loading) rather than navigated away from, which would
    /// cost a renderer swap each way, and the cookies and storage of every origin it visited are
    /// cleared. Its renderer process and HTTP cache stay warm.
    pub(crate) async fn reset(&self) -> Result<()> {
        tokio::try_join!(
            self.call("Emulation.setScriptExecutionDisabled", json!({ "value": true })),
            self.call("Page.stopLoading", json!({})),
        )?;
        self.frozen.store(true, Ordering::Relaxed);

        let origins: Vec<String> = self.origins.lock().unwrap().drain().collect();
        let clear_origins = futures_util::future::try_join_all(origins.iter().map(|origin| {
            self.call("Storage.clearDataForOrigin", json!({ "origin": origin, "storageTypes": "all" }))
        }));

        tokio::try_join!(self.call("Network.clearBrowserCookies", json!({})), clear_origins)?;

        Ok(())
    }

    pub async fn close(self) -> Result<()> {
        self.listener.abort();
        self.connection
            .call(None, "Target.disposeBrowserContext", json!({ "browserContextId": self.context_id }))
            .await
            .map(drop)
    }

    /// Calls a runtime function. Read-only calls are retried when a navigation destroys the page mid-call.
    async fn runtime(&self, function: &str, args: Value, retry_on_navigation: bool) -> Result<Value> {
        let expression = format!(
            "(globalThis.__driver ?? (() => {{ throw new Error('driver runtime missing') }})()).{function}(...{args})"
        );

        loop {
            match self.evaluate(&expression).await {
                Err(error) if retry_on_navigation && is_navigation(&error.to_string()) => self.settle().await?,
                result => return result,
            }
        }
    }

    /// Waits for any in-flight navigation to finish loading.
    async fn settle(&self) -> Result<()> {
        let mut load = self.load.clone();

        timeout(self.timeout(), load.wait_for(|state| !state.loading))
            .await
            .context("timed out waiting for the page to load")??;

        Ok(())
    }

    async fn call(&self, method: &str, params: Value) -> Result<Value> {
        self.connection.call(Some(&self.session_id), method, params).await
    }

    fn timeout(&self) -> Duration {
        Duration::from_millis(self.timeout_ms)
    }
}

/// Follows main-frame navigations so commands know when a page has finished loading.
async fn track_loads(
    mut events: broadcast::Receiver<crate::connection::Event>,
    session_id: Arc<str>,
    main_frame_id: String,
    state: watch::Sender<LoadState>,
    origins: Arc<Mutex<HashSet<String>>>,
) {
    loop {
        let event = match events.recv().await {
            Ok(event) => event,
            Err(broadcast::error::RecvError::Lagged(_)) => continue,
            Err(broadcast::error::RecvError::Closed) => return,
        };

        if event.session_id.as_deref() != Some(&*session_id) {
            continue;
        }

        match event.method.as_str() {
            "Page.frameStartedLoading" if event.params["frameId"] == main_frame_id.as_str() => {
                state.send_modify(|state| state.loading = true);
            }
            "Page.frameNavigated" => {
                if let Some(origin) = event.params.pointer("/frame/securityOrigin").and_then(Value::as_str) {
                    if origin.starts_with("http") {
                        origins.lock().unwrap().insert(origin.to_owned());
                    }
                }
            }
            "Page.loadEventFired" => state.send_modify(|state| {
                state.loads += 1;
                state.loading = false;
            }),
            _ => {}
        }
    }
}

fn is_navigation(message: &str) -> bool {
    NAVIGATION_ERRORS.iter().any(|error| message.contains(error))
}

fn describe_exception(details: &Value) -> String {
    details
        .pointer("/exception/description")
        .or_else(|| details.get("text"))
        .and_then(Value::as_str)
        .unwrap_or("JavaScript exception")
        .to_owned()
}
