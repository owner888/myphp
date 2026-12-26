<?php

// Copies the pure-PHP network stack MyPHP carries in src/Net from the pig checkout it is developed in
// (github.com/owner888/pig: packages/async, the event loop over stream_select and fibers, and packages/ai/src/Http,
// HTTP/1.1 and HTTP/2 over it), its namespaces made MyPHP's; and updates the standalone Composer packages
// owner888/php-async (runtime) and owner888/php-http (HTTP protocols) when their checkouts are present.
//
//   php scripts/sync-net.php            # copy from $PIG_HOME, else ../pig; update sibling packages if present
//   PHP_ASYNC_HOME / PHP_HTTP_HOME     # override the optional sibling checkout locations
//   php scripts/sync-net.php --check    # say what differs, and exit 1 when something does (tests/net_sync_test.php)
//
// The copy is committed: MyPHP is installed as a checkout, which carries what it runs. It is never edited here; a
// change is made in pig, where its tests are, and copied again.
declare(strict_types=1);

const ROOT = __DIR__ . '/..';

/** pig's directory => [the directory under src/Net, the namespace there, pig's namespace, the files left out]. */
const PACKAGES = [
    'packages/async/src' => ['Async', 'MyPHP\\Net\\Async', 'Pig\\Async', []],
    // The parser of server-sent events needs pig's JSON, and nothing here reads them yet; the retries are pig's providers'.
    'packages/ai/src/Http' => [
        'Http',
        'MyPHP\\Net\\Http',
        'Pig\\Ai\\Http',
        ['SseParser.php', 'SseEvent.php', 'Retrying.php'],
    ],
];

/** What src/Net holds, as pig has it now: path under src/Net => contents. @return array<string, string> */
function wanted(string $pig, string $asyncNs = 'MyPHP\\Net\\Async', string $httpNs = 'MyPHP\\Net\\Http'): array
{
    $out = [];
    $map = ['Pig\\Async' => $asyncNs, 'Pig\\Ai\\Http' => $httpNs];
    foreach (PACKAGES as $from => [$to, , , $skip]) {
        $dir = "$pig/$from";
        is_dir($dir) || throw new RuntimeException("$dir does not exist: set PIG_HOME to a pig checkout");
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $f) {
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if ($f->getExtension() !== 'php' || in_array($rel, $skip, true)) {
                continue;
            }
            $text = (string) file_get_contents($f->getPathname());
            foreach ($map as $theirs => $ours) {
                $text = str_replace($theirs, $ours, $text);
            }
            $out["$to/$rel"] = $text;
        }
    }
    ksort($out);
    return $out;
}

/** What $dir holds under Async/ and Http/. @return array<string, string> */
function have(string $dir = ROOT . '/src/Net'): array
{
    $out = [];
    foreach (PACKAGES as [$to]) {
        if (!is_dir("$dir/$to")) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("$dir/$to", FilesystemIterator::SKIP_DOTS),
        ) as $f) {
            $out[substr($f->getPathname(), strlen($dir) + 1)] = (string) file_get_contents($f->getPathname());
        }
    }
    ksort($out);
    return $out;
}

$pig = getenv('PIG_HOME') ?: ROOT . '/../pig';
$wanted = wanted($pig);
// MyPHP apps often wait a screenful of reading between requests. Set the bundled
// pool's fallback at import time, never in pig or the standalone HTTP package.
// A server's Keep-Alive hint still takes precedence in HttpClient.
$wanted['Http/Http1Pool.php'] = str_replace(
    'public const float DEFAULT_IDLE = 4.0;',
    'public const float DEFAULT_IDLE = 90.0;',
    $wanted['Http/Http1Pool.php'],
    $changed,
);
if ($changed !== 1) {
    throw new RuntimeException('Review the MyPHP HTTP/1.1 idle policy: the source pool default changed');
}
$wanted['Http/Http1Pool.php'] = str_replace(
    ["undici's four seconds", "undici's `keepAliveTimeout`"],
    ["MyPHP's 90 seconds", 'MyPHP keep-alive timeout'],
    $wanted['Http/Http1Pool.php'],
);
$wanted['Http/HttpClient.php'] = str_replace('`Http1Pool` (a few seconds, or', '`Http1Pool` (90 seconds, or', $wanted['Http/HttpClient.php']);
$have = have();
$differ = array_merge(
    array_map(fn(string $p) => "missing: $p", array_keys(array_diff_key($wanted, $have))),
    array_map(fn(string $p) => "not pig's: $p", array_keys(array_diff_key($have, $wanted))),
    array_map(
        fn(string $p) => "differs: $p",
        array_keys(array_filter(
            $wanted,
            fn(string $text, string $p) => isset($have[$p]) && $have[$p] !== $text,
            ARRAY_FILTER_USE_BOTH,
        )),
    ),
);
$libWanted = wanted($pig, 'Owner888\\Async', 'Owner888\\Http');
$standalone = [];
foreach ([
    'Async/' => [getenv('PHP_ASYNC_HOME') ?: ROOT . '/../php-async', 'src/', 'php-async'],
    'Http/' => [getenv('PHP_HTTP_HOME') ?: ROOT . '/../php-http', 'src/Http/', 'php-http'],
] as $prefix => [$root, $directory, $name]) {
    if (!is_dir("$root/src")) {
        continue;
    }
    foreach ($libWanted as $relative => $text) {
        if (!str_starts_with($relative, $prefix)) {
            continue;
        }
        $destination = $directory . substr($relative, strlen($prefix));
        $path = "$root/$destination";
        $standalone[$path] = $text;
        if (!is_file($path) || file_get_contents($path) !== $text) {
            $differ[] = "differs: $name/$destination";
        }
    }
}
if (in_array('--check', $argv, true)) {
    echo
        $differ === []
            ? 'src/Net and available standalone packages match pig, ' . count($wanted) . " source files\n"
            : implode("\n", $differ) . "\n";
    exit($differ === [] ? 0 : 1);
}
foreach (array_keys(array_diff_key($have, $wanted)) as $p) {
    unlink(ROOT . "/src/Net/$p");
}
foreach ($wanted as $p => $text) {
    $path = ROOT . "/src/Net/$p";
    is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
    file_put_contents($path, $text);
}
echo 'copied ' . count($wanted) . ' files to src/Net, ' . count($differ) . " changed\n";

foreach ($standalone as $path => $text) {
    is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
    if (!is_file($path) || file_get_contents($path) !== $text) {
        file_put_contents($path, $text);
    }
}
if ($standalone !== []) {
    echo 'synced ' . count($standalone) . " files to the available standalone packages\n";
}
