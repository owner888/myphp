<?php

declare(strict_types=1);

namespace MyPHP\Tests;

// Example app code stays PHP; framework launchers and ignored build output are not examples.
$violations = [];
foreach (glob(__DIR__ . '/../examples/*', GLOB_ONLYDIR) as $project) {
    $config = is_file("$project/myphp.json") ? json_decode(file_get_contents("$project/myphp.json"), true) : [];
    $excluded = $config['exclude'] ?? [];
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($project, \FilesystemIterator::SKIP_DOTS),
        static fn(\SplFileInfo $f): bool => (
            !$f->isDir()
            || !str_starts_with($f->getFilename(), '.')
            && !in_array($f->getFilename(), ['vendor', 'dist', 'out', 'build'], true)
        ),
    ));
    foreach ($files as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($project) + 1));
        $path = basename($project) . '/' . $relative;
        if ($file->getExtension() === 'swift' && !in_array($relative, $excluded, true)) {
            $violations[] = $path;
        }
        if (
            in_array($file->getExtension(), ['php', 'json'], true)
            && preg_match('~\bswiftc\b|/usr/bin/swift\b|\bxcrun\s+swift\b~i', file_get_contents($file->getPathname()))
                === 1
        ) {
            $violations[] = $path;
        }
    }
}
same([], $violations, 'no example compiles Swift or bundles a Swift source');
