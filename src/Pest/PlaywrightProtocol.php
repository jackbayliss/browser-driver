<?php

namespace BrowserDriver\Pest;

use BrowserDriver\Driver;
use BrowserDriver\DriverException;
use BrowserDriver\Page;
use Closure;
use Generator;
use Pest\Browser\Playwright\BrowserLogCollector;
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
 * The ids: "browser-type@chromium", "browser@1", "browser-context@N", "page@N" with its main frame
 * "frame@N", child frames as "frame@M", element handles as "handle@N" and other values handed out
 * by evaluateHandle() as "js-handle@N". Only the calls Pest's API makes are handled; any other
 * fails with a message naming it.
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

    /**
     * Modifier keys as CDP counts them in its input events.
     */
    private const array MODIFIERS = ['Alt' => 1, 'Control' => 2, 'Meta' => 4, 'Shift' => 8];

    /**
     * Playwright key names for characters, as the driver types them.
     */
    private const array CHARACTERS = [
        'Space' => ' ', 'Minus' => '-', 'Equal' => '=', 'Comma' => ',', 'Period' => '.', 'Slash' => '/',
        'Backslash' => '\\', 'BracketLeft' => '[', 'BracketRight' => ']', 'Quote' => "'", 'Backquote' => '`',
        'Semicolon' => ';',
    ];

    private static ?self $instance = null;

    private ?Driver $driver = null;

    private int $lastId = 0;

    /**
     * The browser's own user agent, without "Headless" in it, as Playwright reports Chrome's.
     */
    private ?string $userAgent = null;

    /**
     * Browser contexts, keyed by guid: their options, init scripts, cookies and pages.
     *
     * @var array<string, array{options: array<string, mixed>, scripts: list<string>, cookies: list<array<string, mixed>>, pages: list<string>}>
     */
    private array $contexts = [];

    /**
     * Pages, keyed by page guid: the driver page, its context, its init script identifiers, and
     * the modifier keys held down on it.
     *
     * @var array<string, array{page: Page, context: string, scripts: list<string>, modifiers: list<string>}>
     */
    private array $pages = [];

    /**
     * Frames, keyed by frame guid: their page's guid, and their Chrome frame id (null for a main frame).
     *
     * @var array<string, array{page: string, frame: string|null}>
     */
    private array $frames = [];

    /**
     * Element and value handles, keyed by guid: the frame they belong to and their number in it.
     *
     * @var array<string, array{frame: string, id: int}>
     */
    private array $handles = [];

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
                'handle' => $this->handle($guid, $method, $params, $timeout),
                'js-handle' => $this->jsHandle($guid, $method, $timeout),
                // The driver doesn't record Playwright traces: tracing runs, and saves nothing.
                'tracing' => [$this->result([])],
                default => $this->unsupported($guid, $method),
            };
        } catch (DriverException $exception) {
            throw new ExpectationFailedException($exception->getMessage());
        } finally {
            $this->deliverReports();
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
                $this->contexts[$guid] = ['options' => $params, 'scripts' => [], 'cookies' => [], 'pages' => []];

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
            case 'exposeBinding':
                // Calls to the binding reach the driver as reports, and are delivered from there.
                $this->context($guid, 'addInitScript', ['source' => sprintf(
                    'globalThis[%1$s] = (...args) => __driverReport(JSON.stringify({ binding: %1$s, args }));',
                    json_encode($params['name']),
                )], $timeout);

                return [$this->result([])];
            case 'setOffline':
                $this->contexts[$guid]['options']['offline'] = $params['offline'];

                foreach ($this->contexts[$guid]['pages'] as $page) {
                    $this->goOffline($this->pages[$page]['page'], $params['offline']);
                }

                return [$this->result([])];
            case 'addCookies':
                array_push($this->contexts[$guid]['cookies'], ...$params['cookies']);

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
                // Navigations already wait for the load event; network idle waits for the page's requests.
                if (($params['state'] ?? 'load') === 'networkidle') {
                    $page->run('settled');
                }

                return [$this->result([])];
            case 'waitForURL':
                $page->run('waitForUrl', [$params['url']]);

                return [$this->result([])];
            case 'waitForFunction':
                $page->run('waitForPlaywright', [$params['expression'], $params['arg'] ?? null]);

                return [$this->result([])];
            case 'setViewportSize':
                $page->cdp('Emulation.setDeviceMetricsOverride', [
                    'width' => $params['viewportSize']['width'],
                    'height' => $params['viewportSize']['height'],
                    'deviceScaleFactor' => 1,
                    'mobile' => false,
                ]);

                return [$this->result([])];
            case 'keyboardDown':
            case 'keyboardUp':
                $this->holdKey($guid, $params['key'], $method === 'keyboardDown');

                return [$this->result([])];
            case 'screenshot':
                return [$this->result(['binary' => $this->screenshot($page, $params['fullPage'] ?? false)])];
            case 'expectScreenshot':
                $this->compareScreenshot($page, $params);

                return [$this->result([])];
            default:
                return $this->unsupported($guid, $method);
        }
    }

    private function frame(string $guid, string $method, array $params, int $timeout): array
    {
        $page = $this->framePage($guid, $timeout);
        $selector = isset($params['selector']) ? $this->selector($params['selector'], $params['strict'] ?? false) : '';

        switch ($method) {
            case 'goto':
                $page->goto($params['url']);

                return [$this->result(['response' => null])];
            case 'evaluateExpression':
                return [$this->result(['value' => $page->run('evaluatePlaywright', [$params['expression'], $params['arg'] ?? null], readOnly: false)])];
            case 'evaluateExpressionHandle':
                return $this->evaluateHandle($guid, $page, $params);
            case 'waitForFunction':
                $page->run('waitForPlaywright', [$params['expression'], $params['arg'] ?? null]);

                return [$this->result([])];
            case 'title':
                return [$this->result(['value' => $page->evaluate('document.title')])];
            case 'content':
                return [$this->result(['value' => $page->evaluate('document.documentElement.outerHTML')])];
            case 'setContent':
                $page->run('setContent', [$params['html']], readOnly: false);

                return [$this->result([])];
            case 'addStyleTag':
                $page->run('addStyleTag', [$params['content']], readOnly: false);

                return [$this->result(['element' => null])];
            case 'querySelector':
                return $this->elementResult($guid, $page->run('playwright', ['querySelector', $selector, []]), 'element');
            case 'querySelectorAll':
                $handles = array_map(fn (int $id): string => $this->handleGuid($guid, $id), $page->run('playwright', ['querySelectorAll', $selector, []]));

                return [
                    ...array_map(fn (string $handle): array => $this->created($guid, 'ElementHandle', $handle, ['preview' => 'JSHandle@node']), $handles),
                    $this->result(['elements' => array_map(fn (string $handle): array => ['guid' => $handle], $handles)]),
                ];
            case 'waitForSelector':
                return $this->elementResult($guid, $page->run('playwright', ['waitForSelector', $selector, ['state' => $params['state'] ?? 'visible']]), 'element');
            case 'evalOnSelectorAll':
                return [$this->result(['value' => $page->run('evalOnSelectorAll', [$selector, $params['expression'], $params['arg'] ?? null], readOnly: false)])];
            case 'highlight':
                return [$this->result([])];
            default:
                return $this->elementMethod($guid, $page, $selector, $method, $params);
        }
    }

    /**
     * An element handle's methods: the same as a frame's for a selector, aimed at the one element.
     */
    private function handle(string $guid, string $method, array $params, int $timeout): array
    {
        $handle = $this->handles[$guid] ?? throw new DriverException(sprintf('The element %s has already been disposed.', $guid));
        $page = $this->framePage($handle['frame'], $timeout);
        $selector = 'handle='.$handle['id'];

        switch ($method) {
            case 'contentFrame':
                $frame = $page->contentFrame($selector);

                if ($frame === null) {
                    return [$this->result([])];
                }

                $frameGuid = $this->frameGuid($this->frames[$handle['frame']]['page'], $frame);

                return [
                    $this->created($handle['frame'], 'Frame', $frameGuid, ['url' => '', 'name' => '', 'loadStates' => []]),
                    $this->result(['frame' => ['guid' => $frameGuid]]),
                ];
            case 'ownerFrame':
                return [$this->result(['frame' => ['guid' => $handle['frame']]])];
            case 'screenshot':
                return [$this->result(['binary' => $this->elementScreenshot($page, $selector)])];
            case 'evaluateExpression':
                return [$this->result(['value' => $page->run('evaluatePlaywright', [
                    sprintf('(arg) => (%s)(globalThis.__driver.el(%d), arg)', $params['expression'], $handle['id']),
                    $params['arg'] ?? null,
                ], readOnly: false)])];
            case 'dispose':
                unset($this->handles[$guid]);

                return [$this->result([])];
            default:
                return $this->elementMethod($handle['frame'], $page, $selector, $method, $params);
        }
    }

    /**
     * A value handed out by evaluateHandle().
     */
    private function jsHandle(string $guid, string $method, int $timeout): array
    {
        $handle = $this->handles[$guid] ?? throw new DriverException(sprintf('The handle %s has already been disposed.', $guid));
        $page = $this->framePage($handle['frame'], $timeout);

        switch ($method) {
            case 'jsonValue':
                return [$this->result(['value' => $page->run('jsonValue', [$handle['id']])])];
            case 'dispose':
                $page->run('dispose', [$handle['id']], readOnly: false);
                unset($this->handles[$guid]);

                return [$this->result([])];
            default:
                return $this->unsupported($guid, $method);
        }
    }

    /**
     * What frames and element handles both answer, for the element the selector finds.
     */
    private function elementMethod(string $frame, Page $page, string $selector, string $method, array $params): array
    {
        switch ($method) {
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
            case 'boundingBox':
                return [$this->result(['value' => $page->run('playwright', [$method, $selector, $params])])];
            case 'focus':
            case 'selectText':
            case 'scrollIntoViewIfNeeded':
            case 'dispatchEvent':
                $page->run('playwright', [$method, $selector, $params], readOnly: false);

                return [$this->result([])];
            case 'waitForElementState':
                $page->run('playwright', ['waitForElementState', $selector, ['state' => $params['state']]]);

                return [$this->result([])];
            case 'selectOption':
                return [$this->result(['values' => $page->run('playwright', ['selectOption', $selector, ['options' => $params['options'] ?? []]], readOnly: false)])];
            case 'click':
            case 'dblclick':
            case 'tap':
                $page->click($selector, $this->clickOptions($frame, $params, $method === 'dblclick' ? 2 : 1));

                return [$this->result([])];
            case 'fill':
                if (! $page->run('playwright', ['fill', $selector, ['value' => $params['value']]], readOnly: false)) {
                    $page->fill($selector, $params['value']);
                }

                return [$this->result([])];
            case 'type':
                $this->type($frame, $page, $selector, $params['text'], (int) ($params['delay'] ?? 0));

                return [$this->result([])];
            case 'press':
                $page->keys($selector, [$this->chord($frame, $this->keyOf($params['key']))]);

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
                return $this->unsupported($frame, $method);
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

        $this->pages[$guid] = ['page' => $this->driver()->newPage($timeout), 'context' => $context, 'scripts' => [], 'modifiers' => []];
        $this->frames['frame@'.$id] = ['page' => $guid, 'frame' => null];
        $this->contexts[$context]['pages'][] = $guid;

        $page = $this->pages[$guid]['page'];

        $this->emulate($page, $options);

        if ($this->contexts[$context]['cookies'] !== []) {
            $page->cdp('Network.setCookies', ['cookies' => $this->contexts[$context]['cookies']]);
        }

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
     * Apply a context's viewport, touch, locale, timezone, colour scheme, user agent, geolocation
     * and permissions to a page. The driver undoes all of them when the page is released.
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
        }

        if ($options['hasTouch'] ?? false) {
            $page->cdp('Emulation.setTouchEmulationEnabled', ['enabled' => true]);
        }

        if (isset($options['locale'])) {
            $page->cdp('Emulation.setLocaleOverride', ['locale' => $options['locale']]);
        }

        if (isset($options['timezoneId'])) {
            $page->cdp('Emulation.setTimezoneOverride', ['timezoneId' => $options['timezoneId']]);
        }

        if (isset($options['colorScheme'])) {
            $page->cdp('Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => $options['colorScheme']]]]);
        }

        // The user agent override also carries the languages navigator.languages reports.
        $page->cdp('Emulation.setUserAgentOverride', array_filter([
            'userAgent' => $options['userAgent'] ?? $this->configuredUserAgent() ?? $this->userAgent($page),
            'acceptLanguage' => $options['locale'] ?? null,
        ]));

        if (isset($options['geolocation'])) {
            $page->cdp('Emulation.setGeolocationOverride', [
                'latitude' => $options['geolocation']['latitude'],
                'longitude' => $options['geolocation']['longitude'],
                'accuracy' => $options['geolocation']['accuracy'] ?? 0,
            ]);
        }

        if (($options['permissions'] ?? []) !== []) {
            $page->grantPermissions($options['permissions']);
        }

        if ($options['offline'] ?? false) {
            $this->goOffline($page, true);
        }
    }

    /**
     * Chrome only fails requests while the Network domain is on, which the driver otherwise leaves
     * off: its events cost every page a little. Releasing the page turns it off again.
     */
    private function goOffline(Page $page, bool $offline): void
    {
        if ($offline) {
            $page->cdp('Network.enable');
        }

        $page->cdp('Network.emulateNetworkConditions', ['offline' => $offline, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
    }

    /**
     * The user agent set with pest()->browser()->userAgent(). Pest only passes it when launching
     * a browser, so it's read from where Pest keeps it.
     */
    private function configuredUserAgent(): ?string
    {
        return Closure::bind(static fn (): ?string => Playwright::$userAgent, null, Playwright::class)();
    }

    private function userAgent(Page $page): string
    {
        return $this->userAgent ??= str_replace('HeadlessChrome', 'Chrome', $page->cdp('Browser.getVersion')['userAgent']);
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

        $frames = array_keys(array_filter($this->frames, fn (array $frame): bool => $frame['page'] === $guid));
        $this->handles = array_filter($this->handles, fn (array $handle): bool => ! in_array($handle['frame'], $frames, true));
        $this->frames = array_diff_key($this->frames, array_flip($frames));

        unset($this->pages[$guid]);
    }

    /**
     * Hand what each page reported through an exposed binding to Pest. Its browser log binding is
     * the only one Pest exposes: console logs and JavaScript errors, kept for its assertions.
     */
    private function deliverReports(): void
    {
        foreach ($this->pages as $guid => $page) {
            foreach ($page['page']->reports() as $report) {
                $call = json_decode($report, true);

                if (($call['binding'] ?? null) === '__pestBrowserReport' && is_array($call['args'][0] ?? null) && class_exists(BrowserLogCollector::class)) {
                    BrowserLogCollector::add($this->mainFrameOf($guid), $call['args'][0]);
                }
            }
        }
    }

    private function mainFrameOf(string $page): string
    {
        return 'frame@'.substr($page, strlen('page@'));
    }

    /**
     * Run evaluateHandle(): an element comes back as an element handle, anything else as a value
     * kept in the page for jsonValue().
     */
    private function evaluateHandle(string $frame, Page $page, array $params): array
    {
        $handle = $page->run('evaluatePlaywrightHandle', [$params['expression'], $params['arg'] ?? null], readOnly: false);

        if (isset($handle['element'])) {
            return $this->elementResult($frame, $handle['element'], 'handle');
        }

        $guid = 'js-handle@'.++$this->lastId;
        $this->handles[$guid] = ['frame' => $frame, 'id' => $handle['value']];

        return [
            $this->created($frame, 'JSHandle', $guid, ['preview' => 'JSHandle']),
            $this->result(['handle' => ['guid' => $guid]]),
        ];
    }

    /**
     * The messages for an element the page handed out by number, or for none.
     */
    private function elementResult(string $frame, ?int $id, string $key): array
    {
        if ($id === null) {
            return [$this->result([])];
        }

        $guid = $this->handleGuid($frame, $id);

        return [
            $this->created($frame, 'ElementHandle', $guid, ['preview' => 'JSHandle@node']),
            $this->result([$key => ['guid' => $guid]]),
        ];
    }

    private function handleGuid(string $frame, int $id): string
    {
        $guid = 'handle@'.++$this->lastId;
        $this->handles[$guid] = ['frame' => $frame, 'id' => $id];

        return $guid;
    }

    /**
     * The guid for a child frame of the page, the same one each time it's asked for.
     */
    private function frameGuid(string $page, string $frame): string
    {
        foreach ($this->frames as $guid => $known) {
            if ($known['page'] === $page && $known['frame'] === $frame) {
                return $guid;
            }
        }

        $guid = 'frame@'.++$this->lastId;
        $this->frames[$guid] = ['page' => $page, 'frame' => $frame];

        return $guid;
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
     * Click options as the driver takes them: the button, the count, and the modifiers given or held.
     *
     * @return array{button: string, clickCount: int, modifiers: int}
     */
    private function clickOptions(string $frame, array $params, int $clickCount): array
    {
        $modifiers = array_merge($params['modifiers'] ?? [], $this->pages[$this->frames[$frame]['page']]['modifiers']);

        return [
            'button' => $params['button'] ?? 'left',
            'clickCount' => (int) ($params['clickCount'] ?? $clickCount),
            'modifiers' => array_sum(array_map(fn (string $key): int => self::MODIFIERS[$this->modifierName($key)] ?? 0, array_unique($modifiers))),
        ];
    }

    /**
     * Press or release a key on the page. A modifier stays held for the keys and clicks that
     * follow, until it's released, as Playwright's keyboard.down() holds it.
     */
    private function holdKey(string $guid, string $key, bool $down): void
    {
        $name = $this->modifierName($key);

        if (isset(self::MODIFIERS[$name])) {
            $held = array_values(array_diff($this->pages[$guid]['modifiers'], [$name]));
            $this->pages[$guid]['modifiers'] = $down ? [...$held, $name] : $held;
        }

        $this->pages[$guid]['page']->cdp('Input.dispatchKeyEvent', [
            'type' => $down ? 'rawKeyDown' : 'keyUp',
            'key' => $name,
            'modifiers' => array_sum(array_map(fn (string $held): int => self::MODIFIERS[$held], $this->pages[$guid]['modifiers'])),
        ]);
    }

    private function modifierName(string $key): string
    {
        return $key === 'ControlOrMeta' ? (PHP_OS_FAMILY === 'Darwin' ? 'Meta' : 'Control') : $key;
    }

    /**
     * Type text a key at a time, waiting between keys when a delay is given, as typeSlowly() does.
     */
    private function type(string $frame, Page $page, string $selector, string $text, int $delay): void
    {
        if ($delay <= 0) {
            $page->keys($selector, [$this->chord($frame, $text)]);

            return;
        }

        foreach (mb_str_split($text) as $character) {
            $page->keys($selector, [$this->chord($frame, $character)]);
            usleep($delay * 1000);
        }
    }

    /**
     * Keys to type, with the modifiers held on the frame's page pressed along with them.
     */
    private function chord(string $frame, string|array $keys): string|array
    {
        $held = array_map(fn (string $key): string => '{'.strtolower($key).'}', $this->pages[$this->frames[$frame]['page']]['modifiers']);

        return $held === [] ? $keys : [...$held, ...(array) $keys];
    }

    /**
     * A Playwright key ("Tab", "ArrowDown", "KeyA", "Control+a") as the driver's keys take it: a
     * character, a named key in braces, or a combination as a chord.
     */
    private function keyOf(string $key): string|array
    {
        $parts = array_map(function (string $part): string {
            return match (true) {
                mb_strlen($part) === 1 => $part,
                isset(self::CHARACTERS[$part]) => self::CHARACTERS[$part],
                (bool) preg_match('/^Key([A-Z])$/', $part, $letter) => strtolower($letter[1]),
                (bool) preg_match('/^Digit(\d)$/', $part, $digit) => $digit[1],
                default => '{'.strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $this->modifierName($part))).'}',
            };
        }, $key === '+' ? ['+'] : explode('+', $key));

        return count($parts) === 1 ? $parts[0] : $parts;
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
        $point = $page->point($selector) ?? throw new DriverException("{$selector} can't be pointed at");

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
     * A PNG of the viewport, or of the whole page, base64 encoded as Playwright sends it.
     */
    private function screenshot(Page $page, bool $fullPage): string
    {
        if (! $fullPage) {
            return $page->cdp('Page.captureScreenshot', ['format' => 'png'])['data'];
        }

        $size = $page->cdp('Page.getLayoutMetrics')['cssContentSize'];

        return $page->cdp('Page.captureScreenshot', [
            'format' => 'png',
            'captureBeyondViewport' => true,
            'clip' => ['x' => 0, 'y' => 0, 'width' => ceil($size['width']), 'height' => ceil($size['height']), 'scale' => 1],
        ])['data'];
    }

    /**
     * A PNG of just the element, scrolled into view first.
     */
    private function elementScreenshot(Page $page, string $selector): string
    {
        $page->run('playwright', ['scrollIntoViewIfNeeded', $selector, []], readOnly: false);

        $box = $page->run('playwright', ['boundingBox', $selector, []]) ?? throw new DriverException("{$selector} is not visible");
        $scroll = $page->evaluate('[scrollX, scrollY]');

        return $page->cdp('Page.captureScreenshot', [
            'format' => 'png',
            'captureBeyondViewport' => true,
            'clip' => ['x' => $box['x'] + $scroll[0], 'y' => $box['y'] + $scroll[1], 'width' => $box['width'], 'height' => $box['height'], 'scale' => 1],
        ])['data'];
    }

    /**
     * Compare a screenshot with its snapshot as Playwright does: pixels count as different when
     * their colours differ by more than the threshold, and up to maxDiffPixels of them (and no more
     * than maxDiffPixelRatio of the image) may. Fails with Playwright's own message when it doesn't match.
     */
    private function compareScreenshot(Page $page, array $params): void
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new DriverException('Comparing screenshots needs the GD extension.');
        }

        // Two decoded full-page screenshots can outgrow a test run's memory limit on their own.
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', '-1');

        try {
            $actual = imagecreatefromstring(base64_decode($this->screenshot($page, $params['fullPage'] ?? false)));
            $expected = imagecreatefromstring(base64_decode($params['expected']));

            [$width, $height] = [imagesx($actual), imagesy($actual)];

            if ($width !== imagesx($expected) || $height !== imagesy($expected)) {
                throw new DriverException(sprintf('Expected an image %dpx by %dpx, received %dpx by %dpx.', imagesx($expected), imagesy($expected), $width, $height));
            }

            $differing = $this->differingPixels($actual, $expected, (float) ($params['threshold'] ?? 0.2));
        } finally {
            unset($actual, $expected);
            @ini_set('memory_limit', $limit);
        }

        $allowed = min($params['maxDiffPixels'] ?? PHP_INT_MAX, ($params['maxDiffPixelRatio'] ?? 1) * $width * $height);

        if ($differing > $allowed) {
            throw new DriverException(sprintf('%d pixels (ratio %.2f of all image pixels) are different.', $differing, ceil($differing / ($width * $height) * 100) / 100));
        }
    }

    /**
     * How many pixels' colours differ by more than the threshold, by pixelmatch's measure.
     */
    private function differingPixels(\GdImage $actual, \GdImage $expected, float $threshold): int
    {
        $maxDelta = 35215 * $threshold * $threshold;
        $differing = 0;

        for ($y = 0, $height = imagesy($actual); $y < $height; $y++) {
            for ($x = 0, $width = imagesx($actual); $x < $width; $x++) {
                $a = imagecolorat($actual, $x, $y);
                $b = imagecolorat($expected, $x, $y);

                if ($a === $b) {
                    continue;
                }

                [$r, $g, $bl] = [(($a >> 16) & 0xFF) - (($b >> 16) & 0xFF), (($a >> 8) & 0xFF) - (($b >> 8) & 0xFF), ($a & 0xFF) - ($b & 0xFF)];

                $yDelta = $r * 0.29889531 + $g * 0.58662247 + $bl * 0.11448223;
                $iDelta = $r * 0.59597799 - $g * 0.27417610 - $bl * 0.32180189;
                $qDelta = $r * 0.21147017 - $g * 0.52261711 + $bl * 0.31114694;

                if (0.5053 * $yDelta * $yDelta + 0.299 * $iDelta * $iDelta + 0.1957 * $qDelta * $qDelta > $maxDelta) {
                    $differing++;
                }
            }
        }

        return $differing;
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

        $page->attach($selector, $files);
    }

    private function selector(string $selector, bool $strict): string
    {
        return ($strict ? 'pw!=' : 'pw=').$selector;
    }

    /**
     * The driver page behind a page guid, with the call's timeout applied.
     */
    private function driverPage(string $guid, int $timeout): Page
    {
        $page = $this->pages[$guid]['page'] ?? throw new DriverException(sprintf('The page for %s has already been closed.', $guid));

        $page->timeout = $timeout;

        return $page;
    }

    /**
     * The driver page behind a frame guid, scoped to the frame, with the call's timeout applied.
     */
    private function framePage(string $guid, int $timeout): Page
    {
        $frame = $this->frames[$guid] ?? throw new DriverException(sprintf('The frame %s has already been closed.', $guid));

        return $this->driverPage($frame['page'], $timeout)->inFrame($frame['frame']);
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
