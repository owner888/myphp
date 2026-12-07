<?php
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\AppImage;
use MyPHP\Native\Build\CefSdk;

// Ordinary CI runs no download or Chromium initialization.
same('cef_binary_' . CefSdk::VERSION . '_macosarm64_minimal.tar.bz2', CefSdk::ARCHIVE, 'CEF: archive identifies the exact platform and release');
same('https://cef-builds.spotifycdn.com/' . CefSdk::ARCHIVE, CefSdk::URL, 'CEF: official build distribution');
check(preg_match('/^[a-f0-9]{64}$/D', CefSdk::SHA256) === 1, 'CEF: pinned SHA-256');
check(preg_match('/^[a-f0-9]{40}$/D', CefSdk::API_HASH) === 1, 'CEF: pinned macOS C API ABI');
foreach (['darwin', 'windows', 'linux', 'ios', 'android'] as $platform) {
    check(!AppImage::keepFrameworkFile('Native/Build/CefSdk.php', $platform), "CEF SDK tool excluded from $platform application images");
    check(!AppImage::keepFrameworkFile('Native/Build/cef/helper-macos.cc', $platform), "CEF helper source excluded from $platform application images");
    check(!AppImage::keepFrameworkFile('Native/Build/cef/host-macos.mm', $platform), "CEF smoke host source excluded from $platform application images");
}
// The native test host must isolate its encryption identity and must not
// release C API references after transferring them to the browser runtime.
$host = (string)file_get_contents(__DIR__ . '/../src/Native/Build/cef/host-macos.mm');
check(CefSdk::API_VERSION >= 15600 && str_contains($host, 'settings.keychain_service_name = keychainService.value;')
    && str_contains($host, 'settings.keychain_account_name = keychainAccount.value;')
    && str_contains($host, 'MyPHP CEF Probe Safe Storage'), 'CEF: smoke uses its own keychain identity, not Chromium defaults');
check(!str_contains($host, 'app->base.release') && !str_contains($host, 'client->base.release'), 'CEF: app and client references are transferred, not double-released');
check(str_contains($host, 'settings.external_message_pump = 1;') && str_contains($host, 'on_schedule_message_pump_work')
    && str_contains($host, 'NSEventTrackingRunLoopMode') && str_contains($host, 'NSModalPanelRunLoopMode'), 'CEF: native scheduler runs during live resize and modal loops');
$smoke = (string)file_get_contents(__DIR__ . '/cef_macos_smoke.php');
check(!str_contains($smoke, 'myphp_cef_pump()') && str_contains($smoke, 'if (!$this->cyclePassed || $this->closing || ($this->navigation && !$this->navPassed)) { $this->scheduleTick(); }'), 'CEF: PHP does not drive the engine or poll a loaded page');
$tree = CefSdk::processTree("1 0 4096 0.0 launchd\n30 1 10240 1.2 /Probe.app\n31 30 20480 0.5 /Probe Helper.app\n32 31 4096 0.1 /Probe Helper (Renderer).app\n40 1 99999 9.9 unrelated\n", 30);
same([30, 31, 32], array_keys($tree), 'CEF: process snapshot includes only the test browser and descendants');
same([20480, 0.5, '/Probe Helper.app'], [$tree[31]['rss'], $tree[31]['cpu'], $tree[31]['command']], 'CEF: process snapshot preserves size, CPU and command with spaces');
$bad = tempnam(sys_get_temp_dir(), 'myphp-cef');
try {
    file_put_contents($bad, 'invalid archive');
    foreach ([fn() => CefSdk::verifyArchive($bad), fn() => CefSdk::verifyDirectory($bad)] as $verify) {
        $rejected = false;
        try { $verify(); } catch (\RuntimeException $e) { $rejected = str_contains($e->getMessage(), 'SHA-256 mismatch'); }
        check($rejected, 'CEF: rejects incomplete or corrupt artifact before loading');
    }
} finally { unlink($bad); }
