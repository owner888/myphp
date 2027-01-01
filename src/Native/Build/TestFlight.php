<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use RuntimeException;

/** @internal Single-target iOS release. Xcode owns the archive and both signatures. */
final class TestFlight
{
    public readonly string $exe;
    public readonly string $version;
    private string $team = '';
    private array $auth = [];
    private array $transport = [];
    private array $families;
    private string $manifest;

    public function __construct(
        private array $c,
        private string $number,
        private string $mode,
    ) {
        $dir = $c['projectDir'];
        $ios = $c['ios'];
        $root = json_decode((string) @file_get_contents("$dir/myphp.json"), true);
        foreach (['name', 'identifier', 'version'] as $field) {
            if (!is_string($root[$field] ?? null) || $root[$field] === '' || $root[$field] !== $c[$field]) {
                throw new RuntimeException("set an explicit $field in myphp.json");
            }
        }
        $this->exe = preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $c['name']) ? $c['name'] : Slug::ofConfig($c);
        $this->version = explode('+', $c['version'], 2)[0];
        $this->manifest = "$dir/ios/PrivacyInfo.xcprivacy";
        if (isset($ios['infoPlist']['MyPHPRun']) || isset($ios['infoPlist']['MyPHPProduction'])) {
            throw new RuntimeException('do not override the iOS release flags');
        }
        $this->families = $ios['infoPlist']['UIDeviceFamily'] ?? [1, 2];
        in_array($mode, ['archive', 'export', 'validate', 'upload'], true)
            || throw new RuntimeException('unknown TestFlight mode');
        preg_match('/^[1-9][0-9]{0,3}$/D', $number)
            || throw new RuntimeException('testflight requires -build N (1 to 9999)');
        preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $this->version)
            || throw new RuntimeException('expected a numeric release version like 1.0.0');
        preg_match('/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/D', $c['identifier'])
            || throw new RuntimeException('invalid bundle identifier');
        in_array($this->families, [[1], [2], [1, 2], [2, 1]], true)
            || throw new RuntimeException('invalid UIDeviceFamily');
        !$c['chromium'] && dirname($c['entry']) === '.'
            || throw new RuntimeException('expected an iOS project with a root entry and no Chromium');
        is_file("$dir/ios/Assets.xcassets/AppIcon.appiconset/Contents.json")
            || throw new RuntimeException('supply an iOS AppIcon catalog');
        is_file("$dir/{$c['entry']}") || throw new RuntimeException('missing project entry');
        if ($mode === 'archive') {
            return;
        }
        getenv('MYPHP_NO_XCODE_PROVISION') !== '1'
            || throw new RuntimeException('automatic Xcode provisioning disabled');
        is_file($this->manifest)
            || throw new RuntimeException('review and supply ios/PrivacyInfo.xcprivacy before export');
        if ($ios['signingIdentity'] !== '' || $ios['provisioningProfile'] !== '') {
            throw new RuntimeException('TestFlight uses automatic signing; remove manual iOS signing overrides');
        }
        $this->team = getenv('MYPHP_IOS_TEAM_ID') ?: $ios['teamId'];
        preg_match('/^[A-Z0-9]{10}$/D', $this->team) && ($ios['teamId'] === '' || $ios['teamId'] === $this->team)
            || throw new RuntimeException('set one matching Apple team (MYPHP_IOS_TEAM_ID or ios.teamId)');
        $key = getenv('MYPHP_ASC_KEY_ID') ?: '';
        $issuer = getenv('MYPHP_ASC_ISSUER_ID') ?: '';
        $path = realpath(getenv('MYPHP_ASC_KEY_PATH') ?: '');
        if (
            !preg_match('/^[A-Z0-9]{10}$/D', $key)
            || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $issuer)
            || !$path
            || !is_file($path)
            || !is_readable($path)
            || str_starts_with($path, "$dir/")
        ) {
            throw new RuntimeException(
                'set MYPHP_ASC_KEY_ID, MYPHP_ASC_ISSUER_ID and MYPHP_ASC_KEY_PATH outside the project',
            );
        }
        $this->auth = [
            '-allowProvisioningUpdates',
            '-authenticationKeyPath',
            $path,
            '-authenticationKeyID',
            $key,
            '-authenticationKeyIssuerID',
            $issuer,
        ];
        $this->transport = ['--api-key', $key, '--api-issuer', $issuer, '--p8-file-path', $path];
    }

    public function archive(string $work): void
    {
        $app = "$work/Payload.app";
        $proj = "$work/MyPHP.xcodeproj";
        $out = "$work/result";
        $archive = "$out/$this->exe.xcarchive";
        mkdir($out)
        && mkdir($proj)
        && copy(dirname(__DIR__, 3) . '/scripts/ios-archive.pbxproj', "$proj/project.pbxproj")
        && rename("$work/$this->exe.app", $app)
            || throw new RuntimeException('cannot stage the archive project');
        if (is_file($this->manifest)) {
            $privacy = json_decode(Cmd::run(['plutil', '-convert', 'json', '-o', '-', $this->manifest]), true);
            is_array($privacy['NSPrivacyAccessedAPITypes'] ?? null) && $privacy['NSPrivacyAccessedAPITypes'] !== []
                || throw new RuntimeException('declare required-reason API uses in ios/PrivacyInfo.xcprivacy');
            copy($this->manifest, "$app/PrivacyInfo.xcprivacy")
                || throw new RuntimeException('cannot copy the privacy manifest');
        }
        // Signing the archive needs an unlocked development key. Xcode can sign
        // the unsigned archive at export with the authorized distribution team.
        $this->runApple([
            'xcodebuild',
            '-quiet',
            '-project',
            $proj,
            '-scheme',
            'MyPHP',
            '-configuration',
            'Release',
            '-destination',
            'generic/platform=iOS',
            '-derivedDataPath',
            "$work/DerivedData",
            '-archivePath',
            $archive,
            "PRODUCT_BUNDLE_IDENTIFIER={$this->c['identifier']}",
            "PRODUCT_NAME=$this->exe",
            'TARGETED_DEVICE_FAMILY=' . implode(',', $this->families),
            "IPHONEOS_DEPLOYMENT_TARGET={$this->c['ios']['minimumVersion']}",
            'CODE_SIGNING_ALLOWED=NO',
            'CODE_SIGNING_REQUIRED=NO',
            'archive',
        ], 'archive');
        $this->verify("$archive/Products/Applications/$this->exe.app");
        if ($this->mode === 'archive') {
            return;
        }
        $options = "$work/ExportOptions.plist";
        file_put_contents($options, Bundle::xml($this->exportOptions()))
            || throw new RuntimeException('cannot write export options');
        $this->runApple([
            'xcodebuild',
            '-exportArchive',
            '-archivePath',
            $archive,
            '-exportPath',
            "$work/export",
            '-exportOptionsPlist',
            $options,
            ...$this->auth,
        ], 'export');
        $actual = json_decode(Cmd::run([
            'plutil',
            '-convert',
            'json',
            '-o',
            '-',
            "$work/export/ExportOptions.plist",
        ]), true);
        foreach ($this->exportOptions() as $key => $expected) {
            ($actual[$key] ?? null) === $expected || throw new RuntimeException("unexpected export option $key");
        }
        $ipas = glob("$work/export/*.ipa") ?: [];
        count($ipas) === 1 || throw new RuntimeException('expected one freshly exported IPA');
        Cmd::run(['ditto', '-x', '-k', $ipas[0], "$work/verify"]);
        $signed = "$work/verify/Payload/$this->exe.app";
        $this->verify($signed);
        Cmd::run(['codesign', '--verify', '--deep', '--strict', $signed]);
        Cmd::run(['codesign', '-d', '--xml', '--entitlements', "$work/signed.plist", $signed]);
        $profile = Provisioning::read((string) @file_get_contents("$signed/embedded.mobileprovision"));
        $entitlements = json_decode(Cmd::run(['plutil', '-convert', 'json', '-o', '-', "$work/signed.plist"]), true);
        if (!$profile || !$this->matchesStoreProfile($profile, $entitlements)) {
            throw new RuntimeException('expected an App Store signature and matching profile for the app and team');
        }
        rename($ipas[0], "$out/$this->exe.ipa") || throw new RuntimeException('cannot save the verified IPA');
    }

    public function matchesStoreProfile(array $profile, array $signed): bool
    {
        return (
            $profile['team'] === $this->team
            && $profile['expires'] > time()
            && $profile['devices'] === []
            && (explode('.', $profile['appId'], 2)[1] ?? '') === $this->c['identifier']
            && ($profile['entitlements']['get-task-allow'] ?? true) === false
            && ($profile['entitlements']['beta-reports-active'] ?? false) === true
            && ($signed['application-identifier'] ?? '') === $profile['appId']
            && ($signed['com.apple.developer.team-identifier'] ?? '') === $this->team
            && ($signed['get-task-allow'] ?? false) === false
            && ($signed['beta-reports-active'] ?? false) === true
        );
    }

    public function exportOptions(): array
    {
        return [
            'method' => 'app-store-connect',
            'destination' => 'export',
            'teamID' => $this->team,
            'signingStyle' => 'automatic',
            'manageAppVersionAndBuildNumber' => false,
            'testFlightInternalTestingOnly' => true,
        ];
    }

    private function verify(string $app): void
    {
        $plist = json_decode(Cmd::run(['plutil', '-convert', 'json', '-o', '-', "$app/Info.plist"]), true);
        foreach ([
            'CFBundleIdentifier' => $this->c['identifier'],
            'CFBundleShortVersionString' => $this->version,
            'CFBundleDisplayName' => $this->c['displayName'],
            'CFBundleVersion' => $this->number,
            'CFBundleExecutable' => $this->exe,
            'CFBundleSupportedPlatforms' => ['iPhoneOS'],
            'MinimumOSVersion' => $this->c['ios']['minimumVersion'],
            'MyPHPProduction' => true,
        ] as $key => $expected) {
            ($plist[$key] ?? null) === $expected || throw new RuntimeException("unexpected archived $key");
        }
        if (!preg_match('/^iphoneos[0-9.]+$/D', $plist['DTSDKName'] ?? '') || !ctype_digit($plist['DTXcode'] ?? '')) {
            throw new RuntimeException('missing Xcode or SDK archive metadata');
        }
        $families = $plist['UIDeviceFamily'] ?? [];
        sort($families);
        $expected = $this->families;
        sort($expected);
        if (
            $families !== $expected
            || isset($plist['MyPHPRun'])
            || !is_file("$app/Assets.car")
            || is_file($this->manifest) && !is_file("$app/PrivacyInfo.xcprivacy")
        ) {
            throw new RuntimeException('invalid device family, release settings or resources');
        }
        $binary = "$app/$this->exe";
        $symbols = Cmd::run(['xcrun', 'nm', '-g', $binary]);
        str_contains($symbols, ' _myphp_app_blob_end') || throw new RuntimeException('missing embedded app');
        $build = Cmd::run(['xcrun', 'vtool', '-show-build', $binary]);
        if (
            trim(Cmd::run(['xcrun', 'lipo', '-archs', $binary])) !== 'arm64'
            || !preg_match('/\bplatform IOS\b/', $build)
            || !preg_match('/\bminos ' . preg_quote($plist['MinimumOSVersion'], '/') . '\s/', $build)
        ) {
            throw new RuntimeException('expected an arm64 device executable with the requested minimum iOS version');
        }
    }

    public function deliver(string $out): void
    {
        if (!in_array($this->mode, ['validate', 'upload'], true)) {
            return;
        }
        $ipa = "$out/$this->exe.ipa";
        $hash = hash_file('sha256', $ipa);
        $this->runApple(['xcrun', 'altool', '--validate-app', $ipa, ...$this->transport], 'validation');
        if ($this->mode === 'upload') {
            $hash !== false && $hash === hash_file('sha256', $ipa)
                || throw new RuntimeException('IPA changed after validation');
            $this->runApple(['xcrun', 'altool', '--upload-package', $ipa, ...$this->transport], 'upload');
        }
    }

    private function runApple(array $cmd, string $stage): void
    {
        [$code, $log] = Cmd::output($cmd);
        if ($code !== 0) {
            if ($stage === 'upload') {
                throw new RuntimeException('Upload not confirmed. Check App Store Connect before retrying.');
            }
            if ($stage === 'validation' && str_contains($log, 'Unable to find Apple ID for Bundle ID')) {
                throw new RuntimeException(
                    'Apple cannot find the iOS app record. Check App Store Connect and key access; registering a bundle ID alone is not enough.',
                );
            }
            $errors = preg_grep('/\berror[: ]/i', explode("\n", $log));
            $message = implode("\n", array_slice($errors, -4));
            $safe = str_replace([...$this->auth, ...$this->transport, $this->team], '[redacted]', $message);
            throw new RuntimeException("Apple $stage failed ($code). $safe");
        }
    }
}
