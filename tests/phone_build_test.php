<?php

// Where the phone runtimes and the Android debug keystore are kept (scripts/phone-build-dir.sh): build/ of MyPHP's own
// folder, which a git checkout and an archive keep through `myphp upgrade`; ~/.myphp/phone for a Composer package,
// whose folder every update replaces whole. And what the iOS archive's list holds: the headers the launcher includes.
declare(strict_types=1);

namespace MyPHP\Tests;

$root = dirname(__DIR__);
$where = function (string $rootDir, array $env = []) use ($root): string {
    $cmd =
        'ROOT_DIR='
        . escapeshellarg($rootDir)
        . '; source '
        . escapeshellarg("$root/scripts/phone-build-dir.sh")
        . '; printf %s "$PHONE_BUILD"';
    $prefix = '';
    foreach ($env + ['HOME' => '/home/someone', 'MYPHP_PHONE_BUILD' => ''] as $k => $v) {
        $prefix .= "$k=" . escapeshellarg($v) . ' ';
    }
    return (string) shell_exec("env $prefix bash -c " . escapeshellarg($cmd));
};

$tmp = sys_get_temp_dir() . '/myphp-phone-build-' . bin2hex(random_bytes(4));
$dirs = [
    "$tmp/checkout",
    "$tmp/global/vendor/owner888/myphp",
    "$tmp/project/vendor/owner888/myphp",
    "$tmp/project/vendor/owner888/other",
];
foreach ($dirs as $d) {
    mkdir($d, 0755, true);
}
$real = fn(string $d): string => (string) realpath($d);

same($real($dirs[0]) . '/build', $where($dirs[0]), 'a checkout keeps build/ in its own folder');
same('/home/someone/.myphp/phone', $where($dirs[1]), 'a Composer package keeps it outside the package');
same('/home/someone/.myphp/phone', $where($dirs[2]), 'a project\'s dependency too (shared by its projects)');
same($real($dirs[3]) . '/build', $where($dirs[3]), 'only MyPHP\'s package is moved');
same('/opt/pb', $where($dirs[0], ['MYPHP_PHONE_BUILD' => '/opt/pb']), 'MYPHP_PHONE_BUILD names it');
foreach (['0' => '/opt/pb/android', '1' => '/opt/pb/android-jit'] as $jit => $expected) {
    $cmd =
        'ROOT_DIR='
        . escapeshellarg($root)
        . '; source '
        . escapeshellarg("$root/scripts/phone-build-dir.sh")
        . '; android_build_dir';
    same(
        $expected,
        trim((string) shell_exec(
            'MYPHP_PHONE_BUILD=/opt/pb MYPHP_ANDROID_JIT=' . $jit . ' bash -c ' . escapeshellarg($cmd),
        )),
        "Android JIT=$jit uses its own runtime directory",
    );
}
same(
    '/opt/pb/android-jit',
    trim((string) shell_exec('MYPHP_PHONE_BUILD=/opt/pb MYPHP_ANDROID_JIT= bash -c ' . escapeshellarg($cmd))),
    'Android defaults to JIT',
);
// Exercise the cache gate even without an Apple SDK. The archive check
// independently runs the real nm against both arm64 builds on macOS.
mkdir("$tmp/php-build/main", 0755, true);
mkdir("$tmp/libs");
$config = "$tmp/php-build/main/php_config.h";
$lib = "$tmp/libs/libphp.a";
$accepts = static function (string $headers, string $symbols) use ($tmp, $root, $config, $lib): bool {
    file_put_contents($config, $headers);
    file_put_contents($lib, $symbols);
    $cmd =
        'set -eo pipefail; ROOT_DIR='
        . escapeshellarg($root)
        . '; source "$ROOT_DIR/scripts/phone-build-dir.sh"; '
        . 'xcrun() { cat "${@: -1}"; }; ios_php_has_resolver '
        . escapeshellarg($tmp)
        . ' && echo yes';
    return trim((string) shell_exec('bash -c ' . escapeshellarg($cmd))) === 'yes';
};
$old = "#define HAVE_IPV6 1\n";
$dual = $old . "#define HAVE_GETADDRINFO 1\n";
$stream = "libphp.a:network.o: _getaddrinfo\n";
check($accepts($dual, $stream), 'iOS dual-stack stream headers and object agree');
check(!$accepts($old, $stream), 'IPv6 alone does not enable the PHP resolver');
check(!$accepts("#define HAVE_GETADDRINFO 1\n", $stream), 'IPv6 must also be enabled');
check(!$accepts($dual, "libphp.a:other.o: _getaddrinfo\n"), 'unrelated resolver use cannot qualify PHP streams');
check(!$accepts($dual, "libphp.a:network.o: _gethostbyname\n"), 'new headers cannot hide an old archive');
unlink($config);
unlink($lib);
rmdir("$tmp/php-build/main");
rmdir("$tmp/php-build");
rmdir("$tmp/libs");

foreach (array_reverse($dirs) as $d) {
    rmdir($d);
}
foreach ([
    "$tmp/global/vendor/owner888",
    "$tmp/global/vendor",
    "$tmp/global",
    "$tmp/project/vendor/owner888",
    "$tmp/project/vendor",
    "$tmp/project",
    $tmp,
] as $d) {
    @rmdir($d);
}

// Every script that keeps something there takes the place from this one file, not from build/ beside the script.
foreach ([
    'build-android-php',
    'build-android-launcher',
    'build-ios-php',
    'package-android-apk',
    'package-ios-app',
] as $name) {
    $script = (string) file_get_contents("$root/scripts/$name.sh");
    check(str_contains($script, 'phone-build-dir.sh'), "$name.sh sources phone-build-dir.sh");
    check(!str_contains($script, '${ROOT_DIR}/build'), "$name.sh does not name build/ of its own folder");
}

foreach (['build-android-php', 'build-android-launcher', 'package-android-apk'] as $name) {
    $script = (string) file_get_contents("$root/scripts/$name.sh");
    check(
        str_contains($script, 'BUILD_DIR="$(android_build_dir)"'),
        "$name uses the selected Android runtime directory",
    );
}
// An app using the model layer needs SQLite even without importing the plugin directly; both phones get the plugin's
// release and features (sqlite-amalgamation.sh), Android as libmyphp-sqlite3.so, iOS linked into the app and exported.
$sqliteSh = (string) file_get_contents("$root/scripts/sqlite-amalgamation.sh");
check(
    str_contains($sqliteSh, 'Plugins\\\\Sqlite|MyPHP\\\\Data\\\\') && str_contains($sqliteSh, 'myphp-plugin.json'),
    'SQLite for the plugin and Data, of the plugin\'s release',
);
check(
    str_contains($sqliteSh, '-DSQLITE_DEFAULT_FOREIGN_KEYS=1')
    && str_contains($sqliteSh, '-DSQLITE_ENABLE_FTS5')
    && str_contains($sqliteSh, '-DSQLITE_ENABLE_RTREE'),
    'the phones\' SQLite has the plugin\'s features',
);
$androidPackage = (string) file_get_contents("$root/scripts/package-android-apk.sh");
$iosPackage = (string) file_get_contents("$root/scripts/package-ios-app.sh");
check(
    str_contains($iosPackage, '"$LIB_DIR/$IOS_SDK/"*.a')
    && str_contains($iosPackage, '-Xlinker -force_load -Xlinker "$archive"')
    && str_contains($iosPackage, 'expected static archives for $IOS_SDK'),
    'link only the requested iOS SDK archives and keep FFI entry points without a C caller',
);
check(
    str_contains($androidPackage, 'conflicts with a MyPHP library')
    && str_contains($androidPackage, 'llvm-objdump')
    && str_contains($androidPackage, 'elf64-littleaarch64')
    && str_contains($androidPackage, '16 KB aligned LOAD segments'),
    'check project libraries before copying into the APK or AAB',
);
check(
    str_contains($androidPackage, 'app_uses_sqlite "$PROJECT_DIR"')
    && !str_contains($androidPackage, 'sqlite-amalgamation-3'),
    'Android builds the plugin\'s SQLite, no release of its own',
);
check(
    str_contains($iosPackage, 'app_uses_sqlite "${ENTRY_DIR}"')
    && str_contains($iosPackage, "echo '_sqlite3_*'")
    && str_contains($iosPackage, ' _sqlite3_open_v2$'),
    'iOS links the plugin\'s SQLite into the app and exports it',
);
foreach ([\MyPHP\Platform\Android\Window::class, \MyPHP\Platform\iOS\Window::class] as $class) {
    $window = new \ReflectionClass($class)->newInstanceWithoutConstructor();
    same(
        ['height' => 0.0, 'left' => 0.0, 'right' => 0.0],
        $window->titleBar(),
        "$class returns named title bar metrics",
    );
}
$androidBuild = (string) file_get_contents("$root/scripts/build-android-php.sh");
check(
    str_contains($androidBuild, 'JIT_FLAG=--disable-opcache-jit')
    && str_contains($androidBuild, 'JIT_FLAG=--enable-opcache-jit')
    && str_contains($androidBuild, 'HAVE_JIT 1'),
    'Android JIT is configurable and checked after configure',
);
$androidLauncher = (string) file_get_contents("$root/src/Platform/Android/launcher/myphp_launcher.c");
check(
    str_contains($androidLauncher, '#if MYPHP_ANDROID_JIT')
    && str_contains($androidLauncher, '{"opcache.jit", "tracing"}')
    && str_contains((string) file_get_contents("$root/src/Native/Android.php"), 'Android JIT status:'),
    'Android launcher configures and reports JIT',
);

// The iOS archive carries the PHP source's headers the launcher includes (main/php.h, sapi/embed/php_embed.h need these
// directories); scripts/check-ios-runtime-archive.sh compiles the launcher from an archive alone, in CI.
$package = (string) file_get_contents("$root/scripts/package-phone-runtimes.sh");
check(str_contains($package, 'for TARGET in android android-jit'), 'publish both Android runtime variants');
check(
    str_contains($androidBuild, 'RUNTIME_NAME=android-jit-arm64') && str_contains($androidBuild, 'runtime_jit_matches'),
    'download and validate the selected JIT archive',
);
$ios = substr($package, (int) strpos($package, 'for TARGET in ios ios-simulator'));
foreach (['main/streams', 'Zend/Optimizer', 'sapi/embed', 'ext/standard'] as $dir) {
    check(str_contains($ios, "\${ANDROID_PHP}/$dir\"/*.h"), "the iOS archive holds $dir/*.h");
}
