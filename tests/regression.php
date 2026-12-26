<?php

// php tests/regression.php run HEAD NEW_DIR [pairs] | compare CAPTURE_A CAPTURE_B NEW_DIR
declare(strict_types=1);

namespace MyPHP\Tests;

use RuntimeException;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/RegressionReport.php';

function command(array $args, string $root): string
{
    $child = proc_open($args, [1 => ['pipe', 'w']], $pipes, $root);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($child) !== 0) {
        throw new RuntimeException('Failed: ' . implode(' ', $args) . "\n" . $out);
    }
    return $out;
}

function directory(string $path): string
{
    if (file_exists($path) || !mkdir($path, 0700)) {
        throw new RuntimeException("Expected a new directory: $path");
    }
    return realpath($path);
}

/** Identify uncommitted inputs without exposing local file names or archiving unrelated work. */
function fingerprint(string $root): string
{
    $paths = command(['git', 'ls-files', '-co', '--exclude-standard', '-z', '--', 'src', 'examples/widgets', 'examples/logview',
        'tests/Replay.php', 'tests/Headless.php', 'tests/bench.php', 'tests/replay-macos.php'], $root);
    $files = explode("\0", rtrim($paths, "\0"));
    sort($files, SORT_STRING);
    $hash = hash_init('sha256');
    foreach ($files as $path) {
        if (is_file("$root/$path")) {
            hash_update($hash, "$path\0" . hash_file('sha256', "$root/$path"));
        }
    }
    return hash_final($hash);
}

/** Use the same current test drivers with both engines. Only run revisions you trust. */
function extractBase(string $root, string $sha, string $tmp): void
{
    command(['git', 'archive', '--format=tar', "--output=$tmp/base.tar", $sha, 'src', 'examples/widgets', 'examples/logview'], $root);
    command(['tar', '-xf', 'base.tar'], $tmp);
    directory("$tmp/tests");
    foreach (['Replay.php', 'Headless.php', 'bench.php', 'replay-macos.php'] as $file) {
        if (!copy(__DIR__ . "/$file", "$tmp/tests/$file")) {
            throw new RuntimeException("Missing driver $file");
        }
    }
}

function visuals(string $base, string $candidate, string $out): array
{
    $report = ['firstChange' => null, 'checkpoints' => []];
    foreach (['light', 'dark'] as $theme) {
        foreach (['widgets' => ['open', 'focus', 'toggle'], 'logview' => ['open', 'append']] as $example => $steps) {
            foreach ($steps as $step) {
                $key = "$theme-$example-$step";
                $a = RegressionReport::read("$base/$key.json");
                $b = RegressionReport::read("$candidate/$key.json");
                $result = RegressionReport::trees($a, $b);
                $result['pixels'] = $result['comparablePixels'] && PHP_OS_FAMILY === 'Darwin'
                    ? RegressionReport::pixels(file_get_contents("$base/$key.png"), file_get_contents("$candidate/$key.png"), "$out/$key-diff.png")
                    : ['skipped' => 'different or unknown render environment'];
                $report['checkpoints'][$key] = $result;
                if ($result['changes'] || ($result['pixels']['changed'] ?? 0) || isset($result['pixels']['sizeChanged'])) {
                    $report['firstChange'] ??= ['step' => $key, 'key' => array_key_first($result['changes'])];
                }
            }
        }
    }
    return $report;
}

function runPair(string $ref, string $out, int $pairs): array
{
    $root = dirname(__DIR__);
    $revision = static fn(string $rev) => trim(command(['git', 'rev-parse', '--verify', '--end-of-options', "$rev^{commit}"], $root));
    $head = $revision('HEAD');
    $sha = $ref === 'worktree' ? $head : $revision($ref);
    $tmp = directory(sys_get_temp_dir() . '/myphp-regression-' . bin2hex(random_bytes(8)));
    try {
        if ($ref !== 'worktree') {
            extractBase($root, $sha, $tmp);
        }
        $roots = ['base' => $ref === 'worktree' ? $root : $tmp, 'candidate' => $root];
        $php = [PHP_BINARY, '-d', 'ffi.enable=1'];
        $digest = fingerprint($root);
        $meta = [
            'worktreeSha256' => $digest,
            'base' => $ref === 'worktree' ? "$head+worktree" : $sha,
            'candidate' => "$head+worktree", 'pairs' => $pairs,
            'platform' => PHP_OS_FAMILY . ' ' . php_uname('r') . ' ' . php_uname('m'),
            'php' => PHP_VERSION, 'jit' => ini_get('opcache.jit'),
            'replay' => 'php tests/regression.php run ' . ($ref === 'worktree' ? 'worktree' : $sha) . " NEW_DIR $pairs",
            'artifacts' => ['base/', 'candidate/', 'profiles.json', 'report.json'],
        ];
        RegressionReport::write("$out/run.json", $meta);
        foreach ($roots as $side => $cwd) {
            printf("%s: %s\n", $side, $meta[$side]);
            command([...$php, 'tests/replay-macos.php', '--capture', "$out/$side"], $cwd);
        }
        $samples = ['base' => [], 'candidate' => []];
        for ($i = 0; $i < $pairs; $i++) {
            foreach ($i % 2 === 0 ? $roots : array_reverse($roots, true) as $side => $cwd) {
                $json = command([...$php, 'tests/bench.php', '--json'], $cwd);
                $samples[$side][] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        RegressionReport::write("$out/profiles.json", $samples);
        if ($digest !== fingerprint($root)) {
            throw new RuntimeException('Inputs changed during replay; repeat with a stable worktree');
        }
        return $meta + ['profiles' => RegressionReport::profiles($samples['base'], $samples['candidate'])]
            + visuals("$out/base", "$out/candidate", $out);
    } finally {
        $files = new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($tmp);
    }
}

try {
    if (($argv[1] ?? '') === 'run' && ($argc === 4 || $argc === 5)) {
        $pairs = filter_var($argv[4] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 3]]);
        if ($pairs === false || PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('Native replay requires macOS and at least three pairs');
        }
        $out = directory($argv[3]);
        $report = runPair($argv[2], $out, $pairs);
    } elseif (($argv[1] ?? '') === 'compare' && $argc === 5) {
        $out = directory($argv[4]);
        $report = visuals($argv[2], $argv[3], $out);
    } else {
        throw new RuntimeException('Usage: php tests/regression.php run REV|worktree NEW_DIR [pairs] | compare BASE_DIR CANDIDATE_DIR NEW_DIR');
    }
    RegressionReport::write("$out/report.json", $report);
    foreach ($report['profiles'] ?? [] as $step => $row) {
        printf("%-8s %7.3f → %7.3f ms  %s\n", $step, $row['base']['medianNs'] / 1e6, $row['candidate']['medianNs'] / 1e6, $row['timing']);
    }
    $skipped = count(array_filter($report['checkpoints'], static fn($c) => isset($c['pixels']['skipped'])));
    printf("%d checkpoints, %d pixel comparisons skipped. %s/report.json\n", count($report['checkpoints']), $skipped, $out);
    if ($report['firstChange'] !== null) {
        printf("First change: %s (%s)\n", $report['firstChange']['step'], $report['firstChange']['key'] ?? 'pixels only');
        exit(1);
    }
} catch (\Throwable $e) {
    \MyPHP\Logger::error($e->getMessage(), 'regression');
    exit(2);
}
