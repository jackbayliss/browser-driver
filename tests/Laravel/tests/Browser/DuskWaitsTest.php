<?php

use Facebook\WebDriver\Exception\ScriptTimeoutException;
use Facebook\WebDriver\Exception\TimeoutException;
use Laravel\Dusk\Browser;

// Each wait is called for something that turns up a moment later, and again for something that never
// does, which must fail with Dusk's own exception and message.

dataset('waits', [
    'waitFor' => [fn (Browser $b) => $b->waitFor('#late'), fn (Browser $b) => $b->waitFor('#nope', 1), 'Waited 1 seconds for selector [#nope].'],
    'waitUntilPresent' => [fn (Browser $b) => $b->waitUntilPresent('#late'), fn (Browser $b) => $b->waitUntilPresent('#nope', 1), 'Waited 1 seconds for presence of selector [#nope].'],
    'waitUntilMissing' => [fn (Browser $b) => $b->waitUntilMissing('#leaving'), fn (Browser $b) => $b->waitUntilMissing('#status', 1), 'Waited 1 seconds for removal of selector [#status].'],
    'waitForText' => [fn (Browser $b) => $b->waitForText('Arrived late'), fn (Browser $b) => $b->waitForText('Nope', 1), 'Waited 1 seconds for text [Nope].'],
    'waitForTextIn' => [fn (Browser $b) => $b->waitForTextIn('#status', 'finished'), fn (Browser $b) => $b->waitForTextIn('#status', 'Nope', 1), 'Waited 1 seconds for text "Nope" in selector #status'],
    'waitUntilMissingText' => [fn (Browser $b) => $b->waitUntilMissingText('Leaving soon'), fn (Browser $b) => $b->waitUntilMissingText('Waits', 1), 'Waited 1 seconds for removal of text [Waits].'],
    'waitForLink' => [fn (Browser $b) => $b->waitForLink('Late link'), fn (Browser $b) => $b->waitForLink('Nope', 1), 'Waited 1 seconds for link [Nope].'],
    'waitForInput' => [fn (Browser $b) => $b->waitForInput('late-field'), fn (Browser $b) => $b->waitForInput('nope', 1), 'Waited 1 seconds for selector'],
    'waitForLocation' => [fn (Browser $b) => $b->waitForLocation('/coverage/done'), fn (Browser $b) => $b->waitForLocation('/nope', 1), 'Waited 1 seconds for location [/nope].'],
    'waitForRoute' => [fn (Browser $b) => $b->waitForRoute('coverage.tab', ['tab' => 'done']), fn (Browser $b) => $b->waitForRoute('coverage', [], 1), 'Waited 1 seconds for location [/coverage].'],
    'waitForAttributeIn' => [fn (Browser $b) => $b->waitForAttributeIn('#status', 'data-state', 'done'), fn (Browser $b) => $b->waitForAttributeIn('#status', 'data-state', 'nope', 1), 'Waited 1 seconds for attribute'],
    'waitUntilEnabled' => [fn (Browser $b) => $b->waitUntilEnabled('#opens'), fn (Browser $b) => $b->waitUntilEnabled('#shuts', 1), 'Waited 1 seconds for element to be enabled'],
    'waitUntilDisabled' => [fn (Browser $b) => $b->waitUntilDisabled('#shuts'), fn (Browser $b) => $b->waitUntilDisabled('#start', 1), 'Waited 1 seconds for element to be disabled'],
    'waitUntil' => [fn (Browser $b) => $b->waitUntil('document.getElementById("late")'), fn (Browser $b) => $b->waitUntil('false', 1), 'Waited 1 seconds for callback.'],
    'waitUntil, with a message' => [fn (Browser $b) => $b->waitUntil('return !!document.getElementById("late");'), fn (Browser $b) => $b->waitUntil('false', 1, 'Gave up after %s.'), 'Gave up after 1.'],
    'waitUsing' => [fn (Browser $b) => $b->waitUsing(5, 50, fn () => $b->element('#late') !== null), fn (Browser $b) => $b->waitUsing(1, 50, fn () => false, 'Never true.'), 'Never true.'],
    'waitUntilVue' => [fn (Browser $b) => $b->waitUntilVue('state', 'done', '@vue'), fn (Browser $b) => $b->waitUntilVue('state', 'nope', '@vue', 1), 'Waited 1 seconds'],
    'waitUntilVueIsNot' => [fn (Browser $b) => $b->waitUntilVueIsNot('state', 'idle', '@vue'), fn (Browser $b) => $b->waitUntilVueIsNot('state', 'done', '@vue', 1), 'Waited 1 seconds'],
    'whenAvailable' => [
        fn (Browser $b) => $b->whenAvailable('#late', fn (Browser $late) => $late->assertSee('Arrived late')),
        fn (Browser $b) => $b->whenAvailable('#nope', fn () => null, 1),
        'Waited 1 seconds for selector [#nope].',
    ],
    'elsewhereWhenAvailable' => [
        fn (Browser $b) => $b->elsewhereWhenAvailable('#late', fn (Browser $late) => $late->assertSee('Arrived late')),
        fn (Browser $b) => $b->elsewhereWhenAvailable('#nope', fn () => null, 1),
        'Waited 1 seconds for selector [#nope].',
    ],
    'waitForEvent' => [
        // The event fires once and is gone, so it has to be listened for before it can be missed.
        fn (Browser $b) => $b->waitForEvent('finished', 'document'),
        fn (Browser $b) => $b->waitForEvent('nope', 'document', 1),
        '',
    ],
]);

test('waits', function (Closure $succeeds, Closure $fails, string $message) {
    $this->browse(function (Browser $browser) use ($succeeds, $fails, $message) {
        $browser->visit('/waits')->press('Start');

        $succeeds($browser);

        $started = microtime(true);

        expect(fn () => $fails($browser))->toThrow(TimeoutException::class, $message);

        // It held out for the second it was given, and not for Dusk's default five.
        expect(microtime(true) - $started)->toBeGreaterThan(0.9)->toBeLessThan(4);
    });
})->with('waits');

test('a wait that runs out leaves the browser working', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/waits');

        expect(fn () => $browser->waitFor('#nope', 1))->toThrow(TimeoutException::class);

        $browser->press('Start')->waitFor('#late')->assertSee('Arrived late');
    });
});

test('waiting for a reload that never comes times out', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/waits');

        expect(fn () => $browser->waitForReload(null, 1))->toThrow(TimeoutException::class)
            ->and(fn () => $browser->clickAndWaitForReload('#start', 1))->toThrow(TimeoutException::class);
    });
});

test('waiting for a dialog that never opens times out', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/waits');

        expect(fn () => $browser->waitForDialog(1))->toThrow(TimeoutException::class);
    });
});

test('an async script that never calls back runs out of time', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('/waits');
        $browser->driver->manage()->timeouts()->setScriptTimeout(1);

        expect(fn () => $browser->driver->executeAsyncScript('void 0;'))->toThrow(ScriptTimeoutException::class)
            ->and($browser->driver->executeAsyncScript('arguments[0]("done");'))->toBe('done');
    });
});
