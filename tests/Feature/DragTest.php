<?php

it('drops a native draggable onto its target', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    $page->drag('#card', '#bin');

    expect($page->run('read', ['#dropped']))->toBe('dropped card');
});

it('reorders a native sortable list on every step of the drag', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    $page->drag('#native li:nth-child(1)', '#native li:nth-child(4)');

    expect($page->run('read', ['#order']))->toBe('2,3,4,1');

    $page->drag('#native li:nth-child(4)', '#native li:nth-child(1)');

    expect($page->run('read', ['#order']))->toBe('1,2,3,4');
});

it('drags a native draggable by an offset', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    $point = $page->point('#card');
    $end = $page->drag('#card', [0, 140]);

    expect($end)->toBe(['x' => $point['x'], 'y' => $point['y'] + 140])
        ->and($page->run('read', ['#dropped']))->toBe('dropped card');
});

it('still drags with the mouse when the page makes no native drag', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    $page->drag('#mouse li:nth-child(1)', '#mouse li:nth-child(4)');

    expect($page->run('read', ['#mouse-order']))->toBe('2,3,4,1');
});

it('drags onto a target below the fold', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    // Only the first item is on screen, so finding the last scrolls the first from under the pointer.
    $page->evaluate("document.getElementById('mouse').style.marginTop = 'calc(100vh - ' + document.getElementById('mouse').offsetTop + 'px - 2.5em)'; scrollTo(0, 0); true");
    $page->drag('#mouse li:nth-child(1)', '#mouse li:nth-child(4)');

    expect($page->run('read', ['#mouse-order']))->toBe('2,3,4,1');
});

it('drags a plain element with the mouse again and again', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    $page->drag('#box', [50, 0]);
    expect($page->run('read', ['#box-log']))->toBe('50,0');

    $page->drag('#box', [0, 30]);
    expect($page->run('read', ['#box-log']))->toBe('0,30');
});

it('finishes with the mouse when the page cancels the native drag', function () {
    $page = page()->goto(fixtureUrl('drag.html'));

    // A dragstart from before the drag mustn't be taken for one it began.
    $page->evaluate("document.getElementById('card').dispatchEvent(new DragEvent('dragstart', { bubbles: true })); true");
    $page->drag('#stubborn', [0, 30]);

    expect($page->run('read', ['#box-log']))->toBe('0,30');
});
