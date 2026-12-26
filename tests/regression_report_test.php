<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\ImageIO;

require_once __DIR__ . '/RegressionReport.php';

(static function (): void {
    $tree = [
        'environment' => ['backend' => 'macOS-Metal', 'theme' => 'dark', 'scale' => 2, 'fonts' => ['system'], 'os' => '1', 'smoothing' => true],
        'focus' => '2',
        'nodes' => [
            ['id' => '1', 'key' => 'toolbar', 'role' => 'group', 'bounds' => ['x' => 10]],
            ['id' => '2', 'parent' => '1', 'role' => 'button', 'label' => 'Italic', 'bounds' => ['x' => 40], 'actions' => ['press', 'focus']],
        ],
    ];
    $next = $tree;
    $next['nodes'][0]['id'] = $next['nodes'][1]['parent'] = '22';
    $next['nodes'][1]['id'] = $next['focus'] = '33';
    $next['nodes'][1]['actions'] = ['focus', 'press'];
    same([], RegressionReport::trees($tree, $next)['changes'], 'local IDs and action order do not affect the match');
    $next['nodes'][1]['bounds']['x'] += 4;
    $diff = RegressionReport::trees($tree, $next);
    same('label:Italic#1', array_key_first($diff['changes']), 'first affected control in a toolbar');
    same(44, $diff['changes']['label:Italic#1']['bounds'][1]['x'], 'space before the control grew');
    foreach (['backend', 'fonts', 'scale', 'theme', 'os', 'smoothing'] as $field) {
        $foreign = $next;
        $foreign['environment'][$field] = 'different';
        $diff = RegressionReport::trees($tree, $foreign);
        check(!$diff['comparablePixels'] && !$diff['changes'], "$field mismatch disables geometry and pixel comparisons");
    }
    $next['environment'] = [];
    $next['focus'] = '22';
    $next['nodes'][1]['actions'] = ['focus'];
    $next['nodes'][1]['role'] = 'text';
    $diff = RegressionReport::trees($tree, $next);
    same(['role', 'actions', 'focus'], array_keys($diff['changes']['label:Italic#1']), 'semantics still compared across backends');
    same([false, true], $diff['changes']['key:toolbar#1']['focus'], 'focus follows the resolved key');

    $sample = static fn(int $build, int $calls = 1) => [
        'backend' => 'headless-php', 'php' => PHP_VERSION, 'viewport' => [400, 300],
        'frames' => ['color' => [
            'ns' => ['build' => $build, 'layout' => 5, 'runtime' => 2, 'paint' => 3],
            'work' => ['textMeasures' => $calls], 'scrollY' => 0,
        ]],
    ];
    $base = [$sample(90), $sample(95), $sample(100)];
    $noise = RegressionReport::profiles($base, [$sample(98), $sample(101), $sample(107)])['color'];
    same('overlap', $noise['timing'], 'a higher median within observed spread does not signal a slowdown');
    same([100, 110], $noise['base']['rangeNs'], 'report the observed noise interval');
    $slow = RegressionReport::profiles($base, [$sample(200, 3), $sample(210, 3), $sample(205, 3)])['color'];
    same('slower', $slow['timing'], 'a seeded slowdown moves the entire range');
    same(2, $slow['workDelta']['textMeasures'], 'extra text measurements detected');
    $variable = RegressionReport::profiles($base, [$sample(90), $sample(90, 3), $sample(90)])['color'];
    same([], $variable['workDelta'], 'do not report one run as the stable work count');
    $other = $base;
    $other[2]['frames']['color']['scrollY'] = 120;
    try {
        RegressionReport::profiles($base, $other);
        check(false, 'different workloads must not be timed against one another');
    } catch (\RuntimeException $e) {
        check(str_contains($e->getMessage(), 'scroll'), 'incompatible workload reported');
    }

    if (PHP_OS_FAMILY === 'Darwin') {
        $path = tempnam(sys_get_temp_dir(), 'diff');
        try {
            $black = "\0\0\0\xff";
            $a = ImageIO::pngFromBGRA(str_repeat($black, 6), 3, 2);
            $b = ImageIO::pngFromBGRA(str_repeat($black, 4) . "\xff\xff\xff\xff" . $black, 3, 2);
            same(0, RegressionReport::pixels($a, $a, $path)['changed'], 'identical PNG');
            $diff = RegressionReport::pixels($a, $b, $path);
            same(1, $diff['changed'], 'count one pixel, not three changed channels');
            same([1, 1, 1, 1], $diff['bounds'], 'exact changed pixel bounds');
            $mask = ImageIO::pngFromBGRA(str_repeat($black, 4) . "\xff\0\xff\xff" . $black, 3, 2);
            same(0, RegressionReport::pixels($mask, file_get_contents($path), $path)['changed'], 'the artifact marks that pixel magenta');
            $small = ImageIO::pngFromBGRA($black, 1, 1);
            same([[3, 2], [1, 1]], RegressionReport::pixels($a, $small, $path)['sizeChanged'], 'never resize away a regression');
        } finally {
            unlink($path);
        }
    }
})();
