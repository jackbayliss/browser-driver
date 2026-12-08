//! Breaks per-test overhead into its phases, to show where the time goes.
//!
//!     cargo run --release --example profile
//!
//! Extra Chrome flags can be passed through DRIVER_ARGS (space separated) to compare launch settings.

use std::time::{Duration, Instant};

use anyhow::Result;
use driver_core::{Browser, LaunchOptions};

#[tokio::main]
async fn main() -> Result<()> {
    let base = std::env::var("BENCH_URL").unwrap_or_else(|_| "http://127.0.0.1:8000".to_owned());
    let mut options = LaunchOptions::default();
    options.args.extend(std::env::var("DRIVER_ARGS").unwrap_or_default().split_whitespace().map(String::from));

    let browser = Browser::launch(options).await?;
    let (mut create, mut first_load, mut second_load, mut check, mut close) = (vec![], vec![], vec![], vec![], vec![]);

    for i in 0..23 {
        let t = Instant::now();
        let page = browser.new_page().await?;
        let created = t.elapsed();

        let t = Instant::now();
        page.goto(&format!("{base}/s9")).await?;
        let loaded = t.elapsed();

        let t = Instant::now();
        page.goto(&std::env::var("PROFILE_SECOND").unwrap_or_else(|_| format!("{base}/s1"))).await?;
        let reloaded = t.elapsed();

        let t = Instant::now();
        page.expect_visible("body").await?;
        let checked = t.elapsed();

        let t = Instant::now();
        browser.release(page);
        let closed = t.elapsed();

        if i >= 3 {
            create.push(created);
            first_load.push(loaded);
            second_load.push(reloaded);
            check.push(checked);
            close.push(closed);
        }
    }

    for (name, timings) in [
        ("new_page", create),
        ("first goto", first_load),
        ("second goto", second_load),
        ("one expect", check),
        ("close", close),
    ] {
        println!("{name:<12} {:>7.2} ms", median(timings));
    }

    browser.close().await
}

fn median(mut timings: Vec<Duration>) -> f64 {
    timings.sort();
    timings[timings.len() / 2].as_secs_f64() * 1000.0
}
