use std::collections::HashMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};

use anyhow::{Context as _, Result, anyhow};
use futures_util::{SinkExt, StreamExt};
use serde_json::{Value, json};
use tokio::net::TcpStream;
use tokio::sync::{broadcast, mpsc, oneshot};
use tokio_tungstenite::tungstenite::Message;

use crate::page::REPORT_BINDING;

/// A CDP event, tagged with the session it belongs to.
#[derive(Clone, Debug)]
pub struct Event {
    pub session_id: Option<Arc<str>>,
    pub method: String,
    pub params: Value,
}

type Reply = std::result::Result<Value, String>;
type Pending = Arc<Mutex<HashMap<u64, oneshot::Sender<Reply>>>>;
type Reports = Arc<Mutex<HashMap<Arc<str>, Vec<String>>>>;
type Logs = Arc<Mutex<HashMap<Arc<str>, Vec<Value>>>>;

/// The most console entries kept for a page between collections, so a chatty page can't grow forever.
const MAX_LOGS: usize = 1000;

/// One websocket to Chrome, shared by every page. Commands are written in the order they're
/// first polled, so independent commands can be joined and sent in a single round trip.
#[derive(Clone)]
pub struct Connection {
    inner: Arc<Inner>,
}

struct Inner {
    next_id: AtomicU64,
    outgoing: mpsc::UnboundedSender<Message>,
    pending: Pending,
    events: broadcast::Sender<Event>,
    reports: Reports,
    logs: Logs,
}

impl Connection {
    pub async fn connect(ws_url: &str) -> Result<Self> {
        let address = ws_url
            .strip_prefix("ws://")
            .and_then(|rest| rest.split('/').next())
            .with_context(|| format!("unexpected DevTools URL {ws_url}"))?;

        let stream = TcpStream::connect(address).await?;
        stream.set_nodelay(true)?;

        let (socket, _) = tokio_tungstenite::client_async(ws_url, stream).await?;
        let (mut sink, mut source) = socket.split();

        let (outgoing, mut queue) = mpsc::unbounded_channel::<Message>();
        let pending: Pending = Arc::default();
        let (events, _) = broadcast::channel(4096);
        let reports: Reports = Arc::default();
        let logs: Logs = Arc::default();

        tokio::spawn(async move {
            while let Some(message) = queue.recv().await {
                if sink.send(message).await.is_err() {
                    break;
                }
            }
        });

        let replies = pending.clone();
        let broadcaster = events.clone();
        let reported = reports.clone();
        let logged = logs.clone();

        tokio::spawn(async move {
            while let Some(Ok(message)) = source.next().await {
                let Message::Text(text) = message else { continue };
                let Ok(value) = serde_json::from_str::<Value>(text.as_str()) else { continue };

                if let Some(id) = value.get("id").and_then(Value::as_u64) {
                    if let Some(sender) = replies.lock().unwrap().remove(&id) {
                        let _ = sender.send(match value.get("error") {
                            Some(error) => Err(error["message"].as_str().unwrap_or("unknown CDP error").to_owned()),
                            None => Ok(value.get("result").cloned().unwrap_or(Value::Null)),
                        });
                    }
                } else if let Some(method) = value.get("method").and_then(Value::as_str) {
                    // Kept here rather than by a listener, so a report is in before the reply to any
                    // command that comes after it on the wire.
                    if method == "Runtime.bindingCalled"
                        && value["params"]["name"] == REPORT_BINDING
                        && let Some(session_id) = value.get("sessionId").and_then(Value::as_str)
                    {
                        let payload = value["params"]["payload"].as_str().unwrap_or_default().to_owned();
                        reported.lock().unwrap().entry(session_id.into()).or_default().push(payload);
                        continue;
                    }

                    // Console messages and uncaught errors, kept as WebDriver's browser log has them.
                    if let (Some(entry), Some(session_id)) =
                        (log_entry(method, &value["params"]), value.get("sessionId").and_then(Value::as_str))
                    {
                        let mut logs = logged.lock().unwrap();
                        let entries = logs.entry(session_id.into()).or_default();

                        if entries.len() < MAX_LOGS {
                            entries.push(entry);
                        }

                        continue;
                    }

                    let _ = broadcaster.send(Event {
                        session_id: value.get("sessionId").and_then(Value::as_str).map(Into::into),
                        method: method.to_owned(),
                        params: value.get("params").cloned().unwrap_or(Value::Null),
                    });
                }
            }

            // Dropping the senders fails every in-flight command with "connection closed".
            replies.lock().unwrap().clear();
        });

        Ok(Self { inner: Arc::new(Inner { next_id: AtomicU64::new(1), outgoing, pending, events, reports, logs }) })
    }

    pub async fn call(&self, session_id: Option<&str>, method: &str, params: Value) -> Result<Value> {
        self.send(session_id, method, params).await
    }

    /// Queues the command at once and returns its reply, so commands sent one after another
    /// reach Chrome in that order however their replies are awaited.
    pub fn send(&self, session_id: Option<&str>, method: &str, params: Value) -> impl Future<Output = Result<Value>> + use<> {
        let id = self.inner.next_id.fetch_add(1, Ordering::Relaxed);
        let (sender, reply) = oneshot::channel();
        self.inner.pending.lock().unwrap().insert(id, sender);

        let mut message = json!({ "id": id, "method": method, "params": params });

        if let Some(session_id) = session_id {
            message["sessionId"] = json!(session_id);
        }

        let sent = self.inner.outgoing.send(Message::Text(message.to_string().into()));
        let method = method.to_owned();

        async move {
            sent.map_err(|_| anyhow!("connection closed"))?;

            match reply.await {
                Ok(Ok(result)) => Ok(result),
                Ok(Err(error)) => Err(anyhow!("{method}: {error}")),
                Err(_) => Err(anyhow!("{method}: connection closed")),
            }
        }
    }

    /// What the session's pages sent through the report binding since the last time, oldest first.
    pub fn take_reports(&self, session_id: &str) -> Vec<String> {
        self.inner.reports.lock().unwrap().remove(session_id).unwrap_or_default()
    }

    /// The session's console messages and uncaught errors since the last time, oldest first.
    pub fn take_logs(&self, session_id: &str) -> Vec<Value> {
        self.inner.logs.lock().unwrap().remove(session_id).unwrap_or_default()
    }

    pub fn events(&self) -> broadcast::Receiver<Event> {
        self.inner.events.subscribe()
    }
}

/// A browser log entry as ChromeDriver gives one: level, message, source and timestamp. The
/// message starts with where it came from, then the text: `http://app.test/ 12:7 "Saved"`.
fn log_entry(method: &str, params: &Value) -> Option<Value> {
    let (level, source, text, frame) = match method {
        "Runtime.consoleAPICalled" => {
            let level = match params["type"].as_str() {
                Some("error" | "assert") => "SEVERE",
                Some("warning") => "WARNING",
                Some("debug") => "DEBUG",
                _ => "INFO",
            };

            let text = params["args"].as_array().into_iter().flatten().map(describe).collect::<Vec<_>>().join(" ");

            (level, "console-api", format!("{:?}", text), params.pointer("/stackTrace/callFrames/0"))
        }
        "Runtime.exceptionThrown" => {
            let details = &params["exceptionDetails"];
            let text = details
                .pointer("/exception/description")
                .and_then(Value::as_str)
                .unwrap_or_else(|| details["text"].as_str().unwrap_or_default());

            ("SEVERE", "javascript", format!("Uncaught {text}"), Some(details))
        }
        _ => return None,
    };

    let at = frame
        .map(|frame| format!("{} {}:{} ", frame["url"].as_str().unwrap_or_default(), frame["lineNumber"], frame["columnNumber"]))
        .unwrap_or_default();

    Some(json!({
        "level": level,
        "message": format!("{at}{text}"),
        "source": source,
        "timestamp": params["timestamp"].as_f64().map(|timestamp| timestamp as i64).unwrap_or_default(),
    }))
}

/// A console argument as text: strings as they are, everything else as Chrome describes it.
fn describe(argument: &Value) -> String {
    match &argument["value"] {
        Value::String(text) => text.clone(),
        Value::Null => argument["description"]
            .as_str()
            .or(argument["unserializableValue"].as_str())
            .unwrap_or(argument["type"].as_str().unwrap_or_default())
            .to_owned(),
        value => value.to_string(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn console_messages_read_as_chromedriver_has_them() {
        let entry = log_entry(
            "Runtime.consoleAPICalled",
            &json!({
                "type": "error",
                "args": [{ "type": "string", "value": "Saved" }, { "type": "number", "value": 3 }, { "type": "object", "description": "Object" }],
                "timestamp": 1700000000123.4,
                "stackTrace": { "callFrames": [{ "url": "http://app.test/", "lineNumber": 12, "columnNumber": 7 }] },
            }),
        )
        .unwrap();

        assert_eq!(entry["level"], "SEVERE");
        assert_eq!(entry["message"], r#"http://app.test/ 12:7 "Saved 3 Object""#);
        assert_eq!(entry["source"], "console-api");
        assert_eq!(entry["timestamp"], 1700000000123i64);
    }

    #[test]
    fn uncaught_errors_are_severe() {
        let entry = log_entry(
            "Runtime.exceptionThrown",
            &json!({ "timestamp": 1.0, "exceptionDetails": { "text": "Uncaught", "url": "http://app.test/a.js", "lineNumber": 1, "columnNumber": 2, "exception": { "description": "Error: Boom" } } }),
        )
        .unwrap();

        assert_eq!(entry["level"], "SEVERE");
        assert_eq!(entry["message"], "http://app.test/a.js 1:2 Uncaught Error: Boom");
        assert_eq!(entry["source"], "javascript");
    }
}
