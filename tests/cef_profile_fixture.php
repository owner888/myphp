<?php
declare(strict_types=1);

// Synthetic loopback-only website. No real credentials or PHP web bridge.
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/seed') {
    setcookie('myphp_persistent', 'fixture', ['expires' => time() + 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    setcookie('myphp_session', 'fixture', ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    echo '<!doctype html><title>Profile seeding</title><script>localStorage.setItem("myphp_fixture", "fixture"); location.replace("/check");</script>';
} elseif ($path === '/check') {
    $persistent = ($_COOKIE['myphp_persistent'] ?? '') === 'fixture' ? 1 : 0;
    $session = ($_COOKIE['myphp_session'] ?? '') === 'fixture' ? 1 : 0;
    echo "<!doctype html><title>Profile checking</title><script>document.title = 'Profile $persistent$session' + (localStorage.getItem('myphp_fixture') === 'fixture' ? '1' : '0');</script>";
} else { http_response_code(404); }
