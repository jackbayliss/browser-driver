<?php

namespace BrowserDriver\Dusk;

use BrowserDriver\Driver;
use BrowserDriver\Page;

/**
 * Runs a Dusk test case's browsers on the driver instead of WebDriver.
 *
 * Dusk's own browse() still runs the show, so browsers live exactly as long as they do in Dusk:
 * the first one is kept across browse() calls and tests until the test class finishes, keeping
 * its cookies and login, and extra ones close after each browse(). Each browser is a page from a
 * warm pool, wiped clean when it's handed back. Set BROWSER_DRIVER=webdriver to fall back to
 * Dusk's own WebDriver browsers.
 */
trait UsesBrowserDriver
{
    /**
     * The driver launches Chrome itself, so there is no ChromeDriver to start.
     */
    public static function startChromeDriver(array $arguments = [])
    {
        if (static::usingWebDriver()) {
            parent::startChromeDriver($arguments);
        }
    }

    protected function createWebDriver()
    {
        if (static::usingWebDriver()) {
            return parent::createWebDriver();
        }

        $page = Driver::instance()->newPage(Browser::$waitSeconds * 1000);

        // As long as WebDriver gives a page to load, however soon Dusk's own waits run out.
        $page->loadTimeout = 300_000;

        return $page;
    }

    protected function newBrowser($driver)
    {
        return $driver instanceof Page ? new Browser($driver) : parent::newBrowser($driver);
    }

    /**
     * Whether this run should use Dusk's own WebDriver browsers.
     */
    public static function usingWebDriver(): bool
    {
        return ($_ENV['BROWSER_DRIVER'] ?? $_SERVER['BROWSER_DRIVER'] ?? getenv('BROWSER_DRIVER')) === 'webdriver';
    }
}
