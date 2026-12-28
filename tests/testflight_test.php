<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\Cmd;
use MyPHP\Native\Build\TestFlight;

$tmp = sys_get_temp_dir() . '/myphp-testflight-' . bin2hex(random_bytes(6));
$app = "$tmp/app";
mkdir("$app/ios/Assets.xcassets/AppIcon.appiconset", 0700, true);
$config = [
    'name' => 'My App',
    'identifier' => 'org.example.myapp',
    'entry' => 'app.php',
    'version' => '0.2.3+9',
    'chromium' => false,
    'ios' => [
        'infoPlist' => ['UIDeviceFamily' => [2]],
        'teamId' => '',
        'signingIdentity' => '',
        'provisioningProfile' => '',
    ],
];
file_put_contents("$app/myphp.json", json_encode($config));
$config['projectDir'] = $app;
touch("$app/app.php");
touch("$app/ios/Assets.xcassets/AppIcon.appiconset/Contents.json");
touch("$app/ios/PrivacyInfo.xcprivacy");
touch("$tmp/mock-key");
$env = [
    'MYPHP_NO_XCODE_PROVISION' => '1',
    'MYPHP_IOS_TEAM_ID' => 'TEAM123456',
    'MYPHP_ASC_KEY_ID' => 'SAMPLE1234',
    'MYPHP_ASC_ISSUER_ID' => '00000000-0000-0000-0000-000000000000',
    'MYPHP_ASC_KEY_PATH' => "$tmp/mock-key",
    'PATH' => getenv('PATH'),
    'TESTFLIGHT_RESULT' => 'pass',
];
$saved = [];
foreach ($env as $name => $value) {
    $saved[$name] = getenv($name);
    putenv("$name=$value");
}
try {
    $bin = [PHP_BINARY, dirname(__DIR__) . '/bin/myphp', 'testflight'];
    foreach ([
        [[], 'requires -build'],
        [['-build', '0'], 'requires -build'],
        [['-build', '1.1'], 'requires -build'],
        [['-build', '2', '-upload', '-validate'], 'at most one'],
        [['-build', '2', '-upload', '-debug'], 'at most one'],
        [['-build', '2', '-upload'], 'provisioning disabled'],
    ] as [$args, $text]) {
        [$code, $out] = Cmd::output([...$bin, ...$args, $app]);
        check($code !== 0 && str_contains($out, $text), "testflight refuses $text");
    }
    $driver = (string) file_get_contents(dirname(__DIR__) . '/src/Native/Build/TestFlight.php');
    $archive = explode("], 'archive');", explode('public function archive(', $driver, 2)[1], 2)[0];
    check(
        str_contains($archive, 'CODE_SIGNING_ALLOWED=NO')
        && !str_contains($archive, '$this->auth')
        && !str_contains($archive, 'DEVELOPMENT_TEAM='),
        'all archive modes avoid the local development key; only export provisions',
    );
    check(
        str_contains($driver, "'codesign', '-d', '--xml', '--entitlements'"),
        'request an XML entitlement plist rather than a human-readable dictionary',
    );
    $offline = new TestFlight($config, '11', 'archive');
    same(['my-app', '0.2.3'], [$offline->exe, $offline->version], 'archive preserves the marketing version');
    putenv('MYPHP_NO_XCODE_PROVISION=0');
    $plan = new TestFlight($config, '11', 'export');
    $options = $plan->exportOptions();
    same(
        ['app-store-connect', 'export', 'automatic', false, true],
        [
            $options['method'],
            $options['destination'],
            $options['signingStyle'],
            $options['manageAppVersionAndBuildNumber'],
            $options['testFlightInternalTestingOnly'],
        ],
        'internal-only automatic export never uploads or changes the build number',
    );
    $signed = [
        'application-identifier' => 'TEAM123456.org.example.myapp',
        'com.apple.developer.team-identifier' => 'TEAM123456',
        'get-task-allow' => false,
        'beta-reports-active' => true,
    ];
    $profile = [
        'team' => 'TEAM123456',
        'appId' => $signed['application-identifier'],
        'devices' => [],
        'expires' => time() + 3600,
        'entitlements' => $signed,
    ];
    check($plan->matchesStoreProfile($profile, $signed), 'explicit store profile matches the signed app');
    foreach ([
        'team' => 'OTHER12345',
        'appId' => 'TEAM123456.*',
        'devices' => null,
        'expires' => 0,
        'entitlements' => [],
    ] as $field => $value) {
        check(!$plan->matchesStoreProfile([$field => $value] + $profile, $signed), "reject profile with wrong $field");
    }
    check(!$plan->matchesStoreProfile(['devices' => ['device']] + $profile, $signed), 'reject device provisioning');
    check(!$plan->matchesStoreProfile($profile, ['get-task-allow' => true] + $signed), 'reject debug entitlement');
    if (PHP_OS_FAMILY !== 'Windows') {
        // No real tools or accounts. Restrict PATH to the fixture, even if it fails to start.
        putenv("PATH=$tmp");
        file_put_contents("$tmp/xcrun", <<<'SH'
        #!/bin/sh
        test "$1" = altool || exit 1
        echo "$2" >> "$3.log"
        if test "$2" = --validate-app; then
            case "$TESTFLIGHT_RESULT" in
                reject) exit 1 ;;
                tamper) echo changed >> "$3" ;;
            esac
        elif test "$TESTFLIGHT_RESULT" = uncertain; then
            exit 2
        fi
        SH);
        chmod("$tmp/xcrun", 0700);
        $ipa = "$tmp/my-app.ipa";
        foreach ([
            ['archive',  'pass',      '',                                 true],
            ['export',   'pass',      '',                                 true],
            ['validate', 'pass',      '--validate-app',                   true],
            ['upload',   'reject',    '--validate-app',                   false],
            ['upload',   'tamper',    '--validate-app',                   false],
            ['upload',   'uncertain', "--validate-app\n--upload-package", false],
            ['upload',   'pass',      "--validate-app\n--upload-package", true],
        ] as [$mode, $result, $expected, $success]) {
            putenv("TESTFLIGHT_RESULT=$result");
            file_put_contents($ipa, 'fixture');
            file_put_contents("$ipa.log", '');
            $ok = true;
            try {
                new TestFlight($config, '11', $mode)->deliver($tmp);
            } catch (\RuntimeException) {
                $ok = false;
            }
            same([$expected, $success], [trim(file_get_contents("$ipa.log")), $ok], "delivery $mode $result");
        }
    }
} finally {
    foreach ($saved as $name => $value) {
        putenv($value === false ? $name : "$name=$value");
    }
    removeTree($tmp);
}
