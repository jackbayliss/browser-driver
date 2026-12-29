<?php

namespace BrowserDriver\Dusk\Remote;

use BrowserDriver\DriverException;
use BrowserDriver\Page;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\ScriptTimeoutException;
use Facebook\WebDriver\Exception\StaleElementReferenceException;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\WebDriverBy;

/**
 * Stands in for php-webdriver's RemoteWebDriver, so the parts of Dusk that talk to WebDriver
 * directly run on the driver unchanged. It covers the calls Dusk makes, not all of WebDriver.
 */
class RemoteDriver
{
    /**
     * Text typed into the open prompt, sent when it's accepted.
     */
    public ?string $promptText = null;

    /**
     * Where the mouse is, in viewport pixels, and which modifier keys are held down.
     */
    public array $mouse = [0, 0];

    public int $modifiers = 0;

    /**
     * How long an async script has to call back, in seconds. WebDriver gives it thirty.
     */
    public float $scriptTimeout = 30;

    public function __construct(public Page $page)
    {
        //
    }

    public function get($url)
    {
        $this->page->goto($url);

        return $this;
    }

    public function getCurrentURL()
    {
        return $this->page->url();
    }

    public function getTitle()
    {
        return $this->page->evaluate('document.title');
    }

    public function getPageSource()
    {
        return $this->page->evaluate('document.documentElement.outerHTML');
    }

    public function findElement(WebDriverBy $by, ?int $parent = null)
    {
        return $this->findElements($by, $parent)[0]
            ?? throw new NoSuchElementException(sprintf('no such element: Unable to locate element: {"method":"%s","selector":"%s"}', $by->getMechanism(), $by->getValue()));
    }

    public function findElements(WebDriverBy $by, ?int $parent = null)
    {
        $handles = $this->call(fn () => $this->page->run('locate', [$by->getMechanism(), $by->getValue(), $parent]));

        return array_map(fn (int $handle) => new RemoteElement($this, $handle), $handles);
    }

    /**
     * Run a script as WebDriver does: a function body, with the arguments as `arguments`.
     */
    public function executeScript($script, array $arguments = [])
    {
        $arguments = implode(', ', array_map(fn ($argument) => $argument instanceof RemoteElement
            ? "globalThis.__driver.el({$argument->getID()})"
            : json_encode($argument), $arguments));

        return $this->call(fn () => $this->page->evaluate("(function () { {$script}\n}).apply(null, [{$arguments}])"));
    }

    public function executeAsyncScript($script, array $arguments = [])
    {
        $milliseconds = (int) ($this->scriptTimeout * 1000);

        $script = "return new Promise((resolve, reject) => {
            const expired = setTimeout(() => reject(new Error('script timeout')), {$milliseconds});
            const args = [...arguments, (value) => { clearTimeout(expired); resolve(value); }];
            (function () { {$script}\n}).apply(null, args);
        });";

        return $this->executeScript($script, $arguments);
    }

    /**
     * Retry a condition until it holds, as php-webdriver's WebDriverWait does.
     */
    public function wait($seconds = 30, $intervalMilliseconds = 250)
    {
        return new Wait($this, $seconds, $intervalMilliseconds);
    }

    public function switchTo()
    {
        return new TargetLocator($this);
    }

    public function navigate()
    {
        return new Navigation($this->page);
    }

    public function manage()
    {
        return new Options($this);
    }

    public function getKeyboard()
    {
        return new RemoteKeyboard($this);
    }

    /**
     * The browser is Chrome, which tells Dusk it can read the browser log.
     */
    public function getCapabilities()
    {
        return DesiredCapabilities::chrome();
    }

    public function takeScreenshot($path = null)
    {
        $path ??= tempnam(sys_get_temp_dir(), 'screenshot');

        $this->page->screenshot($path);

        return file_get_contents($path);
    }

    public function quit()
    {
        //
    }

    /**
     * Turn the driver's errors into the php-webdriver exceptions Dusk expects.
     */
    public function call(callable $callback)
    {
        try {
            return $callback();
        } catch (DriverException $e) {
            if (str_contains($e->getMessage(), 'stale element reference')) {
                throw new StaleElementReferenceException($e->getMessage());
            }

            if (str_contains($e->getMessage(), 'script timeout')) {
                throw new ScriptTimeoutException($e->getMessage());
            }

            throw $e;
        }
    }
}
