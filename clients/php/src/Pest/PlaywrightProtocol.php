<?php

namespace BrowserDriver\Pest;

use BrowserDriver\Driver;
use BrowserDriver\DriverException;
use BrowserDriver\Page;
use Closure;
use Generator;
use Pest\Browser\Playwright\Client;
use Pest\Browser\Playwright\Playwright;
use PHPUnit\Framework\ExpectationFailedException;

/**
 * Answers the Playwright protocol messages Pest's browser plugin sends, using the browser driver.
 *
 * Pest's Playwright classes (Browser, Context, Page, Locator...) send every call as a message to an
 * object id, a "guid", and read back what Playwright would reply: a result, plus "__create__"
 * messages for any objects the call made. This hands out the same kind of ids and turns each call
 * into driver commands, so Pest's own classes run unchanged on top.
 *
 * The ids: "browser-type@chromium", "browser@1", "browser-context@N", and "page@N" with its main
 * frame "frame@N" (one frame per page, as child frames aren't supported yet). Only the calls Pest's
 * API makes are handled; any other fails with a message naming it.
 *
 * Playwright's rules for selectors, visibility and values live in runtime/playwright.js, which
 * runs in the page. Selectors are sent with a "pw=" prefix, or "pw!=" when Playwright's strict
 * mode is on (more than one match is then an error), so the driver's own click, fill and keys
 * commands resolve them too.
 */
final class PlaywrightProtocol
{
    /**
     * How long to hold a dragged element over its target before letting go. SortableJS's fallback
     * mode checks what's under the pointer on a 50ms interval, so a release any sooner is missed.
     */
    private const int DRAG_HOLD_MS = 120;

    /**
     * Mouse moves in a drag, so drag handlers see the pointer travel rather than jump.
     */
    private const int DRAG_STEPS = 5;

    private static ?self $instance = null;

    private ?Driver $driver = null;

    private int $lastId = 0;

    /**
     * Browser contexts, keyed by guid: their options, init scripts and pages.
     *
     * @var array<string, array{options: array<string, mixed>, scripts: list<string>, pages: list<string>}>
     */
    private array $contexts = [];

    /**
     * Pages, keyed by page guid: the driver page, its context, and its init script identifiers.
     *
     * @var array<string, array{page: Page, context: string, scripts: list<string>}>
     */
    private array $pages = [];

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * Answer one message, yielding what Playwright would send back for it.
     *
     * @param  array<string, mixed>  $params
     * @return Generator<array<string, mixed>>
     */
    public function execute(string $guid, string $method, array $params): Generator
    {
        $timeout = (int) ($params['timeout'] ?? Client::instance()->timeout());

        try {
            $messages = match ($this->typeOf($guid)) {
                '' => $this->root($method),
                'browser-type' => $this->browserType($method),
                'browser' => $this->browser($method, $params),
                'browser-context' => $this->context($guid, $method, $params, $timeout),
                'page' => $this->page($guid, $method, $params, $timeout),
                'frame' => $this->frame($guid, $method, $params, $timeout),
                default => $this->unsupported($guid, $method),
            };
        } catch (DriverException $exception) {
            throw new ExpectationFailedException($exception->getMessage());
        }

        yield from $messages;
    }

    /**
     * Close every page and stop the driver.
     */
    public function stop(): void
    {
        foreach (array_keys($this->contexts) as $context) {
            $this->closeContext($context);
        }

        $this->driver?->stop();
        $this->driver = null;
    }

    private function root(string $method): array
    {
        return match ($method) {
            'initialize' => [
                $this->created('', 'BrowserType', 'browser-type@chromium', ['name' => 'chromium', 'executablePath' => '']),
                $this->result([]),
            ],
            default => $this->unsupported('', $method),
        };
    }

    private function browserType(string $method): array
    {
        return match ($method) {
            'launch' => [$this->result(['browser' => ['guid' => 'browser@1']])],
            default => $this->unsupported('browser-type', $method),
        };
    }

    private function browser(string $method, array $params): array
    {
        switch ($method) {
            case 'newContext':
                $id = ++$this->lastId;
                $guid = 'browser-context@'.$id;
                $this->contexts[$guid] = ['options' => $params, 'scripts' => [], 'pages' => []];

                return [
                    $this->created('browser@1', 'BrowserContext', $guid, ['tracing' => ['guid' => 'tracing@'.$id]]),
                    $this->result(['context' => ['guid' => $guid]]),
                ];
            case 'close':
                foreach (array_keys($this->contexts) as $context) {
                    $this->closeContext($context);
                }

                return [$this->result([])];
            default:
                return $this->unsupported('browser', $method);
        }
    }

    private function context(string $guid, string $method, array $params, int $timeout): array
    {
        switch ($method) {
            case 'newPage':
                return $this->newPage($guid, $timeout);
            case 'addInitScript':
                $this->contexts[$guid]['scripts'][] = $params['source'];

                foreach ($this->contexts[$guid]['pages'] as $page) {
                    $this->addInitScript($page, $params['source']);
                }

                return [$this->result(['disposable' => ['guid' => 'disposable@'.++$this->lastId]])];
            case 'addCookies':
                foreach ($this->contexts[$guid]['pages'] as $page) {
                    $this->pages[$page]['page']->cdp('Network.setCookies', ['cookies' => $params['cookies']]);
                }

                return [$this->result([])];
            case 'close':
                $this->closeContext($guid);

                return [$this->result([])];
            default:
                return $this->unsupported($guid, $method);
        }
    }

    private function page(string $guid, string $method, array $params, int $timeout): array
    {
        $page = $this->driverPage($guid, $timeout);

        switch ($method) {
            case 'close':
                $this->closePage($guid);

                return [$this->result([])];
            case 'reload':
                $page->goto($page->url());

                return [$this->result(['response' => null])];
            case 'goBack':
                $page->back();

                return [$this->result(['response' => null])];
            case 'goForward':
                $page->forward();

                return [$this->result(['response' => null])];
            case 'waitForLoadState':
                return [$this->result([])]; // The driver's navigations already wait for the load event.
            case 'setViewportSize':
                $page->cdp('Emulation.setDeviceMetricsOverride', [
                    'width' => $params['viewportSize']['width'],
                    'height' => $params['viewportSize']['height'],
                    'deviceScaleFactor' => 1,
                    'mobile' => false,
                ]);

                return [$this->result([])];
            case 'screenshot':
                $path = tempnam(sys_get_temp_dir(), 'pest-screenshot-');
                $page->screenshot($path);
                $binary = base64_encode((string) file_get_contents($path));
                @unlink($path);

                return [$this->result(['binary' => $binary])];
            default:
                return $this->unsupported($guid, $method);
        }
    }

    private function frame(string $guid, string $method, array $params, int $timeout): array
    {
        $page = $this->driverPage($guid, $timeout);
        $selector = isset($params['selector']) ? $this->selector($params['selector'], $params['strict'] ?? false) : '';

        switch ($method) {
            case 'goto':
                $page->goto($params['url']);

                return [$this->result(['response' => null])];
            case 'evaluateExpression':
                return [$this->result(['value' => $page->run('evaluatePlaywright', [$params['expression'], $params['arg'] ?? null], readOnly: false)])];
            case 'title':
                return [$this->result(['value' => $page->evaluate('document.title')])];
            case 'content':
                return [$this->result(['value' => $page->evaluate('document.documentElement.outerHTML')])];
            case 'isVisible':
            case 'isHidden':
            case 'isEnabled':
            case 'isDisabled':
            case 'isEditable':
            case 'isChecked':
            case 'inputValue':
            case 'getAttribute':
            case 'textContent':
            case 'innerText':
            case 'innerHTML':
                return [$this->result(['value' => $page->run('playwright', [$method, $selector, $params])])];
            case 'querySelector':
                $handle = $page->run('playwright', ['querySelector', $selector, []]);

                return $handle === null ? [$this->result([])] : [
                    $this->created($guid, 'ElementHandle', 'handle@'.$handle, ['preview' => 'JSHandle@node']),
                    $this->result(['element' => ['guid' => 'handle@'.$handle]]),
                ];
            case 'selectOption':
                return [$this->result(['values' => $page->run('playwright', ['selectOption', $selector, ['options' => $params['options'] ?? []]], readOnly: false)])];
            case 'click':
                $page->click($selector);

                return [$this->result([])];
            case 'fill':
                if (! $page->run('playwright', ['fill', $selector, ['value' => $params['value']]], readOnly: false)) {
                    $page->fill($selector, $params['value']);
                }

                return [$this->result([])];
            case 'type':
                $page->keys($selector, [$params['text']]);

                return [$this->result([])];
            case 'press':
                $page->keys($selector, [$this->key($params['key'])]);

                return [$this->result([])];
            case 'check':
            case 'uncheck':
                $this->setChecked($page, $selector, $method === 'check');

                return [$this->result([])];
            case 'hover':
                $this->mouseTo($page, $this->pointOf($page, $selector));

                return [$this->result([])];
            case 'dragAndDrop':
                $this->drag($page, $this->selector($params['source'], $params['strict'] ?? false), $this->selector($params['target'], $params['strict'] ?? false));

                return [$this->result([])];
            case 'setInputFiles':
                $this->setInputFiles($page, $selector, $params['payloads'] ?? [], $params['localPaths'] ?? []);

                return [$this->result([])];
            default:
                return $this->unsupported($guid, $method);
        }
    }

    /**
     * Open a page in the context, set up as the context's options ask.
     */
    private function newPage(string $context, int $timeout): array
    {
        $id = ++$this->lastId;
        $guid = 'page@'.$id;
        $options = $this->contexts[$context]['options'];

        $this->pages[$guid] = ['page' => $this->driver()->newPage($timeout), 'context' => $context, 'scripts' => []];
        $this->contexts[$context]['pages'][] = $guid;

        $this->emulate($this->pages[$guid]['page'], $options);

        foreach ($this->contexts[$context]['scripts'] as $source) {
            $this->addInitScript($guid, $source);
        }

        return [
            $this->created($context, 'Frame', 'frame@'.$id, ['url' => 'about:blank', 'name' => '', 'loadStates' => []]),
            $this->created($context, 'Page', $guid, [
                'mainFrame' => ['guid' => 'frame@'.$id],
                'viewportSize' => $options['viewport'] ?? null,
                'isClosed' => false,
            ]),
            $this->result(['page' => ['guid' => $guid]]),
        ];
    }

    /**
     * Apply a context's viewport, locale, timezone, colour scheme and user agent to a page. Pages
     * are recycled, so every override is set afresh rather than left from the last test.
     */
    private function emulate(Page $page, array $options): void
    {
        if (isset($options['viewport'])) {
            $page->cdp('Emulation.setDeviceMetricsOverride', [
                'width' => $options['viewport']['width'],
                'height' => $options['viewport']['height'],
                'deviceScaleFactor' => $options['deviceScaleFactor'] ?? 1,
                'mobile' => $options['isMobile'] ?? false,
            ]);
        } else {
            $page->cdp('Emulation.clearDeviceMetricsOverride');
        }

        // Chrome refuses a locale override while one is in effect, so clear it first.
        $page->cdp('Emulation.setLocaleOverride');

        if (isset($options['locale'])) {
            $page->cdp('Emulation.setLocaleOverride', ['locale' => $options['locale']]);
        }

        if (isset($options['timezoneId'])) {
            $page->cdp('Emulation.setTimezoneOverride', ['timezoneId' => $options['timezoneId']]);
        }

        if (isset($options['colorScheme'])) {
            $page->cdp('Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => $options['colorScheme']]]]);
        }

        $userAgent = $options['userAgent'] ?? $this->configuredUserAgent();

        if ($userAgent !== null) {
            $page->cdp('Emulation.setUserAgentOverride', ['userAgent' => $userAgent, 'acceptLanguage' => $options['locale'] ?? '']);
        }
    }

    /**
     * The user agent set with pest()->browser()->userAgent(). Pest only passes it when launching
     * a browser, so it's read from where Pest keeps it.
     */
    private function configuredUserAgent(): ?string
    {
        return Closure::bind(static fn (): ?string => Playwright::$userAgent, null, Playwright::class)();
    }

    private function addInitScript(string $page, string $source): void
    {
        $added = $this->pages[$page]['page']->cdp('Page.addScriptToEvaluateOnNewDocument', ['source' => $source]);

        $this->pages[$page]['scripts'][] = $added['identifier'];
    }

    private function closeContext(string $context): void
    {
        foreach ($this->contexts[$context]['pages'] ?? [] as $page) {
            $this->closePage($page);
        }

        unset($this->contexts[$context]);
    }

    /**
     * Hand the page back to the driver's pool, without the init scripts it was given, as the next
     * test to get it shouldn't run them.
     */
    private function closePage(string $guid): void
    {
        if (! isset($this->pages[$guid])) {
            return;
        }

        $page = $this->pages[$guid]['page'];

        foreach ($this->pages[$guid]['scripts'] as $identifier) {
            $page->cdp('Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $identifier]);
        }

        $page->release();

        unset($this->pages[$guid]);
    }

    /**
     * Check or uncheck by clicking, as a user would, if it isn't in that state already.
     */
    private function setChecked(Page $page, string $selector, bool $checked): void
    {
        if ($page->run('playwright', ['isChecked', $selector, []]) === $checked) {
            return;
        }

        $page->click($selector);

        if ($page->run('playwright', ['isChecked', $selector, []]) !== $checked) {
            throw new DriverException('Clicking the checkbox did not change its state');
        }
    }

    /**
     * Drag one element onto another with real mouse events: press, travel, hold, release.
     */
    private function drag(Page $page, string $source, string $target): void
    {
        $from = $this->pointOf($page, $source);
        $to = $this->pointOf($page, $target);

        $this->mouseTo($page, $from);
        $this->mouse($page, 'mousePressed', $from, buttons: 1);

        foreach (range(1, self::DRAG_STEPS) as $step) {
            $this->mouse($page, 'mouseMoved', [
                $from[0] + ($to[0] - $from[0]) * $step / self::DRAG_STEPS,
                $from[1] + ($to[1] - $from[1]) * $step / self::DRAG_STEPS,
            ], buttons: 1);
        }

        $page->evaluate(sprintf('new Promise((resolve) => setTimeout(resolve, %d))', self::DRAG_HOLD_MS));

        $this->mouse($page, 'mouseReleased', $to);
    }

    /**
     * The point to click in the element, once it can be clicked.
     *
     * @return array{0: float, 1: float}
     */
    private function pointOf(Page $page, string $selector): array
    {
        $point = $page->run('point', [$selector]);

        return [$point['x'], $point['y']];
    }

    private function mouseTo(Page $page, array $point): void
    {
        $this->mouse($page, 'mouseMoved', $point);
    }

    private function mouse(Page $page, string $type, array $point, int $buttons = 0): void
    {
        $page->cdp('Input.dispatchMouseEvent', [
            'type' => $type,
            'x' => $point[0],
            'y' => $point[1],
            'button' => $type === 'mouseMoved' && $buttons === 0 ? 'none' : 'left',
            'buttons' => $buttons,
            'clickCount' => $type === 'mouseMoved' ? 0 : 1,
        ]);
    }

    /**
     * Put files in a file input. Pest sends their contents, so they're written out for Chrome to read.
     */
    private function setInputFiles(Page $page, string $selector, array $payloads, array $localPaths): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-uploads-'.bin2hex(random_bytes(4));
        @mkdir($directory);

        $files = $localPaths;

        foreach ($payloads as $payload) {
            file_put_contents($files[] = $directory.DIRECTORY_SEPARATOR.basename($payload['name']), base64_decode($payload['buffer']));
        }

        $page->run('playwright', ['isEnabled', $selector, []]); // Waits for the input to be there.
        $handle = $page->run('handleOf', [$selector]);
        $object = $page->cdp('Runtime.evaluate', ['expression' => sprintf('globalThis.__driver.el(%d)', $handle)]);

        $page->cdp('DOM.setFileInputFiles', ['files' => $files, 'objectId' => $object['result']['objectId']]);
    }

    /**
     * A Playwright key ("Tab", "ArrowDown", "Control+a") as the driver's keys take it: named keys
     * in braces, snake case, and a combination as a chord.
     */
    private function key(string $key): string|array
    {
        $parts = array_map(
            static fn (string $part): string => mb_strlen($part) === 1 ? $part : '{'.strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $part)).'}',
            $key === '+' ? ['+'] : explode('+', $key),
        );

        return count($parts) === 1 ? $parts[0] : $parts;
    }

    private function selector(string $selector, bool $strict): string
    {
        return ($strict ? 'pw!=' : 'pw=').$selector;
    }

    /**
     * The driver page behind a page or frame guid, with the call's timeout applied.
     */
    private function driverPage(string $guid, int $timeout): Page
    {
        $page = $this->pages['page@'.substr($guid, strpos($guid, '@') + 1)]['page']
            ?? throw new DriverException(sprintf('The page for %s has already been closed.', $guid));

        $page->timeout = $timeout;

        return $page;
    }

    private function driver(): Driver
    {
        return $this->driver ??= new Driver(['async' => true] + BrowserDriver::options());
    }

    private function typeOf(string $guid): string
    {
        return str_contains($guid, '@') ? strstr($guid, '@', true) : $guid;
    }

    private function created(string $parent, string $type, string $guid, array $initializer): array
    {
        return ['guid' => $parent, 'method' => '__create__', 'params' => ['type' => $type, 'guid' => $guid, 'initializer' => $initializer]];
    }

    private function result(array $result): array
    {
        return ['id' => null, 'result' => $result];
    }

    private function unsupported(string $guid, string $method): never
    {
        throw new DriverException(sprintf('The browser driver doesn\'t support Playwright\'s %s on %s yet.', $method, $this->typeOf($guid) ?: 'the root'));
    }
}
