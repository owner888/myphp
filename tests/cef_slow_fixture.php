<?php
// Local deterministic streaming response for the CEF stop-load regression.
// The runner binds the PHP server only to 127.0.0.1; no user data or files.
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!doctype html><meta charset="utf-8"><title>Partial fixture</title><h1>Partial page rendered</h1><p>Stop must preserve this committed document.</p>';
echo '<!--' . str_repeat(' ', 4096) . '-->';
flush();
// Deliberately slow final response chunk; not a production lifecycle delay.
sleep(5);
echo '<script>document.title="Complete fixture"</script><p>Complete response</p>';
flush();
