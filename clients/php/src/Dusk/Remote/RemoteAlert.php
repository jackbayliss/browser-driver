<?php

namespace BrowserDriver\Dusk\Remote;

class RemoteAlert
{
    public function __construct(protected RemoteDriver $driver, protected array $dialog)
    {
        //
    }

    public function getText()
    {
        return $this->dialog['message'] ?? '';
    }

    public function sendKeys($value)
    {
        $this->driver->promptText = (string) $value;

        return $this;
    }

    public function accept()
    {
        $this->driver->page->handleDialog(true, $this->driver->promptText);
        $this->driver->promptText = null;

        return $this;
    }

    public function dismiss()
    {
        $this->driver->page->handleDialog(false);
        $this->driver->promptText = null;

        return $this;
    }
}
