<?php

use BrowserDriver\Batch;
use BrowserDriver\DriverException;

it('visits a page and reads it', function () {
    $page = page()->goto(fixtureUrl('basics.html'));

    expect($page->url())->toBe(fixtureUrl('basics.html'))
        ->and($page->evaluate('document.title'))->toBe('Basics')
        ->and($page->run('read', ['#heading']))->toBe('Hello, driver');
});

it('waits for a slow page as long as the timeout says, even when it changes', function () {
    $page = page(timeout: 200);

    expect(fn () => $page->goto(fixtureUrl('slow-page')))->toThrow(DriverException::class, 'timed out waiting for');

    $page->timeout = 5000;

    expect($page->goto(fixtureUrl('slow-page'))->run('read', ['#heading']))->toBe('Worth the wait');
});

it('gives a page longer to load than anything on it', function () {
    $page = page(timeout: 200);
    $page->loadTimeout = 10_000;

    expect($page->goto(fixtureUrl('slow-page'))->run('read', ['#heading']))->toBe('Worth the wait')
        ->and(fn () => $page->expectVisible('#nowhere'))->toThrow(DriverException::class, 'Timed out after 200ms');
});

it('sees what a page focuses by itself, which Chrome does a moment after it loads', function () {
    $page = page();
    $focused = fn () => $page->goto(fixtureUrl('autofocus.html'))
        ->run('evalOnSelectorAll', ['pw=#email', 'elements => elements.some((element) => element === document.activeElement)', null]);

    // It's a race, so one visit proves nothing.
    expect(array_filter(array_map($focused, range(1, 50)), fn ($result) => $result !== ['b' => true]))->toBe([]);
});

it('follows a link it clicks and waits for the new page', function () {
    $page = page()->goto(fixtureUrl('basics.html'))->click('#next');

    expect($page->url())->toBe(fixtureUrl('second.html'))
        ->and($page->run('read', ['#heading']))->toBe('Second page');
});

it('takes a page that goes away just after a click as the click working', function () {
    $page = page();
    $submit = fn () => $page->goto(fixtureUrl('submit.html'))->click('#submit')->url();

    // It's a race, so one click proves nothing.
    expect(array_unique(array_map($submit, range(1, 50))))->toBe([fixtureUrl('second.html').'?']);
});

it('goes back and forward through history', function () {
    $page = page()->goto(fixtureUrl('basics.html'))->click('#next')->back();

    expect($page->url())->toBe(fixtureUrl('basics.html'));

    expect($page->forward()->url())->toBe(fixtureUrl('second.html'));
});

it('waits for elements to appear rather than polling for them', function () {
    $page = page()->goto(fixtureUrl('basics.html'))->click('#later');

    $page->expectText('#late', 'Arrived late');

    // Timed from when it arrived, in the page, so a slow runner's click and timer don't count. An
    // event-driven wait notices within a frame or two.
    expect($page->evaluate('performance.now() - window.arrived'))->toBeLessThan(150);
});

it('fails a wait that runs out with what it was waiting for', function () {
    $page = page()->goto(fixtureUrl('basics.html'));
    $page->timeout = 200;

    $page->expectVisible('#nowhere');
})->throws(DriverException::class, 'Timed out after 200ms: #nowhere is not visible');

it('counts, sees and misses elements', function () {
    page()->goto(fixtureUrl('basics.html'))
        ->expectCount('li', 3)
        ->expectContains('#heading', 'driver')
        ->expectGone('#hidden');
})->throwsNoExceptions();

it('clicks with other buttons, counts and modifiers', function () {
    $page = page()->goto(fixtureUrl('basics.html'))
        ->click('#menu', ['button' => 'right'])
        ->click('#double', ['clickCount' => 2])
        ->click('#modifiers', ['modifiers' => 8]);

    expect($page->run('read', ['#menu']))->toBe('Right clicked')
        ->and($page->run('read', ['#double']))->toBe('Double clicked')
        ->and($page->run('read', ['#modifiers']))->toBe('With shift');
});

it('runs a batch of steps in one round trip', function () {
    $page = page()->goto(fixtureUrl('basics.html'))->batch(fn (Batch $batch) => $batch
        ->click('#counter')
        ->expectText('#counter', '1')
        ->click('#counter')
        ->expectText('#counter', '2'));

    expect($page->run('read', ['#counter']))->toBe('2');
});

it('names the step of a batch that failed', function () {
    $page = page()->goto(fixtureUrl('basics.html'));
    $page->timeout = 100;

    $page->batch(fn (Batch $batch) => $batch
        ->click('#counter')
        ->expectText('#counter', 'never'));
})->throws(DriverException::class, 'Step 2 (expect_text #counter)');

it('fills fields and types keys, chords included', function () {
    $page = page()->goto(fixtureUrl('form.html'))
        ->fill('#name', 'Taylor')
        ->keys('#keys', ['abc', ['{shift}', 'de'], '{enter}']);

    expect($page->run('value', ['#name']))->toBe('Taylor')
        ->and($page->run('value', ['#keys']))->toBe('abcDE')
        ->and($page->run('read', ['#last']))->toBe('Enter');
});

it('submits a form, files included, and waits for the response', function () {
    $file = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($file, 'hello');

    $page = page()->goto(fixtureUrl('form.html'))
        ->fill('#name', 'Taylor')
        ->attach('#file', [$file])
        ->click('#submit');

    $body = json_decode($page->run('read', ['#body']), true);

    expect($page->run('read', ['#method']))->toBe('POST')
        ->and($body['name'])->toBe('Taylor')
        ->and($body['upload']['size'])->toBe(5);
});

it('handles alerts, confirms and prompts', function () {
    $page = page()->goto(fixtureUrl('dialogs.html'))->click('#alert');

    expect($page->dialog())->toMatchArray(['type' => 'alert', 'message' => 'Careful']);

    $page->handleDialog(true);
    expect($page->dialog())->toBeNull();

    $page->click('#confirm')->handleDialog(false);
    expect($page->run('read', ['#answer']))->toBe('no');

    $page->click('#prompt')->handleDialog(true, 'Otwell');
    expect($page->run('read', ['#answer']))->toBe('Otwell');
});

it('collects what the page reports, across navigations', function () {
    $page = page()->goto(fixtureUrl('basics.html'));

    $page->evaluate("__driverReport('before')");
    $page->click('#next');
    $page->evaluate("__driverReport('after')");

    expect($page->reports())->toBe(['before', 'after'])
        ->and($page->reports())->toBe([]);
});

it('collects console messages and uncaught errors, as WebDriver does', function () {
    $page = page()->goto(fixtureUrl('basics.html'));

    $page->evaluate("console.error('Broken', 42); setTimeout(() => { throw new Error('Boom') })");
    $page->evaluate('new Promise((resolve) => setTimeout(resolve, 20))');

    $logs = $page->logs();

    expect($logs)->toHaveCount(2)
        ->and($logs[0])->toMatchArray(['level' => 'SEVERE', 'source' => 'console-api'])
        ->and($logs[0]['message'])->toEndWith('"Broken 42"')
        ->and($logs[1])->toMatchArray(['level' => 'SEVERE', 'source' => 'javascript'])
        ->and($logs[1]['message'])->toContain('Uncaught Error: Boom')
        ->and($page->logs())->toBe([]);
});

it('saves screenshots', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'browser-driver-tests'.DIRECTORY_SEPARATOR.'shot.png';
    is_file($path) && unlink($path);

    page()->goto(fixtureUrl('basics.html'))->screenshot($path);

    expect(file_get_contents($path, length: 8))->toBe("\x89PNG\r\n\x1a\n");
});

it('visits a URL with a fragment again without waiting for a load that never comes', function () {
    $page = page();
    $page->goto(fixtureUrl('basics.html#here'));
    $page->evaluate('window.kept = true');

    $page->goto(fixtureUrl('basics.html#here'))->goto(fixtureUrl('basics.html#there'));

    // As in WebDriver, the document only scrolled: nothing was loaded again.
    expect($page->url())->toBe(fixtureUrl('basics.html#there'))
        ->and($page->evaluate('window.kept'))->toBeTrue();
});
