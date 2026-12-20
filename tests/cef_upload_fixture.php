<?php

declare(strict_types=1);

// Local synthetic file-input/multipart fixture. No general upload storage.
header('Cache-Control: no-store');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/receive' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $expected = ['fixture-one.txt' => "myphp synthetic one\n", 'fixture-two.txt' => "myphp synthetic two\n"];
    $files = $_FILES['files'] ?? null;
    $count = is_array($files['name'] ?? null) ? count($files['name']) : 0;
    $ok = $count >= 1 && $count <= 2;
    $seen = [];
    if ($ok) {
        foreach ($files['name'] as $i => $name) {
            $tmp = $files['tmp_name'][$i] ?? '';
            if (
                !isset($expected[$name])
                || isset($seen[$name])
                || ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || ($files['size'][$i] ?? 0) > 1024
                || !is_uploaded_file($tmp)
                || file_get_contents($tmp) !== $expected[$name]
            ) {
                $ok = false;
                break;
            }
            $seen[$name] = true;
        }
    }
    echo json_encode(['ok' => $ok, 'count' => $count], JSON_THROW_ON_ERROR);
    return;
}
header('Content-Type: text/html; charset=utf-8');
if (in_array($path, ['/upload', '/upload-multiple', '/upload-folder'], true)) {
    $extra = match ($path) {
        '/upload-multiple' => ' multiple',
        '/upload-folder' => ' webkitdirectory',
        default => '',
    };
    echo
        '<!doctype html><title>Upload ready</title><input id="files" type="file" accept=".txt" style="position:absolute;left:20px;top:20px;width:240px;height:40px"'
            . $extra
            . '>';
    echo <<<'HTML'
    <script>
    const input = document.getElementById('files');
    input.addEventListener('change', async () => {
        const data = new FormData();
        for (const file of input.files) data.append('files[]', file);
        if (!input.files.length) return;
        try {
            const result = await (await fetch('/receive', {method:'POST', body:data})).json();
            document.title = result.ok ? 'Upload ' + result.count + ' passed' : 'Upload rejected';
        } catch { document.title = 'Upload error'; }
    });
    </script>
    HTML;
} elseif ($path === '/blank') {
    echo '<!doctype html><title>Upload fixture blank</title>';
} else {
    http_response_code(404);
}
