<p align="center">
    <img src="https://raw.githubusercontent.com/jackbayliss/browser-driver/main/art/banner.png" alt="Browser Driver: Laravel Dusk and Pest browser tests, up to 2× faster" width="840">
</p>

<p align="center">
    <a href="https://github.com/jackbayliss/browser-driver/actions/workflows/tests.yml"><img src="https://github.com/jackbayliss/browser-driver/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
    <a href="https://packagist.org/packages/jackbayliss/browser-driver"><img src="https://img.shields.io/packagist/v/jackbayliss/browser-driver" alt="Latest version"></a>
    <a href="https://packagist.org/packages/jackbayliss/browser-driver"><img src="https://img.shields.io/packagist/dt/jackbayliss/browser-driver" alt="Total downloads"></a>
    <a href="https://packagist.org/packages/jackbayliss/browser-driver"><img src="https://img.shields.io/packagist/dependency-v/jackbayliss/browser-driver/php" alt="PHP version"></a>
    <a href="LICENSE.md"><img src="https://img.shields.io/packagist/l/jackbayliss/browser-driver" alt="License"></a>
</p>

# Browser Driver: a fast Chrome driver for PHP, Laravel Dusk and Pest

Drive Chrome from PHP, and run your **Laravel Dusk** and **Pest browser tests** on it up to twice as fast, without changing a single test.

Browser Driver is a small Rust daemon that drives Chrome directly over the Chrome DevTools Protocol (CDP), with a PHP client you can use anywhere: scripts, scrapers, screenshots, your own test tools. Dusk and Pest are supported natively: it's a drop-in replacement for ChromeDriver in Dusk and for Playwright in Pest's browser plugin, so your tests keep the API they already use, Dusk's `Browser` or Pest's `visit()`.

- **Up to 2× faster** end-to-end tests on Linux, macOS and Windows
- **Nothing extra to install:** no ChromeDriver, no Selenium, no Node or Playwright, only the Chrome you already have
- **Use it from any PHP code,** or switch Dusk and Pest onto it with one line
- **Real drag and drop:** native HTML5 drags and SortableJS work in Dusk, which ChromeDriver can't do
- **Ready for Docker:** [pull one image](#docker), and watch your tests from your own browser when you want to
- **One env var to switch back** to ChromeDriver or Playwright

| Suite | Before | With Browser Driver |
| --- | --- | --- |
| Dusk, 36 tests (WebDriver) | 25.0 s | 12.3 s |
| Pest browser plugin's own suite, 237 tests (Playwright) | 246 s | 196 s |
| A typical quick Pest browser test, median | 0.32 s | 0.14 s |

- [Getting started with Pest](#getting-started-with-pest)
- [Getting started with Dusk](#getting-started-with-dusk)
- [Using it from PHP](#using-it-from-php)
- [GitHub Actions](#github-actions)
- [Docker](#docker)
- [Working with AI agents](#working-with-ai-agents)
- [Configuration](#configuration)
- [Troubleshooting](#troubleshooting)
- [Compatibility](#compatibility)
- [FAQ](#faq)

## Requirements

- PHP 8.3 or newer (PHP 8.4 or newer for Pest's browser plugin)
- Google Chrome or Chromium, on the machine that runs the tests. Using Docker or Laravel Sail? [Pull the image](#docker) instead, which has Chrome in it

## Getting started with Pest

**1. Install the package** next to Pest's browser plugin:

```bash
composer require --dev pestphp/pest-plugin-browser jackbayliss/browser-driver
```

**2. Switch it on.** Make this the first line of `tests/Pest.php`:

```php
<?php

BrowserDriver\Pest\BrowserDriver::use();

pest()->extend(Tests\TestCase::class)->in('Feature', 'Browser');
```

**3. Run your tests** as usual:

```bash
vendor/bin/pest
```

That's everything. Skip Pest's `npm install playwright` and `npx playwright install` steps, because nothing here needs Node.

A browser test looks exactly as it does in Pest's documentation:

```php
it('signs in', function () {
    visit('/login')
        ->type('email', 'taylor@laravel.com')
        ->type('password', 'password')
        ->press('Sign in')
        ->assertSee('Dashboard');
});
```

## Getting started with Dusk

**1. Install the package** in an app that already uses Dusk:

```bash
composer require --dev jackbayliss/browser-driver
```

**2. Switch it on.** Add the trait to `tests/DuskTestCase.php`:

```php
abstract class DuskTestCase extends BaseTestCase
{
    use \BrowserDriver\Dusk\UsesBrowserDriver;

    // ...
}
```

**3. Run your tests** as usual:

```bash
php artisan dusk
```

You no longer need ChromeDriver, nor `php artisan dusk:chrome-driver`. The trait skips starting it, and the `driver()` method in your `DuskTestCase` is no longer used.

## Using it from PHP

Browser Driver isn't only for tests. Install it in any PHP 8.3+ project:

```bash
composer require jackbayliss/browser-driver
```

Then open a page and drive it:

```php
use BrowserDriver\Driver;

$page = Driver::instance()->newPage();

$page->goto('https://laravel.com')
    ->click('a[href="/docs"]')
    ->expectVisible('h1')
    ->screenshot('docs.png');

echo $page->url();

$page->release();
```

The driver downloads its daemon on first use and starts Chrome for you. Each page is isolated, with its own cookies and storage, and a released page is wiped and kept warm, so the next `newPage()` is almost instant. Selectors are CSS selectors.

| Method | What it does |
| --- | --- |
| `goto($url)`, `back()`, `forward()` | Navigate, and wait for the page to load. |
| `click($selector, $options)` | Click with real, trusted mouse events once the element is visible, enabled, still and uncovered. It's scrolled into view first, inside a scrolling container too. A click that navigates waits for the new page. Options: `button`, `clickCount`, `modifiers`. |
| `fill($selector, $text)` | Replace a field's contents with trusted typing. |
| `keys($selector, $keys)` | Type text, named keys and chords, as Dusk's `keys()` takes them: `['abc', ['{shift}', 'de'], '{enter}']`. |
| `drag($selector, $target)` | Drag onto another element, or by an `[x, y]` offset. Native HTML5 drags included. |
| `attach($selector, $files)` | Choose files in a file input. |
| `expectText()`, `expectContains()`, `expectCount()`, `expectVisible()`, `expectGone()` | Wait, inside the page, until the condition holds. Throws `DriverException` after the page's timeout. |
| `batch(fn (Batch $batch) => ...)` | Run a chain of clicks, fills and expectations inside the page in one round trip. Its events are dispatched by the page, so they aren't trusted. |
| `evaluate($javascript)` | Run JavaScript in the page and return its value. |
| `url()`, `cookies()`, `logs()`, `screenshot($path)` | Read the page: its URL, cookies, console messages, or a PNG. |
| `dialog()`, `handleDialog($accept, $text)` | See and answer an alert, confirm or prompt. |
| `inFrame($page->contentFrame($selector))` | Work inside an iframe. |
| `cdp($method, $params)` | Send any Chrome DevTools Protocol command. |
| `release()` | Hand the page back to the pool. |

`newPage()` takes a timeout in milliseconds for waits and expectations, 5000 by default. `Driver::instance()` takes the same settings as the [environment variables](#configuration), such as `['headed' => true, 'pool' => 4]`.

## Switching back

Set one environment variable and your tests run exactly as they did before:

```bash
BROWSER_DRIVER=playwright vendor/bin/pest    # Pest
BROWSER_DRIVER=webdriver php artisan dusk    # Dusk
```

This is useful for comparing the two, or for working around a problem while it's fixed. Please [open an issue](https://github.com/jackbayliss/browser-driver/issues) if you need it.

## GitHub Actions

The Chrome on GitHub's runners is enough, so a workflow needs nothing new:

```yaml
- run: composer install
- run: vendor/bin/pest    # or: php artisan dusk
```

Add the action to keep the driver in the Actions cache, or to pin the Chrome version:

```yaml
name: Browser tests

on: [push, pull_request]

jobs:
  browser:
    runs-on: ubuntu-latest

    steps:
      - uses: actions/checkout@v7

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'

      - uses: jackbayliss/browser-driver@v0
        # with:
        #   chrome: stable    # or beta, canary, or a version such as 131

      - run: composer install --no-interaction --prefer-dist

      - run: vendor/bin/pest    # or start your app and run: php artisan dusk
```

| Input | Default | What it does |
| --- | --- | --- |
| `chrome` | the runner's Chrome | A Chrome to install and test with: `stable`, `beta`, `dev`, `canary` or a version number. |
| `cache` | `true` | Keep the downloaded driver in the Actions cache. |

### Other CI services

If the machine that runs your tests has Chrome, there's nothing to add. If it doesn't, as in most containers, run the [Docker image](#docker) beside it. On GitLab, for example:

```yaml
browser-tests:
  image: php:8.4
  services:
    - name: ghcr.io/jackbayliss/browser-driver
      alias: browser
  variables:
    BROWSER_DRIVER_URL: browser:9222
  script:
    - vendor/bin/pest tests/Browser
```

A GitHub Actions job that runs in a `container` can have it as a service in the same way. One that doesn't already has Chrome, and is faster without it.

## Docker

Pull the image, and tell your tests where it is. It has Chrome in it, so your app's own image doesn't need a browser:

```yaml
services:
  app:
    # ...
    environment:
      BROWSER_DRIVER_URL: browser:9222

  browser:
    image: ghcr.io/jackbayliss/browser-driver
    ports:
      - '127.0.0.1:6080:6080'
```

Then run your tests as usual:

```bash
docker compose exec app vendor/bin/pest tests/Browser
```

With Laravel Sail, add `BROWSER_DRIVER_URL` to the `laravel.test` service. There's no Dockerfile to publish and nothing to rebuild.

It works for Dusk and for Pest, on Intel and ARM. The browser uses your tests' own network, so `localhost`, `laravel.test` and every other name mean the same to it as they do to your app. Files that a test attaches are copied over to it, so there's no folder to share between the two.

### Watching tests

Tests run without a window unless you ask for one. To watch, open [localhost:6080](http://localhost:6080), and run a test with `BROWSER_DRIVER_HEADED`:

```bash
docker compose exec -e BROWSER_DRIVER_HEADED=1 app vendor/bin/pest --filter="signs in"
```

The browser appears in the page you opened, slowed down enough to follow. Leave the page open, and the next run shows there too. To use a VNC app instead, publish port `5900`.

### Options

Everything under [Configuration](#configuration) is set on your app, and works with the image as it does without it. These are set on the `browser` service:

| Variable | Default | What it does |
| --- | --- | --- |
| `VNC_PASSWORD` | none | Asks for a password, of up to 8 characters, before showing the screen. |
| `SCREEN` | `1920x1080` | The size of the screen you watch. |

`latest` works with every version of the package from 0.3.0. To stay on one, use its version as the tag, such as `browser-driver:0.3.0`.

Keep its ports on your own machine, as above, or between containers. Whoever can reach them can use the browser.

### Installing Chrome yourself

You don't need the image if the one that runs your tests has Chrome. On Debian and Ubuntu, for Intel and ARM:

```dockerfile
RUN curl -fsSLo /tmp/chrome.deb "https://dl.google.com/linux/direct/google-chrome-stable_current_$(dpkg --print-architecture).deb" \
    && apt-get update \
    && apt-get install -y /tmp/chrome.deb
```

On Alpine, it's `RUN apk add --no-cache chromium`.

## Working with AI agents

The package comes with a skill for [Laravel Boost](https://github.com/laravel/boost), from version 0.2.3 on. It tells your agent how to run browser tests, what to look at when one fails, and how to set them up in Docker and GitHub Actions. Install it with:

```bash
php artisan boost:install
```

Then choose `jackbayliss/browser-driver` from the third-party packages. Not using Boost? Point your agent at [the skill](resources/boost/skills/browser-driver-development/SKILL.md).

## Configuration

Everything is optional. Each setting is an environment variable, so `.env`, `phpunit.xml` and CI all work.

| Variable | Default | What it does |
| --- | --- | --- |
| `BROWSER_DRIVER_HEADED` | `false` | Show the browser window while tests run, slowed down enough to follow. [In Docker too](#watching-tests). |
| `BROWSER_DRIVER_URL` | | Where the [Docker image](#docker) is running, such as `browser:9222`, to use its Chrome. |
| `BROWSER_DRIVER_CHROME` | found for you | The Chrome or Chromium to run. `CHROME_PATH` works too. |
| `BROWSER_DRIVER_CHROME_ARGS` | | Extra Chrome flags, separated by spaces. |
| `BROWSER_DRIVER_WINDOW` | `1920,1080` | The window size. |
| `BROWSER_DRIVER_POOL` | `2` | How many pages to keep warm for the next test. |
| `BROWSER_DRIVER_ANIMATION_SPEED` | `1` | Play CSS animations and transitions this many times faster. Their end events still fire. |
| `BROWSER_DRIVER_BINARY` | downloaded | A `driverd` binary to use instead of the release download. |
| `BROWSER_DRIVER_CACHE` | your cache folder | Where the downloaded driver is kept. |
| `BROWSER_DRIVER_DOWNLOAD_URL` | GitHub releases | A mirror to download the driver from. |

For example, to watch a test run:

```bash
BROWSER_DRIVER_HEADED=1 vendor/bin/pest --filter="signs in"
```

### Setting the language

Chrome is in US English unless you say otherwise, so a date field reads `01022003` as 2 January. To type dates the British way, and get 1 February:

```bash
BROWSER_DRIVER_CHROME_ARGS="--lang=en-GB"
```

This works on Linux, on Windows and with the [Docker image](#docker). On macOS, Chrome uses the system's language instead.

## Troubleshooting

**"Could not start Chrome".** No Chrome was found. Install Google Chrome or Chromium, or set `BROWSER_DRIVER_CHROME` to the browser's full path.

**"Chrome has no screen to show its window on".** `BROWSER_DRIVER_HEADED` is on, but there's no display. In Docker, use [the image](#docker), which has one. Anywhere else without one, such as CI, leave it off.

**"The page crashed".** Chrome usually ran out of memory. Give Docker more, or run fewer tests at once.

**"Could not reach the browser".** `BROWSER_DRIVER_URL` is set, but the [image](#docker) isn't running there. Check it with `docker compose ps`.

**"Could not download …".** The driver is downloaded from GitHub the first time it runs. Behind a firewall, download `driverd-<platform>` from the [releases page](https://github.com/jackbayliss/browser-driver/releases) yourself and set `BROWSER_DRIVER_BINARY` to it. You can also host the releases on a mirror and set `BROWSER_DRIVER_DOWNLOAD_URL`.

**"The browser driver is driverd/x, but this client needs driverd/y".** A cached driver is from another version. Run `vendor/bin/browser-driver install --force`.

**Something else.** The error message includes the reason. The full log is in `browser-driver.log` in your system's temp folder.

## Compatibility

| | |
| --- | --- |
| Test frameworks | Laravel Dusk; Pest's browser plugin 4.x and 5.x |
| Browsers | Google Chrome and Chromium. A Pest test that asks for Firefox or Safari runs in Chrome. |
| Systems | Linux (x64, arm64), macOS (Intel, Apple silicon), Windows (x64) |
| Drag and drop | Native HTML5 drag and drop works, in Dusk too: `draggable` elements, and SortableJS without `forceFallback`. ChromeDriver can only drag with the mouse. |
| Not supported | Pest's `--trace` runs, but no Playwright trace file is saved. |

Every change is tested against Pest's own browser test suite, and against brand-new Laravel apps with Dusk and with Pest on Linux, macOS and Windows. A nightly run catches new releases of Pest, Dusk, Laravel and Chrome.

## FAQ

### Do I have to change my tests?

No. Dusk's `Browser` and Pest's `visit()` work exactly as they do upstream. Every change is checked against Pest's own browser test suite, and against a Dusk suite that calls every public Dusk method, run on both the driver and ChromeDriver.

### Can I run Laravel Dusk without ChromeDriver?

Yes. With the `UsesBrowserDriver` trait, Dusk never starts ChromeDriver, so there's no `php artisan dusk:chrome-driver` and no ChromeDriver version to keep in step with Chrome.

### Can I run Pest browser tests without Node.js or Playwright?

Yes. Skip `npm install playwright` and `npx playwright install`: Browser Driver speaks to Chrome itself, so nothing here needs Node.

### Does drag and drop work?

Yes, including native HTML5 drag and drop: `draggable` elements, and SortableJS without `forceFallback`. Dusk's `drag()` and `dragOffset()` and Pest's `drag()` all carry a native drag through to the drop. ChromeDriver can only drag with the mouse, so if your app forces SortableJS into fallback mode for Dusk, it no longer has to.

### Does it work with `pest --parallel`?

Yes. Each worker runs its own driver and Chrome, so workers never share a page.

### Does it work with Firefox or Safari?

No. It drives Google Chrome and Chromium. A Pest test that asks for Firefox or Safari runs in Chrome.

### Why is it faster?

See [How it's so fast](#how-its-so-fast). In short: one hop to Chrome instead of two, waits that run inside the page instead of polling over the wire, and pages that are recycled between tests instead of rebuilt.

## How it's so fast

- **One hop.** CDP goes straight to Chrome over a single websocket, and independent commands go out together in one round trip.
- **Waits run in the page.** A `MutationObserver`, plus animation-end events, resolves a wait the moment its condition holds, with no polling over the wire.
- **Actionability in one call.** Visible, enabled, not animating and not covered are all checked inside the page before a click, which then goes out as trusted mouse events.
- **Recycled pages.** A finished page is frozen, its cookies, storage and settings are reset, and the page is reused. It keeps a warm renderer and HTTP cache, whereas a new browser context costs over 150 ms per test on Windows.

## Contributing

Read [CLAUDE.md](CLAUDE.md) first: it holds the rules every change follows, whoever or whatever writes it.

```
crates/core     launches Chrome, speaks CDP, pools and recycles pages
crates/driverd  the daemon the PHP client talks to (newline-delimited JSON over TCP)
runtime/        JavaScript injected into every page: waits, actionability, Playwright's selector engines
src/            the PHP package: the client, and the Dusk and Pest adapters
tests/          its tests, plus the Dusk suite run in a fresh Laravel app (tests/Laravel)
                and in Docker (tests/Docker)
resources/boost what agents are told about writing browser tests with it
action.yml      the GitHub Action
```

```bash
cargo build --release                       # the PHP client uses target/release/driverd when it's there
cargo test && cargo clippy --all-targets    # Rust
composer update && vendor/bin/pest
```

To run Pest's browser plugin suite on your build:

```bash
git clone https://github.com/pestphp/pest-plugin-browser && cd pest-plugin-browser && composer update
php ../browser-driver/.github/scripts/use-driver-in-pest-plugin.php .
vendor/bin/pest tests/Browser
```

## License

Browser Driver is open-source software licensed under the [MIT license](LICENSE.md).
