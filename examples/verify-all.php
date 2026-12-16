<?php

/**
 * Runs the verify.php script of every example.
 *
 * Each script uses FakeHttpClient, so no API key is needed. Exits with 1 when
 * any script fails, so it can run in CI.
 *
 * Usage:
 *   composer verify-examples
 *   php examples/verify-all.php
 */
$scripts = glob(__DIR__.'/*/verify.php');
sort($scripts);
$failed = [];

foreach ($scripts as $script) {
    $name = basename(dirname($script));
    $output = [];
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1', $output, $code);

    if ($code === 0) {
        echo "\033[32m✅ {$name}\033[0m\n";
    } else {
        $failed[] = $name;
        echo "\033[31m❌ {$name} (exit {$code})\033[0m\n";

        foreach ($output as $line) {
            if (str_contains($line, '❌')) {
                echo "     {$line}\n";
            }
        }
    }
}

echo "\n".(count($scripts) - count($failed))." of ".count($scripts)." examples passed.\n";

exit(count($failed) === 0 ? 0 : 1);
