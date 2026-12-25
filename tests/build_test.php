<?php

// Packaging an app, as `myphp build` does it (the reference implementation's cmd/the reference implementation dmg_test.go,
// cli_test.go, resources_test.go and s3_test.go): the .DS_Store of the
// disk image's window, byte for byte what dmgbuild writes; binary property
// lists as Python's plistlib lays them out; the arguments of codesign and
// hdiutil; Mach-O files and universal binaries; the resources of each
// platform, merged and combined; the icon; S3's signatures and uploads;
// the commands of bin/myphp that run anywhere; and the Linux packages
// (deb_test.go, pkgbuild_test.go): desktop entry, .deb, PKGBUILD.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Codesign, Deb, Dmg, DsStore, Icns, Linux, MachO, Pkgbuild, Png, Resources, S3, Upload};

if (PHP_OS_FAMILY === 'Windows') { // the bundles of macOS and Linux, their links and modes; Windows's build comes with its stage
    echo "  skipped on Windows\n";
    return;
}

function bldDir(): string
{
    $d = sys_get_temp_dir() . '/myphp-build-' . bin2hex(random_bytes(4));
    mkdir($d, 0755, true);
    return $d;
}

/** @param array<string, string> $files */
function bldWrite(string $dir, array $files): void
{
    foreach ($files as $name => $content) {
        @mkdir(dirname("$dir/$name"), 0755, true);
        file_put_contents("$dir/$name", $content);
    }
}

function bldThrows(\Closure $fn): string
{
    try {
        $fn();
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
}

/** The files under $dir, by path: their contents, or "-> target" for links. @return array<string, string> */
function bldFiles(string $dir, string $prefix = ''): array
{
    $out = [];
    foreach (scandir($dir) as $n) {
        if ($n === '.' || $n === '..') {
            continue;
        }
        $p = "$dir/$n";
        if (is_link($p)) {
            $out["$prefix$n"] = '-> ' . readlink($p);
        } elseif (is_dir($p)) {
            $out += bldFiles($p, "$prefix$n/");
        } else {
            $out["$prefix$n"] = (string) file_get_contents($p);
        }
    }
    ksort($out);
    return $out;
}

/** A Mach-O header followed by load commands of the given types: 64-bit little-endian, or 32-bit big-endian as on PowerPC. */
function bldMachO(bool $le, int ...$cmds): string
{
    $n = count($cmds);
    $b = $le
        ? pack('V8', 0xfeedfacf, 0x0100000c, 0, 2, $n, $n * 16, 0, 0)
        : pack('N7', 0xfeedface, 18, 0, 2, $n, $n * 16, 0);
    foreach ($cmds as $c) {
        $b .= $le ? pack('V4', $c, 16, 0, 0) : pack('N4', $c, 16, 0, 0);
    }
    return $b;
}

// The window of the disk image, as dmgbuild's ds_store writes it for the same records.
same(
    file_get_contents(__DIR__ . '/testdata/dmg.DS_Store'),
    DsStore::encodeFile(DsStore::dmgRecords('Hello Demo.app')),
    'the .DS_Store of dmgbuild, byte for byte',
);
// A binary property list, as Python's plistlib.dumps(fmt=FMT_BINARY, sort_keys=True) writes it.
same(
    '62706c6973743030d70102030405060708090a0b0c0d0e55636f756e7454666c6167546c6f6e67546e616d65536f66665473697a6557756e69636f646511012c095f10147878787878787878787878787878787878787878546e6f6e650823406000000000000065006800e9006c006c006f08171d22272c30353d4041585d5e670000000000000101000000000000000f00000000000000000000000000000072',
    bin2hex(DsStore::binaryPlist([
        'flag' => true,
        'off' => false,
        'count' => 300,
        'size' => 128.0,
        'name' => 'none',
        'unicode' => 'héllo',
        'long' => str_repeat('x', 20),
    ])),
    'a binary plist, as plistlib',
);

// The arguments of codesign and hdiutil.
same(['--force', '--deep', '--sign', '-', 'A.app'], Codesign::args('A.app', '-', '', true), 'ad hoc');
same(
    ['--force', '--sign', 'Apple Development: X', '--timestamp=none', '--entitlements', 'e.plist', 'A.app'],
    Codesign::args('A.app', 'Apple Development: X', 'e.plist', true, deep: false),
    'inside-out outer app signing omits --deep so helpers keep their own entitlements',
);
same(
    [
        '--force',
        '--deep',
        '--sign',
        'Developer ID Application: X',
        '--options',
        'runtime',
        '--timestamp',
        '--entitlements',
        'e.plist',
        'A.app',
    ],
    Codesign::args('A.app', 'Developer ID Application: X', 'e.plist', true),
    'production',
);
check(
    !in_array('--timestamp', Codesign::args('A.app', 'Apple Development: X', '', false), true),
    'development builds need no timestamp',
);
// The keychain's identities (security find-identity -v -p codesigning), which sign an app that names none: by what their certificate is for.
$keychain =
    "  1) 0123456789ABCDEF0123456789ABCDEF01234567 \"Apple Development: Ada (AAAAAAAAAA)\"\n  2) 1123456789ABCDEF0123456789ABCDEF01234567 \"Developer ID Application: Ada Ltd (TEAM123456)\"\n"
    . "  3) 2123456789ABCDEF0123456789ABCDEF01234567 \"Mac Developer: Ada (BBBBBBBBBB)\"\n  4) 3123456789ABCDEF0123456789ABCDEF01234567 \"Apple Development: Ada (AAAAAAAAAA)\"\n"
    . "  5) 4123456789ABCDEF0123456789ABCDEF01234567 \"Developer ID Installer: Ada Ltd (TEAM123456)\"\n  6) 5123456789ABCDEF0123456789ABCDEF01234567 \"Apple Distribution: Ada Ltd (TEAM123456)\"\n     6 valid identities found\n";
same(
    [
        ['Apple Development: Ada (AAAAAAAAAA)', 'Mac Developer: Ada (BBBBBBBBBB)'],
        ['Developer ID Application: Ada Ltd (TEAM123456)'],
        [],
    ],
    [
        Codesign::identities($keychain, Codesign::DEVELOPMENT),
        Codesign::identities($keychain, Codesign::DISTRIBUTION),
        Codesign::identities("     0 valid identities found\n", Codesign::DEVELOPMENT),
    ],
    'the identities of a kind: a name once, an installer\'s or the App Store\'s certificate left out, none in an empty keychain',
);
$cli = (string) preg_replace(
    ['/\s+/', '/,\s*\]/'],
    [' ', ']'],
    (string) file_get_contents(dirname(__DIR__) . '/bin/myphp'),
);
check(
    str_contains($cli, "'-sign', \$sign !== '' ? \$sign : macIdentity(Codesign::DEVELOPMENT, 'development'), '-debug'")
    && str_contains($cli, "if (\$sign === '') { \$sign = macIdentity(Codesign::DEVELOPMENT, 'development'); }")
    && str_contains($cli, "macIdentity(Codesign::DISTRIBUTION, 'distribution') : '-'")
    && !str_contains($cli, "'-sign', '-', '-debug'"),
    'an app that names no identity is signed with the keychain\'s: a development certificate when run, a Developer ID when built',
);
foreach ([
    ['-', '', true, ['--force', '--sign', '-', '--preserve-metadata=entitlements']],
    [
        'Developer ID Application: X',
        '',
        true,
        [
            '--force',
            '--sign',
            'Developer ID Application: X',
            '--options',
            'runtime',
            '--timestamp',
            '--preserve-metadata=entitlements',
        ],
    ],
    [
        'Developer ID Application: X',
        'e.plist',
        true,
        [
            '--force',
            '--sign',
            'Developer ID Application: X',
            '--options',
            'runtime',
            '--timestamp',
            '--entitlements',
            'e.plist',
        ],
    ],
    [
        'Apple Development: X',
        '',
        false,
        ['--force', '--sign', 'Apple Development: X', '--timestamp=none', '--preserve-metadata=entitlements'],
    ],
] as [$id, $ent, $prod, $want]) {
    same($want, Codesign::nestedArgs($id, $ent, $prod), "nested code: $id $ent");
}
$args = Dmg::createArgs('My App', 'src', 'rw.dmg');
check(
    !in_array('-size', $args, true) && !in_array('-quiet', $args, true),
    'hdiutil create sizes the image and says why it failed',
);
check(
    Dmg::busy("hdiutil create -ov ...: exit status 1\nhdiutil: create failed - Resource busy"),
    '"Resource busy" is retried',
);
check(
    !Dmg::busy("hdiutil create -ov ...: exit status 1\nhdiutil: create failed - No space left on device"),
    'only busy resources are retried',
);
same(
    '/dev/disk14',
    Dmg::attachedDisk(
        "/dev/disk14         \tGUID_partition_scheme          \t\n/dev/disk14s1       \tApple_HFS                      \t/tmp/x/mnt\n",
    ),
    'the whole disk attached',
);
same(null, Dmg::attachedDisk(''), 'no device');
// Each architecture's disk image is named apart; a universal one is for every Mac.
foreach ([
    'arm64' => 'A-B- C 1.0 arm64.dmg',
    'amd64' => 'A-B- C 1.0 amd64.dmg',
    'universal' => 'A-B- C 1.0.dmg',
] as $arch => $want) {
    same($want, Dmg::fileName('A/B: C', '1.0', $arch), "the disk image for $arch");
}
check(Codesign::isBundle(__DIR__) === false, 'a directory without an extension of code is no bundle');

// Mach-O files: which are code, and signed; universal binaries.
$d = bldDir();
foreach ([
    'thin' => bldMachO(true, 0x19),
    'signed' => bldMachO(true, 0x19, 0x1d),
    'ppc' => bldMachO(false, 0x1d),
    'truncated' => substr(bldMachO(true, 0x19, 0x1d), 0, 40),
    'header' => "\xcf\xfa\xed\xfe\x0c\x00\x00\x01",
    'class' => "\xca\xfe\xba\xbe\x00\x00\x00\x3d",
    'text' => "#!/bin/sh\necho",
    'short' => "\xcf",
] as $name => $bytes) {
    file_put_contents("$d/$name", $bytes);
}
MachO::writeUniversal("$d/fat", "$d/signed", "$d/signed");
MachO::writeUniversal("$d/mixed", "$d/signed", "$d/thin");
foreach ([
    'thin' => [true, false],
    'signed' => [true, true],
    'ppc' => [true, true],
    'truncated' => [true, false],
    'header' => [true, false],
    'fat' => [true, true],
    'mixed' => [true, false],
    'class' => [false, false],
    'text' => [false, false],
    'short' => [false, false],
    'missing' => [false, false],
] as $name => $want) {
    same($want, MachO::read("$d/$name"), "Mach-O $name");
}
file_put_contents("$d/arm", pack('V2', 0xfeedfacf, MachO::CPU_ARM64) . str_repeat("\0", 992));
file_put_contents("$d/amd", pack('V2', 0xfeedfacf, MachO::CPU_AMD64) . str_repeat("\0", 2992));
MachO::writeUniversal("$d/both", "$d/arm", "$d/amd");
$fat = file_get_contents("$d/both");
same([0xcafebabe, 2], array_values(unpack('N2', $fat)), 'a fat header of two');
foreach ([1000, 3000] as $i => $size) {
    [, $off, $sz] = array_values(unpack('N3', $fat, 8 + ($i * 20) + 4));
    check(
        $sz === $size && ($off % (1 << 14)) === 0 && unpack('V', $fat, $off)[1] === 0xfeedfacf,
        "slice $i at $off, $sz bytes",
    );
}
check(bldThrows(fn() => MachO::writeUniversal("$d/x", "$d/missing")) !== '', 'a missing slice');
same(
    ['arm64 code', 'x86_64 code', '', 'universal or 32-bit code'],
    [MachO::kind("$d/arm"), MachO::kind("$d/amd"), MachO::kind("$d/text"), MachO::kind("$d/fat")],
    'what code is',
);

// A micro.sfx takes its payload inside __LINKEDIT, which codesign signs, and its section says where (v1.28): the signature comes off, the segment grows over the payload.
$microSfx = function (bool $section): string {
    $cmds =
        pack('VV', 0x19, 72 + 80)
        . str_pad('__DATA', 16, "\0")
        . pack('PPPPVVVV', 0x4000, 0x4000, 0x1000, 0x1000, 3, 3, 1, 0)
        . str_pad($section ? MachO::MICRO_SECTION : '__data', 16, "\0")
        . str_pad('__DATA', 16, "\0")
        . pack('PPVVVVVVVV', 0x4000, 16, 0x1000, 0, 0, 0, 0, 0, 0, 0)
        . pack('VV', 0x19, 72)
        . str_pad('__LINKEDIT', 16, "\0")
        . pack('PPPPVVVV', 0x8000, 0x4000, 0x2000, 0x1100, 1, 1, 0, 0)
        . pack('VVVV', 0x1d, 16, 0x3000, 0x100);
    $head = pack('V8', 0xfeedfacf, MachO::CPU_ARM64, 0, 2, 3, strlen($cmds), 0, 0) . $cmds;
    return str_pad($head, 0x2000, "\0") . str_repeat('L', 0x1000) . str_repeat('S', 0x100);
};
MachO::embed($microSfx(true), MachO::microPayload('memory_limit=1G', 'PHAR'), "$d/embedded");
$embedded = file_get_contents("$d/embedded");
$payloadAt = 0x3000;
same(
    ["\xfd\xf6\x69\xe6" . pack('N', 15) . 'memory_limit=1G' . 'PHAR', [$payloadAt, $payloadAt + 27]],
    [substr($embedded, $payloadAt), array_values(unpack('J2', $embedded, 0x1000))],
    'the payload after __LINKEDIT\'s data, where the section says',
);
same(
    [2, 0x1000 + 27, 0x4000],
    [unpack('V', $embedded, 16)[1], unpack('P', $embedded, 32 + 152 + 48)[1], unpack('P', $embedded, 32 + 152 + 32)[1]],
    'the signature\'s command gone, __LINKEDIT over the payload',
);
file_put_contents("$d/nosection", $microSfx(false));
same(
    [[true, false], true, false],
    [MachO::read("$d/embedded"), MachO::hasMicroSection("$d/embedded"), MachO::hasMicroSection("$d/nosection")],
    'unsigned, for the bundle\'s signature; a micro.sfx without the section',
);
check(
    str_contains(bldThrows(fn() => MachO::embed($microSfx(false), 'x', "$d/refused")), MachO::MICRO_SECTION)
    && !is_file("$d/refused"),
    'one without the section is refused',
);
check(bldThrows(fn() => MachO::embed(substr($microSfx(true), 0, 100), 'x', "$d/refused"))
!== '', 'a truncated one too');
// The app's phar is copied after the INI, not read: it is as large as the app, and a build held it twice over (a large
// project's ran out of memory). The same bytes as the payload given whole, and no more memory than a piece of it.
file_put_contents("$d/phar", 'PHAR');
MachO::embed($microSfx(true), MachO::microHead('memory_limit=1G'), "$d/streamed", "$d/phar");
same($embedded, file_get_contents("$d/streamed"), 'the phar copied after the INI makes the same executable');
$big = fopen("$d/big", 'wb');
for ($i = 0; $i < 48; $i++) {
    fwrite($big, str_repeat(chr(65 + ($i % 26)), 1 << 20));
}
fclose($big);
$sfx = $microSfx(true);
memory_reset_peak_usage();
$memWas = memory_get_usage();
MachO::embed($sfx, MachO::microHead('memory_limit=1G'), "$d/large", "$d/big");
check((memory_get_peak_usage() - $memWas) < (8 << 20), sprintf(
    'a 48 MB phar embedded in %.1f MB of memory',
    (memory_get_peak_usage() - $memWas) / 1048576,
));
$large = fopen("$d/large", 'rb');
fseek($large, -4, SEEK_END);
$tail = fread($large, 4);
fclose($large);
same([0x3000 + 23 + (48 << 20), 'VVVV'], [filesize("$d/large"), $tail], 'all of it there, to its end');
same(
    [$payloadAt, $payloadAt + 23 + (48 << 20)],
    array_values(unpack('J2', (string) file_get_contents("$d/large", false, null, 0x1000, 16))),
    'and the section saying so',
);
@unlink("$d/big");
@unlink("$d/large");
// An app's main executable takes a UUID of its own: micro.sfx's is the same in every app made of it, and macOS tells
// programs apart by it (local network privacy showed an app the system's general text for its declared description).
$withUuid = function (string $uuid): string {
    $cmds =
        pack('VV', 0x19, 72)
        . str_pad('__TEXT', 16, "\0")
        . pack('PPPPVVVV', 0, 0x1000, 0, 0x1000, 5, 5, 0, 0)
        . pack('VV', 0x1b, 24)
        . $uuid;
    return (
        str_pad(pack('V8', 0xfeedfacf, MachO::CPU_ARM64, 0, 2, 2, strlen($cmds), 0, 0) . $cmds, 0x1000, "\0") . 'CODE'
    );
};
$sfxUuid = hex2bin('24347023dd083d51a8fff35c31a87404');
foreach (['one', 'again', 'other'] as $name) {
    file_put_contents("$d/uuid-$name", $withUuid($sfxUuid));
}
file_put_contents("$d/uuid-changed", substr($withUuid($sfxUuid), 0, -4) . 'EDIT');
file_put_contents("$d/uuid-runtime", $withUuid(str_repeat("\x11", 16)));
$own = MachO::setAppUuid("$d/uuid-one", 'com.example.one');
$made = file_get_contents("$d/uuid-one");
same(
    [
        strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(substr($made, 32 + 72 + 8, 16)), 4))),
        1,
        substr_replace($withUuid($sfxUuid), '', 32 + 72 + 8, 16),
    ],
    [
        $own,
        preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-8[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', $own),
        substr_replace($made, '', 32 + 72 + 8, 16),
    ],
    'the executable\'s UUID is replaced by a version 8 UUID, and nothing else in it changes',
);
same(
    [$own, true, true, true],
    [
        MachO::setAppUuid("$d/uuid-again", 'com.example.one'),
        MachO::setAppUuid("$d/uuid-other", 'com.example.other') !== $own,
        MachO::setAppUuid("$d/uuid-runtime", 'com.example.one') !== $own,
        MachO::setAppUuid("$d/uuid-changed", 'com.example.one') !== $own,
    ],
    'the same for the same build of an app, another for another app, from another micro.sfx, and once the app\'s files change, as the linker\'s is a hash of the built code',
);
file_put_contents("$d/uuid-none", $microSfx(true));
check(
    str_contains(bldThrows(fn() => MachO::setAppUuid("$d/uuid-none", 'com.example.one')), 'has no UUID')
    && str_contains(bldThrows(fn() => MachO::setAppUuid("$d/phar", 'com.example.one')), 'not a 64-bit Mach-O'),
    'an executable without a UUID, or a file that is none, is refused',
);
preg_match('/^function buildMicroLauncher\(.*?^}/ms', (string) file_get_contents(__DIR__ . '/../bin/myphp'), $m);
check(
    preg_match('/MachO::embed\(.*?MachO::setAppUuid\(\$out, \$identifier\);/s', $m[0] ?? '') === 1
    && str_contains(
        (string) preg_replace(['/\s+/', '/,\s*\)/'], [' ', ')'], (string) file_get_contents(__DIR__ . '/../bin/myphp')),
        "\$opts['micro'], \$c['identifier']);",
    ),
    'a macOS app\'s static launcher takes it right after the payload, before the bundle is signed, from the app\'s identifier',
);
$cli = (string) file_get_contents(__DIR__ . '/../bin/myphp');
check(
    str_contains($cli, "const SPC_VERSION = '3.0.0';") && !str_contains($cli, 'SPC_NIGHTLY'),
    'source runtime builds pin the StaticPHP release',
);
check(
    str_contains($cli, 'SPC_TARGET=native-native-gnu.2.17') && !str_contains($cli, 'SPC_LIBC=glibc'),
    'v3 Linux builds use a glibc Zig target for FFI',
);
check(
    str_contains($cli, "putenv('SPC_TARGET=aarch64-linux-gnu.2.17')")
    && str_contains($cli, "putenv('SPC_COMPILER_EXTRA=-mcpu=baseline')")
    && str_contains($cli, "\$build .= '-armv8a'")
    && str_contains($cli, 'defined(__ARM_FEATURE_SVE)'),
    'Linux ARM64 compiles all packages for the baseline in a separate buildroot, not the CI CPU',
);
check(
    str_contains($cli, "'build:php-micro', MICRO_EXTENSIONS") && str_contains($cli, 'patchMicro($build);'),
    'v3 micro build preserves the macOS signing patch',
);
foreach (['buildMicroLauncher', 'buildLinuxMicroLauncher'] as $fn) {
    preg_match('/^function ' . $fn . '\(.*?^}/ms', $cli, $m);
    check(str_contains($m[0] ?? '', 'MachO::microHead(microIni())'), "$fn uses the same embedded INI");
}
foreach (['appPhar', 'buildMicroLauncher', 'buildLinuxMicroLauncher'] as $fn) {
    preg_match('/^function ' . $fn . '\(.*?^}/ms', $cli, $m);
    check(
        ($m[0] ?? '') !== '' && !preg_match('/file_get_contents\(\$phar|microPayload\(/', $m[0]),
        "$fn does not read the app's phar into memory",
    );
}

// Resources: the directory's entries, the listed ones under their names, hidden files left out, links inside kept.
$p = bldDir();
bldWrite($p, [
    'resources/icon.png' => 'png',
    'resources/data/words.txt' => 'hello',
    'resources/data/.DS_Store' => 'junk',
    'resources/.gitkeep' => '',
    'legal/NOTICE.txt' => 'notice',
    'vendor/models/tiny.bin' => 'model',
    'vendor/models/sub/more.bin' => 'more',
    'resources/bin/tool' => "#!/bin/sh\n",
]);
chmod("$p/resources/bin/tool", 0755);
symlink('data/words.txt', "$p/resources/words");
symlink('words.txt', "$p/resources/data/alias");
$list = Resources::collect(
    $p,
    'myphp.json',
    ['legal/NOTICE.txt', 'vendor/models'],
    'darwin',
    'arm64',
    [],
    Resources::reserved(false),
);
same(
    ['bin', 'data', 'icon.png', 'words', 'NOTICE.txt', 'models'],
    array_column($list, 'name'),
    'the resources, in order',
);
$out = bldDir();
Resources::copy($list, $out);
$got = bldFiles($out);
same(
    [
        'NOTICE.txt' => 'notice',
        'bin/tool' => "#!/bin/sh\n",
        'data/alias' => '-> words.txt',
        'data/words.txt' => 'hello',
        'icon.png' => 'png',
        'models/sub/more.bin' => 'more',
        'models/tiny.bin' => 'model',
        'words' => 'hello',
    ],
    $got,
    'copied: a listed link as a file, a link inside as a link, no hidden files',
);
check((fileperms("$out/bin/tool") & 0111) !== 0, 'bin/tool keeps its executable bit');
check(
    str_contains(bldThrows(fn() => Resources::copy($list, "$p/vendor/models/out")), 'contains the directory'),
    'copying a resource into itself',
);
foreach ([
    [['resources'], [], 'always included'],
    [['./resources/'], [], 'always included'],
    [['missing.txt'], [], 'missing.txt'],
    [['legal/NOTICE.txt', 'other/notice.txt'], [], 'would both be installed as notice.txt'],
    [['vendor/data'], [], 'would both be installed as data'],
    [[], ['ICON.PNG'], "would replace the app's own ICON.PNG"],
] as [$listed, $reserved, $want]) {
    bldWrite($p, ['other/notice.txt' => '', 'vendor/data/x' => '']);
    check(
        str_contains(bldThrows(fn() => Resources::collect(
            $p,
            'myphp.json',
            $listed,
            'linux',
            'amd64',
            [],
            $reserved,
        )), $want),
        "refused: $want",
    );
}
$empty = bldDir();
same([], Resources::collect($empty, 'myphp.json', [], 'darwin', 'arm64'), 'no resources at all');
file_put_contents("$empty/resources", 'not a directory');
check(bldThrows(fn() => Resources::collect($empty, 'myphp.json', [], 'darwin', 'arm64')) !== '', 'a resources file');
same(['AppIcon.icns'], Resources::reserved(false), 'the bundle keeps its icon');
same(['AppIcon.icns', 'Assets.car'], Resources::reserved(true), 'and its asset catalog');

// Platform directories: each app ships its own.
$p = bldDir();
bldWrite($p, [
    'legal/NOTICE.txt' => 'notice',
    'resources/data/words.txt' => 'hello',
    'resources/bin/tool' => 'tool',
    'resources/windows-icons/tray.ico' => 'not a platform directory',
    'resources/darwin/bin/helper' => 'darwin helper',
    'resources/darwin-arm64/bin/server' => 'darwin arm64 server',
    'resources/darwin-amd64/bin/server' => 'darwin amd64 server',
    'resources/darwin-universal/fat.txt' => 'universal apps only',
    'resources/linux-amd64/bin/server' => 'linux amd64 server',
    'resources/linux-amd64/.hidden' => '',
    'resources/linux-arm64/lib/libx.so' => 'linux arm64 library',
    'resources/windows/bin/.keep' => '',
    'resources/windows-amd64/bin/server.exe' => 'windows amd64 server',
    'resources/android/data/android.txt' => 'android',
    'resources/android-arm64/bin/helper' => 'android helper',
    'resources/ios-arm64/bin/helper' => 'ios helper',
]);
$shared = [
    'NOTICE.txt' => 'notice',
    'bin/tool' => 'tool',
    'data/words.txt' => 'hello',
    'windows-icons/tray.ico' => 'not a platform directory',
];
foreach ([
    ['darwin', 'arm64', ['bin/helper' => 'darwin helper', 'bin/server' => 'darwin arm64 server']],
    ['darwin', 'amd64', ['bin/helper' => 'darwin helper', 'bin/server' => 'darwin amd64 server']],
    ['linux', 'amd64', ['bin/server' => 'linux amd64 server']],
    ['linux', 'arm64', ['lib/libx.so' => 'linux arm64 library']],
    ['linux', 'riscv64', []],
    ['android', 'arm64', ['data/android.txt' => 'android', 'bin/helper' => 'android helper']],
    ['ios', 'arm64', ['bin/helper' => 'ios helper']],
] as [$os, $arch, $want]) {
    $out = bldDir();
    Resources::copy(Resources::collect($p, 'myphp.json', ['legal/NOTICE.txt'], $os, $arch), $out);
    $want += $shared;
    ksort($want);
    same($want, bldFiles($out), "the resources of $os/$arch");
}
foreach ([
    'linux/riscv64' => 'linux-amd64',
    'windows/arm64' => 'windows-amd64',
    'linux/amd64' => '',
    'darwin/arm64' => '',
    'darwin/universal' => '',
    'freebsd/amd64' => '',
] as $platform => $want) {
    [$os, $arch] = explode('/', $platform);
    same($want, Resources::otherArch($p, $os, $arch), "another architecture's resources than $platform's");
}
foreach ([
    [
        ['resources/bin/server' => '', 'resources/linux-amd64/bin/server' => ''],
        'resources/bin/server and resources/linux-amd64/bin/server would both be installed as bin/server',
    ],
    [
        ['resources/linux/x' => '', 'resources/linux-amd64/x' => ''],
        'resources/linux/x and resources/linux-amd64/x would both be installed as x',
    ],
    [
        ['resources/Bin/tool' => '', 'resources/linux-amd64/bin/server' => ''],
        'resources/Bin and resources/linux-amd64/bin would both be installed as bin',
    ],
    [
        ['resources/bin' => 'a file', 'resources/linux/bin/server' => ''],
        'resources/bin and resources/linux/bin would both be installed as bin',
    ],
    [['resources/linux' => 'a file'], 'resources/linux is not a directory'],
    [
        ['resources/darwin-x64/server' => ''],
        'resources/darwin-x64 would ship to every platform: name the resources of one platform after its system and architecture, as in resources/darwin-amd64',
    ],
    [['resources/macos/x' => ''], 'as in resources/darwin'],
    [['resources/Linux-ARM64/x' => ''], 'as in resources/linux-arm64'],
    [['resources/win32-x64/x' => ''], 'as in resources/windows-amd64'],
    [['resources/linux-x86_64/x' => ''], 'as in resources/linux-amd64'],
] as [$files, $want]) {
    $q = bldDir();
    bldWrite($q, $files);
    check(
        str_contains(bldThrows(fn() => Resources::collect($q, 'myphp.json', [], 'linux', 'amd64')), $want),
        "refused: $want",
    );
}
foreach (['mac', 'win', 'js', 'windows-icons', 'linux-', 'darwin-universe'] as $name) {
    check(
        Resources::platformDirTypo($name) === '' && Resources::platformDir($name) === null,
        "$name ships to every platform",
    );
}

// A universal app: identical files and links once, arm64 and x86_64 code as universal binaries.
$arm = bldMachO(true, 0x19);
$amd = substr_replace($arm, pack('V', MachO::CPU_AMD64), 4, 4);
$p = bldDir();
bldWrite($p, [
    'resources/bin/tool' => 'tool',
    'resources/darwin/any.txt' => 'any',
    'resources/darwin-universal/fat.txt' => 'fat',
    'resources/darwin-arm64/bin/server' => $arm,
    'resources/darwin-amd64/bin/server' => $amd,
    'resources/darwin-arm64/share/data.txt' => 'same',
    'resources/darwin-amd64/share/data.txt' => 'same',
    'resources/darwin-arm64/Helper.app/Contents/MacOS/Helper' => $arm,
    'resources/darwin-amd64/Helper.app/Contents/MacOS/Helper' => $amd,
    'resources/darwin-arm64/Helper.app/Contents/Info.plist' => 'plist',
    'resources/darwin-amd64/Helper.app/Contents/Info.plist' => 'plist',
]);
chmod("$p/resources/darwin-arm64/bin/server", 0755);
symlink('server', "$p/resources/darwin-arm64/bin/current");
symlink('server', "$p/resources/darwin-amd64/bin/current");
$out = bldDir();
Resources::copy(Resources::collect($p, 'myphp.json', [], 'darwin', 'universal'), $out);
$got = bldFiles($out);
foreach ([
    'bin/tool' => 'tool',
    'any.txt' => 'any',
    'fat.txt' => 'fat',
    'share/data.txt' => 'same',
    'Helper.app/Contents/Info.plist' => 'plist',
    'bin/current' => '-> server',
] as $name => $want) {
    same($want, $got[$name] ?? null, "universal: $name");
}
foreach (['bin/server', 'Helper.app/Contents/MacOS/Helper'] as $name) {
    $fat = $got[$name];
    $cpus = [];
    $data = [];
    for ($i = 0, $n = unpack('N', $fat, 4)[1]; $i < $n; $i++) {
        [$cpu, , $off, $size] = array_values(unpack('N4', $fat, 8 + (20 * $i)));
        $cpus[] = $cpu;
        $data[] = substr($fat, $off, $size);
    }
    same(
        [[MachO::CPU_ARM64, MachO::CPU_AMD64], $arm, $amd],
        [$cpus, $data[0], $data[1]],
        "a universal binary of $name",
    );
}
same(0755, fileperms("$out/bin/server") & 0777, 'with the permissions of the arm64 one');
$out = bldDir();
Resources::copy(Resources::collect($p, 'myphp.json', [], 'darwin', 'arm64'), $out);
$got = bldFiles($out);
check(
    $got['bin/server'] === $arm && !isset($got['fat.txt']) && $got['any.txt'] === 'any',
    'darwin/arm64 gets its own files as they are',
);
foreach ([
    [
        ['resources/darwin-arm64/data.txt' => 'a', 'resources/darwin-amd64/data.txt' => 'b'],
        [],
        'resources/darwin-arm64/data.txt and resources/darwin-amd64/data.txt differ: a universal app holds one of them (files for both architectures go in resources/darwin)',
    ],
    [
        ['resources/darwin-arm64/bin/only' => '', 'resources/darwin-amd64/bin/x' => ''],
        [],
        'resources/darwin-arm64/bin/only has no counterpart in resources/darwin-amd64/bin to make a universal app with',
    ],
    [
        ['resources/darwin-arm64/x' => '', 'resources/darwin-amd64/x' => '', 'resources/darwin-amd64/y' => ''],
        [],
        'resources/darwin-amd64/y has no counterpart in resources/darwin-arm64 ',
    ],
    [
        ['resources/darwin-arm64/x' => ''],
        [],
        'a universal app combines resources/darwin-arm64 with resources/darwin-amd64, which does not exist',
    ],
    [
        ['resources/darwin-amd64/x' => ''],
        [],
        'a universal app combines resources/darwin-amd64 with resources/darwin-arm64, which does not exist',
    ],
    [
        ['resources/darwin-arm64/server' => $arm, 'resources/darwin-amd64/server' => bldMachO(true, 0x19, 0x1d)],
        [],
        'cannot make a universal binary of resources/darwin-arm64/server (arm64 code) and resources/darwin-amd64/server (arm64 code): it takes arm64 and x86_64 code',
    ],
    [
        ['resources/darwin-arm64/server' => $amd, 'resources/darwin-amd64/server' => $arm],
        [],
        '(x86_64 code) and resources/darwin-amd64/server (arm64 code): it takes',
    ],
    [
        ['resources/darwin-arm64/server' => $arm, 'resources/darwin-amd64/server' => '#!/bin/sh'],
        [],
        '(arm64 code) and resources/darwin-amd64/server (not code)',
    ],
    [
        ['resources/darwin-arm64/x/y' => '', 'resources/darwin-amd64/x' => ''],
        [],
        'resources/darwin-arm64/x and resources/darwin-amd64/x differ',
    ],
    [
        [
            'resources/darwin/bin/server' => '',
            'resources/darwin-arm64/bin/server' => $arm,
            'resources/darwin-amd64/bin/server' => $amd,
        ],
        [],
        'resources/darwin/bin/server and resources/darwin-arm64/bin/server would both be installed as bin/server',
    ],
    [
        ['resources/darwin-arm64/bin/a' => '', 'resources/darwin-amd64/bin/a' => ''],
        ['resources/darwin-arm64/bin/l' => 'a', 'resources/darwin-amd64/bin/l' => 'b'],
        'resources/darwin-arm64/bin/l and resources/darwin-amd64/bin/l differ',
    ],
] as [$files, $links, $want]) {
    $q = bldDir();
    bldWrite($q, $files);
    foreach ($links as $name => $target) {
        symlink($target, "$q/$name");
    }
    check(
        str_contains(bldThrows(fn() => Resources::collect($q, 'myphp.json', [], 'darwin', 'universal')), $want),
        "universal refused: $want",
    );
}
// The native libraries of a universal app combine as the resources do.
$q = bldDir();
bldWrite($q, ['natives/arm/libx.dylib' => $arm, 'natives/amd/libx.dylib' => $amd]);
$list = Resources::collect($q, 'myphp.json', [], 'darwin', 'universal', [[
    'libx.dylib',
    "$q/natives/arm/libx.dylib",
    "$q/natives/amd/libx.dylib",
]]);
same(
    [[
        'name' => 'libx.dylib',
        'src' => "$q/natives/arm/libx.dylib",
        'nested' => false,
        'lipo' => "$q/natives/amd/libx.dylib",
    ]],
    $list,
    'a native library of both architectures',
);
// An app of MyPHP\Data models ships the SQLite plugin's library, which they are stored through (natives()).
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../bin/myphp'),
        "\$plugin === 'Sqlite' && str_contains(\$sources, 'MyPHP\\\\Data\\\\')",
    ),
    'MyPHP\Data counts as using the SQLite plugin',
);

// The icon: the sizes macOS expects, each a PNG of its size, scaled as the reference implementation's resize scales them.
$px = '';
for ($y = 0; $y < 64; $y++) {
    for ($x = 0; $x < 64; $x++) {
        $px .= $x < 32 ? "\x80\x40\x20\x80" : "\x00\x00\x00\x00"; // premultiplied (255, 128, 64) at half, then clear
    }
}
$icns = Icns::fromPixels(64, 64, $px);
same(['icns', strlen($icns)], [substr($icns, 0, 4), unpack('N', $icns, 4)[1]], 'the icns header');
$kinds = [];
for ($off = 8; $off < strlen($icns); $off += $size) {
    $kind = substr($icns, $off, 4);
    $size = unpack('N', $icns, $off + 4)[1];
    $png = substr($icns, $off + 8, $size - 8);
    $kinds[$kind] = unpack('N', $png, 16)[1];
    if ($kind === 'ic11') { // 32 pixels from 64: two by two averaged
        $idat = substr($png, 33 + 8, unpack('N', $png, 33)[1]);
        $raw = gzuncompress($idat);
        same(
            [0, 255, 128, 64, 128],
            array_values(unpack('C5', $raw)),
            'a pixel of the opaque half, averaged and unpremultiplied',
        );
        same([0, 0, 0, 0], array_values(unpack('C4', $raw, 1 + (31 * 4))), 'and of the clear half');
    }
}
same(
    [
        'ic11' => 32,
        'ic12' => 64,
        'ic07' => 128,
        'ic13' => 256,
        'ic08' => 256,
        'ic14' => 512,
        'ic09' => 512,
        'ic10' => 1024,
    ],
    $kinds,
    'every entry a PNG of its size, without icp4 and icp5',
);
$icon = Icns::defaultIcon();
same(
    'icns',
    substr(Icns::fromPng(Icns::png(64, str_repeat("\x10\x20\x30\xff", 64 * 64))), 0, 4),
    'Icns::fromPng decodes in PHP on every platform',
);
same(
    ["\x89PNG\r\n\x1a\n", 1024, 1024],
    [substr($icon, 0, 8), unpack('N', $icon, 16)[1], unpack('N', $icon, 20)[1]],
    'the icon myphp init gives',
);

// S3: the PUT Object example of the Signature Version 4 documentation, the URLs of buckets.
$s3 = S3::with(
    'examplebucket',
    'us-east-1',
    'https://s3.amazonaws.com',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
);
[$url, $host, $path] = $s3->objectURL('test$file.text');
same(
    ['https://examplebucket.s3.amazonaws.com/test%24file.text', 'examplebucket.s3.amazonaws.com', '/test%24file.text'],
    [$url, $host, $path],
    'a virtual-hosted URL',
);
$signed = $s3->sign(
    $host,
    $path,
    ['Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'X-Amz-Storage-Class' => 'REDUCED_REDUNDANCY'],
    hash('sha256', 'Welcome to Amazon S3.'),
    gmmktime(0, 0, 0, 5, 24, 2013),
);
same(
    'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class, Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
    $signed['Authorization'],
    'the signature of the documentation',
);
$env = fn(array $vars) => array_walk($vars, fn($v, $k) => putenv($v === null ? $k : "$k=$v"));
$env([
    'AWS_ACCESS_KEY_ID' => 'id',
    'AWS_SECRET_ACCESS_KEY' => 'secret',
    'AWS_REGION' => '',
    'AWS_DEFAULT_REGION' => 'eu-west-1',
    'AWS_SESSION_TOKEN' => null,
]);
foreach ([
    [
        ['bucket' => 'downloads', 'prefix' => '/my-app/'],
        'https://downloads.s3.eu-west-1.amazonaws.com/my-app/My%20App%201.2.0.dmg',
    ],
    [
        ['bucket' => 'dl.example.com', 'region' => 'us-west-2'],
        'https://s3.us-west-2.amazonaws.com/dl.example.com/My%20App%201.2.0.dmg',
    ],
    [
        ['bucket' => 'downloads', 'endpoint' => 'https://acc.r2.cloudflarestorage.com/'],
        'https://acc.r2.cloudflarestorage.com/downloads/My%20App%201.2.0.dmg',
    ],
    [
        ['bucket' => 'downloads', 'endpoint' => 'https://oss-cn-hangzhou.aliyuncs.com', 'pathStyle' => false],
        'https://downloads.oss-cn-hangzhou.aliyuncs.com/My%20App%201.2.0.dmg',
    ],
] as [$cfg, $want]) {
    $c = S3::client($cfg);
    same($want, $c->objectURL($c->key('My App 1.2.0.dmg'))[0], 'the URL of ' . json_encode($cfg));
}
$env(['AWS_SECRET_ACCESS_KEY' => '']);
check(
    str_contains(bldThrows(fn() => S3::client(['bucket' => 'downloads'])), 'AWS_SECRET_ACCESS_KEY'),
    'no upload without credentials',
);

// Uploads to a bucket: the files, then the manifests; their types; S3's errors.
$env([
    'AWS_ACCESS_KEY_ID' => 'id',
    'AWS_SECRET_ACCESS_KEY' => 'secret',
    'AWS_SESSION_TOKEN' => 'token',
    'AWS_DEFAULT_REGION' => null,
]);
$www = bldDir();
$log = "$www/put.log";
file_put_contents("$www/router.php", <<<'PHP'
<?php
$body = file_get_contents('php://input');
$h = getallheaders();
$path = $_SERVER['REQUEST_URI'];
$ok = $_SERVER['REQUEST_METHOD'] === 'PUT' && ($h['X-Amz-Content-Sha256'] ?? '') === hash('sha256', $body) && ($h['X-Amz-Security-Token'] ?? '') === 'token'
    && str_starts_with($h['Authorization'] ?? '', 'AWS4-HMAC-SHA256 Credential=id/') && (int)($h['Content-Length'] ?? -1) === strlen($body);
if (str_contains($path, 'denied')) {
    http_response_code(403);
    echo '<?xml version="1.0" encoding="UTF-8"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>';
    return;
}
if (str_contains($path, 'elsewhere')) {
    header('Location: /moved');
    header('X-Amz-Bucket-Region: eu-west-1');
    http_response_code(301);
    return;
}
file_put_contents(getenv('PUT_LOG'), json_encode([$path, $h['Content-Type'] ?? '', $h['Cache-Control'] ?? '', $ok]) . "\n", FILE_APPEND);
PHP);
$port = 20000 + random_int(0, 20000);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", "$www/router.php"],
    [0 => ['file', DEVNULL, 'r'], 1 => ['file', DEVNULL, 'w'], 2 => ['file', DEVNULL, 'w']],
    $pipes,
    $www,
    ['PUT_LOG' => $log],
);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100_000);
}
$dist = bldDir();
$artifacts = [];
foreach ([
    'update-darwin-arm64.json',
    'App 1.2.0.dmg',
    'app-1.2.0-darwin-arm64.tar.gz',
    'app-1.1.0-to-1.2.0-darwin-arm64.delta',
    'App.app',
    'notes.txt',
] as $name) {
    $name === 'App.app' ? mkdir("$dist/$name") : file_put_contents("$dist/$name", $name);
    $artifacts[] = "$dist/$name";
}
$c = [
    'updates' => [
        'url' => 'https://dl.example.com/app',
        's3' => ['bucket' => 'downloads', 'prefix' => 'app', 'endpoint' => "http://127.0.0.1:$port"],
    ],
];
$said = [];
Upload::publish($c, '1.2.0', $artifacts, '', 'myphp/test', 'myphp.json', function (string $l) use (&$said) {
    $said[] = $l;
});
same(
    [
        ['/downloads/app/App%201.2.0.dmg',                       'application/x-apple-diskimage', '',         true],
        ['/downloads/app/app-1.2.0-darwin-arm64.tar.gz',         'application/gzip',              '',         true],
        ['/downloads/app/app-1.1.0-to-1.2.0-darwin-arm64.delta', 'application/octet-stream',      '',         true],
        ['/downloads/app/update-darwin-arm64.json',              'application/json',              'no-cache', true],
    ],
    array_map(fn($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES)),
    'uploaded, signed, the manifest last',
);
same('Uploaded to s3://downloads/app, which https://dl.example.com/app serves', end($said), 'and said where');
$c['updates']['s3']['prefix'] = 'denied';
check(
    str_contains(bldThrows(fn() => Upload::publish(
        $c,
        '1.2.0',
        $artifacts,
        '',
        'myphp/test',
        'myphp.json',
        fn() => null,
    )), 'AccessDenied: Access Denied'),
    'S3 says why',
);
$c['updates']['s3']['prefix'] = 'elsewhere';
$e = bldThrows(fn() => Upload::publish($c, '1.2.0', $artifacts, '', 'myphp/test', 'myphp.json', fn() => null));
check(
    str_contains($e, '301 Moved Permanently (the bucket is in eu-west-1: set updates.s3.region)'),
    'a bucket in another region: ' . $e,
);
proc_terminate($server);
proc_close($server);
check(
    str_contains(bldThrows(fn() => Upload::uploads(["$dist/App.app", "$dist/notes.txt"])), 'nothing to upload'),
    'nothing to upload',
);
check(
    str_contains(bldThrows(fn() => Upload::check(['updates' => [
        'url' => 'https://x.example',
    ]], 'myphp.json')), 'needs updates.github or updates.s3'),
    '-upload needs somewhere to go',
);
$env([
    'AWS_ACCESS_KEY_ID' => null,
    'AWS_SECRET_ACCESS_KEY' => null,
    'AWS_SESSION_TOKEN' => null,
    'AWS_DEFAULT_REGION' => null,
    'AWS_REGION' => null,
]);

// The commands of bin/myphp that run anywhere.
$myphp = fn(string ...$args): array => (function () use ($args): array {
    $p = proc_open(
        [PHP_BINARY, '-d', 'ffi.enable=1', dirname(__DIR__) . '/bin/myphp', ...$args],
        [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
})();
[$code, $out] = $myphp('version');
same([0, true], [$code, str_starts_with($out, 'myphp ')], 'myphp version');
[$code, $out] = $myphp('frobnicate');
same([2, true], [$code, str_contains($out, 'unknown command "frobnicate"')], 'an unknown command');
[$code, $out] = $myphp('build', '-h');
same([0, true], [$code, str_contains($out, '-skip-notarize')], 'a command\'s flags');
$root = bldDir();
[$code, $out] = $myphp('init', '-name', 'My "Demo" App', "$root/demo");
check($code === 0 && str_contains($out, 'Created My "Demo" App.'), 'myphp init: ' . $out);
$cfg = json_decode(file_get_contents("$root/demo/myphp.json"), true);
same(
    ['My "Demo" App', 'com.example.mydemoapp', '0.1.0', 'app.php', 'build'],
    [$cfg['name'], $cfg['identifier'], $cfg['version'], $cfg['entry'], $cfg['out']],
    'its configuration',
);
check(
    str_contains(file_get_contents("$root/demo/app.php"), "App::setName('My \"Demo\" App');"),
    'its name in the PHP it writes',
);
same("\x89PNG", substr(file_get_contents("$root/demo/resources/icon.png"), 0, 4), 'its icon');
check(!is_dir("$root/demo/.agents"), 'init keeps the project clean without copying .agents/ into it');
[$code, $out] = $myphp('init', "$root/demo");
check($code !== 0 && str_contains($out, 'is not empty'), 'not into a project');
same(
    [null, true],
    [$cfg['framework'] ?? null, is_string($cfg['myphp'] ?? null)],
    'which names the MyPHP it needs, not where this machine has it',
);
$p = proc_open(
    [PHP_BINARY, '-d', 'ffi.enable=1', "$root/demo/tests/ui_test.php"],
    [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    "$root/demo",
    ['MYPHP_HOME' => dirname(__DIR__)] + getenv(),
); // as myphp test runs it (tests/test_command_test.php)
$lines = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check(
    is_file("$root/demo/src/Counter.php") && proc_close($p) === 0,
    'its state in src/, and its headless test, which passes: ' . $lines,
);

// The Info.plist: what myphp.json says, the documents and URL schemes, the production flag, and the app's own keys, which win.
$c = [
    'name' => 'A & B',
    'identifier' => 'com.example.ab',
    'version' => '1.2.3',
    'copyright' => '© Us',
    'urlSchemes' => ['ab'],
    'fileAssociations' => [
        ['ext' => ['md', 'markdown'], 'name' => 'Markdown Document', 'mimeType' => 'text/markdown'],
        ['ext' => ['txt'], 'role' => 'Viewer'],
    ],
    'macos' => [
        'minimumSystemVersion' => '12.0',
        'infoPlist' => ['NSCameraUsageDescription' => 'Scan documents.', 'LSMinimumSystemVersion' => '13.0'],
    ],
];
$xml = \MyPHP\Native\Build\Bundle::xml(\MyPHP\Native\Build\Bundle::infoPlist(
    $c,
    'A & B',
    true,
    false,
    [],
    ['MyPHPUpdateFeed' => 'https://x.example/update-darwin-arm64.json'],
    true,
));
foreach ([
    '<string>A &amp; B</string>',
    "<key>CFBundleIdentifier</key>\n\t<string>com.example.ab</string>",
    "<key>CFBundleIconFile</key>\n\t<string>AppIcon.icns</string>",
    '<key>CFBundleURLSchemes</key>',
    '<string>ab</string>',
    "<key>NSHumanReadableCopyright</key>\n\t<string>© Us</string>",
    "<key>MyPHPProduction</key>\n\t<true/>",
    "<key>LSMinimumSystemVersion</key>\n\t<string>13.0</string>",
    '<string>Scan documents.</string>',
    '<string>Markdown Document</string>',
    '<string>text/markdown</string>',
    '<string>TXT file</string>',
    '<string>Viewer</string>',
    '<key>MyPHPUpdateFeed</key>',
    "<key>NSSupportsAutomaticGraphicsSwitching</key>\n\t<true/>",
] as $want) {
    check(str_contains($xml, $want), "Info.plist has $want");
}
$plist = \MyPHP\Native\Plist::parse($xml);
same([true, null], [$plist['MyPHPProduction'], $plist['CFBundleIconName'] ?? null], 'it parses back');
check(
    !isset(\MyPHP\Native\Build\Bundle::infoPlist($c, 'A', false, true, [], [], false)['MyPHPProduction']),
    'a -debug build is no production build',
);
same(
    'AppIcon',
    \MyPHP\Native\Build\Bundle::infoPlist($c, 'A', false, true, [], [], false)['CFBundleIconName'],
    'the icon of an asset catalog',
);

// The steps that run macOS's tools, with stand-ins that log what they are asked: a disk image notarized, a draft release, a build.
$stub = bldDir();
$stubLog = "$stub/log";
foreach ([
    'ditto' => 'cp -R "$2" "$3"',
    'hdiutil' => 'case "$1" in create|convert) for a; do last=$a; done; : > "$last";; attach) printf "/dev/disk9\tGUID_partition_scheme\t\n/dev/disk9s1\tApple_HFS\t/x\n";; esac',
    'xcrun' => '[ "$1" = notarytool ] && echo \'{"id":"abc","status":"Accepted"}\'; exit 0',
    'codesign' => 'exit 0',
    'gh' => '[ "$2" = view ] && exit 1; exit 0',
    'cc' => 'while [ $# -gt 0 ]; do [ "$1" = -o ] && printf bin > "$2"; shift; done',
] as $tool => $body) {
    file_put_contents("$stub/$tool", "#!/bin/sh\necho \"$tool \$*\" >> \"$stubLog\"\n$body\n");
    chmod("$stub/$tool", 0755);
}
// A diskutil of no image verb, as before macOS 27: the stand-in hdiutil converts the image, not the Mac's own diskutil, which takes no stand-in's image.
$oldDiskutil = "#!/bin/sh\nexit 1\n";
file_put_contents("$stub/diskutil", $oldDiskutil);
chmod("$stub/diskutil", 0755);
$path = getenv('PATH');
putenv("PATH=$stub:$path");
$d = bldDir();
mkdir("$d/A.app/Contents", 0755, true);
$said = [];
$dmg = Dmg::build(
    "$d/A.app",
    $d,
    'A',
    'A 1.0 arm64.dmg',
    'Developer ID Application: X',
    ['keychainProfile' => 'p', 'keychain' => ''],
    function (string $l) use (&$said) {
        $said[] = $l;
    },
);
$ran = array_map(
    fn(string $l) => implode(' ', array_slice(explode(' ', $l), 0, 2)),
    file($stubLog, FILE_IGNORE_NEW_LINES),
);
same(
    [
        "$d/A 1.0 arm64.dmg",
        [
            'ditto --noclone',
            'hdiutil create',
            'hdiutil attach',
            'hdiutil detach',
            'hdiutil convert',
            'codesign --force',
            'xcrun notarytool',
            'xcrun stapler',
            'xcrun stapler',
        ],
    ],
    [$dmg, $ran],
    'a disk image: made, signed, notarized, the image and the app stapled',
);
same(
    [
        'Created A 1.0 arm64.dmg',
        'Notarizing A 1.0 arm64.dmg (usually takes a few minutes)',
        'Notarized A 1.0 arm64.dmg',
    ],
    $said,
    'its steps',
);
same(['.', '..', 'A 1.0 arm64.dmg', 'A.app'], scandir($d), 'its work directory gone');
// macOS 27's: diskutil converts the image, where hdiutil convert fails.
file_put_contents(
    "$stub/diskutil",
    "#!/bin/sh\necho \"diskutil \$*\" >> \"$stubLog\"\n[ \"\$4\" = -h ] && exit 0\nfor a; do last=\$a; done; : > \"\$last\"\n",
);
chmod("$stub/diskutil", 0755);
file_put_contents($stubLog, '');
Dmg::build("$d/A.app", $d, 'A', 'A 1.0 arm64.dmg', '-', null, fn() => null);
same(
    [
        'diskutil image create from -h',
        "diskutil image create from --format ULMO {$d}/.dmg-" . getmypid() . "/rw.dmg $d/A 1.0 arm64.dmg",
    ],
    array_values(array_filter(
        file($stubLog, FILE_IGNORE_NEW_LINES),
        fn(string $l) => str_starts_with($l, 'diskutil') || str_starts_with($l, 'hdiutil convert'),
    )),
    'with diskutil image, it converts the image, not hdiutil',
);
file_put_contents("$stub/diskutil", $oldDiskutil);
file_put_contents($stubLog, '');
touch("$d/update-darwin-arm64.json");
Upload::publish(
    ['updates' => ['github' => 'o/r', 'tagPrefix' => 'app-v']],
    '1.0',
    ["$d/A.app", $dmg, "$d/update-darwin-arm64.json"],
    'notes',
    'ua',
    'myphp.json',
    fn() => null,
);
same(
    [
        'gh release view app-v1.0 --repo o/r',
        'gh release create app-v1.0 --repo o/r --draft --title app-v1.0 --notes notes --latest=false',
        "gh release upload app-v1.0 --repo o/r --clobber $dmg",
        "gh release upload app-v1.0 --repo o/r --clobber $d/update-darwin-arm64.json",
    ],
    file($stubLog, FILE_IGNORE_NEW_LINES),
    'a draft release, the image, then the manifest',
);
file_put_contents($stubLog, '');
Upload::publish(
    ['updates' => ['github' => 'o/r']],
    '1.3.0-beta.1+7',
    ["$d/update-darwin-arm64.json"],
    'notes',
    'ua',
    'myphp.json',
    fn() => null,
);
same(
    'gh release create v1.3.0-beta.1+7 --repo o/r --draft --title v1.3.0-beta.1+7 --notes notes --prerelease',
    file($stubLog, FILE_IGNORE_NEW_LINES)[1],
    'a pre-release version, a prerelease (only apps that take prereleases update to it)',
);
// myphp build: the app of each platform in its directory, signed.
$root = bldDir();
$myphp('init', "$root/b");
file_put_contents("$root/b/resources/icon.png", Icns::png(64, str_repeat("\x10\x20\x30\xff", 64 * 64))); // decoded in PHP on every platform
$sdkFiles = [
    'vendor/autoload.php' => '<?php require __DIR__ . "/owner888/myphp/src/UI/Declarative/functions.php";',
    'vendor/owner888/myphp/src/UI/Declarative/functions.php' => '<?php throw new Exception("SDK copied");',
    'vendor/owner888/myphp/examples/demo/main.php' => '<?php',
    'vendor/owner888/myphp/tests/Headless.php' => '<?php',
    'vendor/owner888/myphp/docs/cli.md' => 'guide',
    'vendor/owner888/myphp/AGENTS.md' => 'instructions',
    'vendor/other/library/runtime.php' => '<?php',
    'android/jniLibs/arm64-v8a/libphone.so' => 'android',
    'ios/lib/iphoneos/libphone.a' => 'device',
    'ios/lib/iphonesimulator/libphone.a' => 'simulator',
    'ios/lib/helper.php' => '<?php',
];
bldWrite("$root/b", [
    ...$sdkFiles,
    'resources/darwin-arm64/bin/tool' => 'arm',
    'resources/darwin-amd64/bin/tool' => 'amd',
    'resources/notes.txt' => 'notes',
]);
$p = proc_open(
    [
        PHP_BINARY,
        '-d',
        'ffi.enable=1',
        dirname(__DIR__) . '/bin/myphp',
        'build',
        '-launcher',
        'exec',
        '-skip-dmg',
        '-platform',
        'darwin/arm64,darwin/amd64',
        '-sign',
        '-',
        "$root/b",
    ],
    [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
    $pipes,
);
$out = stream_get_contents($pipes[1]);
same(0, proc_close($p), 'myphp build: ' . $out);
check(str_contains($out, 'Built b 0.1.0 in') && str_contains($out, 'build/darwin-amd64/'), 'and its summary');
foreach (['arm64' => 'arm', 'amd64' => 'amd'] as $arch => $tool) {
    $app = "$root/b/build/darwin-$arch/b.app/Contents";
    same(
        [$tool, 'notes', true],
        [
            file_get_contents("$app/Resources/bin/tool"),
            file_get_contents("$app/Resources/notes.txt"),
            is_file("$app/Resources/app/app.php"),
        ],
        "darwin/$arch: its resources and the app",
    );
    check(
        array_keys(bldFiles("$app/Resources/app/vendor/owner888/myphp")) === ['src/UI/Declarative/functions.php']
        && !file_exists("$app/Resources/app/tests")
        && is_file("$app/Resources/app/myphp/src/App.php")
        && is_file("$app/Resources/app/vendor/other/library/runtime.php"),
        "darwin/$arch: ship runtime and app dependencies, not the development SDK",
    );
    check(
        !is_dir("$app/Resources/app/android/jniLibs") && !is_dir("$app/Resources/app/ios/lib/iphoneos")
        && !is_dir("$app/Resources/app/ios/lib/iphonesimulator") && is_file("$app/Resources/app/ios/lib/helper.php"),
        "darwin/$arch: exclude only the phone library inputs, not unrelated PHP",
    );
    same(
        [0, 'OK'],
        \MyPHP\Native\Build\Cmd::output([
            PHP_BINARY, '-d', 'ffi.enable=1', '-r',
            'require $argv[1]; if (function_exists("VStack") && class_exists("MyPHP\\App")) echo "OK";',
            "$app/Resources/app/vendor/autoload.php",
        ]),
        "darwin/$arch: Composer boots the packaged framework",
    );
    check(
        !file_exists("$app/Resources/app/resources")
        && !file_exists("$app/Resources/app/.agents")
        && !file_exists("$app/Resources/app/build"),
        "darwin/$arch: without the resources directory, hidden files and the output",
    );
}
$log = file_get_contents($stubLog);
check(
    str_contains($log, 'cc -O2 -Wall -arch arm64 ')
    && str_contains($log, 'cc -O2 -Wall -arch x86_64 ')
    && substr_count($log, 'codesign --force --deep --sign - ') === 2,
    'compiled for each architecture and signed ad hoc',
);
same(['.', '..', 'darwin-amd64', 'darwin-arm64'], scandir("$root/b/build"), 'no staging left');
// A provisioning profile: embedded before signing; with ad-hoc signing, refused before anything is built.
$cfg = json_decode(file_get_contents("$root/b/myphp.json"), true);
$cfg['macos']['provisioningProfile'] = 'app.provisionprofile';
file_put_contents("$root/b/myphp.json", json_encode($cfg));
file_put_contents("$root/b/app.provisionprofile", 'profile');
exec('rm -rf ' . escapeshellarg("$root/b/build"));
[$code, $out] = $myphp('build', '-launcher', 'exec', '-skip-dmg', '-platform', 'darwin/arm64', '-sign', '-', "$root/b");
check(
    $code !== 0
    && str_contains(
        $out,
        'macos.provisioningProfile needs a signing identity, not ad-hoc signing: set macos.signingIdentity or pass -sign',
    )
    && !is_dir("$root/b/build"),
    'a profile with ad-hoc signing: refused, nothing built: ' . $out,
);
[$code, $out] = $myphp(
    'build',
    '-launcher',
    'exec',
    '-skip-dmg',
    '-platform',
    'darwin/arm64',
    '-sign',
    'Developer ID Application: X',
    "$root/b",
);
same(
    [0, 'profile'],
    [$code, @file_get_contents(glob("$root/b/build/darwin-*/b.app/Contents/embedded.provisionprofile")[0] ?? '')],
    'signed with an identity: the profile in Contents/embedded.provisionprofile: ' . $out,
);
// macos.icon an .icns: the app's as it is, in place of the one rendered from icon, and no asset catalog; one that is no .icns refused.
$cfg = json_decode(file_get_contents("$root/b/myphp.json"), true);
unset($cfg['macos']['provisioningProfile']);
$cfg['macos']['icon'] = 'App.icns';
file_put_contents("$root/b/myphp.json", json_encode($cfg));
file_put_contents("$root/b/App.icns", 'icns drawn per size');
exec('rm -rf ' . escapeshellarg("$root/b/build"));
[$code, $out] = $myphp('build', '-launcher', 'exec', '-skip-dmg', '-platform', 'darwin/arm64', '-sign', '-', "$root/b");
$app = glob("$root/b/build/darwin-*/b.app/Contents")[0] ?? '';
same(
    [0, 'icns drawn per size', false],
    [$code, @file_get_contents("$app/Resources/AppIcon.icns"), file_exists("$app/Resources/Assets.car")],
    'macos.icon an .icns: bundled as it is, no catalog: ' . $out,
);
file_put_contents("$root/b/App.icns", 'png');
[$code, $out] = $myphp('build', '-launcher', 'exec', '-skip-dmg', '-platform', 'darwin/arm64', '-sign', '-', "$root/b");
check(
    $code !== 0 && str_contains($out, 'macos.icon App.icns: not an .icns file'),
    'one that is no .icns: refused: ' . $out,
);
unset($cfg['macos']['icon']);
file_put_contents("$root/b/myphp.json", json_encode($cfg));
// An app's own InfoPlist.strings among its resources, in a language it ships, is kept, with the name its catalog gives where it gives none.
$cfg = json_decode(file_get_contents("$root/b/myphp.json"), true);
unset($cfg['macos']['provisioningProfile']);
$cfg['i18n'] = ['dir' => 'locales', 'source' => 'en'];
file_put_contents("$root/b/myphp.json", json_encode($cfg));
bldWrite("$root/b", [
    'locales/en.json' => '{}',
    'locales/zh-Hans.json' => '{"myphp.appName": "乙"}',
    'locales/fr.json' => '{"myphp.appName": "Bé"}',
    'resources/zh-Hans.lproj/InfoPlist.strings' => "/* 中文 */\n\"NSMicrophoneUsageDescription\" = \"录音\";\n",
    'resources/fr.lproj/InfoPlist.strings' =>
        "\xFF\xFE" . mb_convert_encoding("\"CFBundleName\" = \"Bé à moi\";\n", 'UTF-16LE', 'UTF-8'),
]);
exec('rm -rf ' . escapeshellarg("$root/b/build"));
[$code, $out] = $myphp('build', '-launcher', 'exec', '-skip-dmg', '-platform', 'darwin/arm64', '-sign', '-', "$root/b");
$lp = glob("$root/b/build/darwin-*/b.app/Contents/Resources")[0] ?? '';
same(
    [
        0,
        ['CFBundleDisplayName' => '乙', 'CFBundleName' => '乙', 'NSMicrophoneUsageDescription' => '录音'],
        ['CFBundleDisplayName' => 'Bé', 'CFBundleName' => 'Bé à moi'],
    ], // the keys in order, as the plist writes them
    [
        $code,
        \MyPHP\Native\Plist::parse((string) @file_get_contents("$lp/zh-Hans.lproj/InfoPlist.strings")),
        \MyPHP\Native\Plist::parse((string) @file_get_contents("$lp/fr.lproj/InfoPlist.strings")),
    ],
    'the app\'s strings kept, the name added where they give none: ' . $out,
);
same(
    '/* 中文 */',
    substr(file_get_contents("$root/b/resources/zh-Hans.lproj/InfoPlist.strings"), 0, 12),
    'the resources\' own file untouched',
);
file_put_contents("$root/b/resources/zh-Hans.lproj/InfoPlist.strings", '"a" = "b"');
[$code, $out] = $myphp('build', '-launcher', 'exec', '-skip-dmg', '-platform', 'darwin/arm64', '-sign', '-', "$root/b");
check(
    $code !== 0 && str_contains($out, 'zh-Hans.lproj/InfoPlist.strings of the resources: line 1: want a ; after "a"'),
    'one it cannot read stops the build, naming it: ' . $out,
);
putenv("PATH=$path");

// The .strings files apps ship: Xcode's text, in UTF-8 or UTF-16, or a property list in XML.
$text = "/* The reasons of Info.plist, in German. */\n\"NSMicrophoneUsageDescription\" = \"Mikrofon für \\\"Notizen\\\"\\nund mehr \\U00e4 \\UD83C\\UDF99\";\n// A line comment.\nNSCameraUsageDescription = \"Kamera\";\n\"CFBundleName\";\n";
$want = [
    'NSMicrophoneUsageDescription' => "Mikrofon für \"Notizen\"\nund mehr ä 🎙",
    'NSCameraUsageDescription' => 'Kamera',
    'CFBundleName' => 'CFBundleName',
];
$utf16 = fn(string $s): string => "\xFF\xFE" . mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
foreach (['UTF-8' => $text, 'UTF-8 BOM' => "\xEF\xBB\xBF$text", 'UTF-16' => $utf16($text)] as $what => $data) {
    same($want, \MyPHP\Native\Build\Strings::parse($data), "strings in $what");
}
$xmlText = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE plist PUBLIC \"-//Apple//DTD PLIST 1.0//EN\" \"http://www.apple.com/DTDs/PropertyList-1.0.dtd\">\n<plist version=\"1.0\">\n<dict>\n\t<key>NSCameraUsageDescription</key>\n\t<string>Kamera &amp; mehr</string>\n</dict>\n</plist>";
same(['NSCameraUsageDescription' => 'Kamera & mehr'], \MyPHP\Native\Build\Strings::parse($xmlText), 'a property list');
same(
    ['NSCameraUsageDescription' => 'Kamera & mehr'],
    \MyPHP\Native\Build\Strings::parse($utf16(str_replace('UTF-8', 'UTF-16', $xmlText))),
    'a property list in UTF-16',
);
foreach ([
    '"a" = "b"' => 'line 1: want a ; after',
    "\n\"a\" = \"b" => 'line 2: want the end of a string',
    '/* never ends' => 'the end of a comment',
    '"a" = ;' => 'a quoted string',
    "bplist00\x00\x01" => 'binary property list',
] as $data => $err) {
    check(
        str_contains(bldThrows(fn() => \MyPHP\Native\Build\Strings::parse($data)), $err),
        'a malformed file: ' . $err,
    );
}

// myphp dev with --auto-restart: launch, app-requested relaunch, view reload, entry and resource rebuilds, then quit.
$stub = bldDir();
file_put_contents("$stub/cc", <<<'SH'
#!/bin/sh
while [ $# -gt 0 ]; do if [ "$1" = -o ]; then printf '#!/bin/sh
exec sh "$DEVAPP" "$0"
' > "$2"; chmod +x "$2"; fi; shift; done

SH);
file_put_contents("$stub/codesign", '#!/bin/sh
exit 0
');
chmod("$stub/cc", 0755);
chmod("$stub/codesign", 0755);
// The app: asks to be relaunched, then runs until the change replaces it, then quits.
file_put_contents("$stub/app.sh", <<<'SH'
#!/bin/sh
echo "$MYPHP_DEV $MYPHP_ENV $(pwd)" >> "$DEVLOG"
printf '%s' "$MYPHP_HOT_RELOAD" > "$DEVLOG.request"
n=$(wc -l < "$DEVLOG")
[ $n -eq 1 ] && exit 75
[ $n -eq 2 ] || [ $n -eq 3 ] && { sleep 5; exit 3; }
exit 0

SH);
chmod("$stub/app.sh", 0755);
$myphp('init', '-name', 'Demo', "$root/d");
file_put_contents("$root/d/resources/icon.png", Icns::png(64, str_repeat("\x10\x20\x30\xff", 64 * 64)));
file_put_contents("$root/d/resources/data.txt", 'data');
file_put_contents("$root/d/view.php", '<?php
return fn() => null;
');
$devEnv =
    ['DEVAPP' => "$stub/app.sh", 'DEVLOG' => "$stub/log", 'PATH' => "$stub:" . getenv('PATH')]
    + (PHP_OS_FAMILY === 'Linux' ? ['MYPHP_PHP' => "$stub/app.sh"] : [])
    + getenv();
$p = proc_open(
    [PHP_BINARY, '-d', 'ffi.enable=1', dirname(__DIR__) . '/bin/myphp', 'dev', '-sign', '-', '--auto-restart'],
    [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
    $pipes,
    "$root/d",
    $devEnv,
);
for ($i = 0; $i < 100 && substr_count((string) @file_get_contents("$stub/log"), '
') < 2; $i++) {
    usleep(100_000);
}
usleep(300_000);
$devRequest = static function (string $file, string $after = ''): array {
    $until = microtime(true) + 4;
    do {
        $path = (string) @file_get_contents($file);
        $text = $path === '' ? '' : (string) @file_get_contents($path);
        if (preg_match('/^# request ([a-f0-9]{16})$/m', $text, $match) && $match[1] !== $after) {
            return [$path, $text, $match[1]];
        }
        usleep(50_000);
    } while (microtime(true) < $until);
    return [$path, '', ''];
};
$devAck = static function (
    string $path,
    string $id,
    array $applied = [],
    array $rejected = [],
    array $restart = [],
): void {
    file_put_contents(
        "$path.result.tmp",
        json_encode(compact('id', 'applied', 'rejected', 'restart'), JSON_THROW_ON_ERROR),
    );
    rename("$path.result.tmp", "$path.result");
};
file_put_contents("$root/d/view.php", "// changed\n", FILE_APPEND);
[$request, $text, $id] = $devRequest("$stub/log.request");
check(str_starts_with($text, "$root/d/view.php\n# request "), 'a saved view file requests a reload without building');
if ($id !== '') {
    $devAck($request, $id, ["$root/d/view.php"]);
}
usleep(300_000);
file_put_contents("$root/d/app.php", '
// changed
', FILE_APPEND);
for ($i = 0; $i < 50 && substr_count((string) @file_get_contents("$stub/log"), '
') < 3; $i++) {
    usleep(100_000);
}
usleep(300_000);
file_put_contents("$root/d/resources/data.txt", 'data!');
$out = stream_get_contents($pipes[1]);
same(0, proc_close($p), 'myphp dev ends as the app quits: ' . $out);
check(
    str_contains($out, 'Built Demo Dev')
    && str_contains($out, 'Relaunched Demo Dev')
    && str_contains($out, 'Reloaded Demo Dev (view.php changed)')
    && str_contains($out, 'Restarted Demo Dev (app.php changed); reused the development bundle')
    && str_contains($out, 'Rebuilt Demo Dev (resources/data.txt changed)')
    && str_contains($out, 'Demo Dev quit'),
    'built, relaunched, hot reloaded, restarted for the entry, rebuilt, quit: ' . str_replace('
', ' | ', $out),
);
same(
    array_fill(0, 4, "1 development $root/d"),
    file("$stub/log", FILE_IGNORE_NEW_LINES),
    'run in the project, told it is under myphp dev',
);
if (PHP_OS_FAMILY === 'Linux') {
    $devApp = glob("$root/d/.myphp/dev/linux-*/demo-dev")[0] ?? '';
    $info = json_decode((string) file_get_contents("$devApp/info.json"), true);
    same(
        ['com.example.demo.dev', 'Demo Dev', 'demo-dev.png', 'data!'],
        [
            $info['CFBundleIdentifier'] ?? null,
            $info['CFBundleName'] ?? null,
            $info['MyPHPIcon'] ?? null,
            file_get_contents("$devApp/data.txt"),
        ],
        'the Linux development app: its own identifier, name, icon and resources',
    );
} else {
    $devApp = glob("$root/d/.myphp/dev/darwin-*/Demo Dev.app")[0] ?? '';
    same(
        ['com.example.demo.dev', 'Demo Dev', 'icns', 'data!'],
        [
            \MyPHP\Native\Plist::parse(file_get_contents("$devApp/Contents/Info.plist"))['CFBundleIdentifier'],
            \MyPHP\Native\Plist::parse(file_get_contents("$devApp/Contents/Info.plist"))['CFBundleName'],
            substr((string) file_get_contents("$devApp/Contents/Resources/AppIcon.icns"), 0, 4),
            file_get_contents("$devApp/Contents/Resources/data.txt"),
        ],
        'the development app: its own identifier, name, icon and resources',
    );
}
// By default the same running process survives a save that mixes a packaged resource and a view,
// and still survives an entry edit. An abnormal exit is reported but a subsequent save cannot relaunch it.
file_put_contents("$stub/app.sh", <<<'SH'
#!/bin/sh
echo "$$" >> "$DEVLOG"
printf '%s' "$MYPHP_HOT_RELOAD" > "$DEVLOG.request"
while [ ! -f .finish-dev ]; do sleep 0.1; done
exit 17
SH);
$liveEnv = ['DEVLOG' => "$stub/live"] + $devEnv;
$devOutput = "$stub/dev-output";
$p = proc_open(
    [PHP_BINARY, '-d', 'ffi.enable=1', dirname(__DIR__) . '/bin/myphp', 'dev', '-sign', '-'],
    [0 => ['file', DEVNULL, 'r'], 1 => ['file', $devOutput, 'w'], 2 => ['redirect', 1]],
    $pipes,
    "$root/d",
    $liveEnv,
);
$watch = static function (string $text) use ($devOutput): bool {
    $until = microtime(true) + 6;
    do {
        if (str_contains((string) file_get_contents($devOutput), $text)) {
            return true;
        }
        usleep(50_000);
    } while (microtime(true) < $until);
    return false;
};
try {
    check($watch('Watching for changes'), 'default dev started');
    // Wait for the first watch snapshot before saving a mix of files.
    usleep(500_000);
    file_put_contents("$root/d/resources/generated.php", '<?php return [];');
    $view = "$root/d/view.php";
    $viewStat = stat($view);
    file_put_contents($view, str_replace('=> null', '=> true', file_get_contents($view)));
    touch($view, $viewStat['mtime']);
    clearstatcache(true, $view);
    same(
        [$viewStat['size'], $viewStat['mtime'], $viewStat['ino']],
        [filesize($view), filemtime($view), fileinode($view)],
        'same-size and same-mtime in-place fixture, no atomic-save inode change to help',
    );
    check(
        $watch('Restart pending (resources/generated.php changed)'),
        'a packaged PHP resource awaits an explicit restart',
    );
    [$request, $text, $id] = $devRequest("$stub/live.request");
    check(
        str_starts_with($text, "$view\n# request ") && !str_contains($text, 'generated.php'),
        'the changed view is detected by content and the resource never enters the request',
    );
    if ($id !== '') {
        $devAck($request, '1000000000000000', [$view]);
        usleep(350_000);
        check(
            !str_contains(file_get_contents($devOutput), 'Reloaded Demo Dev'),
            'a stale acknowledgement cannot report success',
        );
        $devAck($request, $id, rejected: [$view]);
        check($watch('Hot reload rejected (view.php changed)'), 'the CLI reports the app rejecting the view');
        check(!str_contains(file_get_contents($devOutput), 'Reloaded Demo Dev'), 'no false success on rejection');
        file_put_contents("$view.tmp", file_get_contents($view) . "// fixed\n");
        rename("$view.tmp", $view);
        [, , $nextId] = $devRequest("$stub/live.request", $id);
        check($nextId !== '', 'a fix sends a new request');
        $extra = "$root/d/extra.php";
        file_put_contents("$extra.tmp", '<?php return fn() => null;');
        rename("$extra.tmp", $extra);
        // This packaged resource appears after extra.php. Wait until the watcher sees that snapshot, not for an estimated poll delay.
        file_put_contents("$root/d/resources/queued.txt", 'watch marker');
        check($watch('Restart pending (resources/queued.txt changed)'), 'the watcher saw the second save before the first acknowledgement');
        check(
            str_contains((string) @file_get_contents($request), "# request $nextId"),
            'a second save does not overwrite the in-flight request',
        );
        if ($nextId !== '') {
            $devAck($request, $nextId, [$view]);
        }
        check($watch('Reloaded Demo Dev (view.php changed)'), 'success follows a matching acknowledgement');
        [, $queuedText, $queuedId] = $devRequest("$stub/live.request", $nextId);
        $queuedPaths = explode("\n# request ", $queuedText, 2)[0];
        same($extra, $queuedPaths, 'an edit made during the first request is sent after acknowledgement');
        if ($queuedId !== '') {
            $devAck($request, $queuedId, restart: [$extra]);
        }
        check(
            $watch('Restart required (extra.php changed)'),
            'the CLI reports a restart-only acknowledgement without success',
        );
        file_put_contents($view, "// delayed edit\n", FILE_APPEND);
        [, , $delayedId] = $devRequest("$stub/live.request", $queuedId);
        check(
            $delayedId !== '' && $watch('Hot reload was not confirmed'),
            'a missed acknowledgement times out without claiming success',
        );
        file_put_contents($extra, "\n// after the timeout\n", FILE_APPEND);
        [, $retryText, $retryId] = $devRequest("$stub/live.request", $delayedId);
        check(
            str_contains($retryText, "$view\n") && str_contains($retryText, "$extra\n"),
            'the next request carries the unconfirmed view as well as the new edit',
        );
        if ($retryId !== '') {
            $devAck($request, $retryId, [$view], restart: [$extra]);
        }
    }
    file_put_contents("$root/d/app.php", "\n// edit entry without restarting\n", FILE_APPEND);
    check($watch('Restart pending (app.php changed)'), 'saving an entry file also awaits restart');
    same(
        1,
        count(file("$stub/live", FILE_IGNORE_NEW_LINES)),
        'file changes leave the original process and its state alone',
    );
    file_put_contents("$root/d/.finish-dev", '');
    check($watch('exited (exit status 17)'), 'a crash reports its status separately');
    file_put_contents("$root/d/resources/data.txt", 'do not restart after exit');
    usleep(650_000);
    same(1, count(file("$stub/live", FILE_IGNORE_NEW_LINES)), 'a save does not silently relaunch a crashed app');
} finally {
    file_put_contents("$root/d/.finish-dev", '');
    proc_terminate($p);
    proc_close($p);
}
// Linux (the reference implementation's build.go for linux, deb_test.go and pkgbuild_test.go): the desktop entry, the MIME package, the Debian package and the PKGBUILD.
/** The entries of a tar archive, by name: [type, mode, contents or link target]; PAX paths followed. @return array<string, array{string, int, string}> */
function bldTar(string $tar): array
{
    $out = [];
    $path = null;
    for ($at = 0; ($at + 512) <= strlen($tar) && trim(substr($tar, $at, 512), "\0") !== '';) {
        $h = substr($tar, $at, 512);
        $size = octdec(trim(substr($h, 124, 12), "\0 "));
        $type = $h[156];
        $body = substr($tar, $at + 512, $size);
        $at += 512 + (intdiv($size + 511, 512) * 512);
        if ($type === 'x') {
            preg_match('/\d+ path=([^\n]*)\n/', $body, $m) && ($path = $m[1]);
            continue;
        }
        $prefix = rtrim(substr($h, 345, 155), "\0");
        $name = $path ?? ($prefix !== '' ? "$prefix/" : '') . rtrim(substr($h, 0, 100), "\0");
        $path = null;
        $out[$name] = [
            $type,
            octdec(trim(substr($h, 100, 8), "\0 ")),
            $type === '2' ? rtrim(substr($h, 157, 100), "\0") : $body,
        ];
    }
    return $out;
}

/** The members of an ar archive, by name. @return array<string, string> */
function bldAr(string $ar): array
{
    $out = [];
    for ($at = 8; ($at + 60) <= strlen($ar);) {
        $size = (int) trim(substr($ar, $at + 48, 10));
        $out[trim(substr($ar, $at, 16))] = substr($ar, $at + 60, $size);
        $at += 60 + $size + ($size % 2);
    }
    return $out;
}

$lc = [
    'name' => 'My App',
    'slug' => 'my-app',
    'identifier' => 'com.example.myapp',
    'version' => '1.2.0-beta.1',
    'urlSchemes' => ['myapp'],
    'fileAssociations' => [
        ['ext' => ['myd', 'MYDOC'], 'name' => 'My <Doc>'],
        ['ext' => ['md'], 'mimeType' => 'text/markdown'],
    ],
    'linux' => [
        'maintainer' => 'Jane Doe <jane@example.com>',
        'comment' => 'Take notes',
        'categories' => ['Office'],
        'depends' => ['libnotify4', 'libfoo1'],
        'command' => ['my-app', 'ma'],
    ],
];
$langs = [
    ['en',      '',          ''],
    ['de',      'Meine App', 'Notizen machen'],
    ['pt-BR',   'Meu App',   'Take notes'],
    ['zh-Hans', '我的应用',  ''],
    ['zh-Hant', '我的應用',  ''],
];
same(
    "[Desktop Entry]\nType=Application\nName=My App\nName[de]=Meine App\nName[pt_BR]=Meu App\nName[zh_CN]=我的应用\nName[zh_TW]=我的應用\nComment=Take notes\nComment[de]=Notizen machen\n"
    . "Exec=/opt/my-app/my-app %U\nIcon=my-app\nCategories=Office;\nTerminal=false\nMimeType=application/x-my-app-myd;text/markdown;x-scheme-handler/myapp;\n",
    Linux::desktopEntry($lc, '/opt/my-app/my-app', 'my-app', $langs),
    'the desktop entry: localized where it differs, files and links take %U',
);
same(
    "[Desktop Entry]\nType=Application\nName=B\nExec=b\nIcon=\nCategories=Utility;\nTerminal=false\n",
    Linux::desktopEntry(['name' => 'B', 'slug' => 'b'], 'b', ''),
    'one of nothing but a name',
);
same(
    ['pt_BR', 'sr@latin', 'sr', 'zh_CN', 'zh_TW', 'zh_HK', 'es', 'uz', 'uz@cyrillic'],
    array_map(Linux::desktopTag(...), [
        'pt-BR',
        'sr-Latn',
        'sr',
        'zh-Hans',
        'zh-Hant',
        'zh-HK',
        'es-419',
        'uz-Latn',
        'uz-Cyrl',
    ]),
    'POSIX locales of tags',
);
same(
    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<mime-info xmlns=\"http://www.freedesktop.org/standards/shared-mime-info\">\n  <mime-type type=\"application/x-my-app-myd\">\n    <comment>My &lt;Doc&gt;</comment>\n    <glob pattern=\"*.myd\"/>\n    <glob pattern=\"*.MYDOC\"/>\n  </mime-type>\n</mime-info>\n",
    Linux::mimePackage($lc),
    'the MIME package defines the types of the app alone',
);
same(
    '',
    Linux::mimePackage(['name' => 'B', 'fileAssociations' => [['ext' => ['md'], 'mimeType' => 'text/markdown']]]),
    'none when the system knows them all',
);
same(['1.2.0~beta.1', '1.2.0', '1.0.0~5', '2.0.0~rc.1~b7'], array_map(Linux::debVersion(...), [
    '1.2.0-beta.1',
    'v1.2.0',
    '1.0.0+5',
    '2.0.0-rc-1+b7',
]), 'Debian versions sort pre-releases first');
same(['my-app', 'ma'], Linux::commands(['my-app', 'ma']), 'commands');
same([[], ['x']], [Linux::commands(''), Linux::commands('x')], 'none, or one name');
check(
    str_contains(bldThrows(fn() => Linux::commands(['a b'])), 'is not a command name')
    && str_contains(bldThrows(fn() => Linux::commands(['a', 'a'])), 'names "a" twice')
    && bldThrows(fn() => Linux::commands(3)) !== '',
    'bad commands refused',
);
same(['my-app', 'app', 'frontend', 'info.json'], array_values(array_intersect(Linux::reserved('my-app'), [
    'my-app',
    'app',
    'frontend',
    'info.json',
])), 'the names packaging takes');

// What the packages depend on: GTK, libsecret, WebKitGTK for pages, the app indicator for a tray, the PHP of the exec launcher, then linux.depends.
same(
    [
        'libgtk-3-0 | libgtk-3-0t64',
        'libsecret-1-0',
        'php8.3-cli',
        'php8.3-intl',
        'php8.3-mbstring',
        'php8.3-xml',
        'php8.3-curl',
    ],
    Linux::debDepends([], false, false, false, '8.3'),
    'an app of native UI on the php that built it',
);
same(
    [
        'libgtk-3-0 | libgtk-3-0t64',
        'libsecret-1-0',
        'libwebkit2gtk-4.1-0',
        'libayatana-appindicator3-1',
        'libnotify4',
        'libfoo1',
    ],
    Linux::debDepends(['depends' => ['libnotify4', 'libsecret-1-0', 'libfoo1']], true, true, false, ''),
    'pages, a tray, the static launcher, its own and none twice',
);
same(
    ['libgtk-3-0 | libgtk-3-0t64', 'libsecret-1-0', 'adwaita-icon-theme', 'librsvg2-common'],
    Linux::debDepends([], false, false, true, ''),
    'the system\'s symbols: the icon theme and the SVG loader of its symbolic icons',
);
$native = file_get_contents(dirname(__DIR__) . '/examples/counter-native/main.php');
$web = file_get_contents(dirname(__DIR__) . '/examples/webview/main.php');
$tray = file_get_contents(dirname(__DIR__) . '/examples/desktop/main.php');
same(
    [false, true, true, false, true],
    [
        Linux::usesPages([], $native),
        Linux::usesPages([], $web),
        Linux::usesPages(['frontendDist' => 'dist'], $native),
        Linux::usesPages(['linux' => ['webview' => false]], $web),
        Linux::usesPages(['linux' => ['webview' => true]], $native),
    ],
    'pages: linux.webview, else a frontend or a page in the app',
);
same([false, false, true], [Linux::usesTray($native), Linux::usesTray($web), Linux::usesTray($tray)], 'a tray icon');
same(
    [false, true, true, true, true, true],
    [
        Linux::usesSymbols($native),
        Linux::usesSymbols('VideoPlayer(player: $player)'),
        Linux::usesSymbols('new AVPlayerViewController()'),
        Linux::usesSymbols(file_get_contents(dirname(__DIR__) . '/examples/video/main.php')),
        Linux::usesSymbols('$img = Image::symbol(\'play.fill\', 16);'),
        Linux::usesSymbols('$c->logViewer();'),
    ],
    'the system\'s symbols: drawn, or by the player\'s and the log viewer\'s views',
);
same(
    [['gtk3', 'adwaita-icon-theme', 'librsvg'], []],
    Pkgbuild::depends(['libgtk-3-0 | libgtk-3-0t64', 'adwaita-icon-theme', 'librsvg2-common']),
    'their Arch Linux packages',
);
same(
    [['gtk3', 'libsecret', 'webkit2gtk-4.1', 'php', 'libnotify'], ['libfoo1']],
    Pkgbuild::depends([
        'libgtk-3-0 | libgtk-3-0t64',
        'libsecret-1-0',
        'libwebkit2gtk-4.1-0',
        'php8.3-cli',
        'php8.3-intl',
        'libnotify4 (>= 0.7)',
        'libfoo1',
    ]),
    'the Arch Linux packages of the Debian ones, php once',
);
same(['my-app', 'app', 'a.b'], array_map(Pkgbuild::pkgname(...), ['My-App', '-.', '.A.B']), 'Arch Linux package names');
same(['1.2.0beta.1', '1.2.0pre1', '1.2.0_build.5', '1.2.0rc.1_7', '0'], array_map(Pkgbuild::version(...), [
    '1.2.0-beta.1',
    '1.2.0-1',
    '1.2.0+build.5',
    'v1.2.0-rc.1+7',
    '',
]), 'pkgvers');
same(
    "Package: my-app\nVersion: 1.2.0~beta.1\nArchitecture: arm64\nMaintainer: Jane Doe <jane@example.com>\nInstalled-Size: 2\nDepends: libgtk-3-0 | libgtk-3-0t64, libsecret-1-0\nSection: utils\nPriority: optional\nDescription: Take notes\n My App is a desktop application.\n",
    Deb::control($lc, 'my-app', 'arm64', 1025, ['libgtk-3-0 | libgtk-3-0t64', 'libsecret-1-0']),
    'the control file',
);

// What the runtime reads of the app, and the launcher, which execs the php with the flags on app/<entry>.
$info = Linux::info($lc, 'my-app', true);
same(
    ['My App', 'com.example.myapp', '1.2.0-beta.1', 'my-app', true, ['myapp'], ['application/x-my-app-myd']],
    [
        $info['CFBundleName'],
        $info['CFBundleIdentifier'],
        $info['CFBundleShortVersionString'],
        $info['CFBundleExecutable'],
        $info['MyPHPProduction'],
        $info['CFBundleURLTypes'][0]['CFBundleURLSchemes'],
        $info['CFBundleDocumentTypes'][0]['CFBundleTypeMIMETypes'],
    ],
    'info.json, by the keys of Info.plist',
);
check(!isset(Linux::info($lc, 'my-app', false)['MyPHPProduction']), 'a -debug build is no production build');
$src = Linux::launcherSource('/usr/bin/php8.3', ['-d', 'ffi.enable=1'], 'app "x".php');
foreach ([
    'readlink("/proc/self/exe"',
    '"%s/app", dir',
    '"app \"x\".php"',
    'php = "/usr/bin/php8.3"',
    'getenv("MYPHP_PHP")',
    'setenv("MYPHP_BUNDLE", dir, 1)',
    '{"-d", "ffi.enable=1"}',
    'chdir(app)',
    'execv(php, args)',
] as $want) {
    check(str_contains($src, $want), "the launcher has $want");
}

// The icons: PNGs decoded in PHP, every color type and filter; the hicolor sizes scaled as the .icns's.
$pngOf = function (int $w, int $h, int $depth, int $color, array $rows, string $extra = ''): string {
    $chunk = fn(string $type, string $data): string => (
        pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data))
    );
    return (
        "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $w, $h, $depth, $color, 0, 0, 0))
        . $extra
        . $chunk('IDAT', \MyPHP\Native\Zlib::deflate(implode('', $rows), 15))
        . $chunk('IEND', '')
    );
};
// Two RGBA rows of two pixels, the second filtered by each filter in turn against the first.
$row0 = [200, 100, 50, 255, 10, 20, 30, 128];
$row1 = [60, 70, 80, 255, 0, 0, 0, 0];
$filtered = function (int $f) use ($row0, $row1): string {
    $out = [];
    foreach ($row1 as $i => $v) {
        $a = $i >= 4 ? $row1[$i - 4] : 0;
        $b = $row0[$i];
        $c = $i >= 4 ? $row0[$i - 4] : 0;
        $p = $a + $b - $c;
        [$pa, $pb, $pc] = [abs($p - $a), abs($p - $b), abs($p - $c)];
        $out[] = ($v - [0, $a, $b, ($a + $b) >> 1, $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c)][$f]) & 0xff;
    }
    return chr($f) . pack('C*', ...$out);
};
$want = [200, 100, 50, 255, (10 * 128) / 255, (20 * 128) / 255, (30 * 128) / 255, 128, 60, 70, 80, 255, 0, 0, 0, 0];
foreach ([0, 1, 2, 3, 4] as $f) {
    same([2, 2, $want], Png::decode($pngOf(2, 2, 8, 6, [
        "\0" . pack('C*', ...$row0),
        $filtered($f),
    ])), "RGBA, filter $f");
}
same(
    [2, 1, [0, 0, 0, 0, 255, 0, 0, 255]],
    Png::decode($pngOf(
        2,
        1,
        1,
        3,
        ["\0\x40"],
        pack('N', 6) . 'PLTE' . "\0\0\0\xff\0\0" . pack('N', crc32("PLTE\0\0\0\xff\0\0")) . pack('N', 1) . 'tRNS' . "\0"
            . pack('N', crc32("tRNS\0")),
    )),
    'a palette of 1 bit, the first entry transparent',
);
same([1, 1, [85, 85, 85, 255]], Png::decode($pngOf(1, 1, 2, 0, ["\0\x40"])), 'grayscale of 2 bits');
$gray = Png::decode($pngOf(1, 1, 16, 4, ["\0" . pack('n2', 128 * 257, 128 * 257)]));
same(
    [1, 1, [64.25, 64.25, 64.25, 128.0]],
    [$gray[0], $gray[1], array_map(fn($v) => round($v, 2), $gray[2])],
    'gray and alpha of 16 bits',
);
check(
    str_contains(bldThrows(fn() => Png::decode('GIF89a')), 'not a PNG') && str_contains(bldThrows(fn() => Png::decode(
        substr($pngOf(1, 1, 8, 6, ["\0\0\0\0\0"]), 0, 33) . "\0\0\0\0IEND",
    )), 'without IHDR or IDAT'),
    'what is no PNG',
);
$icons = Linux::icons(Icns::defaultIcon());
same([256, 512], array_keys($icons), 'the hicolor sizes');
foreach ($icons as $px => $png) {
    same(
        ["\x89PNG\r\n\x1a\n", $px, $px],
        [substr($png, 0, 8), unpack('N', $png, 16)[1], unpack('N', $png, 20)[1]],
        "the icon at $px pixels",
    );
}
same(
    Icns::png(256, str_repeat("\xff", 256 * 256 * 4)),
    Linux::icons($pngOf(2, 2, 8, 6, array_fill(0, 2, "\0" . str_repeat("\xff", 8))))[256],
    'a white icon scales to white',
);

// The Debian package: an ar archive of debian-binary, the control and the data, the app in /opt, its commands, entry, icons and types.
$stage = bldDir();
bldWrite($stage, [
    'my-app' => "\x7fELF",
    'app/main.php' => '<?php',
    'info.json' => '{}',
    'my-app.desktop' => 'entry',
    'my-app.png' => 'png',
    'my-app.xml' => 'xml',
    'lib/data.txt' => 'data',
]);
chmod("$stage/my-app", 0755);
symlink('data.txt', "$stage/lib/alias");
$debPath = Deb::write(
    $lc,
    $stage,
    'my-app',
    'amd64',
    ['app', 'info.json', 'lib', 'my-app', 'my-app.desktop', 'my-app.png', 'my-app.xml'],
    ['libgtk-3-0 | libgtk-3-0t64'],
    [256 => 'icon256'],
    $langs,
);
same("$stage/my-app_1.2.0~beta.1_amd64.deb", $debPath, 'named as Debian names packages');
$members = bldAr(file_get_contents($debPath));
same(['debian-binary', 'control.tar.gz', 'data.tar.gz'], array_keys($members), 'its members, in order');
same("2.0\n", $members['debian-binary'], 'format 2.0');
$ctl = bldTar(\MyPHP\Native\Zlib::inflate($members['control.tar.gz'], 31));
same(['./control', './md5sums'], array_keys($ctl), 'control and md5sums');
check(
    str_contains($ctl['./control'][2], "Installed-Size: 1\n")
    && str_contains($ctl['./control'][2], "Depends: libgtk-3-0 | libgtk-3-0t64\n"),
    'the control: ' . $ctl['./control'][2],
);
check(
    str_contains($ctl['./md5sums'][2], md5("\x7fELF") . "  opt/my-app/my-app\n")
    && str_contains($ctl['./md5sums'][2], md5('icon256') . "  usr/share/icons/hicolor/256x256/apps/my-app.png\n"),
    'the sums of the files',
);
$data = bldTar(\MyPHP\Native\Zlib::inflate($members['data.tar.gz'], 31));
same(['0', 0755, "\x7fELF"], $data['./opt/my-app/my-app'], 'the launcher, executable');
same(['0', 0644, 'data'], $data['./opt/my-app/lib/data.txt'], 'the files, 644');
same(['2', 0777, 'data.txt'], $data['./opt/my-app/lib/alias'], 'links kept');
same(
    [
        ['2', 0777, '../../opt/my-app/my-app'],
        ['2', 0777, '../../opt/my-app/my-app'],
    ],
    [$data['./usr/bin/my-app'], $data['./usr/bin/ma']],
    'a link in /usr/bin for each command',
);
same(
    Linux::desktopEntry($lc, '/opt/my-app/my-app', 'my-app', $langs),
    $data['./usr/share/applications/my-app.desktop'][2],
    'the entry runs the app by its path',
);
same(
    [Linux::mimePackage($lc), 'icon256'],
    [$data['./usr/share/mime/packages/my-app.xml'][2], $data['./usr/share/icons/hicolor/256x256/apps/my-app.png'][2]],
    'its types and icons where desktops look',
);
check(
    !isset($data['./opt/my-app/my-app.desktop'])
    && !isset($data['./opt/my-app/my-app.png'])
    && !isset($data['./opt/my-app/my-app.xml']),
    'the entry, icon and types not in /opt',
);
same('5', $data['./opt/my-app/']['0'], 'directories as directories');

// The PKGBUILD: the archive and the icons as sources, checked, the files of the Debian package.
file_put_contents("$stage/my-app-1.2.0-beta.1-linux-amd64.tar.gz", 'archive');
bldWrite($stage, ['package.json' => '{"license": "(MIT OR Apache-2.0)", "homepage": "https://example.com/my-app"}']);
$warned = [];
$written = Pkgbuild::write(
    $stage,
    $lc,
    $stage,
    'my-app',
    'amd64',
    ['app', 'info.json', 'lib', 'my-app', 'my-app.desktop', 'my-app.png', 'my-app.xml'],
    "$stage/my-app-1.2.0-beta.1-linux-amd64.tar.gz",
    ['libgtk-3-0 | libgtk-3-0t64', 'libfoo1'],
    [256 => 'icon256', 512 => 'icon512'],
    $langs,
    function (string $w) use (&$warned) {
        $warned[] = $w;
    },
);
same(
    ["$stage/my-app-256x256.png", "$stage/my-app-512x512.png", "$stage/PKGBUILD"],
    $written,
    'the icons and the PKGBUILD',
);
same(
    [
        "Leaving libfoo1 out of the PKGBUILD's dependencies: it is a Debian package with no Arch Linux package known for it",
    ],
    $warned,
    'a Debian package it knows none for, said',
);
$pkg = file_get_contents("$stage/PKGBUILD");
foreach ([
    "# Maintainer: Jane Doe <jane@example.com>\n",
    "pkgname='my-app'\npkgver='1.2.0beta.1'\npkgrel=1\npkgdesc='Take notes'\narch=('x86_64')\nurl='https://example.com/my-app'\nlicense=('MIT OR Apache-2.0')\ndepends=('gtk3')\n",
    "source=('my-app-1.2.0-beta.1-linux-amd64.tar.gz' 'my-app-256x256.png' 'my-app-512x512.png')\nsha256sums=('"
        . hash('sha256', 'archive')
        . "' '"
        . hash('sha256', 'icon256')
        . "' '"
        . hash('sha256', 'icon512')
        . "')\n",
    "\tcp -dR -- app info.json lib my-app \"\$pkgdir\"/opt/my-app/\n",
    "\tln -s ../../opt/my-app/my-app \"\$pkgdir\"/usr/bin/ma\n",
    "\tinstall -Dm644 my-app.xml \"\$pkgdir\"/usr/share/mime/packages/my-app.xml\n",
    "Exec=/opt/my-app/my-app %U\n",
    "\tinstall -Dm644 my-app-512x512.png \"\$pkgdir\"/usr/share/icons/hicolor/512x512/apps/my-app.png\n}\n",
] as $want) {
    check(str_contains($pkg, $want), 'the PKGBUILD has ' . json_encode($want));
}
same(
    ['LicenseRef-custom', ''],
    [Pkgbuild::license(bldDir()), Pkgbuild::url(bldDir(), [])],
    'no license or home page: the app\'s own',
);
same("'it'\\''s'", Pkgbuild::quote("it's"), 'shell quoting');

// myphp build -platform linux/<arch>, on Linux: the app as installed, its archive, the package and the PKGBUILD in build/linux-<arch>.
if (PHP_OS_FAMILY === 'Linux') {
    $stub = bldDir();
    file_put_contents(
        "$stub/cc",
        "#!/bin/sh\necho \"cc \$*\" >> \"$stub/log\"\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -o ] && printf launcher > \"\$2\"; shift; done\n",
    );
    chmod("$stub/cc", 0755);
    $root = bldDir();
    $myphp('init', '-name', 'Linux Demo', "$root/l");
    bldWrite("$root/l", [...$sdkFiles, 'resources/linux/notes.txt' => 'notes', 'resources/darwin/mac.txt' => 'mac']);
    $cfg = json_decode(file_get_contents("$root/l/myphp.json"), true);
    $cfg['linux'] = ['command' => 'linux-demo'];
    file_put_contents("$root/l/myphp.json", json_encode($cfg));
    $p = proc_open(
        [
            PHP_BINARY,
            '-d',
            'ffi.enable=1',
            dirname(__DIR__) . '/bin/myphp',
            'build',
            '-launcher',
            'exec',
            '-platform',
            'linux/' . (php_uname('m') === 'aarch64' ? 'arm64' : 'amd64'),
            "$root/l",
        ],
        [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        ['PATH' => "$stub:" . getenv('PATH')] + getenv(),
    );
    $out = stream_get_contents($pipes[1]);
    same(0, proc_close($p), 'myphp build linux: ' . $out);
    $arch = php_uname('m') === 'aarch64' ? 'arm64' : 'amd64';
    $dir = "$root/l/build/linux-$arch";
    $files = array_values(array_diff(scandir($dir), ['.', '..']));
    sort($files);
    same(
        [
            'PKGBUILD',
            'app',
            'icon.png',
            'info.json',
            'linux-demo',
            "linux-demo-0.1.0-linux-$arch.tar.gz",
            'linux-demo-256x256.png',
            'linux-demo-512x512.png',
            'linux-demo.desktop',
            'linux-demo.png',
            "linux-demo_0.1.0_$arch.deb",
            'notes.txt',
        ],
        $files,
        'the app, its archive, package and PKGBUILD',
    );
    check(
        array_keys(bldFiles("$dir/app/vendor/owner888/myphp")) === ['src/UI/Declarative/functions.php']
        && !file_exists("$dir/app/tests")
        && is_file("$dir/app/vendor/other/library/runtime.php"),
        'Linux: keep app dependencies without the development SDK',
    );
    check(
        !is_dir("$dir/app/android/jniLibs") && !is_dir("$dir/app/ios/lib/iphoneos")
        && !is_dir("$dir/app/ios/lib/iphonesimulator") && is_file("$dir/app/ios/lib/helper.php"),
        'Linux: exclude only the phone library inputs, not unrelated PHP',
    );
    same(
        ['launcher', 'notes', true, true],
        [
            file_get_contents("$dir/linux-demo"),
            file_get_contents("$dir/notes.txt"),
            is_file("$dir/app/app.php"),
            is_file("$dir/app/myphp/src/App.php"),
        ],
        'the launcher, the resources of linux, the app and the framework',
    );
    check(
        !file_exists("$dir/app/resources") && !file_exists("$dir/app/.agents") && !file_exists("$dir/mac.txt"),
        'without the resources directory, hidden files, nor macOS\'s resources',
    );
    same(
        ['Linux Demo', true],
        [
            json_decode(file_get_contents("$dir/info.json"), true)['CFBundleName'],
            json_decode(file_get_contents("$dir/info.json"), true)['MyPHPProduction'],
        ],
        'info.json',
    );
    $tarFiles = array_keys(bldTar(\MyPHP\Native\Zlib::inflate(
        file_get_contents("$dir/linux-demo-0.1.0-linux-$arch.tar.gz"),
        31,
    )));
    check(
        in_array('linux-demo', $tarFiles, true)
        && in_array('linux-demo.desktop', $tarFiles, true)
        && in_array('app/app.php', $tarFiles, true)
        && !in_array('PKGBUILD', $tarFiles, true),
        'the archive holds the app as installed',
    );
    $dctl = bldTar(\MyPHP\Native\Zlib::inflate(
        bldAr(file_get_contents("$dir/linux-demo_0.1.0_$arch.deb"))['control.tar.gz'],
        31,
    ))['./control'][2];
    check(
        str_contains(
            $dctl,
            'Depends: libgtk-3-0 | libgtk-3-0t64, libsecret-1-0, php'
            . PHP_MAJOR_VERSION
            . '.'
            . PHP_MINOR_VERSION
            . '-cli, ',
        ),
        'a native app depends on GTK, libsecret and its php: ' . $dctl,
    );
    check(
        str_contains(file_get_contents("$stub/log"), "cc -O2 -Wall -o $root/l/build/.staging-linux-$arch-"),
        'the launcher compiled with cc',
    );
    same(['linux-' . $arch], array_values(array_diff(scandir("$root/l/build"), ['.', '..'])), 'no staging left');
    [$code, $out] = $myphp('build', '-platform', 'linux/riscv64', "$root/l");
    check(
        $code !== 0 && str_contains($out, 'linux/arm64, windows/amd64 or windows/arm64, not linux/riscv64'),
        'a platform it does not build: ' . $out,
    );
}

// myphp build with no -launcher: the app carries a static PHP, to run where none is installed. One of another system or
// architecture than this machine's is the prebuilt micro.sfx, downloaded once; where there is none the build says so.
$root = bldDir();
$home = bldDir();
$myphp('init', '-name', 'Carry', "$root/c");
$other = PHP_OS_FAMILY === 'Linux' && !in_array(php_uname('m'), ['aarch64', 'arm64'], true) ? 'arm64' : 'amd64'; // a Linux this machine is not
$carry = function (string $url, string ...$args) use ($root, $home): array {
    $env = ['HOME' => $home, 'MYPHP_PREBUILT_URL' => $url, 'MYPHP_PHP_VERSION' => '8.5'] + getenv();
    unset($env['MYPHP_MICRO_JIT']);
    if (($args[0] ?? '') === 'interpreter') {
        $env['MYPHP_MICRO_JIT'] = '0';
        array_shift($args);
    }
    $p = proc_open(
        [PHP_BINARY, '-d', 'ffi.enable=1', dirname(__DIR__) . '/bin/myphp', 'build', ...$args, "$root/c"],
        [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        $env,
    );
    $out = stream_get_contents($pipes[1]);
    return [proc_close($p), $out];
};
[$code, $out] = $carry("file://$home/none", '-platform', 'darwin/universal');
check(
    $code !== 0 && str_contains($out, 'darwin/universal has no static PHP') && str_contains($out, '-launcher exec'),
    'a universal app has none to carry, and is told the way: ' . $out,
);
[$code, $out] = $carry("file://$home/none", '-platform', "linux/$other");
check(
    $code !== 0
    && str_contains($out, "no static PHP of linux/$other at file://$home/none/myphp-micro-linux-$other-php-8.5.sfx")
    && str_contains($out, '-launcher exec'),
    'none published for the platform: the build stops and says where it looked: ' . $out,
);
check(!is_dir("$root/c/build/linux-$other") && glob("$home/.myphp/*") === [], 'with nothing built and nothing kept');
mkdir("$home/rel");
$asset = "$home/rel/myphp-micro-linux-$other-php-8.5.sfx";
$armMarker = "MYPHP_MICRO_LINUX_ARMV8A_V1\0";
$legacy = "\x7fELF static php" . ($other === 'arm64' ? $armMarker : '');
file_put_contents($asset, $legacy);
[$code, $out] = $carry("file://$home/rel", '-platform', "linux/$other");
check(
    $code !== 0
    && str_contains($out, 'does not support desktop OPcache/JIT')
    && str_contains($out, 'MYPHP_MICRO_JIT=0'),
    'an old runtime is rejected with JIT on',
);
[$code, $out] = $carry("file://$home/rel", 'interpreter', '-platform', "linux/$other");
same(0, $code, 'an old runtime works with the explicit interpreter opt-out');
$dir = "$root/c/build/linux-$other";
$microIniFrom = static function (string $sfx) use ($dir): array {
    $iniAt = strlen($sfx . "\xfd\xf6\x69\xe6");
    $launcher = (string) file_get_contents("$dir/carry");
    $iniLen = unpack('N', substr($launcher, $iniAt, 4))[1];
    return parse_ini_string(substr($launcher, $iniAt + 4, $iniLen), scanner_mode: INI_SCANNER_RAW);
};
$ini = $microIniFrom($legacy);
same(
    ['0', 'disable'],
    [$ini['opcache.enable'] ?? null, $ini['opcache.jit'] ?? null],
    'the interpreter opt-out disables both',
);
$jitSfx = $legacy . "MYPHP_MICRO_JIT_READY_V1\0";
file_put_contents($asset, $jitSfx);
[$code, $out] = $carry("file://$home/rel", '-platform', "linux/$other");
same(0, $code, 'myphp build, the static PHP of another platform downloaded: ' . $out);
$launcher = (string) file_get_contents("$dir/carry");
check(
    str_starts_with($launcher, $jitSfx) && strlen($launcher) > 1000,
    'the cached legacy runtime was replaced before packaging',
);
$ini = $microIniFrom($jitSfx);
same(['1', '1', 'tracing', '64M', '0'], array_map(fn(string $k) => $ini['opcache.' . $k] ?? null, [
    'enable',
    'enable_cli',
    'jit',
    'jit_buffer_size',
    'file_update_protection',
]), 'desktop micro defaults to OPcache and tracing JIT for a freshly built app');
$held = array_keys(bldTar(\MyPHP\Native\Zlib::inflate(file_get_contents(glob("$dir/*.tar.gz")[0]), 31)));
check(
    !file_exists("$dir/app")
    && array_filter($held, fn(string $f) => str_starts_with(ltrim($f, './'), 'app/')) === []
    && str_contains($launcher, 'app.php'),
    'which holds the app once: no app directory beside it, nor in its archive',
);
$dctl = bldTar(\MyPHP\Native\Zlib::inflate(
    bldAr(file_get_contents(glob("$dir/*.deb")[0]))['control.tar.gz'],
    31,
))['./control'][2];
check(!str_contains($dctl, '-cli'), 'and its package depends on no PHP: ' . $dctl);
unlink($asset);
[$code, $out] = $carry("file://$home/rel", '-platform', "linux/$other");
check($code === 0 && !str_contains($out, 'downloading'), 'downloaded once: ' . $out);
file_put_contents("$home/.myphp/micro-linux-$other-php-8.5.sfx", 'not it' . ($other === 'arm64' ? $armMarker : ''));
[$code, $out] = $carry("file://$home/rel", 'interpreter', '-platform', "linux/$other");
check(
    $code !== 0 && str_contains($out, "is no micro.sfx of linux/$other"),
    'one that is no program of that system is refused: ' . $out,
);
if (PHP_OS_FAMILY !== 'Linux' || $other === 'arm64') {
    $path = "$home/.myphp/micro-linux-arm64-php-8.5.sfx";
    $asset = "$home/rel/myphp-micro-linux-arm64-php-8.5.sfx";
    $nativeCpu = "\x7fELF static php MYPHP_MICRO_JIT_READY_V1\0";
    file_put_contents($path, $nativeCpu);
    file_put_contents($asset, $nativeCpu);
    foreach ([[], ['interpreter']] as $mode) {
        [$code, $out] = $carry("file://$home/rel", ...[...$mode, '-platform', 'linux/arm64']);
        check(
            $code !== 0 && str_contains($out, 'ARMv8-A baseline marker') && !file_exists("$path.part"),
            'neither JIT capability nor interpreter mode permits an unqualified Linux ARM64 asset',
        );
    }
    file_put_contents($asset, $nativeCpu . $armMarker);
    [$code, $out] = $carry("file://$home/rel", '-platform', 'linux/arm64');
    check(
        $code === 0 && file_get_contents($path) === $nativeCpu . $armMarker
        && str_starts_with(file_get_contents("$root/c/build/linux-arm64/carry"), $nativeCpu . $armMarker),
        'replace and embed a fresh ARMv8-A runtime even with an unchanged URL: ' . $out,
    );
}
