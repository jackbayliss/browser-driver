<?php

namespace BrowserDriver\Pest;

use Pest\Browser\Contracts\PlaywrightServer;

/**
 * Takes the place of Pest's Playwright server (a Node process), so Pest never starts one. The
 * browser driver is started by PlaywrightProtocol on first use, and stopped here with the run.
 */
final class DriverServer implements PlaywrightServer
{
    public function start(): void
    {
        //
    }

    public function stop(): void
    {
        PlaywrightProtocol::instance()->stop();
    }

    public function url(): string
    {
        return 'browser-driver';
    }
}
