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
$bad = tempnam(sys_get_temp_dir(), 'myphp-cef');
try {
    file_put_contents($bad, 'invalid archive');
    foreach ([fn() => CefSdk::verifyArchive($bad), fn() => CefSdk::verifyDirectory($bad)] as $verify) {
        $rejected = false;
        try { $verify(); } catch (\RuntimeException $e) { $rejected = str_contains($e->getMessage(), 'SHA-256 mismatch'); }
        check($rejected, 'CEF: rejects incomplete or corrupt artifact before loading');
    }
} finally { unlink($bad); }
