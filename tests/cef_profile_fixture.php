<?php

declare(strict_types=1);

// Synthetic loopback-only website. No real credentials or PHP web bridge.
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/site-worker.js') {
    header('Content-Type: application/javascript');
    echo 'self.addEventListener("install", () => self.skipWaiting());';
} elseif ($path === '/local-seed') {
    echo
        '<!doctype html><title>Local seeding</title><script>localStorage.setItem("myphp_fixture", "fixture"); location.replace("/site-check");</script>';
} elseif (in_array($path, ['/seed', '/site-seed', '/storage-seed'], true)) {
    // Non-cookie fixture for restart/reset tests on a background session
    // where the real OS keychain is unavailable. No mock or crypto bypass.
    if ($path !== '/storage-seed') {
        setcookie('myphp_persistent', 'fixture', [
            'expires' => time() + 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        setcookie('myphp_session', 'fixture', ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    if ($path !== '/seed') {
        echo <<<'HTML'
        <!doctype html><title>Site seeding</title><script>
        (async () => {
            localStorage.setItem('myphp_fixture', 'fixture');
            await new Promise((resolve, reject) => {
                const request = indexedDB.open('myphp_fixture', 1);
                request.onupgradeneeded = () => request.result.createObjectStore('fixture');
                request.onsuccess = () => { request.result.close(); resolve(); };
                request.onerror = reject;
            });
            await (await caches.open('myphp_fixture')).put('/fixture-cache', new Response('fixture'));
            await navigator.serviceWorker.register('/site-worker.js');
            await navigator.serviceWorker.ready;
            location.replace('/site-check');
        })().catch(() => document.title = 'Site seed failed');
        </script>
        HTML;
    } else {
        echo
            '<!doctype html><title>Profile seeding</title><script>localStorage.setItem("myphp_fixture", "fixture"); location.replace("/check");</script>';
    }
} elseif ($path === '/check' || $path === '/site-check') {
    $persistent = ($_COOKIE['myphp_persistent'] ?? '') === 'fixture' ? 1 : 0;
    $session = ($_COOKIE['myphp_session'] ?? '') === 'fixture' ? 1 : 0;
    if ($path === '/site-check') {
        echo "<!doctype html><title>Site checking</title><script>const cookieBits = '$persistent$session';</script>";
        echo <<<'HTML'
        <script>
        (async () => {
            const bits = [localStorage.getItem('myphp_fixture') === 'fixture',
                (await indexedDB.databases()).some(db => db.name === 'myphp_fixture'),
                await caches.has('myphp_fixture'),
                (await navigator.serviceWorker.getRegistrations()).length > 0];
            document.title = 'Site ' + cookieBits + bits.map(Number).join('');
        })().catch(() => document.title = 'Site check failed');
        </script>
        HTML;
    } else {
        echo
            "<!doctype html><title>Profile checking</title><script>document.title = 'Profile $persistent$session' + (localStorage.getItem('myphp_fixture') === 'fixture' ? '1' : '0');</script>";
    }
} else {
    http_response_code(404);
}
