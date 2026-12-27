<?php

namespace BrowserDriver;

class Page
{
    /**
     * Whether this page has been sent anywhere yet. A recycled page still shows the last test's
     * frozen document until then, and a frozen document runs no scripts.
     */
    public bool $visited = false;

    /**
     * How many milliseconds a document has to load, or null for the same as everything else.
     */
    public ?int $loadTimeout = null;

    /**
     * The child frame element commands run in, by its Chrome frame id, or null for the main frame.
     */
    protected ?string $frame = null;

    /**
     * Create a new page instance.
     */
    public function __construct(
        protected Driver $driver,
        public readonly string $id,
        public int $timeout = 5000,
    ) {
        //
    }

    /**
     * Get the page scoped to one of its child frames, by the frame id contentFrame() gives, or
     * back to its main frame with null. Element commands then find and act on elements there.
     */
    public function inFrame(?string $frame): static
    {
        $page = clone $this;
        $page->frame = $frame;

        return $page;
    }

    /**
     * The frame id of the page shown by the iframe the selector finds, or null if there is none.
     */
    public function contentFrame(string $selector): ?string
    {
        return $this->send('contentFrame', ['selector' => $selector]);
    }

    /**
     * Navigate to the given URL and wait for it to load.
     */
    public function goto(string $url): static
    {
        $this->tap('goto', ['url' => $url]);
        $this->visited = true;

        return $this;
    }

    /**
     * Go back one page in history and wait for it to load.
     */
    public function back(): static
    {
        return $this->tap('back');
    }

    /**
     * Go forward one page in history and wait for it to load.
     */
    public function forward(): static
    {
        return $this->tap('forward');
    }

    /**
     * Click the element with trusted mouse events once it's visible, enabled, still and uncovered.
     *
     * Options: button (left, right or middle), clickCount (2 for a double click), and modifiers,
     * the keys held down as CDP counts them (Alt 1, Control 2, Meta 4, Shift 8).
     *
     * @param  array{button?: string, clickCount?: int, modifiers?: int}  $options
     */
    public function click(string $selector, array $options = []): static
    {
        return $this->tap('click', ['selector' => $selector] + $options);
    }

    /**
     * The point in the viewport the element would be clicked at, once it can be, or null for an
     * option, which is chosen rather than clicked.
     *
     * @return array{x: float, y: float}|null
     */
    public function point(string $selector): ?array
    {
        return $this->send('point', ['selector' => $selector]);
    }

    /**
     * Drag the element onto another, or by an offset given as [x, y], with trusted input. Native
     * HTML5 drags are carried through with drag events, so draggable elements drop as they would
     * by hand. Returns the point the pointer ends up at.
     *
     * @param  string|array{0: float, 1: float}  $target
     * @return array{x: float, y: float}
     */
    public function drag(string $selector, string|array $target, int $modifiers = 0): array
    {
        return $this->send('drag', [
            'selector' => $selector,
            is_string($target) ? 'target' : 'offset' => $target,
            'modifiers' => $modifiers,
        ]);
    }

    /**
     * Put files in the file input, as if they were chosen in the file picker.
     *
     * @param  list<string>  $files
     */
    public function attach(string $selector, array $files): static
    {
        return $this->tap('setFiles', ['selector' => $selector, 'files' => array_values($files)]);
    }

    /**
     * Grant the page's context permissions, such as geolocation, for every origin or the given one.
     * They're taken back when the page is released.
     *
     * @param  list<string>  $permissions
     */
    public function grantPermissions(array $permissions, ?string $origin = null): static
    {
        return $this->tap('grantPermissions', array_filter(['permissions' => array_values($permissions), 'origin' => $origin]));
    }

    /**
     * Replace the field's contents with trusted text input.
     */
    public function fill(string $selector, string $text): static
    {
        return $this->tap('fill', ['selector' => $selector, 'text' => $text]);
    }

    /**
     * The open JavaScript dialog (type, message, defaultPrompt), or null.
     */
    public function dialog(): ?array
    {
        return $this->send('dialog');
    }

    /**
     * Accept or dismiss the open dialog, answering a prompt with the given text.
     */
    public function handleDialog(bool $accept, ?string $text = null): static
    {
        return $this->tap('handleDialog', array_filter(['accept' => $accept, 'text' => $text], fn ($value) => $value !== null));
    }

    /**
     * Send a raw Chrome DevTools Protocol command to this page's session.
     */
    public function cdp(string $method, array $params = []): mixed
    {
        return $this->send('cdp', ['method' => $method, 'params' => (object) $params]);
    }

    /**
     * Type into the element with trusted key events: text, "{enter}"-style named keys, and
     * arrays as chords, such as ['{shift}', 'taylor'].
     */
    public function keys(string $selector, array $keys): static
    {
        return $this->tap('keys', ['selector' => $selector, 'keys' => array_values($keys)]);
    }

    /**
     * Wait until the element's text is exactly the given text.
     */
    public function expectText(string $selector, string $text): static
    {
        $this->run('text', [$selector, $text, false]);

        return $this;
    }

    /**
     * Wait until the element's text contains the given text.
     */
    public function expectContains(string $selector, string $text): static
    {
        $this->run('text', [$selector, $text, true]);

        return $this;
    }

    /**
     * Wait until the selector matches exactly the given number of elements.
     */
    public function expectCount(string $selector, int $count): static
    {
        $this->run('count', [$selector, $count]);

        return $this;
    }

    /**
     * Wait until the element is visible.
     */
    public function expectVisible(string $selector): static
    {
        $this->run('visible', [$selector]);

        return $this;
    }

    /**
     * Wait until no element matches the selector.
     */
    public function expectGone(string $selector): static
    {
        $this->run('gone', [$selector]);

        return $this;
    }

    /**
     * Run a chain of steps inside the page in a single round trip.
     *
     * @param  callable(\BrowserDriver\Batch): mixed|\BrowserDriver\Batch  $steps
     */
    public function batch(callable|Batch $steps): static
    {
        if (is_callable($steps)) {
            $steps($steps = new Batch);
        }

        return $this->tap('batch', ['steps' => $steps->toArray()]);
    }

    /**
     * Call a function of the in-page runtime. The page's timeout is passed as the last argument.
     */
    public function run(string $function, array $arguments = [], bool $readOnly = true): mixed
    {
        return $this->send('run', [
            'function' => $function,
            'args' => [...$arguments, $this->timeout],
            'readOnly' => $readOnly,
        ]);
    }

    /**
     * Evaluate a JavaScript expression and return its value.
     */
    public function evaluate(string $expression): mixed
    {
        return $this->send('evaluate', ['expression' => $expression]);
    }

    /**
     * Get the page's current URL.
     */
    public function url(): string
    {
        return $this->send('url');
    }

    /**
     * Get every cookie the page can see.
     */
    public function cookies(): array
    {
        return $this->send('cookies');
    }

    /**
     * Save a PNG of the viewport to the given path.
     */
    public function screenshot(string $path): string
    {
        return $this->send('screenshot', ['path' => $path]);
    }

    /**
     * The page's console messages and uncaught errors since the last call, oldest first, as
     * WebDriver's browser log gives them: level, message, source and timestamp.
     *
     * @return list<array{level: string, message: string, source: string, timestamp: int}>
     */
    public function logs(): array
    {
        return $this->send('logs');
    }

    /**
     * Everything the page has passed to __driverReport() since the last call, oldest first. Every
     * frame of the page has the function, it keeps working across navigations, and what's sent
     * reaches the client with its next command, so nothing a page reports before it navigates is lost.
     *
     * @return list<string>
     */
    public function reports(): array
    {
        return $this->driver->takeReports($this->id);
    }

    /**
     * Wait for a window or tab that the page opened, and get it as a page of its own. Releasing it
     * closes it.
     */
    public function popup(): static
    {
        return new static($this->driver, $this->send('popup'), $this->timeout);
    }

    /**
     * Hand the page back to be reset and reused.
     */
    public function release(): void
    {
        $this->send('release');
        $this->driver->takeReports($this->id);
    }

    /**
     * Send a command for this page and return the page.
     */
    protected function tap(string $command, array $payload = []): static
    {
        $this->send($command, $payload);

        return $this;
    }

    /**
     * Send a command for this page, in its frame, and return the value. The page's timeouts go with
     * it, so changing them applies from the next command.
     */
    protected function send(string $command, array $payload = []): mixed
    {
        $target = $this->frame === null ? ['page' => $this->id] : ['page' => $this->id, 'frame' => $this->frame];

        return $this->driver->send($command, $target + $payload + [
            'timeout' => $this->timeout,
            'loadTimeout' => $this->loadTimeout,
        ]);
    }
}
