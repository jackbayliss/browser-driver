//! Checks that a recycled page starts clean: no cookies, no storage, nothing from the last test.
//!
//!     cargo run --release --example isolation

use std::time::Duration;

use anyhow::{Result, ensure};
use driver_core::{Browser, LaunchOptions};

#[tokio::main]
async fn main() -> Result<()> {
    let base = std::env::var("BENCH_URL").unwrap_or_else(|_| "http://127.0.0.1:8000".to_owned());
    let browser = Browser::launch(LaunchOptions { pool_size: 1, ..LaunchOptions::default() }).await?;

    let page = browser.new_page().await?;
    page.goto(&format!("{base}/s6")).await?;
    page.evaluate("localStorage.setItem('left-behind', 'yes'); sessionStorage.setItem('left-behind', 'yes')").await?;

    let session = |cookies: Vec<serde_json::Value>| {
        cookies
            .into_iter()
            .find(|cookie| cookie["name"].as_str().is_some_and(|name| name.ends_with("session")))
            .map(|cookie| cookie["value"].clone())
    };

    let first_session = session(page.cookies().await?);
    ensure!(first_session.is_some(), "expected the Laravel session cookie before the reset");
    println!("before release: session cookie and localStorage set");

    let other = browser.new_page().await?;
    other.goto(&format!("{base}/s9")).await?;
    let other_session = session(other.cookies().await?);
    ensure!(other_session.is_some() && other_session != first_session, "a second page shares the first page's session");
    println!("concurrent page in another context: has its own, different session");

    browser.release(page);
    tokio::time::sleep(Duration::from_millis(500)).await;

    let recycled = browser.new_page().await?;
    ensure!(recycled.cookies().await?.is_empty(), "recycled page still has cookies");

    recycled.goto(&format!("{base}/s9")).await?;
    let leftovers = recycled.evaluate("[localStorage.getItem('left-behind'), sessionStorage.getItem('left-behind')]").await?;
    ensure!(leftovers == serde_json::json!([null, null]), "recycled page still has storage: {leftovers}");

    println!("after recycle: no cookies, no localStorage, no sessionStorage");

    browser.close().await
}
