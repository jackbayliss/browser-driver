# Changelog

## v0.1.0

The first release.

- Runs Laravel Dusk tests on the driver with the `UsesBrowserDriver` trait, and Pest browser tests with `BrowserDriver::use()`
- Passes Pest's own browser test suite (4.x and 5.x) and a Dusk suite covering every public Dusk method
- Downloads its own daemon, checks it against the release checksums, and caches it
- A GitHub Action that caches the driver and can pin the Chrome version
- Linux (x64, arm64), macOS (Intel, Apple silicon) and Windows (x64)
