# browser-driver

A browser driver for tests, built for speed. A Rust daemon speaks CDP directly to Chrome, runs batches of steps inside the page, and serves thin clients for any language.

## Layout

- `crates/driverd` — the daemon: warm Chrome, context pool, CDP over one websocket.
- `runtime/` — JS injected into every page: event-driven waits, actionability checks, batched step runner.
- `protocol/` — the wire protocol spec and the conformance suite every client must pass.
- `clients/php` — the PHP client, with Dusk and Pest adapters on top.
- `clients/node` — a second client, to prove the protocol isn't shaped around PHP.
- `spike/` — the throwaway Phase 2 benchmark spike.

## Status

Workspace skeleton. Benchmarks live in the private `browser-bench` repo.
