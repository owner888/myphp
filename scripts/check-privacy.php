<?php

declare(strict_types=1);

// Run after staging and before committing. Read the index, not a possibly
// different working tree. Report only paths and categories, never matches.
use MyPHP\Logger;
use MyPHP\Native\Build\Cmd;

require_once __DIR__ . '/../src/autoload.php';
Logger::console(true);

$root = dirname(__DIR__);
if (!file_exists("$root/.git")) {
    throw new RuntimeException('Run the privacy check in a MyPHP Git checkout');
}
$index = Cmd::run(['git', 'ls-files', '--stage', '-z'], $root);
$git = proc_open(['git', 'cat-file', '--batch'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, $root);
if (!is_resource($git)) {
    throw new RuntimeException('Cannot read staged objects');
}

$patterns = [
    'private key' => '~-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----~',
    'access token' => '~\b(?:gh[pousr]_[a-zA-Z0-9]{36,}|github_pat_[\w]{60,}|AKIA(?!IOSFODNN7EXAMPLE)[A-Z0-9]{16}|sk-[\w-]{32,})\b~',
    'personal home path' => '~(?<![\w.])(?:/(?:Users|home)/|[a-z]:[\\\\/]+Users[\\\\/]+)(?!(?:ada|me|someone)[\\\\/])[\w.-]+[\\\\/]~i',
    'private address' => '~(?<![\d.])(?:10\.\d{1,3}|172\.(?:1[6-9]|2\d|3[01])|192\.168)\.\d{1,3}\.\d{1,3}(?![\d.])~',
];
$failed = false;
foreach (explode("\0", rtrim($index, "\0")) as $entry) {
    [$meta, $path] = explode("\t", $entry, 2);
    [$mode, $oid, $stage] = explode(' ', $meta);
    if ($stage !== '0') {
        throw new RuntimeException('Resolve merge conflicts before checking the index');
    }
    if ($mode === '160000') {
        continue; // submodule
    }
    fwrite($pipes[0], "$oid\n");
    if (!preg_match('/^\w+ blob (\d+)$/', (string) fgets($pipes[1]), $match)) {
        throw new RuntimeException('Cannot read staged blob');
    }
    $size = (int) $match[1];
    $bytes = stream_get_contents($pipes[1], $size + 1); // includes batch protocol newline
    if (strlen($bytes) !== $size + 1) {
        throw new RuntimeException('Incomplete staged blob');
    }
    if (
        preg_match('~^(?:\.env(?:\..+)?|auth\.json|id_(?:rsa|dsa|ecdsa|ed25519)|.+\.(?:key|p8|p12|pfx|jks|keystore|mobileprovision))$~i', basename($path))
        && basename($path) !== '.env.example'
        && $path !== 'tests/testdata/hls/aes.key'
    ) {
        $failed = true;
        Logger::error("Sensitive filename: $path", 'privacy');
    }
    // These three test fixtures intentionally exercise LAN origins and cookie domains.
    if (in_array($path, ['tests/content_rule_list_test.php', 'tests/cookies_test.php', 'tests/protocol_test.php'], true)) {
        $bytes = preg_replace('~\b192\.168\.(?:0\.1|1\.[23])\b~', '', $bytes);
    }
    foreach ($patterns as $name => $pattern) {
        if (preg_match($pattern, $bytes) !== 0) {
            $failed = true;
            Logger::error("Possible $name: $path", 'privacy');
        }
    }
}
fclose($pipes[0]);
fclose($pipes[1]);
exit(proc_close($git) === 0 && !$failed ? 0 : 1);
