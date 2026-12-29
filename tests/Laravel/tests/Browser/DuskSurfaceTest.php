<?php

use Laravel\Dusk\Browser;

// The promise is that all of Dusk works, so all of Dusk is tested. A method that no test calls,
// such as one a new release of Dusk adds, fails here until it has one.

test('every public method of the browser is tested', function () {
    $untestable = [
        '__construct', '__call', 'macroCall',
        // These stop the run to hand it to a person.
        'dd', 'tinker', 'stop',
        // Dusk's own plumbing, which every test goes through.
        'onComponent', 'ensureElementSupportsValueAttribute',
    ];

    $tests = collect(glob(__DIR__.'/*Test.php'))->map(fn (string $file) => file_get_contents($file))->implode("\n");

    $untested = collect((new ReflectionClass(Browser::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $method) => $method->isStatic())
        ->map->getName()
        ->diff($untestable)
        ->reject(fn (string $name) => preg_match('/->'.$name.'\(/', $tests))
        ->values()
        ->all();

    expect($untested)->toBe([]);
});
