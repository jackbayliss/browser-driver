<?php

namespace BrowserDriver\Dusk;

use BrowserDriver\DriverException;
use BrowserDriver\Dusk\Remote\RemoteDriver;
use BrowserDriver\Page as DriverPage;
use Facebook\WebDriver\Exception\TimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser as DuskBrowser;
use Closure;
use Laravel\Dusk\Component;
use Laravel\Dusk\ElementResolver;
use Laravel\Dusk\Page;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * A Dusk browser running on the driver. It extends Dusk's own Browser, so tests that type-hint
 * Laravel\Dusk\Browser, Dusk pages and macros keep working. The common methods run inside the
 * page: waits pass the moment their condition holds, and assertions check once, as Dusk's do.
 * Everything else is Dusk's own code, talking to a WebDriver stand-in (Remote\RemoteDriver).
 */
class Browser extends DuskBrowser
{
    /**
     * How long assertions retry before failing. Zero fails straight away, as Dusk does.
     *
     * @var int
     */
    public static $assertionWaitSeconds = 0;

    /**
     * Whether the page has been handed back to the pool.
     */
    protected bool $released = false;

    /**
     * The viewport size resize() set, if any.
     */
    protected ?array $resized = null;

    /**
     * Create a new browser instance.
     */
    public function __construct(public DriverPage $driverPage, $resolver = null)
    {
        $driver = new RemoteDriver($driverPage);

        parent::__construct($driver, $resolver ?? new ElementResolver($driver));
    }

    public function with($selector, Closure $callback)
    {
        $callback($this->scoped($this->resolver->format($selector), $selector));

        return $this;
    }

    public function elsewhere($selector, Closure $callback)
    {
        $callback($this->scoped('body '.$selector, $selector));

        return $this;
    }

    public function component(Component $component)
    {
        return $this->scoped($this->resolver->format($component), $component);
    }

    public function keys($selector, ...$keys)
    {
        $this->driverPage->keys($this->format($selector), $this->parseKeys($keys));

        return $this;
    }

    public function visit($url)
    {
        if ($url instanceof Page) {
            $page = $url;
            $url = $page->url();
        }

        if (! Str::startsWith($url, ['http://', 'https://', 'about:', 'data:'])) {
            $url = rtrim(static::$baseUrl, '/').'/'.ltrim($url, '/');
        }

        $this->leaveFor($url);

        if (isset($page)) {
            $this->on($page);
        }

        return $this;
    }

    public function refresh()
    {
        $url = $this->driverPage->url();

        // Visiting a URL with a fragment again only scrolls to it, so ask the page to reload.
        if (str_contains($url, '#')) {
            return $this->waitForReload(fn () => $this->script('location.reload()'), 300);
        }

        $this->leaveFor($url);

        return $this;
    }

    public function back()
    {
        $this->driverPage->back();

        return $this;
    }

    public function forward()
    {
        $this->driverPage->forward();

        return $this;
    }

    public function click($selector = null)
    {
        if ($selector === null) {
            return $this->mouseButton('mousePressed')->mouseButton('mouseReleased');
        }

        $this->driverPage->click($this->format($selector));

        return $this;
    }

    public function press($button)
    {
        $this->driverPage->click($this->lookup('button', $button));

        return $this;
    }

    public function clickLink($link, $element = 'a')
    {
        if ($element !== 'a') {
            return parent::clickLink($link, $element);
        }

        $this->driverPage->click($this->lookup('link', $link));

        return $this;
    }

    /**
     * Clear the field, then type into it key by key, as WebDriver's sendKeys() does.
     */
    public function type($field, $value)
    {
        $field = $this->field($field);

        $this->driverPage->fill($field, '');

        return $this->typeInto($field, (string) $value);
    }

    public function append($field, $value)
    {
        return $this->typeInto($this->field($field), (string) $value);
    }

    public function clear($field)
    {
        $this->driverPage->fill($this->field($field), '');

        return $this;
    }

    public function check($field, $value = null)
    {
        return $this->toggle($this->checkable($field, $value, 'checkbox'), true);
    }

    public function uncheck($field, $value = null)
    {
        return $this->toggle($this->checkable($field, $value, 'checkbox'), false);
    }

    public function radio($field, $value)
    {
        return $this->toggle($this->checkable($field, $value, 'radio'), true);
    }

    public function pause($milliseconds)
    {
        usleep($milliseconds * 1000);

        return $this;
    }

    public function waitFor($selector, $seconds = null)
    {
        return $this->waiting($seconds, fn () => $this->driverPage->run('visible', [$this->format($selector)]),
            $this->formatTimeOutMessage('Waited %s seconds for selector', $selector));
    }

    public function waitUntilMissing($selector, $seconds = null)
    {
        return $this->waiting($seconds, fn () => $this->driverPage->run('gone', [$this->format($selector)]),
            $this->formatTimeOutMessage('Waited %s seconds for removal of selector', $selector));
    }

    public function waitForText($text, $seconds = null, $ignoreCase = false)
    {
        $text = Arr::wrap($text);

        return $this->waiting($seconds, fn () => $this->driverPage->run('sees', [$this->format('') ?: 'body', $text, (bool) $ignoreCase]),
            $this->formatTimeOutMessage('Waited %s seconds for text', implode("', '", $text)));
    }

    public function waitForTextIn($selector, $text, $seconds = null, $ignoreCase = false)
    {
        $this->waiting($seconds, fn () => $this->driverPage->run('sees', [$this->format($selector) ?: 'body', $text, (bool) $ignoreCase]),
            'Waited %s seconds for text "'.$this->escapePercentCharacters($text).'" in selector '.$selector);

        // Dusk waits by polling assertSeeIn(), so the wait counts as an assertion.
        PHPUnit::assertTrue(true);

        return $this;
    }

    public function waitForLink($link, $seconds = null)
    {
        return $this->waiting($seconds, fn () => $this->driverPage->run('visible', [$this->lookup('link', $link)]),
            $this->formatTimeOutMessage('Waited %s seconds for link', $link));
    }

    public function waitUntil($script, $seconds = null, $message = null)
    {
        return $this->waiting($seconds, fn () => $this->driverPage->run('waitScript', [$script]),
            $message ?? 'Waited %s seconds for callback.');
    }

    public function assertSee($text, $ignoreCase = false)
    {
        return $this->assertSeeIn('', $text, $ignoreCase);
    }

    public function assertDontSee($text, $ignoreCase = false)
    {
        return $this->assertDontSeeIn('', $text, $ignoreCase);
    }

    public function assertSeeIn($selector, $text, $ignoreCase = false)
    {
        $target = $this->format($selector ?: '') ?: 'body';

        return $this->asserting(
            fn () => $this->driverPage->run('sees', [$target, $text, (bool) $ignoreCase]),
            "Did not see expected text [{$text}] within element [{$target}].",
        );
    }

    public function assertDontSeeIn($selector, $text, $ignoreCase = false)
    {
        $target = $this->format($selector ?: '') ?: 'body';

        return $this->asserting(
            fn () => $this->driverPage->run('noText', [$target, $text, (bool) $ignoreCase]),
            "Saw unexpected text [{$text}] within element [{$target}].",
        );
    }

    public function assertSeeLink($link)
    {
        return $this->asserting(fn () => $this->driverPage->run('visible', [$this->lookup('link', $link)]), "Did not see expected link [{$link}].");
    }

    public function assertPathIs($path)
    {
        return $this->asserting(fn () => $this->driverPage->run('pathIs', [$path]), "Actual path does not equal expected path [{$path}].");
    }

    public function assertPresent($selector)
    {
        $target = $this->format($selector);

        return $this->asserting(fn () => $this->driverPage->run('present', [$target]), "Element [{$target}] is not present.");
    }

    public function assertMissing($selector)
    {
        $target = $this->format($selector);

        return $this->asserting(fn () => $this->driverPage->run('gone', [$target]), "Saw unexpected element [{$target}].");
    }

    public function assertVisible($selector)
    {
        $target = $this->format($selector);

        return $this->asserting(fn () => $this->driverPage->run('visible', [$target]), "Element [{$target}] is not visible.");
    }

    public function assertCount($selector, $expected)
    {
        $target = $this->format($selector);

        return $this->asserting(
            fn () => $this->driverPage->run('count', [$target, (int) $expected]),
            "Expected element [{$target}] exactly {$expected} times.",
        );
    }

    public function assertInputValue($field, $value)
    {
        return $this->asserting(
            fn () => $this->driverPage->run('inputValue', [$this->field($field), (string) $value]),
            "Expected value [{$value}] for the [{$field}] input does not equal the actual value.",
        );
    }

    public function assertValue($selector, $value)
    {
        $target = $this->format($selector);

        $this->ensureElementSupportsValueAttribute($this->resolver->findOrFail($selector), $target);

        return $this->asserting(
            fn () => $this->driverPage->run('inputValue', [$target, (string) $value]),
            "Did not see expected value [{$value}] within element [{$target}].",
        );
    }

    public function assertRadioSelected($field, $value)
    {
        $target = $this->checkable($field, $value, 'radio');

        return $this->asserting(fn () => $this->driverPage->run('isChecked', [$target, true]), "Expected radio [{$field}] to be selected, but it wasn't.");
    }

    public function assertRadioNotSelected($field, $value = null)
    {
        $target = $this->checkable($field, $value, 'radio');

        return $this->asserting(fn () => $this->driverPage->run('isChecked', [$target, false]), "Radio [{$field}] was unexpectedly selected.");
    }

    public function assertChecked($field, $value = null)
    {
        $target = $this->checkable($field, $value, 'checkbox');

        return $this->asserting(fn () => $this->driverPage->run('isChecked', [$target, true]), "Expected checkbox [{$target}] to be checked, but it wasn't.");
    }

    public function assertNotChecked($field, $value = null)
    {
        $target = $this->checkable($field, $value, 'checkbox');

        return $this->asserting(fn () => $this->driverPage->run('isChecked', [$target, false]), "Checkbox [{$target}] was unexpectedly checked.");
    }

    public function waitForDialog($seconds = null)
    {
        $seconds ??= static::$waitSeconds;
        $deadline = microtime(true) + $seconds;

        while ($this->driverPage->dialog() === null) {
            if (microtime(true) > $deadline) {
                throw new \Facebook\WebDriver\Exception\TimeoutException("Waited {$seconds} seconds for dialog.");
            }

            usleep(10_000);
        }

        return $this;
    }

    public function withinFrame($selector, Closure $callback)
    {
        $prefix = $this->resolver->prefix;
        $this->resolver->prefix = $this->resolver->format($selector).' >>> body';

        try {
            $callback($this);
        } finally {
            $this->resolver->prefix = $prefix;
        }

        return $this;
    }

    public function mouseover($selector)
    {
        return $this->mouseTo($selector);
    }

    public function moveMouse($xOffset, $yOffset)
    {
        [$x, $y] = $this->driver->mouse;

        return $this->mouseEvent('mouseMoved', $x + $xOffset, $y + $yOffset);
    }

    public function clickAndHold($selector = null)
    {
        return $this->mouseTo($selector)->mouseButton('mousePressed');
    }

    public function releaseMouse()
    {
        return $this->mouseButton('mouseReleased');
    }

    public function doubleClick($selector = null)
    {
        return $this->mouseTo($selector)
            ->mouseButton('mousePressed')->mouseButton('mouseReleased')
            ->mouseButton('mousePressed', clickCount: 2)->mouseButton('mouseReleased', clickCount: 2);
    }

    public function rightClick($selector = null)
    {
        return $this->mouseTo($selector)
            ->mouseButton('mousePressed', 'right')
            ->mouseButton('mouseReleased', 'right');
    }

    public function controlClick($selector = null)
    {
        $modifier = PHP_OS_FAMILY === 'Darwin' ? 4 : 2;

        return $this->mouseTo($selector)
            ->mouseButton('mousePressed', modifiers: $modifier)
            ->mouseButton('mouseReleased', modifiers: $modifier);
    }

    public function drag($from, $to)
    {
        return $this->dragTo($from, $this->format($to));
    }

    public function dragOffset($selector, $x = 0, $y = 0)
    {
        return $this->dragTo($selector, [$x, $y]);
    }

    public function resize($width, $height)
    {
        $this->driverPage->cdp('Emulation.setDeviceMetricsOverride', [
            'width' => (int) $width, 'height' => (int) $height, 'deviceScaleFactor' => 0, 'mobile' => false,
        ]);

        $this->resized = [(int) $width, (int) $height];

        return $this;
    }

    /**
     * Back to the full window: the size a resize() set is dropped, and the page has laid out
     * at full size by the time this returns.
     */
    public function maximize()
    {
        if ($this->resized) {
            [$width, $height] = $this->resized;

            $this->driverPage->cdp('Emulation.clearDeviceMetricsOverride');

            // The size drops a frame or so later; wait for it rather than for a resize event,
            // which resize() may already have queued.
            $this->driverPage->evaluate("new Promise((resolve) => {
                const started = performance.now();
                const check = () => innerWidth !== {$width} || innerHeight !== {$height} || performance.now() - started > 1000
                    ? resolve()
                    : setTimeout(check, 5);
                check();
            })");

            $this->resized = null;
        }

        return $this;
    }

    /**
     * Dusk reads every browser's console when browse() ends, one the test has already quit
     * included. There's nothing left to read, and ChromeDriver lets that pass.
     */
    public function storeConsoleLog($name)
    {
        return $this->released ? $this : parent::storeConsoleLog($name);
    }

    /**
     * Hand the page back to the pool, wiped clean for the next browser.
     */
    public function quit()
    {
        if (! $this->released) {
            $this->released = true;
            $this->driverPage->release();
        }
    }

    /**
     * The middle of the element, once it can be clicked, in viewport pixels.
     */
    protected function pointOf(string $selector): array
    {
        $point = $this->driverPage->run('point', [$this->format($selector)]);

        return [$point['x'], $point['y']];
    }

    /**
     * Move the mouse to the element, or leave it where it is.
     */
    protected function mouseTo(?string $selector): static
    {
        return $selector === null ? $this : $this->mouseEvent('mouseMoved', ...$this->pointOf($selector));
    }

    /**
     * Drag the element onto a selector or by an [x, y] offset. The daemon makes the whole drag,
     * so a native HTML5 drag works too, which ChromeDriver has never managed.
     */
    protected function dragTo(string $selector, string|array $target): static
    {
        $point = $this->driverPage->drag($this->format($selector), $target, $this->driver->modifiers);

        $this->driver->mouse = [$point['x'], $point['y']];

        return $this;
    }

    protected function mouseButton(string $type, string $button = 'left', int $clickCount = 1, int $modifiers = 0): static
    {
        [$x, $y] = $this->driver->mouse;

        return $this->mouseEvent($type, $x, $y, $button, $clickCount, $modifiers);
    }

    protected function mouseEvent(string $type, float $x, float $y, string $button = 'none', int $clickCount = 0, int $modifiers = 0, int $buttons = 0): static
    {
        $this->driverPage->cdp('Input.dispatchMouseEvent', [
            'type' => $type,
            'x' => $x,
            'y' => $y,
            'button' => $button,
            'buttons' => $buttons ?: ($type === 'mousePressed' ? ($button === 'right' ? 2 : 1) : 0),
            'clickCount' => $clickCount,
            'modifiers' => $modifiers | $this->driver->modifiers,
        ]);

        $this->driver->mouse = [$x, $y];

        return $this;
    }

    /**
     * A browser scoped to the given selector, sharing this one's page.
     */
    protected function scoped(string $prefix, $selector): static
    {
        $browser = new static($this->driverPage, new ElementResolver($this->driver, $prefix));

        if ($this->page) {
            $browser->onWithoutAssert($this->page);
        }

        if ($selector instanceof Component) {
            $browser->onComponent($selector, $this->resolver);
        }

        return $browser;
    }

    /**
     * A CSS selector as Dusk resolves it: page and component elements, "@name", and the scope.
     */
    protected function format(string $selector): string
    {
        return $this->resolver->format($selector);
    }

    /**
     * A Dusk-style lookup ("button", "link" or "field") of the given name, inside the scope.
     */
    protected function lookup(string $kind, string $name): string
    {
        $prefix = $this->resolver->prefix;
        $this->resolver->prefix = '';

        try {
            $target = $kind.'='.$this->resolver->format($name);
        } finally {
            $this->resolver->prefix = $prefix;
        }

        return trim((string) $prefix) === '' ? $target : $prefix.' >>> '.$target;
    }

    /**
     * A field, found the way Dusk finds one: by id, then input, textarea or select name, then selector.
     */
    protected function field(string $field): string
    {
        return $this->lookup('field', $field);
    }

    /**
     * A checkbox or radio: the given value narrows a field name to one input.
     */
    protected function checkable(string $field, ?string $value, string $type): string
    {
        if ($value === null) {
            return $this->field($field);
        }

        $byName = $this->format(sprintf('input[type=%s][name="%s"][value="%s"]', $type, addslashes($field), addslashes($value)));

        // Dusk falls back to the field as a selector when nothing matches by name.
        return $this->driverPage->evaluate('!!document.querySelector('.json_encode($byName).')') ? $byName : $this->format($field);
    }

    /**
     * Click a checkbox or radio only if it isn't already in the wanted state.
     */
    protected function toggle(string $selector, bool $checked): static
    {
        if ($this->driverPage->run('checked', [$selector]) !== $checked) {
            $this->driverPage->click($selector);
        }

        return $this;
    }

    /**
     * Run a wait, holding out for the given seconds rather than the page's default.
     */
    protected function waiting(?int $seconds, callable $wait, ?string $message = null): static
    {
        $seconds ??= static::$waitSeconds;
        $default = $this->driverPage->timeout;
        $this->driverPage->timeout = $seconds * 1000;

        try {
            $wait();
        } catch (DriverException $e) {
            // A wait that runs out fails as Dusk's do, with its message.
            if ($message === null || ! str_contains($e->getMessage(), 'Timed out')) {
                throw $e;
            }

            throw new TimeoutException(sprintf($message, $seconds)."\n".$e->getMessage());
        } finally {
            $this->driverPage->timeout = $default;
        }

        return $this;
    }

    /**
     * Navigate, first letting the current page's requests finish, as a save sent just before
     * would otherwise be cut off. WebDriver's slower round trips usually hide that race.
     */
    protected function leaveFor(string $url): void
    {
        if ($this->driverPage->visited) {
            $this->driverPage->run('settled');
        }

        $this->driverPage->goto($url);
    }

    /**
     * Type key by key into a field that's already resolved, one character at a time, so text
     * like "{enter}" is typed as it reads rather than pressed as a key.
     */
    protected function typeInto(string $field, string $value): static
    {
        if ($value !== '') {
            $this->driverPage->keys($field, mb_str_split($value));
        }

        return $this;
    }

    /**
     * Turn a failed in-page check into a PHPUnit assertion failure, keeping the driver's detail.
     */
    protected function asserting(callable $check, string $message): static
    {
        try {
            $this->waiting(static::$assertionWaitSeconds, $check);
        } catch (DriverException $exception) {
            PHPUnit::fail($message."\n".$exception->getMessage());
        }

        PHPUnit::assertTrue(true);

        return $this;
    }
}
