<?php

namespace BrowserDriver\Pest;

use BrowserDriver\DriverException;
use Closure;
use Pest\Browser\ServerManager;

/**
 * Runs Pest's browser tests on the browser driver instead of Playwright. Call it from tests/Pest.php:
 *
 *     BrowserDriver\Pest\BrowserDriver::use();
 *
 * Everything else about Pest's browser plugin stays: its API, its in-process HTTP server (so tests
 * can use RefreshDatabase and actingAs()), screenshots on failure. See README.md alongside.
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

        if (self::$installed) {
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
    }

    /**
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return self::$options;
    }
}
