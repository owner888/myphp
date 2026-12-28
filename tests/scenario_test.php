<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, Scenario};
use MyPHP\UI\FrameTrace;

(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-scenario-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $file = "$dir/input.json";
    $expect = ['expect' => ['key' => 'private', 'checked' => true, 'focused' => true], 'capture' => true];
    $press = ['press' => ['role' => 'button', 'label' => 'private']];
    $wheel = ['scroll' => ['x' => 50, 'y' => 20, 'dy' => -50]];
    $plan = ['v' => 1, 'budgetMs' => 10, 'steps' => [['repeat' => 2, 'steps' => [$wheel, $press, $expect]]]];
    $create = static function (array $input, string $name = 'invalid', ?string $base = null) use ($file, $dir): Scenario {
        file_put_contents($file, json_encode($input));
        return new Scenario($file, "$dir/$name", $base === null ? null : "$dir/$base", false, false);
    };
    $reject = static function (array $input, ?string $base = null) use ($create, $dir): void {
        try {
            $create($input, 'invalid', $base);
            check(false, 'invalid scenario or mismatched baseline accepted');
        } catch (\RuntimeException $e) {
            check(!is_dir("$dir/invalid") && !str_contains($e->getMessage(), 'private'), 'refused before launch without data');
        }
    };
    try {
        foreach ([
            [], [$press], [['eval' => 'private'], $expect], [['expect' => ['label' => 'private']]],
            [['expect' => ['key' => 1], 'capture' => '../private']], [['repeat' => 21, 'steps' => [$expect]]],
            [['repeat' => 2, 'steps' => $plan['steps']]], [['repeat' => 20, 'steps' => [$expect, $expect]]],
            [['repeat' => 20, 'steps' => array_fill(0, 11, $press)], $expect],
            [['scroll' => ['x' => 1, 'y' => 2, 'dy' => 0]], $expect], [['press' => ['key' => 1, 'script' => 'private']], $expect],
            [['expect' => ['key' => 1, 'disabled' => 'false']]], [['press' => ['key' => 1], 'capture' => true], $expect],
        ] as $bad) {
            $reject(['v' => 1, 'steps' => $bad]);
        }
        $reject(['v' => 2] + $plan);
        $reject(['timeoutMs' => -1] + $plan);
        $reject(['budgetMs' => 0] + $plan);
        $reject(['command' => 'private'] + $plan);
        $cli = [PHP_BINARY, 'bin/myphp', 'replay', '--out', "$dir/unused", $file];
        [$status, $output] = Cmd::output($cli, dirname(__DIR__));
        same(1, $status, 'bad plan rejected by CLI');
        check(!str_contains($output, 'private') && !file_exists("$dir/unused"), 'no implicit output or app launch');

        $id = '0123456789abcdef';
        $event = static fn(array $e) => FrameTrace::PREFIX . json_encode(['v' => 1, 'session' => $id] + $e) . "\n";
        $row = ['seq' => 1, 'window' => 7, 'frame' => 1, 'quads' => 1, 'submitNs' => null, 'startNs' => 1, 'drawNs' => 5,
            'buildNs' => 2, 'layoutNs' => 1, 'paintNs' => 1, 'otherNs' => 1, 'passes' => 1, 'textLayouts' => 0, 'gcRuns' => 0];
        $log = "$dir/log";
        file_put_contents($log, "private\n" . $event($row) . $event(['end' => 1, 'limit' => FrameTrace::LIMIT]));
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $node = ['key' => 'private', 'role' => 'button', 'label' => 'private', 'id' => '123', 'actions' => ['press'], 'states' => ['checked']];
        $window = ['kind' => 'content', 'id' => 7];
        $actions = $events = [];
        $mode = '';
        $trees = 0;
        $call = static function (string $method, array $p) use ($id, $node, &$mode, &$actions, &$events, &$trees, $png): array {
            switch ($method) {
                case 'frameTrace':
                    return ['session' => $id, 'seq' => $mode === 'limit' ? FrameTrace::LIMIT : 1,
                        'limit' => FrameTrace::LIMIT, 'closed' => $p['finish']];
                case 'idle':
                    return $mode === 'timeout' ? ['error' => 'timeout'] : [];
                case 'capture':
                    return ['width' => 1, 'height' => 1, 'png' => $mode === 'badPng' ? '!' : $png];
                case 'tree':
                    $trees++;
                    $nodes = match ($mode) {
                        'ambiguous' => [$node, $node],
                        'disabled' => [['states' => ['disabled']] + $node],
                        'unstable' => $trees === 3 ? [] : [$node],
                        default => [$node],
                    };
                    return ['nodes' => $nodes, 'focus' => '123'];
                case 'input':
                    $events[] = $p['events'][0];
                    return [];
                case 'act':
                    $actions[] = $p;
                    return [];
                default:
                    throw new \LogicException('unexpected method');
            }
        };
        $run = static function (Scenario $scenario) use ($call, $window, $log): array {
            try {
                $scenario->run($window, $call, microtime(true) + 2);
                $scenario->profile($log);
                $scenario->finish();
            } catch (\RuntimeException) {
                $scenario->failed();
            }
            return $scenario->report();
        };
        $s = $create($plan, 'base');
        same('', $s->environment($dir)['MYPHP_FRAME_VIEWS'], 'no inherited source attribution');
        $report = $run($s);
        check($report['complete'] && count($report['steps']) === 6 && $report['captures'] === 2, 'expanded steps');
        same(2, count($actions), 'two presses');
        same(['window' => 7, 'id' => '123', 'action' => 'press'], $actions[0], 'one pinned native window');
        same([-50, true], [$events[0]['dy'], $events[0]['precise']], 'wheel units are points');
        same(10000000, json_decode(file_get_contents("$dir/base/profile.json"), true)['budgetNs'], 'profile has explicit budget');
        check(!str_contains(file_get_contents("$dir/base/report.json"), 'private'), 'no UI text or app logs');
        $repeat = $run($create($plan, 'again', 'base'));
        check($repeat['complete'] && $repeat['steps'][2]['matchesBaseline'], 'same capture and comparable profiles');
        same(true, json_decode(file_get_contents("$dir/again/comparison.json"), true)['complete'], 'M7 report');
        $reject(['budgetMs' => 11] + $plan, 'base');
        foreach (['limit' => 'frameLimitReached', 'ambiguous' => 'ambiguousTarget', 'disabled' => 'notPressable',
            'timeout' => 'stepTimeout', 'unstable' => 'unstableCapture', 'badPng' => 'invalidCapture'] as $mode => $reason) {
            $trees = 0;
            $failed = $run($create($plan, $mode));
            check(!$failed['complete'] && $failed['failure']['reason'] === $reason, $reason);
        }
        $mode = '';
        file_put_contents($log, $event($row));
        same('incompleteProfile', $run($create($plan, 'partial'))['failure']['reason'], 'missing trace footer');
        file_put_contents("$dir/base/step-003.png", 'modified');
        $reject($plan, 'base');
    } finally {
        foreach (glob("$dir/*") as $path) {
            if (is_dir($path)) {
                foreach (glob("$path/*") as $child) {
                    unlink($child);
                }
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
})();
