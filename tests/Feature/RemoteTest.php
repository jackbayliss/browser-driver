<?php

use BrowserDriver\Driver;
use BrowserDriver\DriverException;
use BrowserDriver\Installer;

/*
|--------------------------------------------------------------------------
| Chrome somewhere else
|--------------------------------------------------------------------------
|
| With BROWSER_DRIVER_URL, Chrome runs where `driverd serve` does, which is how the Docker image
| works. Here that's another process on this machine, and CI runs the image itself.
|
*/

/**
 * Run the callback with a driver whose Chrome was started by another process.
 */
function remotely(callable $callback): void
{
    $process = proc_open([Installer::binary(null), 'serve', '127.0.0.1:0'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $driver = null;

    try {
        $address = trim(str_replace('Ready for tests on ', '', fgets($pipes[1])));

        $callback($driver = new Driver(['url' => $address, 'pool' => 1, 'window' => '900,700']));
    } finally {
        $driver?->stop();
        proc_terminate($process);
        proc_close($process);
    }
}

it('drives a Chrome that runs somewhere else', function () {
    remotely(function (Driver $driver) {
        $page = $driver->newPage();
        $page->goto(fixtureUrl('basics.html'));

        expect($page->url())->toBe(fixtureUrl('basics.html'))
            ->and($page->evaluate('outerWidth'))->toBe(900);

        $page->screenshot($path = sys_get_temp_dir().'/browser-driver-remote.png');

        expect(getimagesize($path)['mime'])->toBe('image/png');
    });
});

it('says when nothing answers at a URL', function () {
    remotely(function (Driver $driver) {
        $driver->newPage()->goto('http://localhost:1/');
    });
})->throws(DriverException::class, 'navigating to http://localhost:1/ failed');

it('copies files over to it', function () {
    remotely(function (Driver $driver) {
        $page = $driver->newPage();
        $page->goto(fixtureUrl('basics.html'));
        $page->evaluate("document.body.innerHTML = '<input type=file multiple>'");

        $paths = array_map(function (string $folder) {
            $directory = sys_get_temp_dir()."/browser-driver-{$folder}";
            is_dir($directory) || mkdir($directory);
            file_put_contents("{$directory}/photo.txt", "From {$folder}");

            return "{$directory}/photo.txt";
        }, ['one', 'two']);

        $page->attach('input', $paths);

        // Gone from here, so what the page reads is the copy.
        array_map(unlink(...), $paths);

        expect($page->evaluate("Promise.all([...document.querySelector('input').files].map(async file => file.name + ': ' + await file.text()))"))
            ->toBe(['photo.txt: From one', 'photo.txt: From two']);
    });
});

it("copies files over for Dusk's attach(), which sets them over CDP", function () {
    remotely(function (Driver $driver) {
        $page = $driver->newPage();
        $page->goto(fixtureUrl('basics.html'));
        $page->evaluate("document.body.innerHTML = '<input type=file>'");

        file_put_contents($path = sys_get_temp_dir().'/browser-driver-dusk.txt', 'From Dusk');

        $input = $page->cdp('Runtime.evaluate', ['expression' => "document.querySelector('input')"]);
        $page->cdp('DOM.setFileInputFiles', ['files' => [$path], 'objectId' => $input['result']['objectId']]);

        // Gone from here, so what the page reads is the copy.
        unlink($path);

        expect($page->evaluate("document.querySelector('input').files[0].text()"))->toBe('From Dusk');
    });
});

it('says when there is no browser there', function () {
    new Driver(['url' => '127.0.0.1:1']);
})->throws(DriverException::class, 'could not reach the browser at 127.0.0.1:1');
