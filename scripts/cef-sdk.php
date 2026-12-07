<?php
// Explicit M0 development tool; no SDK downloads occur in an app or ordinary build.
declare(strict_types=1);

use MyPHP\Logger;
use MyPHP\Native\Build\CefSdk;
use MyPHP\Native\Build\Cmd;

require __DIR__ . '/../src/autoload.php';
Logger::console(true);
Logger::setLevel(Logger::INFO);
try {
    if (count($argv) > 2 || !in_array($argv[1] ?? '', ['probe', 'helper', 'smoke'], true)) {
        throw new InvalidArgumentException('Usage: php -d ffi.enable=1 scripts/cef-sdk.php probe|helper|smoke');
    }
    $home = getenv('HOME');
    if (!is_string($home) || $home === '') { throw new RuntimeException('CEF: HOME is required for the SDK cache'); }
    $cache = "$home/Library/Caches/myphp/cef";
    $sdk = CefSdk::prepare($cache);
    CefSdk::probe($sdk);
    Logger::info('Verified ' . CefSdk::VERSION . ', API ' . CefSdk::API_VERSION . ' (' . CefSdk::API_HASH . ') via PHP FFI', 'chromium');
    if ($argv[1] === 'helper') {
        $output = "$cache/" . CefSdk::DIRECTORY . '-helper';
        CefSdk::buildHelper($sdk, $output);
        Logger::info('Built native macOS helper; not launched by this command', 'chromium');
    } elseif ($argv[1] === 'smoke') {
        $dir = "$cache/smoke-" . bin2hex(random_bytes(6));
        $bundle = CefSdk::smokeBundle($sdk, $dir);
        $profile = "$dir/profile";
        mkdir($profile, 0700);
        Logger::info('Starting a local ad-hoc signed development bundle', 'chromium');
        $log = "$dir/smoke.log";
        $process = proc_open(["$bundle/Contents/MacOS/MyPHP CEF Probe", '-d', 'ffi.enable=1',
            __DIR__ . '/../tests/cef_macos_smoke.php', $bundle, $profile],
            [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes);
        if ($process === false) { throw new RuntimeException('CEF: could not launch smoke bundle'); }
        // Also bound startup: AppKit/CEF can block before PHP's GUI timers run.
        $deadline = hrtime(true) + 45_000_000_000;
        $timedOut = false;
        while (proc_get_status($process)['running']) {
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                usleep(500_000);
                if (proc_get_status($process)['running']) { proc_terminate($process, 9); }
                break;
            }
            usleep(100_000);
        }
        $code = proc_close($process);
        $output = (string)file_get_contents($log);
        Logger::info(trim($output), 'chromium');
        if ($timedOut || $code !== 0 || !str_contains($output, 'CEF real page title and load event received') || !str_contains($output, 'CEF close callback and shutdown completed')) {
            throw new RuntimeException('CEF GUI smoke ' . ($timedOut ? 'timed out' : "failed (exit $code)") . '; bundle and log retained in cache for diagnosis');
        }
        Logger::info('CEF GUI smoke passed', 'chromium');
    }
} catch (Throwable $e) {
    Logger::error($e->getMessage(), 'chromium');
    exit(1);
}
