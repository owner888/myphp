<?php

// The server of http_bytes_test.php, run by php -S: the files of the folder
// MYPHP_FILES names, as a server of films sends them: a range asked for
// (206, Content-Range), unless ?norange (all of it, 200); ?rate=N sends N
// bytes a second; ?cut=N breaks the connection after N bytes of each
// response; ?fail answers 404; ?need answers 403 to a request without the
// header X-Myphp-Test: yes (a site's that wants yt-dlp's http_headers).
$root = (string) getenv('MYPHP_FILES');
$name = rawurldecode(ltrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
// Only the scoped cookie may reach these test resources, not the redirect destination.
if ($name === 'scoped/clean-host') {
    if ($_COOKIE) {
        http_response_code(403);
        return;
    }
    $name = 'big.bin';
} elseif (str_starts_with($name, 'scoped/')) {
    if ($_COOKIE !== ['media' => 'fixture']) {
        http_response_code(403);
        return;
    }
    if ($name === 'scoped/redirect-host') {
        header('Location: http://localhost:' . (int) $_SERVER['SERVER_PORT'] . '/scoped/clean-host', true, 302);
        return;
    }
    if ($name === 'scoped/redirect') {
        header('Location: /clean/big.bin', true, 302);
        return;
    }
    $name = substr($name, strlen('scoped/'));
} elseif (str_starts_with($name, 'clean/')) {
    if ($_COOKIE) {
        http_response_code(403);
        return;
    }
    $name = substr($name, strlen('clean/'));
}
// Require the same per-asset agent for the initial URL and every relative HLS resource.
if (str_starts_with($name, 'agent/')) {
    if (($_SERVER['HTTP_USER_AGENT'] ?? '') !== 'MyPHP/Asset') {
        http_response_code(403);
        return;
    }
    $name = substr($name, strlen('agent/'));
}
$path = $root . '/' . (str_contains("/$name/", '/../') ? '' : $name); // the folder's files, those of its folders too
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
if (isset($q['redirect'])) {
    header('Location: /repo.json', true, 302);
    return;
}
if (isset($q['need']) && ($_SERVER['HTTP_X_MYPHP_TEST'] ?? '') !== 'yes') {
    http_response_code(403);
    echo 'forbidden';
    return;
}
if (isset($q['fail']) || !is_file($path)) {
    http_response_code(404);
    echo 'not found';
    return;
}
$size = filesize($path);
[$from, $to] = [0, $size - 1];
if (!isset($q['norange']) && preg_match('~^bytes=(\d+)-(\d*)$~', $_SERVER['HTTP_RANGE'] ?? '', $m) === 1) {
    [$from, $to] = [(int) $m[1], $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1)];
    http_response_code(206);
    header("Content-Range: bytes $from-$to/$size");
}
header('Accept-Ranges: bytes');
header('Content-Type: application/octet-stream');
header('Content-Length: ' . ($to - $from + 1));
while (ob_get_level() > 0) {
    ob_end_flush();
}
$f = fopen($path, 'rb');
fseek($f, $from);
$left = $to - $from + 1;
$rate = isset($q['rate']) ? (int) $q['rate'] : 0;
$chunk = $rate > 0 ? max(1, intdiv($rate, 20)) : 65536;
if (isset($q['cut'])) {
    $left = min($left, (int) $q['cut']);
} // the response cut short of its length: a connection that broke
while ($left > 0 && !connection_aborted()) {
    $s = fread($f, min($chunk, $left));
    if ($s === false || $s === '') {
        break;
    }
    echo $s;
    flush();
    $left -= strlen($s);
    if ($rate > 0) {
        usleep(50000);
    }
}
