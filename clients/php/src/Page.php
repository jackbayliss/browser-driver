<?php

namespace BrowserDriver;

class Page
{
    /**
     * Create a new page instance.
     */
    /**
     * Whether this page has been sent anywhere yet. A recycled page still shows the last test's
     * frozen document until then, and a frozen document runs no scripts.
     */
    public bool $visited = false;

    public function __construct(
        protected Driver $driver,
        public readonly string $id,
        public int $timeout = 5000,
    ) {
        //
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
     */
    public function click(string $selector): static
    {
        return $this->tap('click', ['selector' => $selector]);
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
        return $this->driver->send('dialog', ['page' => $this->id]);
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
        return $this->driver->send('cdp', ['page' => $this->id, 'method' => $method, 'params' => (object) $params]);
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
        return $this->driver->send('run', [
            'page' => $this->id,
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
        return $this->driver->send('evaluate', ['page' => $this->id, 'expression' => $expression]);
    }

    /**
     * Get the page's current URL.
     */
    public function url(): string
    {
        return $this->driver->send('url', ['page' => $this->id]);
    }

    /**
     * Get every cookie the page can see.
     */
    public function cookies(): array
    {
        return $this->driver->send('cookies', ['page' => $this->id]);
    }

    /**
     * Save a PNG of the viewport to the given path.
     */
    public function screenshot(string $path): string
    {
        return $this->driver->send('screenshot', ['page' => $this->id, 'path' => $path]);
    }

    /**
     * Hand the page back to be reset and reused.
     */
    public function release(): void
    {
        $this->driver->send('release', ['page' => $this->id]);
    }

    /**
     * Send a command for this page and return the page.
     */
    protected function tap(string $command, array $payload = []): static
    {
        $this->driver->send($command, ['page' => $this->id] + $payload);

        return $this;
    }
}
