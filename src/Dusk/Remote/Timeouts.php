<?php

namespace BrowserDriver\Dusk\Remote;

/**
 * WebDriver's timeouts. Only the script timeout changes anything: the driver times pages and
 * elements itself, so the other two are accepted and ignored.
 */
class Timeouts
{
    public function __construct(protected RemoteDriver $driver)
    {
        //
    }

    public function setScriptTimeout($seconds)
    {
        $this->driver->scriptTimeout = (float) $seconds;

        return $this;
    }

    public function implicitlyWait($seconds)
    {
        return $this;
    }

    public function pageLoadTimeout($seconds)
    {
        return $this;
    }
}
