<?php

use BrowserDriver\Driver;
use BrowserDriver\Page;
use Tests\FixtureServer;

require_once __DIR__.'/FixtureServer.php';

/*
|--------------------------------------------------------------------------
| The driver under test
|--------------------------------------------------------------------------
|
| One driver serves the whole run, with a pool of one page so that a released page is the very
| next one handed out: recycling is tested on every test, not just the ones that look for it.
|
*/

function driver(): Driver
{
    return Driver::instance(['pool' => 1]);
}

/**
 * A fresh page, handed back to the pool when the test ends.
 */
function page(int $timeout = 2000): Page
{
    $page = driver()->newPage($timeout);

    OpenPages::$pages[] = $page;

    return $page;
}

/**
 * A URL on the fixture server, or on a second server that's another origin.
 */
function fixtureUrl(string $path, bool $crossOrigin = false): string
{
    return FixtureServer::url($path, $crossOrigin);
}

/**
 * The page's Chrome target, which stays the same when a page is recycled.
 */
function targetOf(Page $page): string
{
    return $page->cdp('Target.getTargetInfo')['targetInfo']['targetId'];
}

/**
 * The pages the current test opened.
 */
final class OpenPages
{
    /** @var list<Page> */
    public static array $pages = [];
}

pest()->afterEach(function () {
    foreach (OpenPages::$pages as $page) {
        $page->release();
    }

    OpenPages::$pages = [];
})->in('Feature');
