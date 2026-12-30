use std::collections::{HashMap, HashSet};
use std::sync::atomic::{AtomicBool, AtomicI64, Ordering};
use std::sync::{Arc, LazyLock, Mutex};
use std::time::Duration;

use anyhow::{Context as _, Result, anyhow, bail};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tokio::sync::{broadcast, watch};
use tokio::task::JoinHandle;
use tokio::time::timeout;

use crate::connection::Connection;
use crate::keys::{self, Keys};

/// The script injected into every page: the core runtime, with its Playwright half (for the Pest
/// adapter) spliced in where runtime.js marks the place.
static RUNTIME: LazyLock<String> = LazyLock::new(|| {
    include_str!("../../../runtime/runtime.js").replacen("/* @playwright */", include_str!("../../../runtime/playwright.js"), 1)
});

/// Errors that mean the page navigated underneath a command, rather than the command failing.
const NAVIGATION_ERRORS: &[&str] = &[
    "Execution context was destroyed",
    "Cannot find default execution context",
    "Inspected target navigated or closed",
    "driver runtime missing",
];

/// The function every frame of a page can call to send the driver a string, which it keeps for
/// the client to collect with take_reports(), even across navigations.
pub const REPORT_BINDING: &str = "__driverReport";

/// The error Chrome gives for an execution context that's gone, as a frame's is when it navigates.
const STALE_CONTEXT: &str = "Cannot find context with specified id";

/// How a click is made: which button, how many presses (2 for a double click), and which
/// modifier keys are held (Alt 1, Control 2, Meta 4, Shift 8, as CDP counts them).
#[derive(Clone, Debug, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct ClickOptions {
    pub button: String,
    pub click_count: u32,
    pub modifiers: u32,
}

impl Default for ClickOptions {
    fn default() -> Self {
        Self { button: "left".into(), click_count: 1, modifiers: 0 }
    }
}

/// Where a drag ends: on another element, or a distance from where it started.
#[derive(Clone, Debug)]
pub enum DragTarget {
    Element(String),
    Offset(f64, f64),
}

/// How many moves a drag makes on its way, so drag handlers see the pointer travel rather than jump.
const DRAG_STEPS: u32 = 5;

/// How long a drag holds over its target before letting go, as a hand does. SortableJS ignores
/// drag-over for 30ms after each move it makes, and in fallback mode checks what's under the
/// pointer on a 50ms interval, so a release any sooner is missed.
const DRAG_HOLD_MS: u64 = 120;

/// How far the pointer travels before Chrome starts a native drag, if one is going to start.
const DRAG_THRESHOLD: f64 = 5.0;

#[derive(Clone, Copy, Debug, Default)]
struct LoadState {
    loads: u64,
    loading: bool,
    /// Same-document navigations: history.pushState, fragments, and history moves between them.
    within_document: u64,
    /// Whether the navigation in progress has committed a new document yet.
    committed: bool,
    /// Navigations that stopped without a new document, such as a download or a 204.
    abandoned: u64,
}

/// One step of a batch. A batch runs entirely inside the page in a single round trip.
#[derive(Clone, Debug, Serialize, Deserialize)]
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
    main_frame_id: String,
    load: watch::Receiver<LoadState>,
    url: Arc<Mutex<String>>,
    origins: Arc<Mutex<HashSet<String>>>,
    frozen: AtomicBool,
    /// The first history entry that belongs to this test. Before it is about:blank on a new page,
    /// or the last test's frozen document on a recycled one, and neither should come back.
    history_start: AtomicI64,
    /// The JavaScript dialog (alert, confirm, prompt) open on the page, as Chrome announced it.
    dialog: watch::Receiver<Option<Value>>,
    /// Whether Chrome lost the page's process, which nothing sent to it survives.
    crashed: watch::Receiver<bool>,
    listener: JoinHandle<()>,
    timeout_ms: u64,
    /// How long a document has to load, when that's not the same as everything else.
    load_timeout: Option<Duration>,
    /// The main-world execution context of every frame, by frame id, kept up to date from events.
    contexts: watch::Receiver<HashMap<String, i64>>,
    /// A window or tab that another page opened. It shares that page's context, so it's closed
    /// by itself and never used again.
    popup: bool,
}

impl Page {
    pub(crate) async fn create(connection: Connection, animation_speed: f64) -> Result<Self> {
        let context = connection.call(None, "Target.createBrowserContext", json!({ "disposeOnDetach": true })).await?;
        let context_id = context["browserContextId"].as_str().context("no browserContextId")?.to_owned();

        let target = connection.call(None, "Target.createTarget", json!({ "url": "about:blank", "browserContextId": context_id })).await?;
        let target_id = target["targetId"].as_str().context("no targetId")?.to_owned();

        Self::attach(connection, context_id, target_id, animation_speed).await
    }

    /// Takes on a window or tab as a page, with the runtime in it.
    async fn attach(connection: Connection, context_id: String, target_id: String, animation_speed: f64) -> Result<Self> {
        let attached = connection.call(None, "Target.attachToTarget", json!({ "targetId": target_id, "flatten": true })).await?;
        let session_id: Arc<str> = attached["sessionId"].as_str().context("no sessionId")?.into();

        let (state, load) = watch::channel(LoadState::default());
        let (dialog_state, dialog) = watch::channel(None);
        let (crash_state, crashed) = watch::channel(false);
        let (url, origins) = (Arc::default(), Arc::default());
        let (frame_contexts, contexts) = watch::channel(HashMap::new());
        let listener = tokio::spawn(track_loads(
            connection.events(),
            session_id.clone(),
            target_id.clone(),
            state,
            dialog_state,
            crash_state,
            Arc::clone(&url),
            Arc::clone(&origins),
            frame_contexts,
        ));

        let session = Some(&*session_id);
        tokio::try_join!(
            connection.call(session, "Inspector.enable", json!({})),
            connection.call(session, "Page.enable", json!({})),
            connection.call(session, "Page.addScriptToEvaluateOnNewDocument", json!({ "source": &*RUNTIME })),
            connection.call(session, "Runtime.evaluate", json!({ "expression": &*RUNTIME })),
            connection.call(session, "Animation.enable", json!({})),
            connection.call(session, "Animation.setPlaybackRate", json!({ "playbackRate": animation_speed })),
            connection.call(session, "Runtime.enable", json!({})),
            connection.call(session, "Runtime.addBinding", json!({ "name": REPORT_BINDING })),
        )?;

        Ok(Self {
            connection,
            session_id,
            context_id,
            main_frame_id: target_id,
            load,
            url,
            origins,
            frozen: AtomicBool::new(false),
            history_start: AtomicI64::new(1),
            dialog,
            crashed,
            listener,
            timeout_ms: 5_000,
            load_timeout: None,
            contexts,
            popup: false,
        })
    }

    /// How long waits and expectations hold out before failing. Defaults to 5 seconds.
    pub fn set_timeout(&mut self, timeout: Duration) {
        self.timeout_ms = timeout.as_millis() as u64;
    }

    /// How long a document has to load, or None for as long as any other wait. WebDriver keeps the
    /// two apart: finding a button should fail soon, but a page is only slow.
    pub fn set_load_timeout(&mut self, timeout: Option<Duration>) {
        self.load_timeout = timeout;
    }

    fn load_timeout(&self) -> Duration {
        self.load_timeout.unwrap_or_else(|| self.timeout())
    }

    pub async fn goto(&self, url: &str) -> Result<()> {
        let before = *self.load.borrow();
        let mut load = self.load.clone();

        // A recycled page was frozen on its last document. It's thawed before the navigation, not in
        // the same round trip: Chrome could start on the new document first, and leave its scripts out.
        let thawing = self.frozen.swap(false, Ordering::Relaxed);

        if thawing {
            self.call("Emulation.setScriptExecutionDisabled", json!({ "value": false })).await?;
        }

        let result = self.call("Page.navigate", json!({ "url": url })).await?;

        if let Some(error) = result.get("errorText").and_then(Value::as_str) {
            bail!("navigating to {url} failed: {error}");
        }

        // Going to a fragment of the document already here only scrolls, so there's no load to wait
        // for. A recycled page's document is the last test's, though, so that one is loaded again.
        let same_document = result.get("loaderId").is_none();

        if same_document && thawing {
            self.call("Page.reload", json!({})).await?;
        }

        let jumped = same_document && !thawing;

        timeout(
            self.load_timeout(),
            load.wait_for(|state| match jumped {
                true => state.within_document > before.within_document,
                false => state.loads > before.loads && !state.loading,
            }),
        )
        .await
        .with_context(|| format!("timed out waiting for {url} to load"))??;

        // The frozen document stays behind in history, unless this visit was to the same URL,
        // which takes over its entry. Either way, this test's history starts here.
        if thawing {
            let history = self.call("Page.getNavigationHistory", json!({})).await?;
            self.history_start.store(history["currentIndex"].as_i64().unwrap_or(1), Ordering::Relaxed);
        }

        Ok(())
    }

    /// Clicks with real, trusted mouse events once the element is visible, enabled, still and uncovered.
    /// If the click submits a form or follows a link, waits for the new page to load.
    pub async fn click(&self, selector: &str) -> Result<()> {
        self.click_in(None, selector, &ClickOptions::default()).await
    }

    /// Clicks an element of the given frame (the main frame when None), with any button, count
    /// and modifiers.
    pub async fn click_in(&self, frame: Option<&str>, selector: &str, options: &ClickOptions) -> Result<()> {
        // An option was chosen in the page rather than clicked.
        let Some((x, y)) = self.point_in(frame, selector).await? else {
            return Ok(());
        };

        let mut input =
            vec![self.send("Input.dispatchMouseEvent", json!({ "type": "mouseMoved", "x": x, "y": y, "modifiers": options.modifiers }))];

        for count in 1..=options.click_count.max(1) {
            for kind in ["mousePressed", "mouseReleased"] {
                input.push(self.send(
                    "Input.dispatchMouseEvent",
                    json!({ "type": kind, "x": x, "y": y, "button": options.button, "clickCount": count, "modifiers": options.modifiers }),
                ));
            }
        }

        let mut events = self.connection.events();
        let before = *self.load.borrow();

        if self.unless_dialog(futures_util::future::try_join_all(input)).await?.is_none() {
            return Ok(());
        }

        self.follow_navigation(&mut events, before, || format!("clicking {selector}")).await
    }

    /// The viewport point to click the element at, once it's clickable, or None for an option,
    /// which is chosen in the page instead. An element in a child frame is placed by its frame.
    pub async fn point_in(&self, frame: Option<&str>, selector: &str) -> Result<Option<(f64, f64)>> {
        let point = self.run_in(frame, "point", json!([selector, self.timeout_ms, frame.is_some()]), true).await?;

        if point["chosen"].as_bool() == Some(true) {
            return Ok(None);
        }

        let (mut x, mut y) = (point["x"].as_f64().unwrap_or_default(), point["y"].as_f64().unwrap_or_default());

        if let Some(frame) = frame {
            let (left, top) = self.frame_origin(frame).await?;
            x += left;
            y += top;
        }

        Ok(Some((x, y)))
    }

    /// Drags the element to the target with trusted input, returning where the pointer ends up.
    ///
    /// It's pressed, moved in steps and released, as a hand would. If that begins a native HTML5
    /// drag (a `draggable` element, or SortableJS out of fallback mode), Chrome hands the drag over
    /// and the rest of it is sent as drag events, each one handled before the next, as Playwright
    /// does. Mouse moves sent together would be merged into a single dragover, and the drop would
    /// land on whatever was under the pointer when the page last looked.
    pub async fn drag_in(&self, frame: Option<&str>, selector: &str, target: &DragTarget, modifiers: u32) -> Result<(f64, f64)> {
        // A dragstart from before this drag mustn't be taken for one it begins.
        self.run_in(frame, "dragStarted", json!([]), true).await?;

        // Finding a point scrolls its element on screen, moving everything else, so the points are
        // found one at a time: the target first, so the source is found where it ends up, then the
        // target again where the source left it. Found together, a target below the fold would
        // scroll the source away and the press would land on whatever moved under it.
        if let DragTarget::Element(target) = target {
            self.point_in(frame, target).await?;
        }

        let from = self.point_in(frame, selector).await?.with_context(|| format!("{selector} can't be dragged"))?;
        let to = match target {
            DragTarget::Element(target) => {
                self.point_in(frame, target).await?.with_context(|| format!("{target} can't be dragged onto"))?
            }
            DragTarget::Offset(x, y) => (from.0 + x, from.1 + y),
        };

        tokio::try_join!(
            self.send("Input.dispatchMouseEvent", json!({ "type": "mouseMoved", "x": from.0, "y": from.1, "modifiers": modifiers })),
            self.send("Input.dispatchMouseEvent", mouse_drag("mousePressed", from, modifiers)),
        )?;

        // Only something draggable once it's pressed (SortableJS makes its items so on mousedown)
        // can begin a native drag. Anything else is dragged with the mouse alone, as ChromeDriver
        // drags it, so the text it passes over isn't selected and can't be dragged next time.
        if self.run_in(frame, "draggable", json!([selector]), true).await?.as_bool() != Some(true) {
            for step in 1..=DRAG_STEPS {
                self.call("Input.dispatchMouseEvent", mouse_glide(along(from, to, step), modifiers)).await?;
            }

            return self.let_go(to, modifiers).await.map(|_| to);
        }

        let mut events = self.connection.events();
        self.call("Input.setInterceptDrags", json!({ "enabled": true })).await?;

        let dragged = self.carry_drag(frame, &mut events, from, to, modifiers).await;

        if dragged.is_err() {
            let _ = self.call("Input.setInterceptDrags", json!({ "enabled": false })).await;
        }

        dragged.map(|_| to)
    }

    /// Moves a pressed, draggable element to the target in steps and drops it, handing over to
    /// drag events as soon as the page shows a native drag has begun.
    async fn carry_drag(
        &self,
        frame: Option<&str>,
        events: &mut broadcast::Receiver<crate::connection::Event>,
        from: (f64, f64),
        to: (f64, f64),
        modifiers: u32,
    ) -> Result<()> {
        let mut native: Option<Value> = None;
        let mut watching = true;

        for step in 1..=DRAG_STEPS {
            let point = along(from, to, step);

            if let Some(data) = &native {
                self.call("Input.dispatchDragEvent", drag_event("dragOver", point, data, modifiers)).await?;
                continue;
            }

            self.call("Input.dispatchMouseEvent", mouse_drag("mouseMoved", point, modifiers)).await?;

            if !watching {
                continue;
            }

            if self.run_in(frame, "dragStarted", json!([]), true).await?.as_bool() == Some(true) {
                let data = self.intercepted_drag(events).await?;

                // Chrome only handed the drag over, so it enters wherever the move that began it got to.
                tokio::try_join!(
                    self.send("Input.setInterceptDrags", json!({ "enabled": false })),
                    self.send("Input.dispatchDragEvent", drag_event("dragEnter", point, &data, modifiers)),
                )?;

                native = Some(data);
            } else {
                watching = (point.0 - from.0).hypot(point.1 - from.1) < DRAG_THRESHOLD;
            }
        }

        // The page cancelled the drag, so it's finished with the mouse.
        let Some(data) = native else {
            self.call("Input.setInterceptDrags", json!({ "enabled": false })).await?;

            return self.let_go(to, modifiers).await;
        };

        self.hold().await?;

        // A browser keeps sending dragover while the pointer rests on a target. The first lets the
        // page react to where the drag is, which may move what's under the pointer; the next lets
        // whatever is there now accept the drop.
        for kind in ["dragOver", "dragOver", "drop"] {
            self.call("Input.dispatchDragEvent", drag_event(kind, to, &data, modifiers)).await?;
        }

        Ok(())
    }

    /// Holds a mouse drag over its target, then lets go of the button.
    async fn let_go(&self, to: (f64, f64), modifiers: u32) -> Result<()> {
        self.hold().await?;
        self.call("Input.dispatchMouseEvent", mouse_drag("mouseReleased", to, modifiers)).await?;

        Ok(())
    }

    /// Rests over a drag's target before letting go, as a hand does.
    async fn hold(&self) -> Result<()> {
        self.evaluate(&format!("new Promise((resolve) => setTimeout(resolve, {DRAG_HOLD_MS}))")).await.map(|_| ())
    }

    /// The data of the native drag Chrome just intercepted, which the drag events carry from here.
    async fn intercepted_drag(&self, events: &mut broadcast::Receiver<crate::connection::Event>) -> Result<Value> {
        let intercepted = async {
            loop {
                match events.recv().await {
                    Ok(event) if event.method == "Input.dragIntercepted" && event.session_id.as_deref() == Some(&*self.session_id) => {
                        return Ok(event.params["data"].clone());
                    }
                    Ok(_) | Err(broadcast::error::RecvError::Lagged(_)) => continue,
                    Err(broadcast::error::RecvError::Closed) => bail!("connection closed"),
                }
            }
        };

        timeout(self.timeout(), intercepted).await.context("timed out waiting for Chrome to hand over the drag")?
    }

    /// Where a child frame's viewport sits in the page's, scrolling its iframe into view first.
    async fn frame_origin(&self, frame: &str) -> Result<(f64, f64)> {
        let owner = self.call("DOM.getFrameOwner", json!({ "frameId": frame })).await?;
        let node = json!({ "backendNodeId": owner["backendNodeId"] });

        let _ = self.call("DOM.scrollIntoViewIfNeeded", node.clone()).await;
        let model = self.call("DOM.getBoxModel", node).await?;
        let content = model.pointer("/model/content").and_then(Value::as_array).context("the frame has no box")?;

        Ok((content[0].as_f64().unwrap_or_default(), content[1].as_f64().unwrap_or_default()))
    }

    /// Types the sequence into the element with trusted key events, all sent in one burst. Text,
    /// "{enter}"-style named keys and chords, as Dusk's keys() takes them. If a key submits a form,
    /// waits for the new page to load.
    pub async fn keys(&self, selector: &str, sequence: &[Keys]) -> Result<()> {
        self.keys_in(None, selector, sequence).await
    }

    /// Types into an element of the given frame (the main frame when None).
    pub async fn keys_in(&self, frame: Option<&str>, selector: &str, sequence: &[Keys]) -> Result<()> {
        self.run_in(frame, "focusEnd", json!([selector, self.timeout_ms]), true).await?;

        let mut events = self.connection.events();
        let before = *self.load.borrow();

        let replies: Vec<_> = keys::events(sequence).into_iter().map(|event| self.send("Input.dispatchKeyEvent", event)).collect();

        if self.unless_dialog(futures_util::future::try_join_all(replies)).await?.is_none() {
            return Ok(());
        }

        self.follow_navigation(&mut events, before, || format!("typing into {selector}")).await
    }

    /// If input asked the page to navigate to another document, waits for that document to load.
    async fn follow_navigation(
        &self,
        events: &mut broadcast::Receiver<crate::connection::Event>,
        before: LoadState,
        action: impl FnOnce() -> String,
    ) -> Result<()> {
        // A form submits one task after the input that triggered it. A round trip through the
        // renderer's main thread runs that task, so its navigation request is buffered by now.
        match self.unless_dialog(self.call("Runtime.evaluate", json!({ "expression": "0" }))).await {
            Ok(None) => return Ok(()),
            // The page can be replaced before it answers, which means the input worked.
            Err(error) if !is_navigation(&error.to_string()) => return Err(error),
            _ => {}
        }

        if self.requested_navigation(events) {
            let mut load = self.load.clone();

            let done = |state: &LoadState| (state.loads > before.loads && !state.loading) || state.abandoned > before.abandoned;

            timeout(self.load_timeout(), load.wait_for(done))
                .await
                .with_context(|| format!("timed out waiting for the page to load after {}", action()))??;
        }

        Ok(())
    }

    /// Goes back one page in history, as the browser's back button does, and waits for it to load.
    pub async fn back(&self) -> Result<()> {
        self.travel(-1).await
    }

    /// Goes forward one page in history and waits for it to load.
    pub async fn forward(&self) -> Result<()> {
        self.travel(1).await
    }

    /// Moves through history. Entries before this test's first visit (about:blank, or the last
    /// test's frozen document on a recycled page) show a blank page instead, as a fresh browser
    /// would. Going past either end does nothing.
    async fn travel(&self, delta: i64) -> Result<()> {
        let history = self.call("Page.getNavigationHistory", json!({})).await?;
        let index = history["currentIndex"].as_i64().unwrap_or_default() + delta;

        let Some(entry) = usize::try_from(index).ok().and_then(|index| history["entries"].get(index)) else {
            return Ok(());
        };

        if index < self.history_start.load(Ordering::Relaxed) {
            return self.goto("about:blank").await;
        }

        let before = *self.load.borrow();
        let mut load = self.load.clone();

        self.call("Page.navigateToHistoryEntry", json!({ "entryId": entry["id"] })).await?;

        timeout(
            self.load_timeout(),
            load.wait_for(|state| (state.loads > before.loads && !state.loading) || state.within_document > before.within_document),
        )
        .await
        .context("timed out waiting for the page to load after moving through history")??;

        Ok(())
    }

    /// Whether the page asked to navigate to another document since `events` was subscribed.
    /// Chrome sends the request before it replies to the input that caused it, so it's already buffered.
    fn requested_navigation(&self, events: &mut broadcast::Receiver<crate::connection::Event>) -> bool {
        let document = |url: &str| url.split('#').next().unwrap_or_default().to_owned();
        let current = document(&self.url.lock().unwrap());

        loop {
            match events.try_recv() {
                Ok(event) => {
                    let requested = event.method == "Page.frameRequestedNavigation"
                        && event.session_id.as_deref() == Some(&*self.session_id)
                        && event.params["frameId"] == self.main_frame_id.as_str();

                    // Everything but a jump to a fragment of this same document loads a new one,
                    // including a form posted back to its own URL.
                    let url = event.params["url"].as_str().unwrap_or_default();
                    let fragment_jump = url.contains('#')
                        && document(url) == current
                        && !event.params["reason"].as_str().unwrap_or_default().starts_with("formSubmission");

                    if requested && !fragment_jump {
                        return true;
                    }
                }
                Err(broadcast::error::TryRecvError::Lagged(_)) => continue,
                Err(_) => return false,
            }
        }
    }

    /// Replaces the field's contents with trusted text input.
    pub async fn fill(&self, selector: &str, text: &str) -> Result<()> {
        self.fill_in(None, selector, text).await
    }

    /// Fills a field of the given frame (the main frame when None).
    pub async fn fill_in(&self, frame: Option<&str>, selector: &str, text: &str) -> Result<()> {
        self.run_in(frame, "focus", json!([selector, self.timeout_ms]), true).await?;

        if text.is_empty() {
            self.call(
                "Input.dispatchKeyEvent",
                json!({ "type": "keyDown", "key": "Delete", "code": "Delete", "windowsVirtualKeyCode": 46 }),
            )
            .await?;
            self.call("Input.dispatchKeyEvent", json!({ "type": "keyUp", "key": "Delete", "code": "Delete", "windowsVirtualKeyCode": 46 }))
                .await?;
        } else {
            self.call("Input.insertText", json!({ "text": text })).await?;
        }

        Ok(())
    }

    pub async fn expect_text(&self, selector: &str, text: &str) -> Result<()> {
        self.run("text", json!([selector, text, false, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_contains(&self, selector: &str, text: &str) -> Result<()> {
        self.run("text", json!([selector, text, true, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_count(&self, selector: &str, count: usize) -> Result<()> {
        self.run("count", json!([selector, count, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_visible(&self, selector: &str) -> Result<()> {
        self.run("visible", json!([selector, self.timeout_ms]), true).await.map(drop)
    }

    pub async fn expect_gone(&self, selector: &str) -> Result<()> {
        self.run("gone", json!([selector, self.timeout_ms]), true).await.map(drop)
    }

    /// Runs every step inside the page in one round trip. Clicks and fills are synthetic events.
    ///
    /// A batch of expectations only is retried if a navigation lands mid-batch. A batch with
    /// actions that ends by submitting a form or following a link destroys its own page as it
    /// finishes; that navigation counts as success, and the next command waits for the new page.
    pub async fn batch(&self, steps: &[Step]) -> Result<()> {
        let read_only = steps.iter().all(Step::is_expectation);

        match self.run("batch", json!([steps, self.timeout_ms]), read_only).await {
            Err(error) if !read_only && is_navigation(&error.to_string()) => self.settle().await,
            result => result.map(drop),
        }
    }

    /// Everything the page has sent through the report binding since the last time, oldest first.
    pub fn take_reports(&self) -> Vec<String> {
        self.connection.take_reports(&self.session_id)
    }

    /// The page's console messages and uncaught errors since the last time, as WebDriver's browser log has them.
    pub fn take_logs(&self) -> Vec<Value> {
        self.connection.take_logs(&self.session_id)
    }

    /// The open JavaScript dialog: its type, message and default prompt text, or None.
    pub fn dialog(&self) -> Option<Value> {
        self.dialog.borrow().clone()
    }

    /// Accepts or dismisses the open dialog, answering a prompt with the given text.
    pub async fn handle_dialog(&self, accept: bool, prompt_text: Option<&str>) -> Result<()> {
        let mut params = json!({ "accept": accept });

        if let Some(text) = prompt_text {
            params["promptText"] = json!(text);
        }

        self.call("Page.handleJavaScriptDialog", params).await?;

        let mut dialog = self.dialog.clone();
        timeout(self.timeout(), dialog.wait_for(Option::is_none)).await.context("timed out waiting for the dialog to close")??;

        Ok(())
    }

    /// Runs the future unless a dialog opens first, which blocks the page and every reply with
    /// it. Returns None when a dialog opened: the input was delivered, and the test handles it.
    async fn unless_dialog<T>(&self, future: impl Future<Output = Result<T>>) -> Result<Option<T>> {
        let mut dialog = self.dialog.clone();

        tokio::select! {
            result = future => result.map(Some),
            _ = dialog.wait_for(Option::is_some) => Ok(None),
        }
    }

    /// Runs the future unless the page crashes, now or before. Chrome never replies to a command
    /// sent to a crashed page, so without this it would be waited for forever.
    pub async fn unless_crashed<T>(&self, future: impl Future<Output = Result<T>>) -> Result<T> {
        let mut crashed = self.crashed.clone();

        tokio::select! {
            biased;
            Ok(_) = crashed.wait_for(|crashed| *crashed) => bail!(
                "the page crashed at {}. Chrome usually does this when the machine or container runs out of memory, so give it more, or run fewer tests at once",
                self.url.lock().unwrap()
            ),
            result = future => result,
        }
    }

    pub(crate) fn has_crashed(&self) -> bool {
        *self.crashed.borrow()
    }

    /// Puts the page's window in front of the others, for whoever is watching.
    pub(crate) async fn bring_to_front(&self) -> Result<()> {
        self.unless_crashed(self.call("Page.bringToFront", json!({}))).await.map(drop)
    }

    /// Sends any CDP command to the page's session, for features the driver has no command for yet.
    /// If the command opens a dialog (setting files can fire a change handler that alerts), Chrome
    /// holds its reply until the dialog closes, so it returns null and leaves the dialog to handle.
    /// Files are copied to where Chrome is first, as Dusk's attach() sets them with this command.
    pub async fn cdp(&self, method: &str, mut params: Value) -> Result<Value> {
        if method == "DOM.setFileInputFiles" {
            let files: Vec<String> = serde_json::from_value(params["files"].take())?;

            params["files"] = json!(futures_util::future::try_join_all(files.iter().map(|file| self.connection.share_file(file))).await?);
        }

        Ok(self.unless_dialog(self.call(method, params)).await?.unwrap_or(Value::Null))
    }

    /// A PNG of the viewport.
    pub async fn screenshot(&self) -> Result<Vec<u8>> {
        use base64::Engine as _;

        let result = self.call("Page.captureScreenshot", json!({ "format": "png" })).await?;
        let data = result["data"].as_str().context("no screenshot data")?;

        Ok(base64::engine::general_purpose::STANDARD.decode(data)?)
    }

    /// The page's current URL.
    pub async fn url(&self) -> Result<String> {
        Ok(self.evaluate("location.href").await?.as_str().unwrap_or_default().to_owned())
    }

    /// Every cookie the page can see, across all origins, as CDP returns them.
    pub async fn cookies(&self) -> Result<Vec<Value>> {
        let result = self.call("Network.getAllCookies", json!({})).await?;

        Ok(result["cookies"].as_array().cloned().unwrap_or_default())
    }

    /// Evaluates a JavaScript expression and returns its value, awaiting it if it's a promise.
    /// A dialog the script opens blocks the page, so that's the end of it: the dialog is left to handle.
    pub async fn evaluate(&self, expression: &str) -> Result<Value> {
        self.evaluate_in(None, expression).await
    }

    /// Evaluates in the given frame (the main frame when None). A frame that navigated since its
    /// context was looked up is looked up again.
    pub async fn evaluate_in(&self, frame: Option<&str>, expression: &str) -> Result<Value> {
        let mut params = json!({ "expression": expression, "awaitPromise": true, "returnByValue": true });
        let deadline = tokio::time::Instant::now() + self.timeout();

        let result = loop {
            if let Some(frame) = frame {
                params["contextId"] = json!(self.context_of(frame).await?);
            }

            match self.unless_dialog(self.call("Runtime.evaluate", params.clone())).await {
                Ok(Some(result)) => break result,
                Ok(None) => return Ok(Value::Null),
                // The frame navigated: its next context is on its way.
                Err(error) if frame.is_some() && error.to_string().contains(STALE_CONTEXT) && tokio::time::Instant::now() < deadline => {
                    tokio::time::sleep(Duration::from_millis(5)).await;
                }
                Err(error) => return Err(error),
            }
        };

        match result.get("exceptionDetails") {
            Some(details) => Err(anyhow!(describe_exception(details))),
            None => Ok(result.pointer("/result/value").cloned().unwrap_or(Value::Null)),
        }
    }

    /// The id of a frame's main-world execution context, once it has one.
    async fn context_of(&self, frame: &str) -> Result<i64> {
        let mut contexts = self.contexts.clone();

        let found = timeout(self.timeout(), contexts.wait_for(|contexts| contexts.contains_key(frame)))
            .await
            .with_context(|| format!("timed out waiting for frame {frame} to load"))??;

        Ok(found[frame])
    }

    /// The id of the frame shown by an iframe (or frame) element, found in the given frame.
    pub async fn content_frame(&self, frame: Option<&str>, selector: &str) -> Result<Option<String>> {
        let Some(object) = self.object_in(frame, selector).await? else {
            return Ok(None);
        };

        let node = self.call("DOM.describeNode", json!({ "objectId": object })).await?;
        let _ = self.call("Runtime.releaseObject", json!({ "objectId": object })).await;

        Ok(node.pointer("/node/frameId").and_then(Value::as_str).map(str::to_owned))
    }

    /// Puts files in a file input of the given frame, as if chosen in the file picker.
    pub async fn set_files(&self, frame: Option<&str>, selector: &str, files: &[String]) -> Result<()> {
        self.run_in(frame, "present", json!([selector, self.timeout_ms]), true).await?;

        let object = self.object_in(frame, selector).await?.with_context(|| format!("{selector} was not found"))?;
        let set = self.cdp("DOM.setFileInputFiles", json!({ "files": files, "objectId": object })).await;
        let _ = self.call("Runtime.releaseObject", json!({ "objectId": object })).await;

        set.map(drop)
    }

    /// A remote reference to the element, for CDP commands that act on DOM nodes.
    async fn object_in(&self, frame: Option<&str>, selector: &str) -> Result<Option<String>> {
        let mut params = json!({ "expression": format!("globalThis.__driver.pick({})", json!(selector)) });

        if let Some(frame) = frame {
            params["contextId"] = json!(self.context_of(frame).await?);
        }

        let result = self.call("Runtime.evaluate", params).await?;

        if let Some(details) = result.get("exceptionDetails") {
            bail!(describe_exception(details));
        }

        Ok(result.pointer("/result/objectId").and_then(Value::as_str).map(str::to_owned))
    }

    /// Grants permissions (geolocation, notifications...) to the page's context, for every origin
    /// or just the given one. They're taken back when the page is reset.
    pub async fn grant_permissions(&self, permissions: &[String], origin: Option<&str>) -> Result<()> {
        let mut params = json!({ "permissions": permissions, "browserContextId": self.context_id });

        if let Some(origin) = origin {
            params["origin"] = json!(origin);
        }

        self.connection.call(None, "Browser.grantPermissions", params).await.map(drop)
    }

    /// Leaves the page as good as new for the next test, which starts with goto(): the old
    /// document is frozen (no scripts, no loading) rather than navigated away from, which would
    /// cost a renderer swap each way, and the cookies and storage of every origin it visited are
    /// cleared. Its renderer process and HTTP cache stay warm.
    pub(crate) async fn reset(&self) -> Result<()> {
        if self.dialog().is_some() {
            self.handle_dialog(false, None).await?;
        }

        self.close_popups().await?;

        tokio::try_join!(
            self.call("Emulation.setScriptExecutionDisabled", json!({ "value": true })),
            self.call("Page.stopLoading", json!({})),
            self.call("Page.resetNavigationHistory", json!({})),
            self.reset_emulation(),
        )?;
        self.frozen.store(true, Ordering::Relaxed);
        self.take_reports();
        self.take_logs();

        let origins: Vec<String> = self.origins.lock().unwrap().drain().collect();
        let clear_origins = futures_util::future::try_join_all(
            origins.iter().map(|origin| self.call("Storage.clearDataForOrigin", json!({ "origin": origin, "storageTypes": "all" }))),
        );

        tokio::try_join!(self.call("Network.clearBrowserCookies", json!({})), clear_origins)?;

        Ok(())
    }

    /// Closes the windows and tabs the page opened. One left in front of it would keep it hidden, and
    /// Chrome doesn't draw a hidden page: its animations never end, so nothing on it can be clicked.
    async fn close_popups(&self) -> Result<()> {
        let popups =
            self.popups().await?.into_iter().map(|target| self.connection.call(None, "Target.closeTarget", json!({ "targetId": target })));

        futures_util::future::try_join_all(popups).await.map(drop)
    }

    /// Undoes every override a test can set through the driver or CDP: viewport, locale, timezone,
    /// media, geolocation, user agent, touch, network conditions and permissions, so the next test
    /// sees a plain browser.
    async fn reset_emulation(&self) -> Result<Value> {
        tokio::try_join!(
            self.call("Emulation.clearDeviceMetricsOverride", json!({})),
            self.call("Emulation.setLocaleOverride", json!({})),
            self.call("Emulation.setTimezoneOverride", json!({ "timezoneId": "" })),
            self.call("Emulation.setEmulatedMedia", json!({ "media": "", "features": [] })),
            self.call("Emulation.clearGeolocationOverride", json!({})),
            self.call("Emulation.setUserAgentOverride", json!({ "userAgent": "" })),
            self.call("Emulation.setTouchEmulationEnabled", json!({ "enabled": false })),
            async {
                self.call(
                    "Network.emulateNetworkConditions",
                    json!({ "offline": false, "latency": 0, "downloadThroughput": -1, "uploadThroughput": -1 }),
                )
                .await?;
                self.call("Network.disable", json!({})).await
            },
            self.connection.call(None, "Browser.resetPermissions", json!({ "browserContextId": self.context_id })),
        )?;

        Ok(Value::Null)
    }

    /// Waits for a window or tab that this page opened, and takes it on as a page of its own.
    pub(crate) async fn popup(&self, animation_speed: f64) -> Result<Page> {
        let mut events = self.connection.events();

        // Turning discovery on again doesn't repeat what's already there, so that's asked for after.
        self.connection.call(None, "Target.setDiscoverTargets", json!({ "discover": true })).await?;

        let target = match self.popups().await?.pop() {
            Some(target) => target,
            None => timeout(self.timeout(), async {
                loop {
                    match events.recv().await {
                        Ok(event) if event.method == "Target.targetCreated" && self.opened(&event.params["targetInfo"]) => {
                            break Ok(event.params["targetInfo"]["targetId"].as_str().unwrap_or_default().to_owned());
                        }
                        Ok(_) | Err(broadcast::error::RecvError::Lagged(_)) => {}
                        Err(error) => break Err(anyhow!(error)),
                    }
                }
            })
            .await
            .context("the page didn't open a window or tab")??,
        };

        let mut page = Self::attach(self.connection.clone(), self.context_id.clone(), target, animation_speed).await?;
        page.popup = true;
        page.timeout_ms = self.timeout_ms;

        Ok(page)
    }

    /// Whether Chrome's description of a target is of a window or tab that this page's test opened.
    fn opened(&self, target: &Value) -> bool {
        target["type"] == "page" && target["browserContextId"] == *self.context_id && target["targetId"] != *self.main_frame_id
    }

    /// The ids of the windows and tabs that are open besides this one.
    async fn popups(&self) -> Result<Vec<String>> {
        let targets = self.connection.call(None, "Target.getTargets", json!({})).await?;

        Ok(targets["targetInfos"]
            .as_array()
            .into_iter()
            .flatten()
            .filter(|target| self.opened(target))
            .filter_map(|target| target["targetId"].as_str().map(str::to_owned))
            .collect())
    }

    pub fn is_popup(&self) -> bool {
        self.popup
    }

    pub async fn close(self) -> Result<()> {
        self.listener.abort();

        if self.popup {
            // It may have closed itself, as a sign-in window does, which is just as good.
            let _ = self.connection.call(None, "Target.closeTarget", json!({ "targetId": self.main_frame_id })).await;

            return Ok(());
        }

        self.connection.call(None, "Target.disposeBrowserContext", json!({ "browserContextId": self.context_id })).await.map(drop)
    }

    /// Calls a function of the in-page runtime with the given arguments. Read-only calls are
    /// retried when a navigation destroys the page mid-call; calls that change the page are not.
    pub async fn run(&self, function: &str, args: Value, retry_on_navigation: bool) -> Result<Value> {
        self.run_in(None, function, args, retry_on_navigation).await
    }

    /// Calls a function of the runtime in the given frame (the main frame when None).
    pub async fn run_in(&self, frame: Option<&str>, function: &str, args: Value, retry_on_navigation: bool) -> Result<Value> {
        let expression =
            format!("(globalThis.__driver ?? (() => {{ throw new Error('driver runtime missing') }})()).{function}(...{args})");

        loop {
            match self.evaluate_in(frame, &expression).await {
                Err(error) if retry_on_navigation && is_navigation(&error.to_string()) => self.settle().await?,
                result => return result,
            }
        }
    }

    /// Waits for any in-flight navigation to finish loading.
    async fn settle(&self) -> Result<()> {
        let mut load = self.load.clone();

        timeout(self.load_timeout(), load.wait_for(|state| !state.loading)).await.context("timed out waiting for the page to load")??;

        Ok(())
    }

    async fn call(&self, method: &str, params: Value) -> Result<Value> {
        self.connection.call(Some(&self.session_id), method, params).await
    }

    fn send(&self, method: &str, params: Value) -> impl Future<Output = Result<Value>> + use<> {
        self.connection.send(Some(&self.session_id), method, params)
    }

    fn timeout(&self) -> Duration {
        Duration::from_millis(self.timeout_ms)
    }
}

/// The point a drag has reached after the given step of its way.
fn along(from: (f64, f64), to: (f64, f64), step: u32) -> (f64, f64) {
    let progress = f64::from(step) / f64::from(DRAG_STEPS);

    (from.0 + (to.0 - from.0) * progress, from.1 + (to.1 - from.1) * progress)
}

/// A mouse event of a drag: the left button pressed, held down or released.
fn mouse_drag(kind: &str, (x, y): (f64, f64), modifiers: u32) -> Value {
    let (buttons, click_count) = match kind {
        "mouseMoved" => (1, 0),
        "mouseReleased" => (0, 1),
        _ => (1, 1),
    };

    json!({ "type": kind, "x": x, "y": y, "button": "left", "buttons": buttons, "clickCount": click_count, "modifiers": modifiers })
}

/// A move with the button held but no button named, as ChromeDriver sends it. Chrome then selects
/// no text and starts no native drag, so the page sees only the mouse.
fn mouse_glide((x, y): (f64, f64), modifiers: u32) -> Value {
    json!({ "type": "mouseMoved", "x": x, "y": y, "button": "none", "buttons": 1, "modifiers": modifiers })
}

/// A drag event carrying the intercepted drag's data.
fn drag_event(kind: &str, (x, y): (f64, f64), data: &Value, modifiers: u32) -> Value {
    json!({ "type": kind, "x": x, "y": y, "data": data, "modifiers": modifiers })
}

/// Follows main-frame navigations so commands know when a page has finished loading.
#[allow(clippy::too_many_arguments)]
async fn track_loads(
    mut events: broadcast::Receiver<crate::connection::Event>,
    session_id: Arc<str>,
    main_frame_id: String,
    state: watch::Sender<LoadState>,
    dialog: watch::Sender<Option<Value>>,
    crashed: watch::Sender<bool>,
    url: Arc<Mutex<String>>,
    origins: Arc<Mutex<HashSet<String>>>,
    contexts: watch::Sender<HashMap<String, i64>>,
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
            "Page.frameStartedLoading" if event.params["frameId"] == main_frame_id.as_str() => state.send_modify(|state| {
                state.loading = true;
                state.committed = false;
            }),
            "Page.frameStoppedLoading" if event.params["frameId"] == main_frame_id.as_str() => state.send_modify(|state| {
                if state.loading && !state.committed {
                    state.loading = false;
                    state.abandoned += 1;
                }
            }),
            "Page.frameNavigated" => {
                if event.params.pointer("/frame/id").and_then(Value::as_str) == Some(main_frame_id.as_str()) {
                    state.send_modify(|state| state.committed = true);
                    *url.lock().unwrap() = event.params.pointer("/frame/url").and_then(Value::as_str).unwrap_or_default().to_owned();
                }

                if let Some(origin) =
                    event.params.pointer("/frame/securityOrigin").and_then(Value::as_str).filter(|origin| origin.starts_with("http"))
                {
                    origins.lock().unwrap().insert(origin.to_owned());
                }
            }
            "Page.navigatedWithinDocument" if event.params["frameId"] == main_frame_id.as_str() => {
                *url.lock().unwrap() = event.params["url"].as_str().unwrap_or_default().to_owned();
                state.send_modify(|state| state.within_document += 1);
            }
            "Runtime.executionContextCreated" => {
                let context = &event.params["context"];

                if let (Some(id), Some(frame), Some(true)) = (
                    context["id"].as_i64(),
                    context.pointer("/auxData/frameId").and_then(Value::as_str),
                    context.pointer("/auxData/isDefault").and_then(Value::as_bool),
                ) {
                    contexts.send_modify(|contexts| {
                        contexts.insert(frame.to_owned(), id);
                    });
                }
            }
            "Runtime.executionContextDestroyed" => {
                let id = event.params["executionContextId"].as_i64();
                contexts.send_modify(|contexts| contexts.retain(|_, context| Some(*context) != id));
            }
            "Runtime.executionContextsCleared" => contexts.send_modify(HashMap::clear),
            "Page.javascriptDialogOpening" => {
                dialog.send_replace(Some(event.params.clone()));
            }
            "Page.javascriptDialogClosed" => {
                dialog.send_replace(None);
            }
            "Inspector.targetCrashed" => {
                crashed.send_replace(true);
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

/// The exception's message without its JavaScript stack: "Timed out after 5000ms: #save was not found".
fn describe_exception(details: &Value) -> String {
    let description =
        details.pointer("/exception/description").or_else(|| details.get("text")).and_then(Value::as_str).unwrap_or("JavaScript exception");

    let message = description.lines().next().unwrap_or(description);

    message.strip_prefix("Error: ").unwrap_or(message).to_owned()
}
