<?php

// Local deterministic streaming response for progressive paint and Stop regressions.
// The runner binds the PHP server only to 127.0.0.1; no user data or files.
declare(strict_types=1);

if (($_SERVER['REQUEST_URI'] ?? '/') === '/favicon.ico') {
    http_response_code(204);
    return;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo
    '<!doctype html><meta charset="utf-8"><title>Partial fixture</title><style>body{font:24px system-ui;margin:24px;color:#111;background:white}section{padding:32px;margin:0 0 16px;background:#b6edcb}</style><section><h1>1. Partial page rendered</h1><p>This green section must be visible while the browser is still loading.</p></section>';
// The second animation-frame callback provides a rendering opportunity
// before EOF. This is not itself a screenshot/pixel assertion.
echo '<script>requestAnimationFrame(()=>requestAnimationFrame(()=>{document.title="Partial frame ready"}))</script>';
echo '<!--' . str_repeat(' ', 4096) . '-->';
flush();
// Deliberately slow final response chunk; not a production lifecycle delay.
sleep(5);
echo
    '<section style="background:#c3ddff"><h1>2. Complete response</h1><p>This blue section arrives five seconds later.</p></section><script>document.title="Complete fixture"</script>';
flush();
