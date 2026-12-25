<?php

/** Release gate for a freshly built native desktop runtime. */
declare(strict_types=1);

use MyPHP\Native\Build\MachO;

require dirname(__DIR__) . '/src/Native/Build/MachO.php';

$sfx = isset($argv[1]) && is_file($argv[1]) ? file_get_contents($argv[1]) : false;
if ($sfx === false || !in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true)) {
    throw new RuntimeException(
        'Usage on macOS or Linux: php -d phar.readonly=0 scripts/check-micro-opcache.php <micro.sfx>',
    );
}
$dir = sys_get_temp_dir() . '/myphp-micro-' . bin2hex(random_bytes(8));
mkdir($dir, 0700) || throw new RuntimeException('Cannot create probe directory');
try {
    $archive = "$dir/probe.phar";
    $probe = __DIR__ . '/probe-opcache.php';
    $phar = new Phar($archive);
    $phar->addFile($probe, 'probe.php');
    $phar->compressFiles(Phar::GZ); // the same layout as the application bundle
    $phar->setStub('<?php Phar::mapPhar("app.phar"); require "phar://app.phar/probe.php"; __HALT_COMPILER();');
    $phar->setSignatureAlgorithm(Phar::SHA256);
    $stubSize = strlen($phar->getStub());
    unset($phar);

    // Also exercise archives made by packers that reproducibly store a zero mtime.
    $bytes = file_get_contents($archive);
    $header = unpack('Vsize/Vfiles/vversion/Vflags/Valias', $bytes, $stubSize);
    $metadata = $stubSize + 18 + $header['alias'];
    $entry = $metadata + 4 + unpack('V', $bytes, $metadata)[1];
    $nameSize = unpack('V', $bytes, $entry)[1];
    if ($header['files'] !== 1 || substr($bytes, $entry + 4, $nameSize) !== 'probe.php') {
        throw new RuntimeException('Unexpected PHAR manifest');
    }
    $timestamp = $entry + 4 + $nameSize + 4; // name length, name, uncompressed size
    $body = substr_replace(substr($bytes, 0, -40), pack('V', 0), $timestamp, 4); // SHA-256 and 8-byte footer
    $zeroArchive = "$dir/probe-no-mtime.phar";
    file_put_contents($zeroArchive, $body . hash('sha256', $body, true) . substr($bytes, -8)) !== false
        || throw new RuntimeException('Cannot write the zero-mtime PHAR');

    $protection = 2;
    // PHAR entries record their own mtime at build time; touching the launcher does not age them.
    sleep($protection);

    foreach (['php' => $probe, 'phar' => $archive, 'phar-no-mtime' => $zeroArchive] as $format => $file) {
        foreach (['off', 'cache', 'tracing'] as $mode) {
            $path = "$dir/$format-$mode";
            $enabled = $mode !== 'off';
            $jit = $mode === 'tracing';
            $ini =
                "ffi.enable=1\nopcache.enable="
                . (int) $enabled
                . "\nopcache.enable_cli=1\nopcache.validate_timestamps=1\nopcache.file_update_protection=$protection"
                . "\nopcache.jit="
                . ($jit ? "tracing\nopcache.jit_buffer_size=64M" : "disable\nopcache.jit_buffer_size=0");
            $head = MachO::microHead($ini);
            if (PHP_OS_FAMILY === 'Darwin') {
                MachO::embed($sfx, $head, $path, $file);
            } else {
                file_put_contents($path, $sfx . $head . file_get_contents($file)) !== false
                    || throw new RuntimeException("Cannot write $format/$mode");
            }
            chmod($path, 0700);
            $command = escapeshellarg($path);
            if (PHP_OS_FAMILY === 'Darwin') {
                $messages = [];
                $entitlements = '';
                if ($jit) {
                    $plist = "$dir/jit.plist";
                    file_put_contents(
                        $plist,
                        '<?xml version="1.0"?><plist version="1.0"><dict><key>com.apple.security.cs.allow-jit</key><true/></dict></plist>',
                    );
                    $entitlements = ' --entitlements ' . escapeshellarg($plist);
                }
                exec(
                    "codesign --sign - --options runtime$entitlements $command && codesign --verify --strict $command",
                    $messages,
                    $code,
                );
                if ($code !== 0) {
                    throw new RuntimeException("Cannot sign $format/$mode");
                }
            }
            // Make the executable older than file_update_protection instead of turning it off.
            touch($path, time() - 10) || throw new RuntimeException("Cannot age $format/$mode");
            $lines = [];
            exec("$command 2>&1", $lines, $code);
            $output = implode("\n", $lines);
            if ($code !== 0) {
                throw new RuntimeException("$format/$mode exited $code: $output");
            }
            $status = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            if (
                $status['sapi'] !== 'micro'
                || !$status['micro_jit_ready']
                || (PHP_OS_FAMILY === 'Linux' && in_array(php_uname('m'), ['aarch64', 'arm64'], true)
                    && !$status['linux_armv8a'])
                || $status['opcache'] !== $enabled
                || $status['script_cached'] !== $enabled
                || $status['cached_scripts'] !== ($enabled ? ($format === 'php' ? 1 : 2) : 0)
                || $enabled
                && (
                    $status['validate_timestamps'] !== '1'
                    || $status['file_update_protection'] !== (string) $protection
                )
                || ($status['jit']['on'] ?? false) !== $jit
                || $jit && $status['jit_buffer_used'] <= 0
            ) {
                throw new RuntimeException("Unexpected status for $format/$mode: $output");
            }
            echo "$format/$mode: $output\n";
        }
    }
} finally {
    foreach (glob("$dir/*") as $path) {
        unlink($path);
    }
    rmdir($dir);
}
