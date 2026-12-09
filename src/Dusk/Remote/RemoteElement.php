<?php

namespace BrowserDriver\Dusk\Remote;

use Facebook\WebDriver\Remote\FileDetector;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverDimension;
use Facebook\WebDriver\WebDriverElement;
use Facebook\WebDriver\WebDriverPoint;

/**
 * Stands in for php-webdriver's RemoteWebElement: a numbered handle on an element in the page.
 * Clicks and keys go through the driver's trusted input, with its actionability checks.
 */
class RemoteElement extends RemoteWebElement
{
    public function __construct(protected RemoteDriver $driver, protected int $handle)
    {
        //
    }

    public function getID()
    {
        return $this->handle;
    }

    /**
     * The handle as a selector the driver's commands accept.
     */
    public function selector(): string
    {
        return 'handle='.$this->handle;
    }

    public function click()
    {
        // An option is chosen, not clicked: its box is empty while the list is closed, so
        // ChromeDriver selects it and fires the select's events, and so does this.
        if ($this->js('el instanceof HTMLOptionElement')) {
            $this->js('(() => {
                const select = el.closest("select");
                el.selected = select?.multiple ? !el.selected : true;
                select?.dispatchEvent(new Event("input", { bubbles: true }));
                select?.dispatchEvent(new Event("change", { bubbles: true }));
            })()');

            return $this;
        }

        $this->driver->call(fn () => $this->driver->page->click($this->selector()));

        return $this;
    }

    public function clear()
    {
        $this->driver->call(fn () => $this->driver->page->fill($this->selector(), ''));

        return $this;
    }

    public function sendKeys($value)
    {
        if ($this->js('el.type') === 'file') {
            return $this->setFiles((array) $value);
        }

        $this->driver->call(fn () => $this->driver->page->keys($this->selector(), is_array($value) ? $value : [(string) $value]));

        return $this;
    }

    public function setFileDetector(FileDetector $detector)
    {
        return $this;
    }

    public function submit()
    {
        $this->js('(el.form ?? el).requestSubmit ? (el.form ?? el).requestSubmit() : (el.form ?? el).submit()');

        return $this;
    }

    public function getText()
    {
        return trim((string) $this->js('el.innerText ?? el.textContent'));
    }

    public function getTagName()
    {
        return strtolower($this->js('el.tagName'));
    }

    /**
     * An attribute, or the matching property for ones like value and checked, as WebDriver reads them.
     */
    /**
     * As Dusk gets it through php-webdriver and ChromeDriver: value and index from the property,
     * as the field holds them now; a boolean attribute as "true" when it's there; anything else as
     * the attribute's own text, never a property, so a checkbox's indeterminate state isn't one.
     */
    public function getAttribute($name)
    {
        if ($name === 'value' || $name === 'index') {
            $value = $this->getDomProperty($name);

            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }

            if ($value !== null) {
                return (string) $value;
            }
        }

        return $this->js('(() => {
            const booleans = ["allowfullscreen", "async", "autofocus", "autoplay", "checked", "controls", "default", "defer", "disabled", "formnovalidate", "hidden", "inert", "ismap", "itemscope", "loop", "multiple", "muted", "nomodule", "novalidate", "open", "playsinline", "readonly", "required", "reversed", "selected"];

            if (booleans.includes(name.toLowerCase())) {
                return el.hasAttribute(name) ? "true" : null;
            }

            return el.getAttribute(name);
        })()', compact('name'));
    }

    public function getDomProperty($name)
    {
        return $this->js('el[name]', compact('name'));
    }

    public function getCSSValue($name)
    {
        return $this->js('getComputedStyle(el).getPropertyValue(name)', compact('name'));
    }

    public function isDisplayed()
    {
        return $this->js('(() => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== "hidden" && s.display !== "none"; })()');
    }

    public function isEnabled()
    {
        return ! $this->js('el.matches(":disabled")');
    }

    public function isSelected()
    {
        return (bool) $this->js('el.checked ?? el.selected ?? false');
    }

    public function getLocation()
    {
        $rect = $this->js('(() => { const r = el.getBoundingClientRect(); return { x: r.x + scrollX, y: r.y + scrollY }; })()');

        return new WebDriverPoint($rect['x'], $rect['y']);
    }

    public function getSize()
    {
        $rect = $this->js('(() => { const r = el.getBoundingClientRect(); return { width: r.width, height: r.height }; })()');

        return new WebDriverDimension($rect['width'], $rect['height']);
    }

    public function findElement(WebDriverBy $by)
    {
        return $this->driver->findElement($by, $this->handle);
    }

    public function findElements(WebDriverBy $by)
    {
        return $this->driver->findElements($by, $this->handle);
    }

    public function equals(WebDriverElement $other)
    {
        return $other instanceof self && $other->getID() === $this->handle;
    }

    public function takeElementScreenshot($path = null)
    {
        $rect = $this->js('(() => { const r = el.getBoundingClientRect(); return { x: r.x + scrollX, y: r.y + scrollY, width: r.width, height: r.height }; })()');

        $data = base64_decode($this->driver->page->cdp('Page.captureScreenshot', [
            'format' => 'png',
            'clip' => $rect + ['scale' => 1],
            'captureBeyondViewport' => true,
        ])['data']);

        if ($path) {
            file_put_contents($path, $data);
        }

        return $data;
    }

    /**
     * Evaluate an expression with the element as `el` and the given variables in scope.
     */
    public function js(string $expression, array $variables = [])
    {
        $names = implode(', ', ['el', ...array_keys($variables)]);
        $values = implode(', ', ["globalThis.__driver.el({$this->handle})", ...array_map('json_encode', array_values($variables))]);

        return $this->driver->call(fn () => $this->driver->page->evaluate("(({$names}) => {$expression})({$values})"));
    }

    /**
     * Put files in a file input, as a user choosing them would.
     */
    protected function setFiles(array $paths)
    {
        $object = $this->driver->page->cdp('Runtime.evaluate', ['expression' => "globalThis.__driver.el({$this->handle})"]);

        $this->driver->page->cdp('DOM.setFileInputFiles', [
            'files' => array_map('realpath', $paths),
            'objectId' => $object['result']['objectId'],
        ]);

        return $this;
    }
}
