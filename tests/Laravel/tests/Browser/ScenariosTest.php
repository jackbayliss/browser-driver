<?php

use Laravel\Dusk\Browser;

// Plain Dusk tests: they run unchanged on WebDriver (BROWSER_DRIVER=webdriver) and on the browser driver.

test('S1: a page with three pieces of text', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s1')
            ->assertSee('Alpha')
            ->assertSee('Bravo')
            ->assertSeeIn('#c', 'Charlie')
            ->assertDontSee('Delta');
    });
});

test('S3: debounced search', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s3')
            ->type('#q', 'Item 01')
            ->waitForText('Item 019')
            ->assertCount('.result', 10)
            ->assertSeeIn('.result:nth-child(6)', 'Item 015');
    });
});

test('S4: a dialog with transitions', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s4')
            ->press('Open dialog')
            ->waitFor('.dialog[data-state="open"]')
            ->assertSeeIn('.dialog-title', 'Confirm order')
            ->press('Close')
            ->waitUntilMissing('.dialog');
    });
});

test('S6: a long form with validation errors', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s6');

        foreach (range(1, 20) as $i) {
            $browser->type("f{$i}", 'x');
        }

        // The form comes back to the same path, so only its errors say that it's the new page.
        $browser->press('Save')
            ->waitFor('#error-f20')
            ->assertPathIs('/s6')
            ->assertCount('.error', 20)
            ->assertSeeIn('#error-f20', 'at least 3')
            ->assertInputValue('f1', 'x');
    });
});

test('S7: a table of 500 rows', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s7')
            ->assertCount('tbody tr', 500)
            ->assertSeeIn('tbody tr:nth-child(250)', 'Row 250');
    });
});

test('S8: fifty clicks, each checked', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s8');

        foreach (range(1, 50) as $i) {
            $browser->press('Increment')->assertSeeIn('#count', (string) $i);
        }
    });
});

test('S9: an empty test', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/s9')->assertSee('Ready');
    });
});
