<?php

dataset('frames', [
    'same origin' => ['#same'],
    'cross origin' => ['#cross'],
]);

it('finds, fills and clicks inside a frame', function (string $iframe) {
    $page = page()->goto(fixtureUrl('frames.html').'?other='.urlencode(rtrim(fixtureUrl('', crossOrigin: true), '/')));

    $frame = $page->inFrame($page->contentFrame($iframe));

    $frame->expectText('#where', 'Inside the frame')
        ->fill('#input', 'Taylor')
        ->click('#button')
        ->expectText('#result', 'Clicked with Taylor');

    expect($frame->evaluate('document.title'))->toBe('Inside')
        ->and($page->evaluate('document.title'))->toBe('Frames');
})->with('frames');

it('has no content frame for an element that is not a frame', function () {
    $page = page()->goto(fixtureUrl('basics.html'));

    expect($page->contentFrame('#heading'))->toBeNull()
        ->and($page->contentFrame('#nowhere'))->toBeNull();
});
