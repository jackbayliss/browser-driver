<?php

use BrowserDriver\Driver;

it('is the same version as the daemon', function () {
    preg_match('/^\[workspace\.package\]\R+version = "(.+)"/m', file_get_contents(__DIR__.'/../../../../Cargo.toml'), $cargo);

    expect(Driver::VERSION)->toBe($cargo[1]);
});

it('runs a daemon of its own version', function () {
    $binary = BrowserDriver\Installer::binary($_ENV['BROWSER_DRIVER_BINARY'] ?? getenv('BROWSER_DRIVER_BINARY') ?: null);

    expect(trim(shell_exec(escapeshellarg($binary).' --version')))->toBe('driverd '.Driver::VERSION);
});
