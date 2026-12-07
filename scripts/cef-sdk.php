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
    if (count($argv) > 2 || !in_array($argv[1] ?? '', ['probe', 'helper', 'smoke-build', 'smoke-package', 'smoke', 'smoke-ui', 'smoke-composition', 'smoke-diagnostic'], true)) {
        throw new InvalidArgumentException('Usage: php -d ffi.enable=1 scripts/cef-sdk.php probe|helper|smoke-build|smoke-package|smoke|smoke-ui|smoke-composition|smoke-diagnostic');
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
    } elseif (in_array($argv[1], ['smoke-build', 'smoke-package', 'smoke', 'smoke-ui', 'smoke-composition', 'smoke-diagnostic'], true)) {
        // SDK cache is for development inputs, not application bundles. Launch
        // from a fresh ordinary temporary directory, with an isolated profile.
        $dir = rtrim(sys_get_temp_dir(), '/') . '/myphp-cef-smoke-' . bin2hex(random_bytes(6));
        $bundle = CefSdk::smokeBundle($sdk, $dir);
        Logger::info("Built smoke bundle: $bundle", 'chromium');
        if ($argv[1] === 'smoke-build') { exit(0); }
        if ($argv[1] === 'smoke-package') {
            // Preserve the entire signed app (including framework symlinks),
            // verify the extracted copy, and keep the ZIP for interactive testing.
            $archive = "$dir/MyPHP CEF Probe.zip";
            Cmd::run(['ditto', '-c', '-k', '--sequesterRsrc', '--keepParent', $bundle, $archive]);
            $verify = "$dir/verify";
            mkdir($verify, 0700);
            Cmd::run(['ditto', '-x', '-k', $archive, $verify]);
            Cmd::run(['codesign', '--verify', '--deep', '--strict', "$verify/" . basename($bundle)]);
            Cmd::run(['rm', '-rf', $verify]); // only the freshly extracted verification copy
            Logger::info('Verified portable test ZIP (not notarized): ' . $archive . ', ' . round(filesize($archive) / 1048576, 1) . ' MiB, SHA-256 ' . hash_file('sha256', $archive), 'chromium');
            exit(0);
        }
        $profile = "$dir/profile";
        mkdir($profile, 0700);
        Logger::info('Starting a local ad-hoc signed MyPHP micro bundle', 'chromium');
        $log = "$dir/smoke.log";
        $composition = $argv[1] === 'smoke-composition';
        $interactive = $composition || $argv[1] === 'smoke-ui';
        $diagnostic = $argv[1] === 'smoke-diagnostic';
        if ($interactive) { Logger::info('Try resize and keyboard/IME, then close the window (3 minute test limit)', 'chromium'); }
        if ($composition) { Logger::info('Open the native sheet, check it covers Chromium and accepts input, then dismiss it', 'chromium'); }
        $process = proc_open(["$bundle/Contents/MacOS/MyPHP CEF Probe", $profile, ...($composition ? ['--composition'] : ($interactive ? ['--interactive'] : []))],
            [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes);
        if ($process === false) { throw new RuntimeException('CEF: could not launch smoke bundle'); }
        // Also bound startup: AppKit/CEF can block before PHP's GUI timers run.
        $deadline = hrtime(true) + ($interactive ? 180 : 90) * 1_000_000_000; // three automated cycles or a manual test window
        $timedOut = false;
        $shutdownSeen = null;
        $sampled = false;
        while (($status = proc_get_status($process))['running']) {
            if ($diagnostic && !$sampled) {
                $progress = (string)file_get_contents($log);
                if (str_contains($progress, 'CEF shutdown requested') && !str_contains($progress, 'CEF shutdown returned')) {
                    $shutdownSeen ??= hrtime(true);
                    if (hrtime(true) - $shutdownSeen >= 2_000_000_000) {
                        $sampled = true;
                        // Explicit diagnostic mode only: capture the stalled browser
                        // process before CEF's own watchdog. Never alter its timeout.
                        [$sampleCode, $sampleOutput] = Cmd::output(['/usr/bin/sample', (string)$status['pid'], '2', '10', '-file', "$dir/shutdown.sample.txt"]);
                        if ($sampleCode === 0) { Logger::info("Shutdown sample: $dir/shutdown.sample.txt", 'chromium'); }
                        else { Logger::warn('Shutdown sample unavailable: ' . trim($sampleOutput), 'chromium'); }
                    }
                }
            }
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
        if (!$timedOut && $status['exitcode'] >= 0) { $code = $status['exitcode']; }
        $termination = !$timedOut && $status['signaled'] ? 'signal ' . $status['termsig'] : "exit $code";
        $output = (string)file_get_contents($log);
        Logger::info(trim($output), 'chromium');
        $cycles = $interactive ? 1 : 3;
        if ($timedOut || $code !== 0 || substr_count($output, 'CEF real page title and load event received (cycle ') !== $cycles
            || substr_count($output, 'CEF browser closed (cycle ') !== $cycles || !str_contains($output, 'CEF close callback and shutdown completed')) {
            throw new RuntimeException('CEF GUI smoke ' . ($timedOut ? 'timed out' : "failed ($termination)") . "; bundle and log retained in $dir for diagnosis");
        }
        Logger::info('CEF GUI smoke passed', 'chromium');
    }
} catch (Throwable $e) {
    Logger::error($e->getMessage(), 'chromium');
    exit(1);
}
