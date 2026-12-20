<?php

// Local synthetic navigation fixture for the browser address-bar regression.
// Run the PHP server on 127.0.0.1 only. No private data or network dependencies.
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/favicon.ico' || $path === '/favicon-alt.ico') {
    header('Content-Type: image/png');
    header('Cache-Control: no-store');
    echo base64_decode(
        $path === '/favicon.ico'
            ? 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAAAGUlEQVR4nGPQqLj0nxLMMGrAqAGjBgwXAwBm3HEfTLMFeQAAAABJRU5ErkJggg=='
            : 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAAAGUlEQVR4nGN4VqHxnxLMMGrAqAGjBgwXAwB7UoUf5MtNuQAAAABJRU5ErkJggg==',
        true,
    );
    return;
}
if ($path === '/redirect') {
    header('Location: /destination', true, 302);
    return;
}
if ($path === '/download') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="agc-download-fixture.txt"');
    header('Content-Length: 8388608');
    header('Cache-Control: no-store');
    // A slow, deterministic harmless text file for pause/resume/cancel.
    for ($i = 0; $i < 128 && !connection_aborted(); $i++) {
        echo str_repeat('x', 65536);
        flush();
        usleep(100_000);
    }
    return;
}
if ($path === '/image.svg') {
    header('Content-Type: image/svg+xml');
    echo
        '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="100"><rect width="160" height="100" rx="12" fill="#a5d8ff"/><text x="25" y="55" font-size="16">Local image</text></svg>';
    return;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<meta charset="utf-8">
<title>MyPHP navigation fixture</title>
<link rel="icon" type="image/png" sizes="16x16" href="<?= $path === '/favicon-second'
    ? '/favicon-alt.ico'
    : '/favicon.ico' ?>">
<style>body{font:20px system-ui;margin:32px}button,a{margin:8px;padding:8px}#address{overflow-wrap:anywhere}</style>
<h1>Navigation fixture</h1>
<p><a href="/redirect">HTTP redirect to /destination</a> <a href="#fragment">Same-document fragment</a></p>
<p><button id="push">Push SPA state</button><button id="replace">Replace SPA state</button></p>
<p><a href="/destination?from=blank" target="_blank" rel="noopener">Open foreground tab</a> <a href="/destination?from=modifier">Cmd-click for background tab</a></p>
<p><button id="popup">Request script popup (denied)</button> <a href="file:///fixture-denied" target="_blank">Forbidden new-tab URL</a></p>
<p id="address"></p><p id="fragment">Fragment target</p>
<p>needle needle NEEDLE 中文 中文</p>
<h2>Context menu fixture</h2>
<p>Right-click this page, a link, the image, selected text or the editable field below.</p>
<p><a href="/destination?from=context-menu">Context link</a> <img src="/image.svg" alt="Context image" width="160" height="100"></p>
<p>Selectable context fixture text.</p>
<p><input aria-label="Context edit" value="Editable fixture text"><textarea aria-label="Context textarea">Copy and paste fixture</textarea></p>
<p><a href="/download">Download harmless text fixture (8 MiB, slow)</a></p>
<script>
const update=()=>document.getElementById('address').textContent=location.href;
document.getElementById('push').onclick=()=>{history.pushState({},'', '/spa?step=1');update()};
document.getElementById('replace').onclick=()=>{history.replaceState({},'', '/spa?step=2');update()};
document.getElementById('popup').onclick=()=>window.open('/destination','fixturePopup','width=320,height=240');
addEventListener('popstate',update);addEventListener('hashchange',update);update();
// A page without a user gesture must not create an application tab.
addEventListener('load',()=>window.open('/destination?from=automatic','_blank'));
</script>
