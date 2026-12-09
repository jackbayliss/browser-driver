<?php

use Laravel\Dusk\Browser;

// Dusk methods that run Dusk's own code against the driver's WebDriver stand-in.

test('url assertions', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api?tab=2')
            ->assertSchemeIs('http')
            ->assertSchemeIsNot('https')
            ->assertHostIs('127.0.0.1')
            ->assertHostIsNot('example.com')
            ->assertPortIs('8000')
            ->assertPortIsNot('9000')
            ->assertPathBeginsWith('/ap')
            ->assertPathEndsWith('pi')
            ->assertPathContains('ap')
            ->assertPathIsNot('/s1')
            ->assertQueryStringHas('tab', '2')
            ->assertQueryStringMissing('page')
            ->click('#jump')
            ->assertFragmentIs('section')
            ->assertFragmentBeginsWith('sec')
            ->assertFragmentIsNot('other');
    });
});

test('source, script and element assertions', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->assertSourceHas('id="attrs"')
            ->assertSourceMissing('id="nope"')
            ->assertScript('document.title', 'Dusk API · browser-bench')
            ->assertScript('1 + 1 === 2')
            ->assertSeeAnythingIn('#attrs')
            ->assertSeeNothingIn('#empty')
            ->assertSeeLink('Go to S1')
            ->assertDontSeeLink('Nowhere')
            ->assertNotPresent('#nope')
            ->assertAttribute('#attrs', 'data-state', 'ready')
            ->assertAttributeMissing('#attrs', 'data-missing')
            ->assertAttributeContains('#attrs', 'class', 'beta')
            ->assertAttributeDoesntContain('#attrs', 'class', 'gamma')
            ->assertAriaAttribute('#attrs', 'label', 'Things')
            ->assertDataAttribute('#attrs', 'state', 'ready')
            ->assertSelectHasOptions('color', ['red', 'blue'])
            ->assertSelectMissingOptions('color', ['green'])
            ->assertInputPresent('notes')
            ->assertInputMissing('missing')
            ->assertValueIsNot('#keys', 'something');

        expect($browser->elements('[data-form]'))->toHaveCount(2)
            ->and($browser->element('#attrs')->getText())->toBe('Attributes')
            ->and($browser->seeLink('Go to S1'))->toBeTrue();
    });
});

test('enabled, disabled and focus', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->assertDisabled('#later')
            ->assertButtonDisabled('Later')
            ->assertEnabled('#enable')
            ->assertButtonEnabled('Enable later')
            ->click('#enable')
            ->waitUntilEnabled('#later')
            ->assertEnabled('#later')
            ->clickWhenEnabled('#later')
            ->click('#notes')
            ->assertFocused('#notes')
            ->assertNotFocused('#keys');
    });
});

test('cookies', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->plainCookie('flavour', 'oatmeal')
            ->assertHasPlainCookie('flavour')
            ->assertPlainCookieValue('flavour', 'oatmeal')
            ->deleteCookie('flavour')
            ->assertPlainCookieMissing('flavour');

        expect($browser->plainCookie('missing'))->toBeNull();
    });
});

test('waiting for reloads, text and presence', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->waitUntilPresent('#attrs')
            ->clickAndWaitForReload('#reload')
            ->assertSee('Dusk API')
            ->waitForReload(fn (Browser $b) => $b->script('location.reload()'))
            ->keys('#keys', '{escape}')
            ->waitUntilMissingText('A modal, closed with escape');
    });
});

test('attach a file', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->attach('upload', base_path('composer.json'))
            ->assertSeeIn('#upload-name', 'composer.json');
    });
});

test('hidden elements count as missing', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')
            ->assertMissing('#hidden-display')
            ->assertMissing('#hidden-visibility')
            ->assertMissing('#hidden-opacity')
            ->assertMissing('#nowhere')
            ->assertPresent('#hidden-display')
            ->waitUntilMissing('#hidden-display')
            ->assertVisible('#to-hide')
            ->click('#hide')
            ->waitUntilMissing('#to-hide')
            ->assertMissing('#to-hide');
    });
});
