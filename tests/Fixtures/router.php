<?php

// Serves the fixture pages, plus a few endpoints tests need a server for.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// A pretend release host: v1.2.3 has a good binary for every platform, v6.6.6 a tampered one.
if (preg_match('#^/releases/(v[\d.]+)/(.+)$#', $path, $release)) {
    [, $version, $file] = $release;
    $binary = "driverd {$version}";

    if ($file === 'checksums.txt') {
        foreach (['linux-x64', 'linux-arm64', 'darwin-x64', 'darwin-arm64', 'windows-x64.exe'] as $platform) {
            echo hash('sha256', $version === 'v6.6.6' ? 'something else' : $binary)."  driverd-{$platform}\n";
        }
    } else {
        echo $binary;
    }

    return true;
}

switch ($path) {
    case '/ready':
        echo 'fixtures';

        return true;
    case '/set-cookie':
        setcookie('flavour', 'oatmeal', ['path' => '/']);
        echo '<p id="done">Cookie set</p>';

        return true;
    case '/echo':
        header('Content-Type: text/html');
        echo '<pre id="method">'.htmlspecialchars($_SERVER['REQUEST_METHOD']).'</pre>';
        echo '<pre id="body">'.htmlspecialchars(json_encode($_POST + $_FILES)).'</pre>';

        return true;
    case '/slow':
        usleep((int) ($_GET['ms'] ?? 300) * 1000);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);

        return true;
    case '/slow-page':
        echo '<h1 id="heading">Worth the wait</h1><img src="/slow?ms=1000">';

        return true;
}

return false;
