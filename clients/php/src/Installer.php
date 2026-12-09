<?php

namespace BrowserDriver;

/**
 * Finds the driverd binary, downloading the one built for this package's release the first time
 * it's needed. Downloads are checked against the release's checksums and kept in a cache shared
 * by every project on the machine, so each version is fetched once.
 */
class Installer
{
    /**
     * The package's name on Packagist, and its repository on GitHub.
     */
    public const PACKAGE = 'jackbayliss/browser-driver';

    /**
     * The driverd binary to run: the one given, a local build of this checkout, or the release
     * binary for this version, downloaded if it isn't cached yet.
     */
    public static function binary(?string $binary = null): string
    {
        if ($binary !== null) {
            return is_file($binary) ? $binary : throw new DriverException("The driverd binary [{$binary}] does not exist.");
        }

        $local = dirname(__DIR__, 3).'/target/release/'.static::executable('driverd');

        if (is_file($local)) {
            return $local;
        }

        return static::install();
    }

    /**
     * Download the release binary for this version, unless it's already cached, and return its path.
     */
    public static function install(?string $version = null, bool $force = false): string
    {
        $version ??= 'v'.Driver::VERSION;

        $file = static::executable('driverd-'.static::platform());
        $path = static::cacheDirectory().'/'.$version.'/'.$file;

        if (is_file($path) && ! $force) {
            return $path;
        }

        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true) || is_dir(dirname($path));

        // Parallel test workers can all get here at once: one downloads, the rest wait for it.
        $lock = fopen($path.'.lock', 'c');
        flock($lock, LOCK_EX);

        try {
            if (is_file($path) && ! $force) {
                return $path;
            }

            $url = static::downloadUrl().'/'.$version;
            $binary = static::download("{$url}/{$file}");

            static::verify($file, $binary, static::download("{$url}/checksums.txt"));

            $temporary = $path.'.'.getmypid().'.tmp';
            file_put_contents($temporary, $binary);
            chmod($temporary, 0755);
            rename($temporary, $path);

            return $path;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The platform name release binaries are built for: linux-x64, darwin-arm64, windows-x64...
     */
    public static function platform(): string
    {
        $os = match (PHP_OS_FAMILY) {
            'Linux' => 'linux',
            'Darwin' => 'darwin',
            'Windows' => 'windows',
            default => throw new DriverException('There is no driverd release for '.PHP_OS_FAMILY.'. Build one with `cargo build --release`, and set BROWSER_DRIVER_BINARY to it.'),
        };

        $arch = match (strtolower(php_uname('m'))) {
            'x86_64', 'amd64' => 'x64',
            'aarch64', 'arm64' => 'arm64',
            default => throw new DriverException('There is no driverd release for '.php_uname('m').' processors. Build one with `cargo build --release`, and set BROWSER_DRIVER_BINARY to it.'),
        };

        return "{$os}-{$arch}";
    }

    /**
     * Where downloaded binaries are kept: BROWSER_DRIVER_CACHE, or the user's cache directory.
     */
    public static function cacheDirectory(): string
    {
        if ($directory = static::env('BROWSER_DRIVER_CACHE')) {
            return rtrim($directory, '/\\');
        }

        $base = match (PHP_OS_FAMILY) {
            'Windows' => static::env('LOCALAPPDATA'),
            'Darwin' => static::env('HOME').'/Library/Caches',
            default => static::env('XDG_CACHE_HOME') ?? static::env('HOME').'/.cache',
        };

        return ($base ?? sys_get_temp_dir()).'/browser-driver';
    }

    /**
     * Where releases are downloaded from: BROWSER_DRIVER_DOWNLOAD_URL, for a mirror, or GitHub.
     */
    protected static function downloadUrl(): string
    {
        return rtrim(static::env('BROWSER_DRIVER_DOWNLOAD_URL') ?? 'https://github.com/'.static::PACKAGE.'/releases/download', '/');
    }

    protected static function download(string $url): string
    {
        $context = stream_context_create(['http' => [
            'follow_location' => true,
            'timeout' => 60,
            'user_agent' => static::PACKAGE,
        ]]);

        $error = 'unknown error';
        set_error_handler(function (int $level, string $message) use (&$error) {
            $error = preg_replace('/^file_get_contents\(.*?\): /', '', $message);

            return true;
        });

        try {
            $contents = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }

        return $contents !== false ? $contents : throw new DriverException(
            "Could not download [{$url}]: {$error}. Download it yourself and set BROWSER_DRIVER_BINARY to its path."
        );
    }

    protected static function verify(string $file, string $binary, string $checksums): void
    {
        preg_match('/^([a-f0-9]{64})\s+\*?'.preg_quote($file, '/').'$/m', $checksums, $match);

        if (! isset($match[1]) || ! hash_equals($match[1], hash('sha256', $binary))) {
            throw new DriverException("The downloaded [{$file}] does not match the release's checksum.");
        }
    }

    protected static function executable(string $name): string
    {
        return $name.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    }

    protected static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
