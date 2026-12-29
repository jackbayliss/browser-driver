<?php

use Facebook\WebDriver\Exception\NoSuchElementException;
use Laravel\Dusk\Browser;

// What can't be done must fail, never quietly pass: the riskiest way for a driver to differ.

dataset('actions on nothing', [
    'click' => [fn (Browser $b) => $b->click('#nope')],
    'press' => [fn (Browser $b) => $b->press('Nope')],
    'clickLink' => [fn (Browser $b) => $b->clickLink('Nope')],
    'clickAtXPath' => [fn (Browser $b) => $b->clickAtXPath('//nope')],
    'type' => [fn (Browser $b) => $b->type('nope', 'x')],
    'append' => [fn (Browser $b) => $b->append('nope', 'x')],
    'clear' => [fn (Browser $b) => $b->clear('nope')],
    'value' => [fn (Browser $b) => $b->value('#nope', 'x')],
    'text' => [fn (Browser $b) => $b->text('#nope')],
    'attribute' => [fn (Browser $b) => $b->attribute('#nope', 'id')],
    'keys' => [fn (Browser $b) => $b->keys('#nope', 'x')],
    'select' => [fn (Browser $b) => $b->select('nope', 'x')],
    'check' => [fn (Browser $b) => $b->check('nope')],
    'uncheck' => [fn (Browser $b) => $b->uncheck('nope')],
    'radio' => [fn (Browser $b) => $b->radio('nope', 'x')],
    'attach' => [fn (Browser $b) => $b->attach('nope', __FILE__)],
    'mouseover' => [fn (Browser $b) => $b->mouseover('#nope')],
    'doubleClick' => [fn (Browser $b) => $b->doubleClick('#nope')],
    'rightClick' => [fn (Browser $b) => $b->rightClick('#nope')],
    'controlClick' => [fn (Browser $b) => $b->controlClick('#nope')],
    'clickAndHold' => [fn (Browser $b) => $b->clickAndHold('#nope')],
    'clickWhenVisible' => [fn (Browser $b) => $b->clickWhenVisible('#nope')],
    'clickWhenEnabled' => [fn (Browser $b) => $b->clickWhenEnabled('#nope')],
    'drag' => [fn (Browser $b) => $b->drag('#nope', '#clicked')],
    'dragOffset' => [fn (Browser $b) => $b->dragOffset('#nope', 1, 1)],
    'scrollIntoView' => [fn (Browser $b) => $b->scrollIntoView('#nope')],
    'screenshotElement' => [fn (Browser $b) => $b->screenshotElement('#nope', 'nope')],
]);

test('actions on an element that does not exist throw', function (Closure $action) {
    $this->browse(function (Browser $browser) use ($action) {
        $browser->visit('/actions');

        expect(fn () => $action($browser))->toThrow(Exception::class);
    });
})->with('actions on nothing');

test('finding nothing', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/actions');

        expect($browser->element('#nope'))->toBeNull()
            ->and($browser->elements('#nope'))->toBe([])
            ->and(fn () => $browser->resolver->findOrFail('#nope'))->toThrow(NoSuchElementException::class);
    });
});

test('a covered button cannot be clicked', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/actions');

        expect(fn () => $browser->click('#covered'))->toThrow(Exception::class);

        $browser->assertSeeIn('#clicked', 'none');
    });
});

test('a button below the fold is scrolled to and clicked', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/actions')->press('Far below')->assertSeeIn('#clicked', 'below');
    });
});
