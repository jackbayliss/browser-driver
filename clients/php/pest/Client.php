<?php

// This file declares Pest's own Playwright client class, so it lives outside src/: it's loaded
// once by BrowserDriver\Pest\BrowserDriver::use(), before Composer would load Pest's version.
// It must keep the public methods of the Client in pestphp/pest-plugin-browser, as Pest's own
// classes call them; check them against vendor/pestphp/pest-plugin-browser/src/Playwright/Client.php
// when Pest's browser plugin is upgraded.

namespace Pest\Browser\Playwright;

use BrowserDriver\Pest\PlaywrightProtocol;
use Generator;

/**
 * Stands in for Pest's Playwright client. Pest's browser API runs as it is; each Playwright message
 * it sends is answered by the browser driver, through PlaywrightProtocol, instead of a Playwright server.
 */
final class Client
{
    private static ?Client $instance = null;

    /**
     * Default timeout for requests in milliseconds.
     */
    private int $timeout = 5_000;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * Pest connects to its Playwright server here. The driver starts on first use instead.
     */
    public function connectTo(string $url): void
    {
        //
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $meta
     * @return Generator<array<string, mixed>>
     */
    public function execute(string $guid, string $method, array $params = [], array $meta = []): Generator
    {
        return PlaywrightProtocol::instance()->execute($guid, $method, $params);
    }

    public function disconnect(): void
    {
        //
    }

    public function setTimeout(int $timeout): void
    {
        $this->timeout = $timeout;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    /**
     * Pest's trace viewer reads these. Tracing isn't supported by the driver.
     *
     * @return array<string, array<int, array{file: string, line: int, function: string}>>
     */
    public function stacks(): array
    {
        return [];
    }

    public function flushStacks(): void
    {
        //
    }
}
