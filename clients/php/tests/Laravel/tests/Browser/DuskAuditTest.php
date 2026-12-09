<?php

use Facebook\WebDriver\Exception\TimeoutException;
use Laravel\Dusk\Browser;

// Each test pins a behaviour where the driver once differed from Dusk. All pass on WebDriver too.

test('type and append send real key events, and type text literally', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->type('#typed', 'abc')
            ->assertSeeIn('#keyup-log', 'c')
            ->append('#typed', 'd')
            ->assertInputValue('#typed', 'abcd')
            ->type('#typed', '{enter}')
            ->assertInputValue('#typed', '{enter}')
            ->value('#typed', 'zzz')
            ->assertInputValue('#typed', 'zzz');

        expect($browser->value('#typed'))->toBe('zzz');
    });
});

test('select, multiple select and random select', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->select('color', 'blue')
            ->assertSelected('color', 'blue')
            ->assertNotSelected('color', 'red')
            ->select('sizes', ['s', 'l'])
            ->assertSelected('sizes', 's')
            ->assertSelected('sizes', 'l')
            ->assertNotSelected('sizes', 'm')
            ->select('color');

        expect(['red', 'blue'])->toContain($browser->value('[name=color]'));
    });
});

test('pressAndWaitFor and click without a selector', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->pressAndWaitFor('Busy')
            ->assertSeeIn('#busy-log', 'done')
            ->mouseover('#mouse-target')
            ->click()
            ->assertSeeIn('#mouse-log', 'up');
    });
});

test('links are found when visible', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->assertSeeLink('Docs')
            ->assertDontSeeLink('Secret')
            ->waitForLink('Docs')
            ->clickLink('Enable later', 'button')
            ->waitUntilEnabled('#later')
            ->clickLink('Docs')
            ->assertQueryStringHas('docs');
    });
});

test('text keeps its line breaks', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->assertSeeIn('#lines', 'Hello')
            ->assertDontSeeIn('#lines', 'Hello World')
            ->waitForText(['Not on the page', 'Hello Dusk']);

        expect($browser->text('#lines'))->toBe("Hello\nWorld");
        expect(fn () => $browser->assertDontSeeIn('#nowhere', 'x'))->toThrow(Throwable::class);
    });
});

test('locations and URLs', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api?tab=2')
            ->waitForLocation('/api')
            ->waitForLocation('http://127.0.0.1:8000/api')
            ->assertUrlIs('http://127.0.0.1:8000/api')
            ->assertUrlIs('http://127.0.0.1:8000/a*')
            ->assertTitle('Dusk API · browser-bench')
            ->assertTitleContains('Dusk API');
    });
});

test('waits that run out throw Dusk timeouts', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api');

        expect(fn () => $browser->waitFor('#never', 1))->toThrow(TimeoutException::class, 'Waited 1 seconds for selector [#never].');
        expect(fn () => $browser->waitForText('Never there', 1))->toThrow(TimeoutException::class, 'Waited 1 seconds for text [Never there].');
    });
});

test('resize, maximize and nested screenshots', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->resize(600, 700)
            ->assertScript('window.innerWidth <= 600')
            ->maximize()
            ->assertScript('window.innerWidth > 600')
            ->screenshot('nested/dir/shot');

        expect(file_exists(Browser::$storeScreenshotsAt.'/nested/dir/shot.png'))->toBeTrue();
    });
});
