<?php

use BrowserDriver\Driver;

it('shows the welcome page', function () {
    visit('/')->assertSee('Laravel')->assertNoJavaScriptErrors();
});

it('uploads a file from the app\'s container', function () {
    file_put_contents($path = sys_get_temp_dir().'/photo.txt', 'From another container');

    visit('/upload')->attach('photo', $path)->assertSee('photo.txt: From another container');
});

it('types dates in the order of the language that --lang asks for', function (string $language, string $date) {
    $driver = new Driver(['chromeArguments' => ["--lang={$language}"]]);

    try {
        $page = $driver->newPage()->goto('data:text/html,<input type="date">');

        expect($page->keys('input', ['01022003'])->evaluate("document.querySelector('input').value"))->toBe($date);
    } finally {
        $driver->stop();
    }
})->with([
    ['en-US', '2003-01-02'],
    ['en-GB', '2003-02-01'],
]);
