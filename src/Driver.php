<?php

namespace BrowserDriver;

class Driver
{
    /**
     * The shared driver for this process.
     */
    protected static ?Driver $instance = null;

    /**
     * The daemon process and its stdin, which keeps it alive: when it closes, the daemon exits.
     *
     * @var resource|null
     */
    protected $process = null;

    /**
     * @var resource|null
     */
    protected $stdin = null;

    /**
     * The connection to the daemon.
     *
     * @var resource|null
     */
    protected $socket = null;

    /**
     * The connection to the daemon when it's async (amphp), and a reader over it for whole lines.
     */
    protected ?\Amp\Socket\Socket $connection = null;

    protected ?\Amp\ByteStream\BufferedReader $reader = null;

    /**
     * The driver's version. The daemon must be the same one, and releases are tagged with it.
     */
    public const VERSION = '0.3.1';

    /**
     * The id of the last request sent.
     */
    protected int $lastId = 0;

    /**
     * What each page has sent through its report binding, not yet collected, by page id.
     *
     * @var array<string, list<string>>
     */
    protected array $reports = [];

    /**
     * Start the daemon and connect to it.
     *
     * Options: binary, url, headed, pool, animationSpeed, window, chrome, async. Each falls back to its
     * BROWSER_DRIVER_* environment variable. With async, the connection runs on amphp's event loop,
     * so an HTTP server in the same process keeps serving the browser while a command is waiting.
     */
    public function __construct(array $options = [])
    {
        $this->start($options + $this->optionsFromEnvironment());
    }

    /**
     * Get the shared driver, starting it on first use.
     */
    public static function instance(array $options = []): static
    {
        return static::$instance ??= new static($options);
    }

    /**
     * Open a new page: its own isolated context, usually handed over from the pool instantly.
     */
    public function newPage(int $timeout = 5000): Page
    {
        return new Page($this, $this->send('newPage', ['timeout' => $timeout]), $timeout);
    }

    /**
     * Send a command to the daemon and return its value.
     *
     * @throws \BrowserDriver\DriverException
     */
    public function send(string $command, array $payload = []): mixed
    {
        $request = json_encode(
            ['id' => ++$this->lastId, 'cmd' => $command] + $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        $line = $this->connection ? $this->exchangeAsync($request) : $this->exchange($request);

        $response = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        if (isset($response['reports'], $payload['page'])) {
            $this->reports[$payload['page']] = [...$this->reports[$payload['page']] ?? [], ...$response['reports']];
        }

        if (! $response['ok']) {
            throw new DriverException($response['error']);
        }

        return $response['value'];
    }

    /**
     * Take what the page has sent through __driverReport() so far, oldest first.
     *
     * @return list<string>
     */
    public function takeReports(string $page): array
    {
        $reports = $this->reports[$page] ?? [];

        unset($this->reports[$page]);

        return $reports;
    }

    /**
     * Send a request line and read the reply line, blocking.
     */
    protected function exchange(string $request): string
    {
        for ($written = 0; $written < strlen($request); $written += $bytes) {
            if (! $bytes = fwrite($this->socket, substr($request, $written))) {
                throw new DriverException('Lost the connection to the browser driver.');
            }
        }

        if (($line = fgets($this->socket)) === false) {
            throw new DriverException('Lost the connection to the browser driver.');
        }

        return $line;
    }

    /**
     * Send a request line and read the reply line, suspending rather than blocking.
     */
    protected function exchangeAsync(string $request): string
    {
        try {
            $this->connection->write($request);

            return $this->reader->readUntil("\n");
        } catch (\Throwable $exception) {
            throw new DriverException('Lost the connection to the browser driver.', previous: $exception);
        }
    }

    /**
     * Stop the daemon, and Chrome with it.
     */
    public function stop(): void
    {
        $this->connection?->close();
        $this->connection = $this->reader = null;

        if (is_resource($this->socket)) {
            fclose($this->socket);
        }

        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }

        if (is_resource($this->process)) {
            proc_close($this->process);
        }

        $this->socket = $this->stdin = $this->process = null;

        if (static::$instance === $this) {
            static::$instance = null;
        }
    }

    /**
     * Start the daemon and connect to the address it prints.
     */
    protected function start(array $options): void
    {
        $command = [$this->binary($options['binary'] ?? null)];

        if ($options['headed'] ?? false) {
            $command[] = '--headed';
        }

        foreach (['url' => '--url', 'pool' => '--pool', 'animationSpeed' => '--animation-speed', 'window' => '--window', 'chrome' => '--chrome'] as $key => $flag) {
            if (isset($options[$key])) {
                array_push($command, $flag, (string) $options[$key]);
            }
        }

        foreach ($options['chromeArguments'] ?? [] as $argument) {
            array_push($command, '--chrome-arg', $argument);
        }

        $log = sys_get_temp_dir().DIRECTORY_SEPARATOR.'browser-driver.log';
        $logged = is_file($log) ? filesize($log) : 0;

        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes);

        if (! is_resource($this->process)) {
            throw new DriverException('Could not start the browser driver.');
        }

        [$this->stdin, $stdout] = [$pipes[0], $pipes[1]];

        $line = fgets($stdout);

        if (! $line || ! str_starts_with($line, 'listening ')) {
            proc_close($this->process);
            $this->process = null;

            $reason = trim((string) file_get_contents($log, offset: $logged));

            throw new DriverException('The browser driver failed to start'.($reason !== '' ? ": {$reason}" : '').". The full log is in {$log}.");
        }

        [$address, $daemon] = explode(' ', trim(substr($line, strlen('listening '))), 2) + [1 => 'an older driverd'];

        if ($daemon !== 'driverd/'.static::VERSION) {
            $this->stop();

            throw new DriverException(sprintf(
                'The browser driver is %s, but this client needs driverd/%s. Run `vendor/bin/browser-driver install --force`, rebuild with `cargo build --release`, or point BROWSER_DRIVER_BINARY at the matching driverd.',
                $daemon, static::VERSION,
            ));
        }

        register_shutdown_function($this->stop(...));

        if ($options['async'] ?? false) {
            $this->connection = \Amp\Socket\connect("tcp://{$address}", (new \Amp\Socket\ConnectContext)->withTcpNoDelay());
            $this->reader = new \Amp\ByteStream\BufferedReader($this->connection);

            return;
        }

        $this->socket = stream_socket_client(
            "tcp://{$address}", $errorCode, $errorMessage, 5, STREAM_CLIENT_CONNECT,
            stream_context_create(['socket' => ['tcp_nodelay' => true]]),
        ) ?: throw new DriverException("Could not connect to the browser driver at {$address}: {$errorMessage}");

        // Every wait has a limit of its own in the daemon, and PHP gives up after 60 seconds, which
        // a slow page can outlast. A daemon that dies closes the socket, and that's seen at once.
        stream_set_timeout($this->socket, 3600);
    }

    /**
     * Find the daemon binary, downloading it on first use.
     */
    protected function binary(?string $binary): string
    {
        return Installer::binary($binary);
    }

    /**
     * Read options from BROWSER_DRIVER_* environment variables.
     */
    protected function optionsFromEnvironment(): array
    {
        $env = fn (string $name) => ($value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name)) === false || $value === '' ? null : $value;

        return array_filter([
            'binary' => $env('BROWSER_DRIVER_BINARY'),
            'headed' => filter_var($env('BROWSER_DRIVER_HEADED'), FILTER_VALIDATE_BOOL),
            'url' => $env('BROWSER_DRIVER_URL'),
            'pool' => $env('BROWSER_DRIVER_POOL'),
            'animationSpeed' => $env('BROWSER_DRIVER_ANIMATION_SPEED'),
            'window' => $env('BROWSER_DRIVER_WINDOW'),
            'chrome' => $env('BROWSER_DRIVER_CHROME'),
            'chromeArguments' => preg_split('/\s+/', trim((string) $env('BROWSER_DRIVER_CHROME_ARGS')), -1, PREG_SPLIT_NO_EMPTY),
        ], fn ($value) => $value !== null && $value !== false);
    }

    /**
     * Stop the daemon when the driver goes away.
     */
    public function __destruct()
    {
        $this->stop();
    }
}
