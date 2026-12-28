<?php

// Standalone loopback workload for `myphp profile --http`. No external service or application credentials.
declare(strict_types=1);

use MyPHP\{Http, URLError, URLSession};
use function MyPHP\Tests\rangeServer;

define('MYPHP_TEST_SUITE', true);
require __DIR__ . '/Headless.php';

$dir = sys_get_temp_dir() . '/myphp-http-trace-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$payload = str_repeat('fixture-body', 1024);
file_put_contents("$dir/repo.json", $payload);
[$base, $stop] = rangeServer($dir);
try {
    $url = "$base/repo.json?fixture-query";
    $session = new URLSession(['X-Fixture' => 'fixture-header'], 5);
    [$data] = $session->data(from: $url);
    [$path] = $session->download(from: $url);
    try {
        if ($data !== $payload || file_get_contents($path) !== $payload) {
            throw new RuntimeException('Response or file mismatch');
        }
    } finally {
        unlink($path);
    }
    $session->upload(for: $url, from: 'fixture-upload');
    Http::request('HEAD', $url);
    if (Http::get("$base/missing")->status !== 404 || Http::get("$base/repo.json?redirect")->body !== $payload) {
        throw new RuntimeException('Status or redirect mismatch');
    }
    try {
        Http::request('GET', "$base/repo.json?cancel", progress: static fn() => false);
        throw new LogicException('Expected cancellation');
    } catch (URLError $e) {
        if (!$e->isCancelled()) {
            throw $e;
        }
    }
    try {
        Http::request('FIXTURE-METHOD', 'fixture-scheme://invalid');
        throw new LogicException('Expected protocol failure');
    } catch (RuntimeException) {}
    $error = new LogicException('fixture-error');
    try {
        Http::request('GET', "$base/repo.json?callback", onData: static fn() => throw $error);
        throw new LogicException('Expected callback failure');
    } catch (LogicException $e) {
        if ($e !== $error) {
            throw $e;
        }
    }
    // Four pieces paced at 50 ms intervals: a body delay rather than a slow response head.
    if (Http::get("$base/repo.json?rate=" . (5 * strlen($payload)), timeout: 5)->body !== $payload) {
        throw new RuntimeException('Paced body mismatch');
    }
} finally {
    $stop();
    unlink("$dir/repo.json");
    rmdir($dir);
}
