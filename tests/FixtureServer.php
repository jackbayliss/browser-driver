<?php

namespace Tests;

use RuntimeException;

/**
 * Serves tests/Fixtures with PHP's built-in server, on two ports so tests have two origins.
 * Started on first use and stopped when the run ends.
 */
final class FixtureServer
{
    /**
     * The running servers, by whether they're the cross-origin one: their process and port.
     *
     * @var array<int, array{process: resource, port: int}>
     */
    private static array $servers = [];

    public static function url(string $path, bool $crossOrigin = false): string
    {
        $port = (self::$servers[(int) $crossOrigin] ??= self::start())['port'];

        return 'http://127.0.0.1:'.$port.'/'.ltrim($path, '/');
    }

    /**
     * Started on a free port, and again on another if something else takes the port first. The
     * port is free when it's picked, but only until php -S binds it, which on Windows is long
     * enough for the system to hand it out again.
     *
     * @return array{process: resource, port: int}
     */
    private static function start(): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($server = self::startOn(self::freePort())) {
                return $server;
            }
        }

        throw new RuntimeException("The fixture server didn't start.");
    }

    /**
     * @return array{process: resource, port: int}|null
     */
    private static function startOn(int $port): ?array
    {
        $fixtures = __DIR__.DIRECTORY_SEPARATOR.'Fixtures';

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $fixtures, $fixtures.DIRECTORY_SEPARATOR.'router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', self::nullDevice(), 'w'], 2 => ['file', self::nullDevice(), 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the fixture server.');
        }

        // Anything listening on the port would accept a connection, so it's only ours once it answers as the router does.
        $ready = stream_context_create(['http' => ['timeout' => 0.5]]);

        set_error_handler(static fn (): bool => true);

        try {
            for ($attempt = 0; $attempt < 100 && proc_get_status($process)['running']; $attempt++) {
                if (file_get_contents('http://127.0.0.1:'.$port.'/ready', context: $ready) === 'fixtures') {
                    register_shutdown_function(static fn () => proc_terminate($process));

                    return ['process' => $process, 'port' => $port];
                }

                usleep(20_000);
            }
        } finally {
            restore_error_handler();
        }

        proc_terminate($process);

        return null;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private static function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
}
