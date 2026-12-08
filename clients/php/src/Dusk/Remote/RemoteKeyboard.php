<?php

namespace BrowserDriver\Dusk\Remote;

use Facebook\WebDriver\WebDriverKeys;

/**
 * Stands in for php-webdriver's keyboard, used by Dusk's withKeyboard(): modifiers pressed here
 * stay down, for the keys typed and the clicks made until they're released.
 */
class RemoteKeyboard
{
    /**
     * Modifier keys: CDP key, code, key code and modifier bit.
     */
    protected const MODIFIERS = [
        WebDriverKeys::ALT => ['Alt', 'AltLeft', 18, 1],
        WebDriverKeys::CONTROL => ['Control', 'ControlLeft', 17, 2],
        WebDriverKeys::META => ['Meta', 'MetaLeft', 91, 4],
        WebDriverKeys::SHIFT => ['Shift', 'ShiftLeft', 16, 8],
    ];

    public function __construct(protected RemoteDriver $driver)
    {
        //
    }

    public function pressKey($key)
    {
        if ($modifier = static::MODIFIERS[$key] ?? null) {
            $this->driver->modifiers |= $modifier[3];

            return $this->dispatch('rawKeyDown', $modifier);
        }

        return $this->sendKeys($key);
    }

    public function releaseKey($key)
    {
        if ($modifier = static::MODIFIERS[$key] ?? null) {
            $this->driver->modifiers &= ~$modifier[3];

            return $this->dispatch('keyUp', $modifier);
        }

        return $this;
    }

    /**
     * Type into the focused element, with the held modifiers still down.
     */
    public function sendKeys($keys)
    {
        $held = array_keys(array_filter(static::MODIFIERS, fn ($modifier) => $this->driver->modifiers & $modifier[3]));
        $handle = $this->driver->call(fn () => $this->driver->page->run('handleOf', [null]));

        $this->driver->call(fn () => $this->driver->page->keys('handle='.$handle, [[...$held, ...(array) $keys]]));

        foreach ($held as $key) {
            $this->dispatch('rawKeyDown', static::MODIFIERS[$key]);
        }

        return $this;
    }

    protected function dispatch(string $type, array $modifier)
    {
        [$key, $code, $keyCode] = $modifier;

        $this->driver->page->cdp('Input.dispatchKeyEvent', [
            'type' => $type, 'key' => $key, 'code' => $code, 'windowsVirtualKeyCode' => $keyCode, 'modifiers' => $this->driver->modifiers,
        ]);

        return $this;
    }
}
