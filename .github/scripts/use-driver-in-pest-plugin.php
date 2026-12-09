<?php

// Points a checkout of pestphp/pest-plugin-browser at the browser driver, so its own browser
// test suite runs on the driver instead of Playwright:
//
//     php .github/scripts/use-driver-in-pest-plugin.php path/to/pest-plugin-browser

$plugin = rtrim($argv[1] ?? '', '/\\') ?: exit("Usage: php use-driver-in-pest-plugin.php <pest-plugin-browser checkout>\n");
$client = str_replace('\\', '/', dirname(__DIR__, 2).'/clients/php/src/');
$file = $plugin.'/tests/Pest.php';

$source = file_get_contents($file);

if (str_contains($source, 'BrowserDriver')) {
    exit("{$file} already uses the browser driver.\n");
}

$use = sprintf(
    "(require __DIR__.'/../vendor/autoload.php')->addPsr4(%s, %s);\nBrowserDriver\\Pest\\BrowserDriver::use();",
    var_export('BrowserDriver\\', true),
    var_export($client, true),
);

file_put_contents($file, preg_replace_callback('/declare\(strict_types=1\);\R/', fn (array $match): string => "{$match[0]}\n{$use}\n", $source, 1));

echo "{$file} now runs on the browser driver.\n";
