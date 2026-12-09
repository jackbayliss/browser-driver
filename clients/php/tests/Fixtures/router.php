<?php

// Serves the fixture pages, plus a few endpoints tests need a server for.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

switch ($path) {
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
}

return false;
