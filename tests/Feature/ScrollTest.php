<?php

it('scrolls to an element that its container has scrolled under a header', function () {
    $page = page()->goto(fixtureUrl('scroll.html'));

    // Out of the container's view, but still inside the window.
    $page->evaluate("document.querySelector('#content').scrollTop = 50");

    $page->click('#top');

    expect($page->run('read', ['#top']))->toBe('clicked');
});

it('scrolls to an element below the end of its container', function () {
    $page = page()->goto(fixtureUrl('scroll.html'));

    $page->click('#bottom')->click('#top');

    expect($page->run('read', ['#bottom']))->toBe('clicked')
        ->and($page->run('read', ['#top']))->toBe('clicked');
});
