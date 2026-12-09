<?php

use Laravel\Dusk\Browser;
use Tests\Browser\Components\Late;
use Tests\Browser\Pages\HomePage;

// Every public Dusk method the other tests don't reach, so none can break unnoticed. All pass on
// WebDriver too: run them with BROWSER_DRIVER=webdriver to check a change against Dusk itself.

test('form values and their assertions', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->assertValue('#value-button', 'go')
            ->assertInputValueIsNot('name', 'Otwell')
            ->assertSelectHasOption('flavour', 'oat')
            ->assertSelectMissingOption('flavour', 'vanilla')
            ->assertIndeterminate('#mixed')
            ->select('flavour', 'choc');

        // Attributes are read as ChromeDriver reads them: never a property, booleans as "true".
        expect($browser->attribute('#name', 'value'))->toBe('Taylor')
            ->and($browser->attribute('#name', 'autocomplete'))->toBe('off')
            ->and($browser->attribute('#name', 'disabled'))->toBeNull()
            ->and($browser->attribute('#name', 'nodeName'))->toBeNull();

        expect($browser->inputValue('name'))->toBe('Taylor')
            ->and($browser->attribute('#status', 'data-state'))->toBe('idle')
            ->and($browser->selected('flavour', 'choc'))->toBeTrue()
            ->and($browser->selected('flavour', 'oat'))->toBeFalse();

        $browser->clear('name')
            ->assertInputValue('name', '')
            ->typeSlowly('name', 'abc', 5)
            ->appendSlowly('name', 'd', 5)
            ->assertInputValue('name', 'abcd');
    });
});

test('vue assertions and waits', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->assertVue('name', 'Taylor', '@vue')
            ->assertVueIsNot('name', 'Otwell', '@vue')
            ->assertVueContains('tags', 'dusk', '@vue')
            ->assertVueDoesNotContain('tags', 'rails', '@vue')
            ->assertVueDoesntContain('tags', 'django', '@vue');

        expect($browser->vueAttribute('@vue', 'name'))->toBe('Taylor');

        $browser->click('#appear')
            ->waitUntilVue('name', 'Otwell', '@vue')
            ->waitUntilVueIsNot('name', 'Taylor', '@vue');
    });
});

test('waiting for text, attributes, events, inputs and scripts', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->click('#appear')
            ->waitForEvent('coverage-ready', 'document')
            ->waitForTextIn('#status', 'ready')
            ->waitForAttributeIn('#status', 'data-state', 'ready')
            ->waitForInput('late-field')
            ->waitUntil('document.getElementById("status").textContent === "ready"')
            ->waitUsing(1, 50, fn () => true)
            ->click('#disable')
            ->waitUntilDisabled('#disable-target');
    });
});

test('elements that turn up later', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->click('#appear')
            ->whenAvailable('#late', fn (Browser $late) => $late->assertSee('Hello late'))
            ->elsewhereWhenAvailable('#late', fn (Browser $late) => $late->assertSee('Hello late'))
            ->within(new Late, fn (Browser $late) => $late->assertSee('Hello late')->click('@button'))
            ->assertSeeIn('#status', 'late clicked')
            ->clickWhenVisible('#late-button');
    });
});

test('routes', function () {
    $this->browse(function (Browser $browser) {
        $browser->visitRoute('coverage')
            ->assertRouteIs('coverage')
            ->click('#to-tab')
            ->waitForRoute('coverage.tab', ['tab' => 'two'])
            ->assertRouteIs('coverage.tab', ['tab' => 'two'])
            ->assertSeeIn('#tab', 'two')
            ->visitRoute('coverage.tab', ['tab' => 'three'])
            ->assertSeeIn('#tab', 'three');
    });
});

test('cookies, encrypted and plain', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->cookie('flavour', 'oatmeal')
            ->assertHasCookie('flavour')
            ->assertCookieValue('flavour', 'oatmeal')
            ->addCookie('plain', 'raw', null, [], false)
            ->assertCookieValue('plain', 'raw', false)
            ->deleteCookie('flavour')
            ->assertCookieMissing('flavour');

        expect($browser->plainCookie('plain'))->toBe('raw');
    });
});

test('the mouse: points, drags and moves', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage');

        [$x, $y] = $browser->script("const box = document.getElementById('point').getBoundingClientRect(); return [box.x + box.width / 2, box.y + box.height / 2];")[0];

        $browser->clickAtPoint($x, $y)
            ->assertSeeIn('#point-log', 'clicked')
            ->dragRight('#dragger', 50)
            ->assertSeeIn('#drag-log', '50,0')
            ->dragDown('#dragger', 30)
            ->assertSeeIn('#drag-log', '0,30')
            ->dragLeft('#dragger', 20)
            ->assertSeeIn('#drag-log', '-20,0')
            ->dragUp('#dragger', 10)
            ->assertSeeIn('#drag-log', '0,-10')
            ->moveMouse(5, 5)
            ->move(0, 0);
    });
});

test('pages, pauses, refresh and tap', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/')
            ->on(new HomePage)
            ->onWithoutAssert(new HomePage)
            ->visit('/coverage')
            ->pauseIf(true, 10)
            ->pauseUnless(false, 10)
            ->type('name', 'Changed')
            ->refresh()
            ->assertInputValue('name', 'Taylor')
            ->tap(fn (Browser $browser) => $browser->assertSee('Coverage'));
    });
});

test('jQuery on demand', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')->ensurejQueryIsAvailable();

        expect($browser->script('return typeof jQuery')[0])->toBe('function');
    });
});

test('stored sources, console logs and screenshots', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/coverage')
            ->storeSource('coverage')
            ->storeConsoleLog('coverage')
            ->responsiveScreenshots('coverage/responsive')
            ->fitContent()
            ->disableFitOnFailure()
            ->enableFitOnFailure();
    });

    expect(file_get_contents(Browser::$storeSourceAt.'/coverage.txt'))->toContain('<h1>Coverage</h1>')
        ->and(file_get_contents(Browser::$storeConsoleLogAt.'/coverage.log'))->toContain('coverage page loaded')
        ->and(glob(Browser::$storeScreenshotsAt.'/coverage/responsive*'))->not->toBeEmpty();
});
