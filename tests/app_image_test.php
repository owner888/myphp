<?php

// AppImage: production PHP bundle compaction (comments & whitespace stripped while preserving exact line numbers and
// #[Attribute] metadata), platform-specific framework pruning, MYPHPAP1 binary encoding/decoding, and mobile native
// binary packaging (`libapp.so` on Android, `__TEXT,__const` on iOS) with zero `.php` source files shipped in release.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\AppImage;
use MyPHP\UI\Reactive\{Observer, Scope};

foreach (['new AVPlayer(url: $url)', 'VideoPlayer(player: $model->lesson)', 'new AVPlayerViewController()', 'use MyPHP\Media\AVPlayer as Movie;'] as $source) {
    check(AppImage::usesMedia($source), 'desktop decoder detection: ' . $source);
}
check(!AppImage::usesMedia('Text("Hello")'), 'ordinary views need no video decoder');

// 1. Line-preserving PHP compaction keeps exact line numbers, #[Attribute] annotations, and Observer closure tracking.
$sample = <<<'PHP'
<?php
declare(strict_types=1);

/**
 * Multi-line docblock on lines 4..6
 */
#[SomeAttribute('keep-me')]
final class SampleBox
{
    public string $title = 'hello'; // inline comment
    public int $clicks = 0;

    public function view(): \Closure
    {
        /* block
           comment */
        return fn() => [
            $this->title,
            fn() => $this->clicks++,
        ];
    }
}
return __LINE__;
PHP;

$compacted = AppImage::compactPhp($sample);
same(substr_count($sample, '
'), substr_count($compacted, '
'), 'compactPhp preserves exact newline count');
check(
    !str_contains($compacted, 'Multi-line docblock')
    && !str_contains($compacted, 'inline comment')
    && !str_contains($compacted, 'block'),
    'comments and docblocks stripped',
);
check(str_contains($compacted, "#[SomeAttribute('keep-me')]"), 'PHP 8 #[Attribute] preserved');
check(strlen($compacted) < strlen($sample), 'compacted source is smaller than raw source');

$tmpFile = sys_get_temp_dir() . '/myphp-appimage-sample-' . getmypid() . '.php';
file_put_contents($tmpFile, $compacted);
$endLine = require $tmpFile;
same(23, $endLine, '__LINE__ matches original source line number');
$box = new \SampleBox();
$scope = new Scope(null);
Observer::run($scope, static fn() => null, $box->view());
$tracked = [];
foreach ($scope->targets() as [$ref, $prop]) {
    $tracked[] = $prop;
}
same(['title'], $tracked, 'Observer tracks outer reactive property and skips nested action closure on compacted file');
@unlink($tmpFile);

// 2. Framework platform pruning removes other OS backends, build tools, C/ObjC sources and .test.ts files.
same(true, AppImage::keepFrameworkFile('Platform/Android/Window.php', 'android'), 'Android keeps Platform/Android');
same(false, AppImage::keepFrameworkFile('Platform/Darwin/Window.php', 'android'), 'Android drops Platform/Darwin');
same(false, AppImage::keepFrameworkFile('Platform/Windows/Window.php', 'android'), 'Android drops Platform/Windows');
same(false, AppImage::keepFrameworkFile('Platform/Linux/Window.php', 'android'), 'Android drops Platform/Linux');
same(false, AppImage::keepFrameworkFile('Platform/iOS/Window.php', 'android'), 'Android drops Platform/iOS');
same(
    false,
    AppImage::keepFrameworkFile('Platform/Android/launcher/myphp_launcher.c', 'android'),
    'C launcher source excluded',
);
same(false, AppImage::keepFrameworkFile('Platform/iOS/launcher/main.m', 'ios'), 'ObjC launcher source excluded');
same(false, AppImage::keepFrameworkFile('Native/bridge.test.ts', 'darwin'), '.test.ts excluded');
same(false, AppImage::keepFrameworkFile('Native/Build/Dmg.php', 'ios'), 'Native/Build/Dmg excluded from runtime');
same(
    true,
    AppImage::keepFrameworkFile('Native/Build/Png.php', 'windows'),
    'Windows keeps Native/Build/Png for Tray/MenuDraw/Clipboard',
);
same(true, AppImage::keepFrameworkFile('Platform/Linux/Keys.php', 'windows'), 'Windows keeps Linux/Keys shared keymap');
same(
    true,
    AppImage::keepFrameworkFile('Platform/Android/Symbols.php', 'linux'),
    'Linux keeps Material Symbols fallback',
);

// 3. Binary MYPHPAP1 encode / decode roundtrip (sorted table, raw DEFLATE + stored small files).
$inputFiles = [
    'z/last.php' => "<?php
return 'last';
",
    'app.php' => str_repeat("<?php // compressible payload
\$x = 'hello world';
", 40),
    'tiny.txt' => 'ok',
    'locales/zh-Hans.json' => '{"hello":"你好"}',
];
$blob = AppImage::encode($inputFiles);
same(AppImage::MAGIC, substr($blob, 0, 8), 'starts with MYPHPAP1 magic');
$decoded = AppImage::decode($blob);
same(
    ['app.php', 'locales/zh-Hans.json', 'tiny.txt', 'z/last.php'],
    array_keys($decoded),
    'entries sorted lexicographically for binary search',
);
same($inputFiles['app.php'], $decoded['app.php'], 'DEFLATE-compressed entry roundtrips byte-for-byte');
same('ok', $decoded['tiny.txt'], 'small stored entry roundtrips byte-for-byte');
same('{"hello":"你好"}', $decoded['locales/zh-Hans.json'], 'UTF-8 JSON entry roundtrips byte-for-byte');

// 4. Mobile blob builder & assembler generation (`libapp.so` ELF / iOS Mach-O).
$root = dirname(__DIR__);
$collision = sys_get_temp_dir() . '/myphp-collision-' . getmypid();
mkdir("$collision/src", 0700, true);
file_put_contents("$collision/main.php", '<?php');
file_put_contents("$collision/src/App.php", '<?php class App {}');
try {
    foreach (['android', 'ios'] as $os) {
        try {
            AppImage::buildMobileBlob($root, $collision, null, $os);
            check(false, "$os must not replace framework sources");
        } catch (\RuntimeException $e) {
            check(str_contains($e->getMessage(), 'collision at src/App.php'), "$os names the conflicting file");
        }
    }
} finally {
    unlink("$collision/src/App.php");
    unlink("$collision/main.php");
    rmdir("$collision/src");
    rmdir($collision);
}
// A project-local Composer install brings a complete SDK next to real app dependencies.
$project = sys_get_temp_dir() . '/myphp-app-sdk-' . bin2hex(random_bytes(6));
$sdk = "$project/vendor/owner888/myphp";
mkdir("$sdk/examples", 0700, true);
mkdir("$sdk/tests");
mkdir(dirname("$project/" . AppImage::COMPOSER_ENTRY), 0700, true);
file_put_contents("$project/" . AppImage::COMPOSER_ENTRY, '<?php throw new Exception("SDK copied");');
file_put_contents("$project/app.php", '<?php');
file_put_contents("$project/vendor/autoload.php", '<?php');
file_put_contents("$sdk/examples/main.php", '<?php');
file_put_contents("$sdk/tests/Headless.php", '<?php');
try {
    foreach (['android', 'ios'] as $os) {
        $map = AppImage::decode(AppImage::buildMobileBlob($root, $project, null, $os));
        same(
            AppImage::compactPhp((string) file_get_contents(AppImage::COMPOSER_LOADER)),
            $map[AppImage::COMPOSER_ENTRY] ?? null,
            "$os: Composer loads the bundled framework instead of a second copy",
        );
        unset($map[AppImage::COMPOSER_ENTRY]);
        check(
            isset($map['src/App.php'], $map['vendor/autoload.php'], $map['app.php'])
            && !preg_grep('~^(?:tests|examples|docs|vendor/owner888/myphp)/~', array_keys($map)),
            "$os: embed only the framework runtime alongside the app and its Composer dependencies",
        );
        unset($map);
    }
    $debug = "$project/build/debug";
    mkdir("$debug/vendor", 0700, true);
    mkdir("$debug/src");
    file_put_contents("$debug/vendor/autoload.php", '<?php');
    file_put_contents("$debug/src/autoload.php", '<?php echo "runtime";');
    AppImage::installComposerEntry($project, $debug);
    same(
        [0, 'runtime'],
        \MyPHP\Native\Build\Cmd::output([PHP_BINARY, "$debug/" . AppImage::COMPOSER_ENTRY]),
        'The Composer entry loads the phone runtime at the bundle root',
    );
} finally {
    removeTree($project);
}
$mobileBlob = AppImage::buildMobileBlob(
    $root,
    "$root/examples/counter-native",
    "$root/examples/counter-native/main.php",
    'android',
);
$mobileMap = AppImage::decode($mobileBlob);
check(
    isset($mobileMap['app.php'])
    && isset($mobileMap['src/autoload.php'])
    && isset($mobileMap['src/Platform/Android/Backend.php']),
    'Android mobile blob holds app.php, autoload.php, and Android backend',
);
check(
    !isset($mobileMap['src/Platform/Darwin/Backend.php']) && !isset($mobileMap['src/Native/Build/Dmg.php']),
    'Android mobile blob prunes Darwin backend and Build tools',
);
check(strlen($mobileBlob) < (3 << 20), sprintf('compressed mobile blob is compact (%d KB)', strlen($mobileBlob) >> 10));

$elfAsm = AppImage::assemblySource('/tmp/app.bin', false);
$machAsm = AppImage::assemblySource('/tmp/app.bin', true);
check(
    str_contains($elfAsm, '.section .rodata') && str_contains($elfAsm, 'myphp_app_blob:'),
    'ELF assembly exports myphp_app_blob in .rodata',
);
check(
    str_contains($machAsm, '.section __TEXT,__const') && str_contains($machAsm, '_myphp_app_blob:'),
    'Mach-O assembly exports _myphp_app_blob in __TEXT,__const',
);

// 5. Release scripts wire `libapp.so` (Android) and `__TEXT,__const` (iOS) while keeping debug hot reload intact.
$androidSh = (string) file_get_contents("$root/scripts/package-android-apk.sh");
check(
    str_contains($androidSh, 'lib/arm64-v8a/libapp.so') && str_contains($androidSh, 'AppImage::buildMobileBlob'),
    'package-android-apk.sh builds libapp.so in release mode',
);
check(
    str_contains($androidSh, 'if [ "${MYPHP_ANDROID_DEBUGGABLE:-}" = "1" ]; then'),
    'package-android-apk.sh preserves source assets in debug mode for myphp run',
);

$activity = (string) file_get_contents("$root/bin/template/android/src/com/owner888/myphp/MyphpActivity.java");
check(
    preg_match('/if \(Build\.VERSION\.SDK_INT >= 33\)\s*\{\s*return new String\(in\.readAllBytes\(\)/', $activity) === 1
    && substr_count($activity, 'in.readAllBytes()') === 1,
    'Android: guard API 33 stream reader',
);
check(
    str_contains($activity, 'readAssetText(in).equals(installed)')
    && str_contains($activity, 'manifest = readAssetText(in);'),
    'Android: both asset metadata readers support API 31',
);

$iosSh = (string) file_get_contents("$root/scripts/package-ios-app.sh");
check(
    str_contains($iosSh, 'MYPHP_IOS_RELEASE') && str_contains($iosSh, '_myphp_app_blob'),
    'package-ios-app.sh links __TEXT,__const app image in release mode',
);
