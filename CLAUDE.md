# browser-driver

Runs existing Laravel Dusk and Pest browser tests on a Rust daemon that drives Chrome over CDP, about twice as fast, with no changes to the tests. Read README.md first.

These rules come from mistakes already made here. Follow them exactly. If one gets in the way, stop and ask; don't work around it.

## The promise

- **Users never change their tests.** Dusk's `Browser` API and Pest's `visit()` API behave exactly as upstream. If the driver behaves differently, the driver is wrong.
- **It just works.** `composer require --dev` plus one line (Pest) or one trait (Dusk) is the whole install: no Node, Playwright, ChromeDriver or config. Every manual step a user has to take is a bug.
- **Unsupported is loud.** A Playwright message the protocol doesn't handle throws "The browser driver doesn't support Playwright's X on Y yet". Never answer one with a silent success to make a test pass. The only deliberate no-op is tracing, and the README documents it.
- **Escape hatches stay working.** `BROWSER_DRIVER=playwright` (Pest) and `BROWSER_DRIVER=webdriver` (Dusk) must put users back on upstream untouched.

## Parity is measured, not claimed

- CI runs pestphp/pest-plugin-browser's own suite (newest 4.x and 5.x) on the driver. Its `--filter` excludes three tests that exercise Playwright itself: the trace archive, the websocket property and a second `initialize`. **Never add an exclusion, skip or `markTestIncomplete` to make CI green.** Fix the driver, or ask.
- Dusk parity is `tests/Laravel`: a Dusk suite, copied into a fresh Laravel app, that reaches every public Dusk method. CI runs it on the driver **and** on Dusk's own ChromeDriver (`BROWSER_DRIVER=webdriver`). A test that fails on ChromeDriver is a wrong test, so fix the test. A test that passes there but fails on the driver is a driver bug. A new Dusk method, or a fix to one, gets a test in that suite.
- CI also builds brand-new Laravel apps with Dusk and with Pest on Linux, macOS and Windows. A change that needs a user to do more than those jobs do breaks the promise.
- To work on parity locally: clone the plugin, run `.github/scripts/use-driver-in-pest-plugin.php` on it, run `vendor/bin/pest tests/Browser`, and compare with Playwright when unsure what upstream does.

## Recycled pages must start clean

Pages are reused between tests, so anything a test can change on a page has to be undone in `Page::reset()` / `reset_emulation()` in `crates/core/src/page.rs`. That covers: cookies, storage, history, viewport, locale, timezone, media, geolocation, user agent, touch, network conditions and permissions. Anything new that a test can set is added there **and** gets a test in `tests/Feature/RecyclingTest.php`.

## Speed is the product

- Waits run in the page and are event-driven (MutationObserver and animation events). Never poll over the wire, and never add `sleep`s to fix a flake. Find the race.
- Don't leave a CDP domain enabled on every page unless it's needed: each one streams events for every page. `Network` is turned on only while a test is offline, and reset turns it off.
- Independent CDP calls go out together (`tokio::join!` / `try_join!`), in one round trip.
- Before claiming a speed-up, measure it on the bench or the Pest suite and give before and after numbers.

## Ordering and races

- Replies and events arrive on one websocket, in order. Anything that must be seen before a later reply (page reports through `__driverReport`) is recorded in the connection's read loop (`connection.rs`), **not** in a listener task, which can fall behind.
- A flaky test is a real bug. Run it in a loop (`for i in $(seq 1 12)`) until it passes every time.

## Code

- **PHP** (`src/`, `bin/`, `pest/`): Laravel style, as Taylor Otwell would write it: expressive names, short methods, docblocks that say *why*. `src/` supports PHP **8.3**, so no property hooks, asymmetric visibility or `new Foo()->bar()`. Tests may use 8.4.
- **No PHP warnings, even suppressed ones.** Pest reports `@`-suppressed warnings in users' suites. Use `set_error_handler` around calls that can warn (see `Installer::download()`).
- **Rust**: `cargo fmt` (rustfmt.toml, width 140) and `cargo clippy --all-targets -- -D warnings` must pass.
- **Chrome flags**: Chrome honours only the last `--disable-features`, so `chrome_arguments()` merges them. Never add a second one.
- **Runtime JS** (`runtime/`) is compiled into the binary with `include_str!`. Rebuild driverd after changing it.

## Versions and releases

- There is one version. It's `[workspace.package] version` in `Cargo.toml`, and `Driver::VERSION` in `src/Driver.php` must match it (a test checks). The client refuses a daemon of another version.
- Releases make themselves. When Tests pass on main and the version has no published release yet, the Release workflow builds driverd for every platform, attaches the binaries plus `checksums.txt` to a draft, and only then publishes it, creating the tag `vX.Y.Z` at the tested commit. So **bumping the version on main is releasing it**: bump only when main is ready for every user. Pushing a tag `vX.Y.Z` by hand still releases that commit the same way. **Never draft or publish a release in GitHub's UI**: releases are immutable, so one published before the binaries are attached can never get them (v0.1.0 was lost that way). To list a release on the Marketplace, edit it afterwards and tick the box. The client downloads the binary for its own version.
- **The only tags are `vX.Y.Z` releases.** Packagist reads every tag as a version and locks it to its commit for good, so a tag like `v1` would publish "1.0.0" to Composer, and moving one is blocked. `uses: jackbayliss/browser-driver@v0` follows the `v0` tag, frozen at the commit Packagist has. That's fine because the action doesn't depend on the package version: it installs Chrome and caches whatever driver `composer.lock` needs. A change to `action.yml` therefore doesn't reach `@v0` users: tell them to pin `@vX.Y.Z` instead, which Dependabot keeps current.
- Wire protocol changes need a version bump, because old clients and new daemons must not meet silently.

## Tests

- Every behaviour fix comes with a test in `tests/Feature` (fixtures in `tests/Fixtures`, served by `php -S` on two origins for cross-origin cases).
- Run before pushing: `cargo test`, `cargo clippy --all-targets -- -D warnings`, `cargo build --release`, then `composer update && vendor/bin/pest`.

## Pull requests

- One change per PR, with a description of what changed, why, and how it was checked. For a parity fix, name the upstream test or Dusk/Pest method it fixes. For speed, give before and after numbers.
- Every job in the Tests workflow must be green: Rust on three operating systems, the PHP client, Pest's own suite on 4.x and 5.x, and the fresh Laravel apps. Don't re-run a failing job until it passes: a flaky job is a bug, so find it.
- A PR that adds a user-facing setting, behaviour or limitation updates README.md in the same PR.
- A PR that changes the wire protocol bumps the version.
