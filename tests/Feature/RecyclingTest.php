<?php

use BrowserDriver\DriverException;

/*
|--------------------------------------------------------------------------
| Recycled pages
|--------------------------------------------------------------------------
|
| Pages are handed back and reused rather than rebuilt. Each test here dirties a page, releases
| it, and checks the next test's page (the same Chrome target) starts as a fresh browser would.
|
*/

/**
 * Dirty a page with the callback, release it, and get it back once it's been reset.
 */
function recycled(callable $dirty): BrowserDriver\Page
{
    $page = driver()->newPage();
    $target = targetOf($page);

    $dirty($page);
    $page->release();

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $next = page();

        if (targetOf($next) === $target) {
            return $next;
        }

        usleep(20_000);
    }

    throw new RuntimeException('The released page never came back from the pool.');
}

it('forgets cookies and storage', function () {
    $page = recycled(function ($page) {
        $page->goto(fixtureUrl('set-cookie'));
        $page->evaluate("localStorage.setItem('left', 'behind'); sessionStorage.setItem('left', 'behind')");
    });

    expect($page->cookies())->toBe([]);

    $page->goto(fixtureUrl('basics.html'));

    expect($page->evaluate("[localStorage.getItem('left'), sessionStorage.getItem('left')]"))->toBe([null, null]);
});

it('replaces a page that crashed', function () {
    $page = driver()->newPage();
    $page->goto(fixtureUrl('basics.html'));
    $target = targetOf($page);

    expect(fn () => $page->cdp('Page.crash'))->toThrow(DriverException::class, 'the page crashed at '.fixtureUrl('basics.html'));
    expect(fn () => $page->goto(fixtureUrl('basics.html')))->toThrow(DriverException::class, 'runs out of memory');

    $page->release();

    $next = page();
    $next->goto(fixtureUrl('second.html'));

    expect(targetOf($next))->not->toBe($target);
});

it('forgets history', function () {
    $page = recycled(fn ($page) => $page->goto(fixtureUrl('basics.html'))->click('#next'));

    $page->goto(fixtureUrl('basics.html'))->back();

    expect($page->url())->toBe('about:blank');
});

it('keeps the history of a test that starts where the last one ended', function () {
    $page = recycled(fn ($page) => $page->goto(fixtureUrl('basics.html')));

    $page->goto(fixtureUrl('basics.html'))->click('#next')->back();

    expect($page->url())->toBe(fixtureUrl('basics.html'));
});

it('forgets emulation overrides', function () {
    $fresh = page()->goto(fixtureUrl('basics.html'));
    $defaults = $fresh->evaluate('[navigator.userAgent, Intl.DateTimeFormat().resolvedOptions().timeZone, innerWidth, matchMedia("(prefers-color-scheme: dark)").matches]');
    $fresh->release();
    OpenPages::$pages = [];

    $page = recycled(function ($page) {
        $page->cdp('Emulation.setUserAgentOverride', ['userAgent' => 'Overridden']);
        $page->cdp('Emulation.setTimezoneOverride', ['timezoneId' => 'Asia/Tokyo']);
        $page->cdp('Emulation.setDeviceMetricsOverride', ['width' => 320, 'height' => 480, 'deviceScaleFactor' => 1, 'mobile' => true]);
        $page->cdp('Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => 'dark']]]);
        $page->cdp('Emulation.setLocaleOverride', ['locale' => 'nl-NL']);
    });

    $page->goto(fixtureUrl('basics.html'));

    expect($page->evaluate('[navigator.userAgent, Intl.DateTimeFormat().resolvedOptions().timeZone, innerWidth, matchMedia("(prefers-color-scheme: dark)").matches]'))
        ->toBe($defaults);
});

it('comes back online', function () {
    $page = recycled(function ($page) {
        $page->goto(fixtureUrl('basics.html'))->cdp('Network.enable');
        $page->cdp('Network.emulateNetworkConditions', ['offline' => true, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
    });

    $page->goto(fixtureUrl('basics.html'));

    expect($page->evaluate('navigator.onLine'))->toBeTrue()
        ->and($page->evaluate("fetch(location.href).then(() => 'reachable', () => 'unreachable')"))->toBe('reachable');
});

it('takes back permissions', function () {
    $state = 'navigator.permissions.query({ name: "geolocation" }).then((status) => status.state)';

    $page = recycled(function ($page) use ($state) {
        $page->goto(fixtureUrl('basics.html'))->grantPermissions(['geolocation']);

        expect($page->evaluate($state))->toBe('granted');
    });

    expect($page->goto(fixtureUrl('basics.html'))->evaluate($state))->toBe('prompt');
});

it('closes a dialog left open', function () {
    $page = recycled(fn ($page) => $page->goto(fixtureUrl('dialogs.html'))->click('#alert'));

    expect($page->dialog())->toBeNull();

    $page->goto(fixtureUrl('basics.html'));

    expect($page->evaluate('document.title'))->toBe('Basics');
});

it('runs the scripts of every page it opens', function () {
    foreach (range(1, 5) as $visit) {
        $page = recycled(fn ($page) => $page->goto(fixtureUrl('basics.html')));

        $page->goto(fixtureUrl('dialogs.html'));

        expect($page->evaluate("document.getElementById('alert').onclick !== null"))->toBeTrue();

        // Hand every page back now, so the next visit gets one that's been used.
        array_map(fn ($page) => $page->release(), OpenPages::$pages);
        OpenPages::$pages = [];
    }
});

it('forgets how long a page had to load', function () {
    $page = recycled(function ($page) {
        $page->loadTimeout = 100;

        expect(fn () => $page->goto(fixtureUrl('slow-page')))->toThrow(BrowserDriver\DriverException::class, 'timed out waiting for');
    });

    expect($page->goto(fixtureUrl('slow-page'))->run('read', ['#heading']))->toBe('Worth the wait');
});

it('drives a window that a page opens, and goes back to the page once it closes', function () {
    $page = page()->goto(fixtureUrl('popup.html'))->click('#open');
    $popup = $page->popup();

    expect($popup->run('read', ['#heading']))->toBe('Second page');

    $popup->release();

    // The page draws again as soon as nothing is in front of it.
    $drawn = $page->evaluate('new Promise((resolve) => { requestAnimationFrame(() => resolve(true)); setTimeout(() => resolve(false), 1500) })');

    expect($drawn)->toBeTrue();
});

it('says when a page opened no window', function () {
    $page = page(timeout: 200)->goto(fixtureUrl('basics.html'));

    expect(fn () => $page->popup())->toThrow(DriverException::class, "didn't open a window or tab");
});

it('closes the windows a page opened', function () {
    $page = recycled(function ($page) {
        $page->goto(fixtureUrl('popup.html'))->click('#open');

        expect($page->evaluate('document.visibilityState'))->toBe('hidden');
    });

    $page->goto(fixtureUrl('basics.html'));

    // Chrome only draws a page that nothing is in front of, and animations wait to be drawn.
    $drawn = $page->evaluate('new Promise((resolve) => { requestAnimationFrame(() => resolve(true)); setTimeout(() => resolve(false), 1500) })');

    expect($page->evaluate('document.visibilityState'))->toBe('visible')
        ->and($drawn)->toBeTrue();
});

it('loads the document afresh when the last test left it on the same fragment', function () {
    $next = recycled(function ($page) {
        $page->goto(fixtureUrl('basics.html#here'));
        $page->evaluate('window.leftBehind = true');
    });

    $next->goto(fixtureUrl('basics.html#here'));

    expect($next->evaluate('window.leftBehind === undefined'))->toBeTrue();
});
