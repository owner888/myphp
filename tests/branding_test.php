<?php

declare(strict_types=1);

namespace MyPHP\Tests;

// Historical upstream names are not part of the current framework identity.
// The original copyright and consolidated attribution must remain intact.
$root = dirname(__DIR__);
$pattern = '/mygo|egoist/i';
foreach ([
    'LICENSE' => 'Copyright (c) 2026 MyGo contributors',
    'README.md' => 'Originally inspired by [mygo](https://github.com/egoist/mygo); see `LICENSE` for copyright attribution.',
] as $file => $attribution) {
    $lines = file("$root/$file", FILE_IGNORE_NEW_LINES);
    same(
        [$attribution],
        array_values(array_filter($lines, static fn(string $line): bool => preg_match($pattern, $line) === 1)),
        "$file only retains the required attribution",
    );
}

if (file_exists("$root/.git")) {
    $command = [
        'git',
        '-C',
        $root,
        'grep',
        '-I',
        '-n',
        '-i',
        '-E',
        'mygo|egoist',
        '--',
        '.',
        ':!LICENSE',
        ':!README.md',
        ':!tests/branding_test.php',
    ];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        check(false, 'Git branding scan could not start');
    } else {
        $matches = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        same(1, $status, 'No legacy brand in tracked source, examples, tests and guides: ' . $matches . $errors);
    }
}

foreach (glob("$root/tests/testdata/shader/*.gz") ?: [] as $file) {
    $contents = gzdecode(file_get_contents($file));
    check(
        is_string($contents) && preg_match($pattern, $contents) === 0,
        basename($file) . ' contains no legacy diagnostics',
    );
}
