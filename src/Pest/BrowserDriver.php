<?php

namespace BrowserDriver\Pest;

use BrowserDriver\DriverException;
use Closure;
use Pest\Browser\Playwright\Servers\AlreadyStartedPlaywrightServer;
use Pest\Browser\ServerManager;
use Pest\Plugins\Parallel;

/**
 * Runs Pest's browser tests on the browser driver instead of Playwright. Call it from tests/Pest.php:
 *
 *     BrowserDriver\Pest\BrowserDriver::use();
 *
 * Everything else about Pest's browser plugin stays: its API, its in-process HTTP server (so tests
 * can use RefreshDatabase and actingAs()), screenshots on failure. Set BROWSER_DRIVER=playwright
 * to run on Playwright again.
 */
final class BrowserDriver
{
    /**
     * Options for the driver, as BrowserDriver\Driver takes them (binary, headed, pool, chrome...).
     *
     * @var array<string, mixed>
     */
    private static array $options = [];

    private static bool $installed = false;

    /**
     * @param  array<string, mixed>  $options
     */
    public static function use(array $options = []): void
    {
        self::$options = $options;

        if (self::$installed || self::usingPlaywright()) {
            return;
        }

        // Pest's Client must not have been loaded yet, or ours couldn't take its name.
        if (class_exists(\Pest\Browser\Playwright\Client::class, false)) {
            throw new DriverException('Pest\'s Playwright client was loaded before BrowserDriver::use(). Call it first thing in tests/Pest.php.');
        }

        require_once dirname(__DIR__, 2).'/pest/Client.php';
        self::$installed = true;

        // Pest's server manager starts a Node Playwright server unless it already has one.
        Closure::bind(static function (): void {
            ServerManager::instance()->playwright = new DriverServer;
        }, null, ServerManager::class)();

        // With --parallel, Pest's workers look for the Playwright server the main process started.
        // There isn't one: each worker runs its own driver, so leave a record saying so, in a file of
        // the worker's own where Pest allows it (5.x) and Pest's shared one otherwise (4.x).
        if (class_exists(Parallel::class) && Parallel::isWorker()) {
            putenv('PEST_BROWSER_STATE_FILE='.sys_get_temp_dir().DIRECTORY_SEPARATOR.'browser-driver-pest-'.getmypid().'.json');

            AlreadyStartedPlaywrightServer::persist('browser-driver', 0);
        }
    }

    /**
     * Whether this run should use Pest's own Playwright browsers.
     */
    public static function usingPlaywright(): bool
    {
        return ($_ENV['BROWSER_DRIVER'] ?? $_SERVER['BROWSER_DRIVER'] ?? getenv('BROWSER_DRIVER')) === 'playwright';
    }

    /**
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return self::$options;
    }
}
