<?php

use Facebook\WebDriver\WebDriverKeys;
use Laravel\Dusk\Browser;
use Laravel\Dusk\Keyboard;

test('dialogs', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->click('#alert')
            ->assertDialogOpened('Hello alert')
            ->acceptDialog()
            ->click('#confirm')
            ->waitForDialog()
            ->dismissDialog()
            ->assertSeeIn('#dialog-result', 'no')
            ->click('#confirm')
            ->acceptDialog()
            ->assertSeeIn('#dialog-result', 'yes')
            ->click('#prompt')
            ->typeInDialog('Taylor')
            ->acceptDialog()
            ->assertSeeIn('#dialog-result', 'Taylor');
    });
});

test('mouse', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->mouseover('#mouse-target')
            ->assertSeeIn('#mouse-log', 'over')
            ->doubleClick('#mouse-target')
            ->assertSeeIn('#mouse-log', 'double')
            ->rightClick('#mouse-target')
            ->assertSeeIn('#mouse-log', 'right')
            ->clickAndHold('#mouse-target')
            ->assertSeeIn('#mouse-log', 'down')
            ->releaseMouse()
            ->assertSeeIn('#mouse-log', 'up')
            ->controlClick('#mouse-target')
            ->assertSeeIn('#mouse-log', 'ctrl-click')
            ->clickAtXPath('//div[@id="mouse-target"]')
            ->assertSeeIn('#mouse-log', 'up')
            ->dragOffset('#drag-handle', 30, 0)
            ->assertSeeIn('#drag-log', 'moved 30,0')
            ->drag('#drag-handle', '#drop')
            ->assertSeeIn('#drag-log', 'dropped');
    });
});

test('frames', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->waitFor('#frame')
            ->pause(300)
            ->withinFrame('#frame', function (Browser $frame) {
                $frame->assertSee('Bravo')
                    ->assertSeeIn('#c', 'Charlie')
                    ->assertPresent('#a');
            })
            ->assertSee('Dusk API');
    });
});

test('keyboard, scrolling, screenshots and blank', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->click('#keys')
            ->withKeyboard(function (Keyboard $keyboard) {
                $keyboard->type('abc')
                    ->press(WebDriverKeys::SHIFT)
                    ->type('d')
                    ->release(WebDriverKeys::SHIFT);
            })
            ->assertInputValue('#keys', 'abcD')
            ->scrollIntoView('#frame')
            ->scrollTo('#section')
            ->screenshotElement('#attrs', 'element-shot');

        expect(file_exists(Browser::$storeScreenshotsAt.'/element-shot.png'))->toBeTrue();

        $browser->blank();

        expect($browser->driver->getCurrentURL())->toBe('about:blank');
    });
});
