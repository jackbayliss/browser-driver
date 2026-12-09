# Browser Driver: faster Laravel Dusk and Pest browser tests

Run your **Laravel Dusk** and **Pest browser tests** up to twice as fast, without changing a single test.

Browser Driver is a drop-in replacement for ChromeDriver and WebDriver in Dusk, and for Playwright in Pest's browser plugin. A small Rust daemon drives Chrome directly over the Chrome DevTools Protocol (CDP), so there's no Selenium, Node.js or Playwright in between. Your tests keep the API they already use: Dusk's `Browser`, or Pest's `visit()`.

- **Up to 2× faster** end-to-end tests on Linux, macOS and Windows
- **Nothing extra to install:** no ChromeDriver, no `npm install playwright`, only the Chrome you already have
- **One line to switch on, one env var to switch back**

| Suite | Before | On the driver |
| --- | --- | --- |
| Dusk, 36 tests (WebDriver) | 25.0 s | 12.3 s |
| Pest browser plugin's own suite, 237 tests (Playwright) | 246 s | 196 s |
| A typical quick Pest browser test, median | 0.32 s | 0.14 s |

## Install

```bash
composer require --dev jackbayliss/browser-driver
```

You need Chrome or Chromium, which most machines and every GitHub-hosted runner already have. The driver finds it, and downloads its own daemon the first time it runs.

### Pest

Make this the first line of `tests/Pest.php`:

```php
BrowserDriver\Pest\BrowserDriver::use();
```

That's it. You don't need `npm install playwright` or `npx playwright install`.

### Dusk

Add the trait to `tests/DuskTestCase.php`:

```php
abstract class DuskTestCase extends BaseTestCase
{
    use \BrowserDriver\Dusk\UsesBrowserDriver;
```

You don't need ChromeDriver either. The trait skips starting it.

### Switching back

To compare the two, or work around a problem, set `BROWSER_DRIVER=playwright` for Pest or `BROWSER_DRIVER=webdriver` for Dusk. Your tests then run exactly as they did before.

## Configuration

Everything is optional. Each setting is an environment variable, so `.env`, `phpunit.xml` and CI all work.

| Variable | Default | What it does |
| --- | --- | --- |
| `BROWSER_DRIVER_HEADED` | `false` | Show the browser window. |
| `BROWSER_DRIVER_CHROME` | found for you | The Chrome or Chromium to run. `CHROME_PATH` is also honoured. |
| `BROWSER_DRIVER_CHROME_ARGS` | | Extra Chrome flags, separated by spaces. |
| `BROWSER_DRIVER_WINDOW` | `1920,1080` | The window size. |
| `BROWSER_DRIVER_POOL` | `2` | How many pages to keep warm, ready for the next test. |
| `BROWSER_DRIVER_ANIMATION_SPEED` | `1` | Play CSS animations and transitions this many times faster. Their end events still fire. |
| `BROWSER_DRIVER_BINARY` | downloaded | A `driverd` to use instead of the release download. |
| `BROWSER_DRIVER_CACHE` | your cache directory | Where downloaded daemons are kept. |
| `BROWSER_DRIVER_DOWNLOAD_URL` | GitHub releases | A mirror to download daemons from. |

## Continuous integration

On GitHub Actions, `composer install` and your usual test command are all you need:

```yaml
- run: composer install
- run: vendor/bin/pest
```

The daemon is about 5 MB and is fetched once per version. To keep it in your cache, or to bake it into a Docker image, run `vendor/bin/browser-driver install` and cache the directory it prints.

## Compatibility

- Chrome and Chromium only. A Pest test that asks for Firefox or Safari runs in Chrome.
- PHP 8.3+ for Dusk, and PHP 8.4+ for Pest's browser plugin 4.x and 5.x.
- Linux (x64 and arm64), macOS (Intel and Apple silicon) and Windows.
- Pest's `--trace` runs, but no Playwright trace is saved.

Every push runs Pest's own browser test suite on the driver, plus brand-new Laravel apps with Dusk and with Pest on Linux, macOS and Windows. A nightly run catches new Pest, Dusk, Laravel and Chrome releases.

## Why it's fast

- **One hop.** CDP goes straight to Chrome over a single websocket. Independent commands go out together in one round trip.
- **Waits run in the page.** A `MutationObserver`, plus animation-end events, resolves a wait the moment its condition holds, with no polling over the wire.
- **Actionability in one call.** Visible, enabled, not animating and not covered are all checked in the page. The click then goes out as trusted mouse events.
- **Recycled pages.** A finished page is frozen, its cookies, storage and emulation are reset, and the page is reused. It keeps a warm renderer and HTTP cache, whereas a new browser context costs over 150 ms per test on Windows.
- **Batches.** A chain of steps can run in one round trip.

## Contributing

```
crates/core     launches Chrome, speaks CDP, pools and recycles pages
crates/driverd  the daemon clients talk to (newline-delimited JSON over TCP)
runtime/        JS injected into every page: waits, actionability, Playwright's selector engines
protocol/       the wire protocol
clients/php     the PHP client, with the Dusk and Pest adapters
```

```bash
cargo build --release                         # the PHP client uses target/release/driverd when it's there
cargo test && cargo clippy --all-targets      # Rust
cd clients/php && composer update && vendor/bin/pest
```

To run Pest's browser plugin suite on your build:

```bash
git clone https://github.com/pestphp/pest-plugin-browser && cd pest-plugin-browser && composer update
php ../browser-driver/.github/scripts/use-driver-in-pest-plugin.php .
vendor/bin/pest tests/Browser
```
