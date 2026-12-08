# browser-driver

A browser driver for tests, built for speed. A Rust daemon speaks CDP directly to Chrome, runs batches of steps inside the page, and serves thin clients for any language.

## Layout

- `crates/core` — the driver: launches Chrome, speaks CDP over one websocket, pools and recycles pages.
- `crates/driverd` — the daemon that will serve clients over the wire protocol (not started).
- `runtime/` — JS injected into every page: event-driven waits, actionability checks, batched step runner.
- `protocol/` — the wire protocol spec and the conformance suite every client must pass.
- `clients/php` — the PHP client, with Dusk and Pest adapters on top.
- `clients/node` — a second client, to prove the protocol isn't shaped around PHP.

## What makes it fast

- **One hop.** CDP straight to Chrome over a single websocket with TCP_NODELAY. Independent commands go out together in one round trip.
- **Waits run in the page.** A `MutationObserver` plus animation-end events resolve the moment a condition holds. There is no polling over the wire.
- **Actionability in one call.** Visible, enabled, not animating and not covered are all checked in the page, then the click is sent as trusted mouse events.
- **Batches.** `page.batch(&[...])` runs a whole chain of steps in one round trip.
- **Recycled pages.** Finished pages are frozen, their cookies and storage are cleared, and they are reused, keeping a warm renderer process and HTTP cache. A new context per test costs over 150 ms on Windows.
- **Fast animations (opt-in).** `animation_speed` plays CSS transitions and animations faster while still firing their end events.

## Try it

Start the bench app (from `browser-bench`, with OPcache on):

```bash
cd public && php -d zend_extension=opcache -d opcache.enable_cli=1 -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

Then:

```bash
cargo run --release --example scenarios    # every scenario, sequential and batched
cargo run --release --example isolation    # recycled pages start clean
cargo run --release --example profile      # per-test overhead by phase
```
