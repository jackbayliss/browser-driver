<?php

use Laravel\Dusk\Browser;
use PHPUnit\Framework\AssertionFailedError;

// Dusk's API, method by method. Runs on WebDriver too (BROWSER_DRIVER=webdriver), to keep the two in step.

test('back and forward between pages', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->clickLink('Go to S1')
            ->assertPathIs('/s1')
            ->back()
            ->assertPathIs('/api')
            ->forward()
            ->assertPathIs('/s1');
    });
});

test('back and forward through pushState', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->press('Next tab')
            ->press('Next tab')
            ->assertSeeIn('#tab', '3')
            ->back()
            ->assertSeeIn('#tab', '2')
            ->forward()
            ->assertSeeIn('#tab', '3');
    });
});

test('keys', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->keys('#keys', 'abc', '{enter}')
            ->assertInputValue('#keys', 'abc')
            ->assertSeeIn('#last-key', 'Enter')
            ->keys('#keys', ['{shift}', 'xy'], 'z')
            ->assertInputValue('#keys', 'abcXYz')
            ->keys('#keys', '{backspace}', '{backspace}')
            ->assertInputValue('#keys', 'abcX')
            ->keys('#keys', ['{control}', 'a'], '{delete}')
            ->assertInputValue('#keys', '')
            ->keys('#keys', ['{control}', 'b'])
            ->assertSeeIn('#last-key', 'ctrl+b')
            ->keys('#keys', '{escape}')
            ->assertMissing('#modal');
    });
});

test('with and within scope lookups', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->within('#two', function (Browser $form) {
                $form->press('Save')
                    ->type('email', 'taylor@laravel.com')
                    ->assertSee('Only in two')
                    ->assertCount('input', 1);
            })
            ->assertSeeIn('#saved', 'two')
            ->assertInputValue('#two input[name=email]', 'taylor@laravel.com')
            ->with('#one', function (Browser $form) {
                $form->assertDontSee('Only in two')
                    ->press('Save')
                    ->elsewhere('#saved', fn (Browser $saved) => $saved->assertSee('one'));
            });
    });
});

test('forms and dusk selectors', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->check('terms')
            ->assertChecked('terms')
            ->uncheck('terms')
            ->assertNotChecked('terms')
            ->radio('size', 'm')
            ->assertRadioSelected('size', 'm')
            ->assertRadioNotSelected('size', 's')
            ->select('color', 'blue')
            ->assertSelected('color', 'blue')
            ->assertSeeIn('@greeting', 'Hello Dusk');
    });
});

test('a page can take longer to load than Dusk waits', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/slow')->assertSee('Worth the wait');
    });
});

test('assertions fail straight away', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api');

        $started = microtime(true);

        try {
            $browser->assertSee('Never on the page');
            $this->fail('The assertion passed.');
        } catch (AssertionFailedError $e) {
            expect($e->getMessage())->toContain('Did not see expected text [Never on the page]');
        }

        expect(microtime(true) - $started)->toBeLessThan(2);
    });
});
