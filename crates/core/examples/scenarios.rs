//! Runs the browser-bench scenarios against a running bench app and prints how long each takes.
//!
//!     cargo run --release --example scenarios
//!
//! Set BENCH_URL (default http://127.0.0.1:8000), BENCH_RUNS (default 20) and BENCH_WARMUP (default 3).

use std::future::Future;
use std::time::{Duration, Instant};

use anyhow::Result;
use driver_core::{Browser, LaunchOptions, Page, Step};

fn env_or<T: std::str::FromStr>(name: &str, default: T) -> T {
    std::env::var(name).ok().and_then(|value| value.parse().ok()).unwrap_or(default)
}

#[tokio::main]
async fn main() -> Result<()> {
    let base: String = env_or("BENCH_URL", "http://127.0.0.1:8000".to_owned());
    let runs: usize = env_or("BENCH_RUNS", 20);
    let warmup: usize = env_or("BENCH_WARMUP", 3);

    let started = Instant::now();
    let animation_speed: f64 = env_or("BENCH_ANIMATION_SPEED", 1.0);
    let browser = Browser::launch(LaunchOptions { animation_speed, ..LaunchOptions::default() }).await?;
    println!("Chrome ready in {:.0} ms\n", started.elapsed().as_secs_f64() * 1000.0);
    println!("{:<5} {:<11} {:>10} {:>10}", "", "mode", "median ms", "p95 ms");

    let url = |path: &str| format!("{base}{path}");

    macro_rules! scenario {
        ($name:literal, $mode:literal, |$page:ident| $body:block) => {
            report(
                $name,
                $mode,
                time(&browser, runs, warmup, |$page| async move {
                    $body;
                    Ok($page)
                })
                .await?,
            );
        };
    }

    scenario!("S1", "sequential", |page| {
        page.goto(&url("/s1")).await?;
        page.expect_text("#a", "Alpha").await?;
        page.expect_text("#b", "Bravo").await?;
        page.expect_text("#c", "Charlie").await?;
    });
    scenario!("S1", "batched", |page| {
        page.goto(&url("/s1")).await?;
        page.batch(&[Step::expect_text("#a", "Alpha"), Step::expect_text("#b", "Bravo"), Step::expect_text("#c", "Charlie")]).await?;
    });

    scenario!("S3", "sequential", |page| {
        page.goto(&url("/s3")).await?;
        page.fill("#q", "Item 01").await?;
        page.expect_count(".result", 10).await?;
        page.expect_text(".result:nth-child(6)", "Item 015").await?;
    });
    scenario!("S3", "batched", |page| {
        page.goto(&url("/s3")).await?;
        page.batch(&[
            Step::fill("#q", "Item 01"),
            Step::expect_count(".result", 10),
            Step::expect_text(".result:nth-child(6)", "Item 015"),
        ])
        .await?;
    });

    scenario!("S4", "sequential", |page| {
        page.goto(&url("/s4")).await?;
        page.click("#open").await?;
        page.expect_visible(".dialog[data-state=\"open\"]").await?;
        page.expect_text(".dialog-title", "Confirm order").await?;
        page.click("#close").await?;
        page.expect_gone(".dialog").await?;
    });
    scenario!("S4", "batched", |page| {
        page.goto(&url("/s4")).await?;
        page.batch(&[
            Step::click("#open"),
            Step::expect_visible(".dialog[data-state=\"open\"]"),
            Step::expect_text(".dialog-title", "Confirm order"),
            Step::click("#close"),
            Step::expect_gone(".dialog"),
        ])
        .await?;
    });

    scenario!("S6", "sequential", |page| {
        page.goto(&url("/s6")).await?;
        for i in 1..=20 {
            page.fill(&format!("#f{i}"), "x").await?;
        }
        page.click("#submit").await?;
        page.expect_count(".error", 20).await?;
        page.expect_contains("#error-f20", "at least 3").await?;
    });
    scenario!("S6", "batched", |page| {
        page.goto(&url("/s6")).await?;
        let mut steps: Vec<Step> = (1..=20).map(|i| Step::fill(format!("#f{i}"), "x")).collect();
        steps.push(Step::click("#submit"));
        page.batch(&steps).await?;
        page.batch(&[Step::expect_count(".error", 20), Step::expect_contains("#error-f20", "at least 3")]).await?;
    });

    scenario!("S7", "sequential", |page| {
        page.goto(&url("/s7")).await?;
        page.expect_count("tbody tr", 500).await?;
        page.expect_contains("tbody tr:nth-child(250)", "Row 250").await?;
    });
    scenario!("S7", "batched", |page| {
        page.goto(&url("/s7")).await?;
        page.batch(&[Step::expect_count("tbody tr", 500), Step::expect_contains("tbody tr:nth-child(250)", "Row 250")]).await?;
    });

    scenario!("S8", "sequential", |page| {
        page.goto(&url("/s8")).await?;
        for i in 1..=50 {
            page.click("#inc").await?;
            page.expect_text("#count", &i.to_string()).await?;
        }
    });
    scenario!("S8", "batched", |page| {
        page.goto(&url("/s8")).await?;
        let steps: Vec<Step> = (1..=50).flat_map(|i| [Step::click("#inc"), Step::expect_text("#count", i.to_string())]).collect();
        page.batch(&steps).await?;
    });

    // S9 is the whole per-test overhead: a fresh context, one page load, one check, tear-down.
    let mut overhead = Vec::with_capacity(runs);
    for i in 0..warmup + runs {
        let start = Instant::now();
        let page = browser.new_page().await?;
        page.goto(&url("/s9")).await?;
        page.expect_text("#ready", "Ready").await?;
        browser.release(page);
        if i >= warmup {
            overhead.push(start.elapsed());
        }
    }
    report("S9", "full test", overhead);

    browser.close().await
}

/// Runs a scenario on a fresh page each time, timing the steps only.
async fn time<F, Fut>(browser: &Browser, runs: usize, warmup: usize, steps: F) -> Result<Vec<Duration>>
where
    F: Fn(Page) -> Fut,
    Fut: Future<Output = Result<Page>>,
{
    let mut timings = Vec::with_capacity(runs);

    for i in 0..warmup + runs {
        let page = browser.new_page().await?;
        let start = Instant::now();
        let page = steps(page).await?;
        let elapsed = start.elapsed();
        browser.release(page);

        if i >= warmup {
            timings.push(elapsed);
        }
    }

    Ok(timings)
}

fn report(name: &str, mode: &str, mut timings: Vec<Duration>) {
    timings.sort();
    let ms = |d: Duration| d.as_secs_f64() * 1000.0;
    let median = timings[timings.len() / 2];
    let p95 = timings[((timings.len() as f64 * 0.95).ceil() as usize).saturating_sub(1)];

    println!("{name:<5} {mode:<11} {:>10.1} {:>10.1}", ms(median), ms(p95));
}
