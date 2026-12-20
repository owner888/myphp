<?php

declare(strict_types=1);

// Local synthetic authentication fixture only; never use this as a real
// authentication server. No credentials, Authorization headers or hashes logged.
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$user = 'fixture-user';
$password = 'fixture-password';
if (in_array($path, ['/basic', '/retry', '/cancel', '/stale', '/close', '/cross-protected'], true)) {
    $realm = 'MyPHP fixture ' . ltrim($path, '/');
    $expectedPassword = $path === '/basic' ? $password : $password . '-' . ltrim($path, '/');
    $ok =
        hash_equals($user, $_SERVER['PHP_AUTH_USER'] ?? '')
        && hash_equals($expectedPassword, $_SERVER['PHP_AUTH_PW'] ?? '');
    if (!$ok) {
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="' . $realm . '"');
    }
    echo '<!doctype html><title>' . ($ok ? 'Auth granted' : 'Auth required') . '</title>';
} elseif ($path === '/digest') {
    $realm = 'MyPHP fixture digest';
    $nonce = 'myphp-synthetic-nonce';
    $fields = [];
    preg_match_all(
        '/([a-zA-Z0-9_]+)=(?:"([^"]*)"|([^,\s]+))/',
        $_SERVER['PHP_AUTH_DIGEST'] ?? '',
        $matches,
        PREG_SET_ORDER,
    );
    foreach ($matches as $match) {
        $fields[$match[1]] = $match[2] !== '' ? $match[2] : $match[3] ?? '';
    }
    $ok = false;
    if (
        ($fields['username'] ?? '') === $user
        && ($fields['realm'] ?? '') === $realm
        && ($fields['nonce'] ?? '') === $nonce
        && ($fields['uri'] ?? '') === '/digest'
        && ($fields['qop'] ?? '') === 'auth'
        && isset($fields['nc'], $fields['cnonce'], $fields['response'])
    ) {
        $ha1 = md5($user . ':' . $realm . ':' . $password);
        $ha2 = md5('GET:/digest');
        $expected = md5($ha1 . ':' . $nonce . ':' . $fields['nc'] . ':' . $fields['cnonce'] . ':auth:' . $ha2);
        $ok = hash_equals($expected, $fields['response']);
    }
    if (!$ok) {
        http_response_code(401);
        header('WWW-Authenticate: Digest realm="' . $realm . '", nonce="' . $nonce . '", qop="auth", algorithm=MD5');
    }
    echo '<!doctype html><title>' . ($ok ? 'Digest granted' : 'Digest required') . '</title>';
} elseif ($path === '/cross') {
    $port = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT);
    if (!is_int($port) || $port <= 0 || $port > 65535) {
        http_response_code(400);
        return;
    }
    echo
        '<!doctype html><title>Cross loading</title><iframe src="http://localhost:'
            . $port
            . '/cross-protected" onload="document.title=\'Cross frame loaded\'"></iframe>';
} elseif ($path === '/blank') {
    echo '<!doctype html><title>Auth fixture blank</title>';
} else {
    http_response_code(404);
}
