<?php

declare(strict_types=1);

// Loopback fixture never sends a notification or reports a position/device.
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/notify') {
    echo <<<'HTML'
    <!doctype html><title>Notification requesting</title><script>
    Notification.requestPermission().then(value => document.title = 'Notification ' + value, () => document.title = 'Notification error');
    </script>
    HTML;
} elseif ($path === '/geo') {
    echo <<<'HTML'
    <!doctype html><title>Location requesting</title><script>
    navigator.geolocation.getCurrentPosition(() => document.title = 'Location supplied', error => document.title = 'Location error ' + error.code, {timeout: 5000});
    </script>
    HTML;
} elseif ($path === '/cross') {
    $port = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT);
    if (!is_int($port) || $port <= 0 || $port > 65535) {
        http_response_code(400);
        return;
    }
    $child = 'http://localhost:' . $port;
    echo
        '<!doctype html><title>Cross-origin requesting</title><script>addEventListener("message", e => { if (e.origin === '
            . json_encode($child)
            . ' && typeof e.data === "string") document.title = e.data; });</script>';
    echo '<iframe allow="geolocation" src="' . $child . '/child-geo"></iframe>';
} elseif ($path === '/child-geo') {
    echo <<<'HTML'
    <!doctype html><title>Child location</title><script>
    navigator.geolocation.getCurrentPosition(() => parent.postMessage('Child location supplied', '*'), error => parent.postMessage('Child location error ' + error.code, '*'), {timeout: 5000});
    </script>
    HTML;
} elseif ($path === '/check') {
    echo <<<'HTML'
    <!doctype html><title>Permission checking</title><script>
    Promise.all(['geolocation', 'notifications'].map(name => navigator.permissions.query({name}))).then(values => document.title = 'Permissions ' + values.map(v => v.state).join('/'), () => document.title = 'Permissions error');
    </script>
    HTML;
} elseif ($path === '/media') {
    // Manual device gate only. No capture begins until an explicit button
    // and both website/system consent; stop tracks immediately, no upload.
    echo <<<'HTML'
    <!doctype html><title>Media permission fixture</title><h1>Local media permission test</h1>
    <button onclick="testMedia('camera')">Test camera</button>
    <button onclick="testMedia('microphone')">Test microphone</button>
    <p id="result">No capture requested.</p>
    <script>
    async function testMedia(kind) {
        const label = kind === 'camera' ? 'Camera' : 'Microphone';
        let status;
        try {
            const stream = await navigator.mediaDevices.getUserMedia(kind === 'camera' ? {video:true} : {audio:true});
            stream.getTracks().forEach(track => track.stop());
            status = label + ' granted; tracks stopped';
        } catch (error) { status = label + ' ' + error.name; }
        document.title = status; document.getElementById('result').textContent = status;
    }
    </script>
    HTML;
} elseif ($path === '/blank') {
    echo '<!doctype html><title>Permission fixture blank</title>';
} else {
    http_response_code(404);
}
