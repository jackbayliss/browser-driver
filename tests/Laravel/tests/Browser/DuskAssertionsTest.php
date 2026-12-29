<?php

use Laravel\Dusk\Browser;
use PHPUnit\Framework\AssertionFailedError;

// An assertion that can't fail proves nothing, so each one is called twice: once where it must pass,
// and once where it must fail with Dusk's own message.

dataset('page assertions', [
    'assertTitle' => [fn (Browser $b) => $b->assertTitle('Assertions · browser-bench'), fn (Browser $b) => $b->assertTitle('Nope'), 'Expected title [Nope] does not equal actual title'],
    'assertTitleContains' => [fn (Browser $b) => $b->assertTitleContains('Assert'), fn (Browser $b) => $b->assertTitleContains('Nope'), 'Did not see expected text [Nope] within title'],

    'assertSee' => [fn (Browser $b) => $b->assertSee('Some content'), fn (Browser $b) => $b->assertSee('Nope'), 'Did not see expected text [Nope]'],
    'assertSee, hidden text' => [fn (Browser $b) => $b->assertDontSee('Hidden text'), fn (Browser $b) => $b->assertSee('Hidden text'), 'Did not see expected text [Hidden text]'],
    'assertSee, ignoring case' => [fn (Browser $b) => $b->assertSee('some CONTENT', true), fn (Browser $b) => $b->assertSee('some CONTENT'), 'Did not see expected text [some CONTENT]'],
    'assertDontSee' => [fn (Browser $b) => $b->assertDontSee('Nope'), fn (Browser $b) => $b->assertDontSee('Some content'), 'Saw unexpected text [Some content]'],
    'assertSeeIn' => [fn (Browser $b) => $b->assertSeeIn('#box', 'content'), fn (Browser $b) => $b->assertSeeIn('#box', 'Assertions'), 'Did not see expected text [Assertions] within element [body #box]'],
    'assertDontSeeIn' => [fn (Browser $b) => $b->assertDontSeeIn('#box', 'Assertions'), fn (Browser $b) => $b->assertDontSeeIn('#box', 'content'), 'Saw unexpected text [content] within element [body #box]'],
    'assertSeeAnythingIn' => [fn (Browser $b) => $b->assertSeeAnythingIn('#box'), fn (Browser $b) => $b->assertSeeAnythingIn('#blank'), 'Saw unexpected text [\'\'] within element [body #blank]'],
    'assertSeeNothingIn' => [fn (Browser $b) => $b->assertSeeNothingIn('#blank'), fn (Browser $b) => $b->assertSeeNothingIn('#box'), 'Did not see expected text [\'\'] within element [body #box]'],
    'assertCount' => [fn (Browser $b) => $b->assertCount('.item', 2), fn (Browser $b) => $b->assertCount('.item', 3), 'Expected element [body .item] exactly 3 times'],
    'assertScript' => [fn (Browser $b) => $b->assertScript('1 + 1', 2), fn (Browser $b) => $b->assertScript('1 + 1', 3), 'JavaScript expression [return 1 + 1] mismatched'],
    'assertSourceHas' => [fn (Browser $b) => $b->assertSourceHas('id="box"'), fn (Browser $b) => $b->assertSourceHas('id="nope"'), 'Did not find expected source code [id="nope"]'],
    'assertSourceMissing' => [fn (Browser $b) => $b->assertSourceMissing('id="nope"'), fn (Browser $b) => $b->assertSourceMissing('id="box"'), 'Found unexpected source code [id="box"]'],
    'assertSeeLink' => [fn (Browser $b) => $b->assertSeeLink('Visible link'), fn (Browser $b) => $b->assertSeeLink('Hidden link'), 'Did not see expected link [Hidden link]'],
    'assertDontSeeLink' => [fn (Browser $b) => $b->assertDontSeeLink('Hidden link'), fn (Browser $b) => $b->assertDontSeeLink('Visible link'), 'Saw unexpected link [Visible link]'],

    'assertVisible' => [fn (Browser $b) => $b->assertVisible('#box'), fn (Browser $b) => $b->assertVisible('#hidden'), 'Element [body #hidden] is not visible'],
    'assertPresent' => [fn (Browser $b) => $b->assertPresent('#hidden'), fn (Browser $b) => $b->assertPresent('#nope'), 'Element [body #nope] is not present'],
    'assertNotPresent' => [fn (Browser $b) => $b->assertNotPresent('#nope'), fn (Browser $b) => $b->assertNotPresent('#hidden'), 'Element [body #hidden] is present'],
    'assertMissing' => [fn (Browser $b) => $b->assertMissing('#hidden'), fn (Browser $b) => $b->assertMissing('#box'), 'Saw unexpected element [body #box]'],

    'assertInputValue' => [fn (Browser $b) => $b->assertInputValue('name', 'Taylor'), fn (Browser $b) => $b->assertInputValue('name', 'Nope'), 'Expected value [Nope] for the [name] input does not equal the actual value'],
    'assertInputValueIsNot' => [fn (Browser $b) => $b->assertInputValueIsNot('name', 'Nope'), fn (Browser $b) => $b->assertInputValueIsNot('name', 'Taylor'), 'Value [Taylor] for the [name] input should not equal the actual value'],
    'assertInputPresent' => [fn (Browser $b) => $b->assertInputPresent('name'), fn (Browser $b) => $b->assertInputPresent('nope'), 'is not present'],
    'assertInputMissing' => [fn (Browser $b) => $b->assertInputMissing('nope'), fn (Browser $b) => $b->assertInputMissing('name'), 'Saw unexpected element'],
    'assertValue' => [fn (Browser $b) => $b->assertValue('#go', 'go'), fn (Browser $b) => $b->assertValue('#go', 'nope'), 'Did not see expected value [nope] within element [body #go]'],
    'assertValueIsNot' => [fn (Browser $b) => $b->assertValueIsNot('#go', 'nope'), fn (Browser $b) => $b->assertValueIsNot('#go', 'go'), 'Saw unexpected value [go] within element [body #go]'],

    'assertChecked' => [fn (Browser $b) => $b->assertChecked('on'), fn (Browser $b) => $b->assertChecked('off'), "to be checked, but it wasn't"],
    'assertNotChecked' => [fn (Browser $b) => $b->assertNotChecked('off'), fn (Browser $b) => $b->assertNotChecked('on'), 'was unexpectedly checked'],
    'assertIndeterminate' => [fn (Browser $b) => $b->assertIndeterminate('#mixed'), fn (Browser $b) => $b->assertIndeterminate('on'), 'was unexpectedly checked'],
    'assertRadioSelected' => [fn (Browser $b) => $b->assertRadioSelected('size', 's'), fn (Browser $b) => $b->assertRadioSelected('size', 'm'), "to be selected, but it wasn't"],
    'assertRadioNotSelected' => [fn (Browser $b) => $b->assertRadioNotSelected('size', 'm'), fn (Browser $b) => $b->assertRadioNotSelected('size', 's'), 'was unexpectedly selected'],

    'assertSelected' => [fn (Browser $b) => $b->assertSelected('color', 'red'), fn (Browser $b) => $b->assertSelected('color', 'blue'), 'Expected value [blue] to be selected for [color]'],
    'assertNotSelected' => [fn (Browser $b) => $b->assertNotSelected('color', 'blue'), fn (Browser $b) => $b->assertNotSelected('color', 'red'), 'Unexpected value [red] selected for [color]'],
    'assertSelectHasOptions' => [fn (Browser $b) => $b->assertSelectHasOptions('color', ['red', 'blue']), fn (Browser $b) => $b->assertSelectHasOptions('color', ['red', 'green']), 'Expected options [red,green] for selection field [color]'],
    'assertSelectMissingOptions' => [fn (Browser $b) => $b->assertSelectMissingOptions('color', ['green']), fn (Browser $b) => $b->assertSelectMissingOptions('color', ['red']), 'Unexpected options [red] for selection field [color]'],
    'assertSelectHasOption' => [fn (Browser $b) => $b->assertSelectHasOption('color', 'blue'), fn (Browser $b) => $b->assertSelectHasOption('color', 'green'), 'Expected options [green] for selection field [color]'],
    'assertSelectMissingOption' => [fn (Browser $b) => $b->assertSelectMissingOption('color', 'green'), fn (Browser $b) => $b->assertSelectMissingOption('color', 'blue'), 'Unexpected options [blue] for selection field [color]'],

    'assertAttribute' => [fn (Browser $b) => $b->assertAttribute('#box', 'data-state', 'ready'), fn (Browser $b) => $b->assertAttribute('#box', 'data-state', 'nope'), "Expected 'data-state' attribute [nope] does not equal actual value [ready]"],
    'assertAttribute, no such attribute' => [fn (Browser $b) => $b->assertAttributeMissing('#box', 'title'), fn (Browser $b) => $b->assertAttribute('#box', 'title', 'nope'), 'Did not see expected attribute [title] within element [body #box]'],
    'assertAttributeMissing' => [fn (Browser $b) => $b->assertAttributeMissing('#box', 'data-nope'), fn (Browser $b) => $b->assertAttributeMissing('#box', 'data-state'), 'Saw unexpected attribute [data-state] within element [body #box]'],
    'assertAttributeContains' => [fn (Browser $b) => $b->assertAttributeContains('#box', 'class', 'beta'), fn (Browser $b) => $b->assertAttributeContains('#box', 'class', 'gamma'), "Attribute 'class' does not contain [gamma]"],
    'assertAttributeDoesntContain' => [fn (Browser $b) => $b->assertAttributeDoesntContain('#box', 'class', 'gamma'), fn (Browser $b) => $b->assertAttributeDoesntContain('#box', 'class', 'beta'), "Attribute 'class' contains [beta]"],
    'assertAriaAttribute' => [fn (Browser $b) => $b->assertAriaAttribute('#box', 'label', 'Things'), fn (Browser $b) => $b->assertAriaAttribute('#box', 'label', 'nope'), "Expected 'aria-label' attribute [nope]"],
    'assertDataAttribute' => [fn (Browser $b) => $b->assertDataAttribute('#box', 'state', 'ready'), fn (Browser $b) => $b->assertDataAttribute('#box', 'state', 'nope'), "Expected 'data-state' attribute [nope]"],

    'assertEnabled' => [fn (Browser $b) => $b->assertEnabled('name'), fn (Browser $b) => $b->assertEnabled('locked'), 'Expected element [locked] to be enabled'],
    'assertDisabled' => [fn (Browser $b) => $b->assertDisabled('locked'), fn (Browser $b) => $b->assertDisabled('name'), 'Expected element [name] to be disabled'],
    'assertButtonEnabled' => [fn (Browser $b) => $b->assertButtonEnabled('Go'), fn (Browser $b) => $b->assertButtonEnabled('Stop'), 'Expected button [Stop] to be enabled'],
    'assertButtonDisabled' => [fn (Browser $b) => $b->assertButtonDisabled('Stop'), fn (Browser $b) => $b->assertButtonDisabled('Go'), 'Expected button [Go] to be disabled'],
    'assertFocused' => [fn (Browser $b) => $b->assertFocused('focused'), fn (Browser $b) => $b->assertFocused('name'), 'Expected element [name] to be focused'],
    'assertNotFocused' => [fn (Browser $b) => $b->assertNotFocused('name'), fn (Browser $b) => $b->assertNotFocused('focused'), 'Expected element [focused] not to be focused'],

    'assertVue' => [fn (Browser $b) => $b->assertVue('name', 'Taylor', '@vue'), fn (Browser $b) => $b->assertVue('name', 'Nope', '@vue'), 'Failed asserting that two strings are equal'],
    'assertVueIsNot' => [fn (Browser $b) => $b->assertVueIsNot('name', 'Nope', '@vue'), fn (Browser $b) => $b->assertVueIsNot('name', 'Taylor', '@vue'), 'Failed asserting that'],
    'assertVueContains' => [fn (Browser $b) => $b->assertVueContains('tags', 'dusk', '@vue'), fn (Browser $b) => $b->assertVueContains('tags', 'rails', '@vue'), 'Failed asserting that an array contains'],
    'assertVueDoesntContain' => [fn (Browser $b) => $b->assertVueDoesntContain('tags', 'rails', '@vue'), fn (Browser $b) => $b->assertVueDoesntContain('tags', 'dusk', '@vue'), 'Failed asserting that'],
    'assertVueDoesNotContain' => [fn (Browser $b) => $b->assertVueDoesNotContain('tags', 'rails', '@vue'), fn (Browser $b) => $b->assertVueDoesNotContain('tags', 'dusk', '@vue'), 'Failed asserting that'],
]);

test('page assertions', function (Closure $passes, Closure $fails, string $message) {
    $this->browse(function (Browser $browser) use ($passes, $fails, $message) {
        $browser->visit('/assertions');

        $passes($browser);

        expect(fn () => $fails($browser))->toThrow(AssertionFailedError::class, $message);
    });
})->with('page assertions');

dataset('url assertions', [
    'assertUrlIs' => [fn (Browser $b) => $b->assertUrlIs('http://127.0.0.1:8000/assertions'), fn (Browser $b) => $b->assertUrlIs('http://127.0.0.1:8000/nope'), 'does not equal expected URL'],
    'assertSchemeIs' => [fn (Browser $b) => $b->assertSchemeIs('http'), fn (Browser $b) => $b->assertSchemeIs('https'), 'does not equal expected scheme [https]'],
    'assertSchemeIsNot' => [fn (Browser $b) => $b->assertSchemeIsNot('https'), fn (Browser $b) => $b->assertSchemeIsNot('http'), 'should not equal the actual value'],
    'assertHostIs' => [fn (Browser $b) => $b->assertHostIs('127.0.0.1'), fn (Browser $b) => $b->assertHostIs('nope.test'), 'Actual host [127.0.0.1] does not equal expected host'],
    'assertHostIsNot' => [fn (Browser $b) => $b->assertHostIsNot('nope.test'), fn (Browser $b) => $b->assertHostIsNot('127.0.0.1'), 'should not equal the actual value'],
    'assertPortIs' => [fn (Browser $b) => $b->assertPortIs('8000'), fn (Browser $b) => $b->assertPortIs('9000'), 'does not equal expected port [9000]'],
    'assertPortIsNot' => [fn (Browser $b) => $b->assertPortIsNot('9000'), fn (Browser $b) => $b->assertPortIsNot('8000'), 'should not equal the actual value'],
    'assertPathIs' => [fn (Browser $b) => $b->assertPathIs('/assert*'), fn (Browser $b) => $b->assertPathIs('/nope'), 'does not equal expected path [/nope]'],
    'assertPathIsNot' => [fn (Browser $b) => $b->assertPathIsNot('/nope'), fn (Browser $b) => $b->assertPathIsNot('/assertions'), 'should not equal the actual value'],
    'assertPathBeginsWith' => [fn (Browser $b) => $b->assertPathBeginsWith('/assert'), fn (Browser $b) => $b->assertPathBeginsWith('/nope'), 'does not begin with expected path [/nope]'],
    'assertPathEndsWith' => [fn (Browser $b) => $b->assertPathEndsWith('ions'), fn (Browser $b) => $b->assertPathEndsWith('nope'), 'does not end with expected path [nope]'],
    'assertPathContains' => [fn (Browser $b) => $b->assertPathContains('sert'), fn (Browser $b) => $b->assertPathContains('nope'), 'does not contain the expected string [nope]'],
    'assertRouteIs' => [fn (Browser $b) => $b->assertRouteIs('assertions'), fn (Browser $b) => $b->assertRouteIs('coverage'), 'does not equal expected path [/coverage]'],
    'assertQueryStringHas' => [fn (Browser $b) => $b->assertQueryStringHas('tab', '2'), fn (Browser $b) => $b->assertQueryStringHas('nope'), 'Did not see expected query string parameter [nope]'],
    'assertQueryStringMissing' => [fn (Browser $b) => $b->assertQueryStringMissing('nope'), fn (Browser $b) => $b->assertQueryStringMissing('tab'), 'Found unexpected query string parameter [tab]'],
    'assertFragmentIs' => [fn (Browser $b) => $b->assertFragmentIs('section'), fn (Browser $b) => $b->assertFragmentIs('nope'), 'does not equal expected fragment [nope]'],
    'assertFragmentBeginsWith' => [fn (Browser $b) => $b->assertFragmentBeginsWith('sec'), fn (Browser $b) => $b->assertFragmentBeginsWith('nope'), 'does not begin with expected fragment [nope]'],
    'assertFragmentIsNot' => [fn (Browser $b) => $b->assertFragmentIsNot('nope'), fn (Browser $b) => $b->assertFragmentIsNot('section'), 'should not equal the actual value'],
]);

test('url assertions', function (Closure $passes, Closure $fails, string $message) {
    $this->browse(function (Browser $browser) use ($passes, $fails, $message) {
        $browser->visit('/assertions?tab=2#section');

        $passes($browser);

        expect(fn () => $fails($browser))->toThrow(AssertionFailedError::class, $message);
    });
})->with('url assertions');

dataset('cookie assertions', [
    'assertHasCookie' => [fn (Browser $b) => $b->assertHasCookie('secret'), fn (Browser $b) => $b->assertHasCookie('nope'), 'Did not find expected cookie [nope]'],
    'assertHasPlainCookie' => [fn (Browser $b) => $b->assertHasPlainCookie('plain'), fn (Browser $b) => $b->assertHasPlainCookie('nope'), 'Did not find expected cookie [nope]'],
    'assertCookieMissing' => [fn (Browser $b) => $b->assertCookieMissing('nope'), fn (Browser $b) => $b->assertCookieMissing('secret'), 'Found unexpected cookie [secret]'],
    'assertPlainCookieMissing' => [fn (Browser $b) => $b->assertPlainCookieMissing('nope'), fn (Browser $b) => $b->assertPlainCookieMissing('plain'), 'Found unexpected cookie [plain]'],
    'assertCookieValue' => [fn (Browser $b) => $b->assertCookieValue('secret', 'sauce'), fn (Browser $b) => $b->assertCookieValue('secret', 'nope'), "Cookie [secret] had value [sauce], but expected [nope]"],
    'assertPlainCookieValue' => [fn (Browser $b) => $b->assertPlainCookieValue('plain', 'oat'), fn (Browser $b) => $b->assertPlainCookieValue('plain', 'nope'), "Cookie [plain] had value [oat], but expected [nope]"],
]);

test('cookie assertions', function (Closure $passes, Closure $fails, string $message) {
    $this->browse(function (Browser $browser) use ($passes, $fails, $message) {
        $browser->visit('/assertions')->cookie('secret', 'sauce')->plainCookie('plain', 'oat');

        $passes($browser);

        expect(fn () => $fails($browser))->toThrow(AssertionFailedError::class, $message);
    });
})->with('cookie assertions');

test('dialog and authentication assertions fail too', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/api')->click('#alert');

        expect(fn () => $browser->assertDialogOpened('Nope'))->toThrow(AssertionFailedError::class, 'Expected dialog message [Nope] does not equal actual message [Hello alert]');

        $browser->acceptDialog()->visit('/s1')->logout();

        expect(fn () => $browser->assertAuthenticated())->toThrow(AssertionFailedError::class, 'The user is not authenticated');

        $user = new App\Models\User;
        $user->id = 1;

        expect(fn () => $browser->assertAuthenticatedAs($user))->toThrow(AssertionFailedError::class, 'The currently authenticated user is not who was expected');
    });
});
