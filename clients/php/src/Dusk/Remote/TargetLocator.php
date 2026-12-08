<?php

namespace BrowserDriver\Dusk\Remote;

use BadMethodCallException;
use Facebook\WebDriver\Exception\NoSuchAlertException;

class TargetLocator
{
    public function __construct(protected RemoteDriver $driver)
    {
        //
    }

    public function activeElement()
    {
        return new RemoteElement($this->driver, $this->driver->call(fn () => $this->driver->page->run('handleOf', [null])));
    }

    public function alert()
    {
        throw new NoSuchAlertException('no such alert: dialogs are not supported by the browser driver yet');
    }

    public function frame($frame)
    {
        throw new BadMethodCallException('Frames are not supported by the browser driver yet.');
    }

    public function defaultContent()
    {
        return $this->driver;
    }
}
