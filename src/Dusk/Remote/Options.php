<?php

namespace BrowserDriver\Dusk\Remote;

use BrowserDriver\Page;
use Facebook\WebDriver\Cookie;
use Facebook\WebDriver\Exception\NoSuchCookieException;

/**
 * Cookies for the page's current URL, as WebDriver's manage() sees them. Window sizing is accepted
 * and ignored.
 */
class Options
{
    protected Page $page;

    public function __construct(protected RemoteDriver $driver)
    {
        $this->page = $driver->page;
    }

    public function getCookies()
    {
        $cookies = $this->page->cdp('Network.getCookies', ['urls' => [$this->page->url()]])['cookies'] ?? [];

        return array_map(fn (array $cookie) => Cookie::createFromArray(array_filter([
            'name' => $cookie['name'],
            'value' => $cookie['value'],
            'path' => $cookie['path'] ?? null,
            'domain' => $cookie['domain'] ?? null,
            'expiry' => ($cookie['session'] ?? false) ? null : (int) $cookie['expires'],
            'secure' => $cookie['secure'] ?? false,
            'httpOnly' => $cookie['httpOnly'] ?? false,
            'sameSite' => $cookie['sameSite'] ?? null,
        ], fn ($value) => $value !== null)), $cookies);
    }

    public function getCookieNamed($name)
    {
        foreach ($this->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        throw new NoSuchCookieException("no such cookie: {$name}");
    }

    public function addCookie($cookie)
    {
        $cookie = $cookie instanceof Cookie ? $cookie->toArray() : $cookie;

        $this->page->cdp('Network.setCookie', array_filter([
            'name' => $cookie['name'],
            'value' => (string) $cookie['value'],
            'url' => isset($cookie['domain']) ? null : $this->page->url(),
            'domain' => $cookie['domain'] ?? null,
            'path' => $cookie['path'] ?? '/',
            'secure' => $cookie['secure'] ?? null,
            'httpOnly' => $cookie['httpOnly'] ?? null,
            'sameSite' => $cookie['sameSite'] ?? null,
            'expires' => $cookie['expiry'] ?? null,
        ], fn ($value) => $value !== null));

        return $this;
    }

    public function deleteCookieNamed($name)
    {
        $this->page->cdp('Network.deleteCookies', ['name' => $name, 'url' => $this->page->url()]);

        return $this;
    }

    public function deleteAllCookies()
    {
        $this->page->cdp('Network.clearBrowserCookies');

        return $this;
    }

    public function window()
    {
        return new class
        {
            public function __call($method, $arguments)
            {
                return $this;
            }
        };
    }

    public function timeouts()
    {
        return new Timeouts($this->driver);
    }

    /**
     * WebDriver's browser log: the page's console messages and uncaught errors since the last
     * call. Dusk stores it on failure, and with storeConsoleLog().
     */
    public function getLog($type)
    {
        return $type === 'browser' ? $this->page->logs() : [];
    }
}
