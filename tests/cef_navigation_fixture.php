<?php
// Local synthetic navigation fixture for the browser address-bar regression.
// Run the PHP server on 127.0.0.1 only. No private data or network dependencies.
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/favicon.ico') { http_response_code(204); return; }
if ($path === '/redirect') { header('Location: /destination', true, 302); return; }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<meta charset="utf-8">
<title>MyPHP navigation fixture</title>
<style>body{font:20px system-ui;margin:32px}button,a{margin:8px;padding:8px}#address{overflow-wrap:anywhere}</style>
<h1>Navigation fixture</h1>
<p><a href="/redirect">HTTP redirect to /destination</a> <a href="#fragment">Same-document fragment</a></p>
<p><button id="push">Push SPA state</button><button id="replace">Replace SPA state</button></p>
<p><a href="/destination?from=blank" target="_blank" rel="noopener">Open foreground tab</a> <a href="/destination?from=modifier">Cmd-click for background tab</a></p>
<p><button id="popup">Request script popup (denied)</button> <a href="file:///fixture-denied" target="_blank">Forbidden new-tab URL</a></p>
<p id="address"></p><p id="fragment">Fragment target</p>
<p>needle needle NEEDLE 中文 中文</p>
<script>
const update=()=>document.getElementById('address').textContent=location.href;
document.getElementById('push').onclick=()=>{history.pushState({},'', '/spa?step=1');update()};
document.getElementById('replace').onclick=()=>{history.replaceState({},'', '/spa?step=2');update()};
document.getElementById('popup').onclick=()=>window.open('/destination','fixturePopup','width=320,height=240');
addEventListener('popstate',update);addEventListener('hashchange',update);update();
// A page without a user gesture must not create an application tab.
addEventListener('load',()=>window.open('/destination?from=automatic','_blank'));
</script>
