<?php

namespace BrowserDriver\Dusk\Remote;

use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;

class Wait
{
    public function __construct(protected RemoteDriver $driver, protected $seconds, protected $intervalMilliseconds)
    {
        //
    }

    public function until(callable $condition, $message = '')
    {
        $deadline = microtime(true) + $this->seconds;

        do {
            try {
                if ($value = $condition($this->driver)) {
                    return $value;
                }
            } catch (NoSuchElementException) {
                //
            }

            usleep((int) $this->intervalMilliseconds * 1000);
        } while (microtime(true) < $deadline);

        throw new TimeoutException($message);
    }
}
