<?php

namespace BrowserDriver\Dusk;

use BrowserDriver\Driver;
use Closure;
use ReflectionFunction;
use Throwable;

/**
 * Runs a Dusk test case's browse() calls on the driver instead of WebDriver.
 *
 * Every browse() call gets fresh pages: isolated contexts, recycled from a warm pool, so no cookies
 * or storage carry over from the previous test. Set BROWSER_DRIVER=webdriver to fall back to Dusk's
 * own WebDriver browsers.
 */
trait UsesBrowserDriver
{
    public function browse(Closure $callback)
    {
        if (static::usingWebDriver()) {
            return parent::browse($callback);
        }

        $driver = Driver::instance();
        $count = max(1, (new ReflectionFunction($callback))->getNumberOfParameters());

        $browsers = collect(range(1, $count))->map(
            fn () => new Browser($driver->newPage(Browser::$waitSeconds * 1000))
        );

        try {
            $callback(...$browsers->all());
        } catch (Throwable $e) {
            $this->captureFailuresFor($browsers);
            $this->storeSourceLogsFor($browsers);

            throw $e;
        } finally {
            $browsers->each(fn (Browser $browser) => $browser->driverPage->release());
        }
    }

    /**
     * Whether this run should use Dusk's own WebDriver browsers.
     */
    public static function usingWebDriver(): bool
    {
        return ($_ENV['BROWSER_DRIVER'] ?? $_SERVER['BROWSER_DRIVER'] ?? getenv('BROWSER_DRIVER')) === 'webdriver';
    }
}
