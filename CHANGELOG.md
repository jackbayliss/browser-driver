# Changelog

## v0.4.1

- Going to the URL the browser is already on, with a `#fragment`, no longer waits for a load that never comes
- Dusk's `waitForEvent()` gives up after its seconds when the event never fires. It used to wait forever
- Quitting an extra browser inside `browse()` no longer fails with "no page"

## v0.4.0

- A `popup` command, and `Page::popup()`, drive a window or tab that a page opened

## v0.3.1

- A click that loads a page no longer fails with "Inspected target navigated or closed" when the page goes away before the driver has finished

## v0.3.0

- A Docker image, `ghcr.io/jackbayliss/browser-driver`, with Chrome in it and a screen you can watch from your own browser. Set `BROWSER_DRIVER_URL` to where it's running, and Dusk and Pest use it with every option they have. It replaces the setup to copy in v0.2.3
- A command sent after Chrome has closed fails at once. It used to wait forever, which could also leave the driver running after the tests

## v0.2.3

- Docker: the README shows how to run tests in a container, including Laravel Sail, and how to watch them over VNC from your own browser
- A page that crashes, as Chrome's do when a container runs out of memory, fails its test at once and says why. It used to wait for up to an hour
- `BROWSER_DRIVER_HEADED` shows each test's window in front of the last one's, and slows down enough to follow
- Showing the browser on a machine without a screen says so, and how to add one in Docker
- A skill for Laravel Boost, which tells agents how to write, run and debug browser tests, locally and in GitHub Actions

## v0.2.2

- A window or tab that a test opens is closed when the test ends. One left open kept its page hidden for the next test, where animations never ended and clicks timed out
- A page that's used again always runs its JavaScript. Chrome could load it before JavaScript was back on, so its buttons did nothing
- Dusk: a page has as long to load as WebDriver gives it, 300 seconds, rather than the five that Dusk waits for other things. A visit on a slow machine failed here that passed on ChromeDriver
- Changing a page's `timeout` after it's opened also changes how long it has to load
- Chrome has 120 seconds to start rather than 30, for the first start on a cold machine
- The first check of a page with an `autofocus` element waits for Chrome to focus it

## v0.2.1

- Dragging onto a target below the fold no longer scrolls the source out from under the pointer, so the drop lands where it should

## v0.2.0

- Native HTML5 drag and drop: `draggable` elements, and SortableJS without `forceFallback`, drag and drop in Dusk's `drag()` and `dragOffset()` and Pest's `drag()`. The drag is handed over from Chrome and carried on with drag events, as Playwright does, so no step is merged away. ChromeDriver can't do this, so Dusk apps no longer need `forceFallback` to be tested
- The daemon has a `drag` command, so the client needs driverd v0.2.0

## v0.1.1

The first working release: v0.1.0 was published without its binaries, so it can't install. Use v0.1.1 or later.

- `pest --parallel` works on the driver
- Dusk's `attribute()` and `assertIndeterminate()` read attributes as ChromeDriver does
- Dusk's browser console log is stored on failure, as with ChromeDriver

## v0.1.0

The first release.

- Runs Laravel Dusk tests on the driver with the `UsesBrowserDriver` trait, and Pest browser tests with `BrowserDriver::use()`
- Passes Pest's own browser test suite (4.x and 5.x) and a Dusk suite covering every public Dusk method
- Downloads its own daemon, checks it against the release checksums, and caches it
- A GitHub Action that caches the driver and can pin the Chrome version
- Linux (x64, arm64), macOS (Intel, Apple silicon) and Windows (x64)
