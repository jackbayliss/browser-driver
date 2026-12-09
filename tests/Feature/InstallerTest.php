<?php

use BrowserDriver\DriverException;
use BrowserDriver\Installer;

beforeEach(function () {
    $this->cache = sys_get_temp_dir().'/browser-driver-test-'.uniqid();

    $_ENV['BROWSER_DRIVER_CACHE'] = $this->cache;
    $_ENV['BROWSER_DRIVER_DOWNLOAD_URL'] = fixtureUrl('releases');
});

afterEach(function () {
    unset($_ENV['BROWSER_DRIVER_CACHE'], $_ENV['BROWSER_DRIVER_DOWNLOAD_URL']);

    if (is_dir($this->cache)) {
        array_map(unlink(...), glob($this->cache.'/*/*'));
        array_map(rmdir(...), glob($this->cache.'/*'));
        rmdir($this->cache);
    }
});

it('downloads the release binary for this platform', function () {
    $path = Installer::install('v1.2.3');

    expect($path)->toBe($this->cache.'/v1.2.3/driverd-'.Installer::platform().(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''))
        ->and(file_get_contents($path))->toBe('driverd v1.2.3')
        ->and(PHP_OS_FAMILY === 'Windows' || is_executable($path))->toBeTrue();
});

it('downloads each version once', function () {
    $path = Installer::install('v1.2.3');
    file_put_contents($path, 'cached');

    expect(file_get_contents(Installer::install('v1.2.3')))->toBe('cached')
        ->and(file_get_contents(Installer::install('v1.2.3', force: true)))->toBe('driverd v1.2.3');
});

it('refuses a binary that does not match its checksum', function () {
    Installer::install('v6.6.6');
})->throws(DriverException::class, 'does not match the release\'s checksum');

it('says what to do when a release cannot be downloaded', function () {
    $_ENV['BROWSER_DRIVER_DOWNLOAD_URL'] = fixtureUrl('missing');

    Installer::install('v1.2.3');
})->throws(DriverException::class, 'set BROWSER_DRIVER_BINARY');

it('prefers the binary it is given', function () {
    expect(Installer::binary(__FILE__))->toBe(__FILE__);

    Installer::binary('/missing/driverd');
})->throws(DriverException::class, 'does not exist');

it('names the platform the way releases do', function () {
    expect(Installer::platform())->toMatch('/^(linux|darwin|windows)-(x64|arm64)$/');
});
