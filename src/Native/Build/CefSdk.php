<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use FFI;
use MyPHP\Logger;
use RuntimeException;

/** @internal M0 development SDK. Not loaded or bundled by ordinary apps. */
final class CefSdk
{
    public const VERSION = '158.0.7+g8900448+chromium-158.0.8127.108';
    public const API_VERSION = 15800;
    public const API_HASH = 'ef54ab815fa59ca460eb89037ac5fbab8c2f6299'; // macOS, cef_api_versions.h
    public const DIRECTORY = 'cef_binary_' . self::VERSION . '_macosarm64_minimal';
    public const ARCHIVE = self::DIRECTORY . '.tar.bz2';
    public const URL = 'https://github.com/owner888/myphp/releases/download/cef-158.0.7-codecs-4/cef_binary_158.0.7-codecs-4_macosarm64_minimal.tar.bz2';
    public const SHA256 = 'f11367ae6881483e7dcbe1e5bc4fe18ff47780b770d96d04ef87723161c7ca27';
    public const FRAMEWORK = 'Release/Chromium Embedded Framework.framework';
    public const LIBRARY = self::FRAMEWORK . '/Chromium Embedded Framework';
    public const SANDBOX = self::FRAMEWORK . '/Libraries/libcef_sandbox.dylib';
    private const LIBRARY_SHA256 = '9af00161de338420d677288f100f979870466c51432eb0d90204d1c37e51eb0e';
    private const SANDBOX_SHA256 = 'a871919a191ee6af2cd05bbe05629f044f7a21f4d3431d5400744942269eacba';

    // Local candidate until the corresponding GitHub release is verified. Never
    // select an arbitrary library or share the public distribution's cache.
    private const CODECS5_SHA256 = '8bf8cdee665da2b40bd57a50ea39135ba4ae3a74d8184a81ac3a3df5e95acb12';
    private const CODECS5_LIBRARY = '49427b4a023bd550bf9c931e9533d944e4c6ccb1b5dba0df5f7bdc8f3962dba2';

    private static function localCandidate(): ?string
    {
        $path = getenv('MYPHP_CEF_CODECS5_ARCHIVE');
        return $path === false || $path === '' ? null : $path;
    }

    public static function verifyArchive(string $path): void
    {
        self::verify($path, self::localCandidate() === null ? self::SHA256 : self::CODECS5_SHA256);
    }

    private static function verify(string $path, string $expected): void
    {
        if (!is_file($path) || hash_file('sha256', $path) !== $expected) {
            throw new RuntimeException('CEF: missing file or SHA-256 mismatch: ' . basename($path));
        }
    }

    /** Inspect the pinned SDK, including the two binaries used by the browser and sandbox helper. */
    public static function verifyDirectory(string $sdk): void
    {
        self::verify(
            "$sdk/" . self::LIBRARY,
            self::localCandidate() === null ? self::LIBRARY_SHA256 : self::CODECS5_LIBRARY,
        );
        self::verify("$sdk/" . self::SANDBOX, self::SANDBOX_SHA256);
        foreach ([
            'LICENSE.txt',
            'CREDITS.html',
            'include/cef_api_versions.h',
            'include/capi/cef_app_capi.h',
            self::FRAMEWORK . '/Resources/icudtl.dat',
            self::FRAMEWORK . '/Resources/resources.pak',
            self::FRAMEWORK . '/Resources/v8_context_snapshot.arm64.bin',
        ] as $file) {
            if (!is_file("$sdk/$file")) {
                throw new RuntimeException("CEF: SDK lacks $file");
            }
        }
    }

    private static function requireMac(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin' || php_uname('m') !== 'arm64') {
            throw new RuntimeException('CEF M0 SDK targets macOS arm64 only');
        }
    }

    /** Explicit developer command only. A failed or partial download is never used. */
    public static function prepare(string $cache): string
    {
        self::requireMac();
        $candidate = self::localCandidate();
        if ($candidate !== null) {
            $cache .= '/codecs-5';
        }
        if (!is_dir($cache) && !mkdir($cache, 0700, true)) {
            throw new RuntimeException('CEF: cannot create SDK cache');
        }
        $lock = fopen("$cache/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('CEF: cannot lock SDK cache');
        }
        try {
            $archive = $candidate ?? "$cache/" . self::ARCHIVE;
            if ($candidate === null && is_file($archive) && hash_file('sha256', $archive) !== self::SHA256) {
                // Replace a stale cached archive for the same CEF version (e.g. switching build variants).
                unlink($archive);
            }
            if ($candidate === null && !is_file($archive)) {
                $partial = "$archive.part";
                try {
                    Logger::info('Downloading pinned CEF SDK', 'chromium');
                    Cmd::run([
                        'curl',
                        '--fail',
                        '--location',
                        '--retry',
                        '2',
                        '--connect-timeout',
                        '15',
                        '--max-time',
                        '300',
                        '--output',
                        $partial,
                        self::URL,
                    ]);
                    self::verifyArchive($partial);
                    if (!rename($partial, $archive)) {
                        throw new RuntimeException('CEF: cannot store SDK archive');
                    }
                } finally {
                    if (is_file($partial)) {
                        unlink($partial);
                    }
                }
            }
            self::verifyArchive($archive);
            $sdk = "$cache/" . self::DIRECTORY;
            if (is_dir($sdk)) {
                try {
                    self::verifyDirectory($sdk);
                } catch (RuntimeException) {
                    // Replace a stale extracted directory for the same CEF version before re-extracting.
                    self::removeDir($sdk);
                }
            }
            if (!is_dir($sdk)) {
                // Extract the verified archive into the cache. An interrupted extraction will
                // fail directory verification next time, rather than load an incomplete SDK.
                Cmd::run(['tar', '-xjf', $archive, '-C', $cache]);
            }
            self::verifyDirectory($sdk);
            return $sdk;
        } finally {
            fclose($lock);
        }
    }

    /** Check the actual library's version and C ABI via PHP FFI, without starting Chromium. */
    public static function probe(string $sdk): void
    {
        self::requireMac();
        self::verifyDirectory($sdk);
        $ffi = FFI::cdef(
            'const char *cef_version_full(void); const char *cef_api_hash(int version, int entry); int cef_api_version(void);',
            "$sdk/" . self::LIBRARY,
        );
        if (
            $ffi->cef_version_full() !== self::VERSION
            || $ffi->cef_api_hash(self::API_VERSION, 0) !== self::API_HASH
            || $ffi->cef_api_version() !== self::API_VERSION
        ) {
            throw new RuntimeException('CEF: library version or C API ABI does not match the SDK pin');
        }
    }

    /** A fresh local smoke bundle using MyPHP's actual self-contained micro launcher. */
    public static function smokeBundle(string $sdk, string $dir): string
    {
        self::requireMac();
        $name = 'MyPHP CEF Probe';
        $root = dirname(__DIR__, 3);
        $project = "$dir/project";
        mkdir($project, 0755, true);
        copy("$root/tests/cef_macos_smoke.php", "$project/app.php");
        copy("$root/tests/cef_smoke_file_input.php", "$project/cef_smoke_file_input.php");
        file_put_contents("$project/myphp.json", json_encode([
            'name' => $name,
            'identifier' => 'org.myphp.cefprobe',
            'version' => '1.0.0',
            'entry' => 'app.php',
        ], JSON_THROW_ON_ERROR));
        // Build with the same CLI and static PHP launcher as an actual application.
        Cmd::run([
            PHP_BINARY,
            "$root/bin/myphp",
            'build',
            '-platform',
            'darwin/arm64',
            '-launcher',
            'micro',
            '-skip-dmg',
            '-sign',
            '-',
            $project,
        ]);
        $bundle = "$project/dist/darwin-arm64/$name.app";
        self::stageBundle($sdk, $bundle, $name, 'org.myphp.cefprobe', true);
        Cmd::run(['codesign', '--force', '--sign', '-', $bundle]);
        self::verifyBundle($bundle, $name);
        return $bundle;
    }

    /** Stage explicitly opted-in CEF runtime before the app's outer signature. */
    /** @param ?list<string> $locales optional .lproj locale codes to retain inside the staged framework (always keeps 'en') */
    public static function stageBundle(
        string $sdk,
        string $bundle,
        string $name,
        string $identifier,
        bool $smoke = false,
        ?array $locales = null,
        string $sign = '-',
        bool $production = false,
    ): void {
        self::requireMac();
        self::verifyDirectory($sdk);
        $contents = "$bundle/Contents";
        $frameworks = "$contents/Frameworks";
        if (!is_dir($frameworks) && !mkdir($frameworks, 0755, true)) {
            throw new RuntimeException('CEF: cannot create Frameworks');
        }
        $framework = "$frameworks/Chromium Embedded Framework.framework";
        // Xcode 26+ signs versioned frameworks; the CEF SDK ships unversioned.
        mkdir("$framework/Versions", 0755, true);
        Cmd::run(['ditto', "$sdk/" . self::FRAMEWORK, "$framework/Versions/A"]);
        if ($locales !== null) {
            self::pruneLocales("$framework/Versions/A/Resources", $locales);
        }
        symlink('A', "$framework/Versions/Current");
        foreach (['Chromium Embedded Framework', 'Resources', 'Libraries'] as $entry) {
            symlink("Versions/Current/$entry", "$framework/$entry");
        }
        foreach (['LICENSE.txt', 'CREDITS.html'] as $file) {
            copy("$sdk/$file", "$contents/Resources/CEF-$file");
        }
        $plist = [
            'CFBundleName' => $name,
            'CFBundleExecutable' => $name,
            'CFBundleIdentifier' => $identifier,
            'CFBundlePackageType' => 'APPL',
            'CFBundleVersion' => '1',
            'CFBundleShortVersionString' => '1.0',
            'NSHighResolutionCapable' => true,
        ];
        self::buildHost($sdk, "$frameworks/myphp-cef-host.dylib", $smoke);
        $helperBinary = "$frameworks/.myphp-cef-helper-build";
        self::buildHelper($sdk, $helperBinary);
        // Renderer and GPU helpers match Chromium's helper-renderer/gpu-entitlements.plist (JIT only);
        // outer app restricted entitlements (e.g. WebAuthn keychain-access-groups) must never leak onto helpers.
        $helperJitPlist = "$frameworks/.myphp-cef-helper-jit.plist";
        file_put_contents($helperJitPlist, Bundle::xml(['com.apple.security.cs.allow-jit' => true]));
        try {
            foreach ([
                '' => '',
                ' (Alerts)' => '.alerts',
                ' (GPU)' => '.gpu',
                ' (Plugin)' => '.plugin',
                ' (Renderer)' => '.renderer',
            ] as $suffix => $id) {
                $helperName = "$name Helper$suffix";
                $helper = "$frameworks/$helperName.app";
                mkdir("$helper/Contents/MacOS", 0755, true);
                copy($helperBinary, "$helper/Contents/MacOS/$helperName");
                chmod("$helper/Contents/MacOS/$helperName", 0755);
                file_put_contents(
                    "$helper/Contents/Info.plist",
                    Bundle::xml(array_replace($plist, [
                        'CFBundleName' => $helperName,
                        'CFBundleExecutable' => $helperName,
                        'CFBundleIdentifier' => $identifier . '.helper' . $id,
                        'LSBackgroundOnly' => true,
                    ])),
                );
                $ent = in_array($id, ['.gpu', '.renderer'], true) ? $helperJitPlist : '';
                Cmd::run(['codesign', ...Codesign::nestedArgs($sign, $ent, $production), $helper]);
            }
        } finally {
            if (is_file($helperJitPlist)) {
                unlink($helperJitPlist);
            }
        }
        unlink($helperBinary);
        // Preserve the CEF process sandbox; no disabling flags or entitlements that waive renderer isolation.
        foreach (glob("$framework/Libraries/*.dylib") ?: [] as $library) {
            Cmd::run(['codesign', ...Codesign::nestedArgs($sign, '', $production), $library]);
        }
        Cmd::run(['codesign', ...Codesign::nestedArgs($sign, '', $production), $framework]);
        Cmd::run(['codesign', ...Codesign::nestedArgs($sign, '', $production), "$frameworks/myphp-cef-host.dylib"]);
    }

    /** Prunes unused Chromium *.lproj locale packs before signing; always keeps 'en'. @param list<string> $keep */
    public static function pruneLocales(string $resourcesDir, array $keep): int
    {
        if (!is_dir($resourcesDir)) {
            return 0;
        }
        $allowed = ['en' => true];
        foreach ($keep as $code) {
            if (!is_string($code) || preg_match('/^[A-Za-z0-9_-]{2,16}$/D', $code) !== 1) {
                throw new RuntimeException('CEF: invalid chromiumLocales entry: ' . (string) $code);
            }
            $allowed[$code] = true;
        }
        $removed = 0;
        foreach (glob("$resourcesDir/*.lproj") ?: [] as $dir) {
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }
            $code = basename($dir, '.lproj');
            if (isset($allowed[$code])) {
                continue;
            }
            self::removeDir($dir);
            ++$removed;
        }
        return $removed;
    }

    private static function removeDir(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = "$dir/$item";
            is_dir($p) && !is_link($p) ? self::removeDir($p) : unlink($p);
        }
        rmdir($dir);
    }

    /** Do not replace a bundle whose Chromium browser executable is still running. */
    public static function assertNotRunning(string $binary): void
    {
        self::requireMac();
        if (self::bundleRunning(Cmd::run(['ps', '-axo', 'comm=']), $binary)) {
            throw new RuntimeException(
                basename($binary) . ' is already running; quit the existing app (Cmd+Q) before rebuilding',
            );
        }
    }

    /** Match only the main executable path, never unrelated helper processes. */
    public static function bundleRunning(string $output, string $binary): bool
    {
        $expected = realpath($binary) ?: $binary;
        foreach (explode("\n", $output) as $line) {
            $command = trim($line);
            if ($command === $binary || $command === $expected) {
                return true;
            }
            if (basename($command) === basename($binary) && realpath($command) === $expected) {
                return true;
            }
        }
        return false;
    }

    /** Launch the exact bundle through LaunchServices, as Finder does, not as a shell process. */
    public static function launchCommand(string $bundle, string $stdout, string $stderr, array $args): array
    {
        return ['/usr/bin/open', '-W', '-n', '--stdout', $stdout, '--stderr', $stderr, $bundle, '--args', ...$args];
    }

    /** The main process only, for graceful CLI interruption; never match a helper or another copy. */
    public static function bundleProcessId(string $output, string $binary): ?int
    {
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\s*(\d+)\s+(.+)$/D', $line, $m) === 1 && self::bundleRunning($m[2], $binary)) {
                return (int) $m[1];
            }
        }
        return null;
    }

    /** Check the signed app and its static launcher without running it. */
    public static function verifyBundle(string $bundle, string $name): void
    {
        Cmd::run(['codesign', '--verify', '--deep', '--strict', $bundle]);
        $links = explode("\n", trim(Cmd::run(['otool', '-L', "$bundle/Contents/MacOS/$name"])));
        foreach (array_slice($links, 1) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '/usr/lib/') && !str_starts_with($line, '/System/Library/')) {
                throw new RuntimeException('CEF: unexpected non-system launcher dependency: ' . $line);
            }
        }
    }

    /** @return array<int, array{rss: int, cpu: float, command: string}> snapshot of a test process and descendants */
    public static function processTree(string $output, int $root): array
    {
        $rows = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s+([0-9.]+)\s+(.+)$/D', $line, $m) === 1) {
                $rows[(int) $m[1]] = [
                    'parent' => (int) $m[2],
                    'rss' => (int) $m[3],
                    'cpu' => (float) $m[4],
                    'command' => trim($m[5]),
                ];
            }
        }
        $tree = [];
        $pending = [$root];
        for ($i = 0; $i < count($pending); $i++) {
            $pid = $pending[$i];
            if (!isset($rows[$pid]) || isset($tree[$pid])) {
                continue;
            }
            $r = $rows[$pid];
            $tree[$pid] = ['rss' => $r['rss'], 'cpu' => $r['cpu'], 'command' => $r['command']];
            foreach ($rows as $child => $row) {
                if ($row['parent'] === $pid && $child !== $pid) {
                    $pending[] = $child;
                }
            }
        }
        return $tree;
    }

    /** Build the native host; only explicit smoke bundles include fixture keychain code. */
    public static function buildHost(string $sdk, string $output, bool $smoke = false): void
    {
        self::requireMac();
        self::verifyDirectory($sdk);
        Cmd::run([
            'xcrun',
            'clang++',
            '-std=c++20',
            '-O2',
            '-DCEF_API_VERSION=' . self::API_VERSION,
            '-DWRAPPING_CEF_SHARED',
            '-I' . $sdk,
            '-arch',
            'arm64',
            '-mmacosx-version-min=13.0',
            '-fobjc-arc',
            '-dynamiclib',
            ...($smoke ? ['-DMYPHP_CEF_SMOKE=1'] : []),
            __DIR__ . '/cef/host-macos.mm',
            "$sdk/libcef_dll/wrapper/libcef_dll_dylib.cc",
            '-framework',
            'AppKit',
            '-framework',
            'Foundation',
            '-framework',
            'CoreServices',
            '-framework',
            'AVFoundation',
            '-framework',
            'LocalAuthentication',
            '-o',
            $output,
        ]);
    }

    /** Build a standalone helper using CEF's official dynamic and sandbox loaders. */
    public static function buildHelper(string $sdk, string $output): void
    {
        self::requireMac();
        self::verifyDirectory($sdk);
        $wrapper = "$sdk/libcef_dll/wrapper";
        $source = __DIR__ . '/cef/helper-macos.cc';
        Cmd::run([
            'xcrun',
            'clang++',
            '-std=c++20',
            '-O2',
            '-DCEF_API_VERSION=' . self::API_VERSION,
            '-DWRAPPING_CEF_SHARED',
            '-I' . $sdk,
            '-arch',
            'arm64',
            '-mmacosx-version-min=13.0',
            $source,
            "$wrapper/cef_scoped_sandbox_context_mac.mm",
            "$wrapper/cef_scoped_library_loader_mac.mm",
            "$wrapper/libcef_dll_dylib.cc",
            '-framework',
            'Foundation',
            '-o',
            $output,
        ]);
        // The helper must initialize the sandbox before loading the framework.
        if (str_contains(Cmd::run(['otool', '-L', $output]), 'Chromium Embedded Framework.framework/')) {
            throw new RuntimeException('CEF: helper must not directly link the Chromium framework');
        }
    }
}
