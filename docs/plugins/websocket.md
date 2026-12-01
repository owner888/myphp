# WebSockets & Composer Ecosystem

MyPHP applications are standard PHP 8.4+ / 8.5 projects: you can use both MyPHP's built-in `libcurl` WebSocket client (`MyPHP\Plugins\WebSocket`) and any pure-PHP package from the **Composer / Packagist** ecosystem.

---

## 1. Using Composer Packages Across All 5 Platforms

Every project scaffolded with `myphp init` automatically loads `vendor/autoload.php` in `boot.php`, and `myphp build` / `myphp run` automatically bundles your project's `vendor/` directory into macOS `.app`, Windows `.exe`, Linux `.deb`, iOS `.ipa`, and Android `.apk` packages.

```sh
composer require nesbot/carbon
composer require guzzlehttp/psr7
```

### Composer Compatibility Matrix (Desktop & Mobile)

| Package Category | Compatibility on Desktop & Mobile (iOS / Android) | Notes |
| --- | --- | --- |
| **Pure PHP libraries** (DTOs, Markdown/YAML/TOML/CSV parsers, math, state machines, JWT, validation, Carbon, Brick/Math, Ramsey/Uuid) | ✅ **100% Compatible** | Bundled directly into the app across all 5 platforms |
| **Standard extension libraries** (`ext-json`, `ext-mbstring`, `ext-ctype`, `ext-openssl`, `ext-zlib`, `ext-curl`, `ext-xml`, `ext-SimpleXML`, `ext-dom`, `ext-pdo`) | ✅ **100% Compatible** | All compiled into MyPHP's mobile (`libphp.a` / `libphp.so`) and desktop runtimes |
| **`ext-ffi` / JNI native wrappers** | ✅ **100% Compatible** | Supported via `myphp ffigen` and `myphp jnigen` |
| **CLI / Web-Server frameworks** (Workerman, Swoole, ReactPHP event loops, or libraries calling `pcntl_fork` / `proc_open` on iOS) | ⚠️ **Desktop Only / Use `App::go()` Instead** | GUI apps already run on the OS main event loop (`NSRunLoop` / `ALooper` / Win32 / GTK); use `App::go()` fibers and `URLSession` instead of external event loops. iOS sandboxes forbid `fork`/`proc_open`. |

---

## 2. Built-in `libcurl` WebSocket Client

MyPHP also ships a native `libcurl`-based WebSocket transport (`MyPHP\Plugins\WebSocket\WebSocket`) that supports custom handshake headers (`Authorization`, `Cookie`, `Origin`), subprotocols, text/binary frames, and automatic ping/pong handling on the run loop.

### Connect from native PHP

`MyPHP\Plugins\WebSocket\Client` shares the plugin's handshake and framing
without a WebView or IPC. Its constructor starts no blocking work; `poll()`
advances the connection and returns `open` (with `protocol`), `text` or
`binary` (raw bytes in `data`), and `close` (with `code`) events. Use a fiber:

<!-- no-test -->
```php
use MyPHP\App;
use MyPHP\Plugins\WebSocket\Client;

$client = new Client('wss://example.com/socket');
App::go(static function () use ($client): void {
    try {
        while (!$client->closed()) {
            foreach ($client->poll() as $event) {
                if ($event['type'] === 'open') { $client->sendText('hello'); }
                if ($event['type'] === 'text') { $client->close(); }
            }
            App::sleep(0.015);
        }
    } finally {
        $client->close();
    }
});
```

Pass `headers: [['Authorization', 'Bearer …']]` and `protocols: [...]` when
needed. `sendText()` and `sendBinary()` queue nonblocking writes;
`pendingBytes()` tells how many unsent frame bytes wait in the transport.
Bound that number when streaming audio. `close()` cancels a pending handshake
or closes the transport; exceptions from `poll()` signal failures. Call it
also on app/window shutdown.
