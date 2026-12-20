<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\Native\Plist;
use RuntimeException;

/**
 * iOS provisioning profiles, as Xcode's automatic signing uses them: an app
 * runs on an iPhone signed by an Apple Development (or Distribution)
 * certificate, with a profile in it (embedded.mobileprovision) that names
 * the team, the app's identifier (or a wildcard of it), the devices it may
 * run on and the certificates that may sign it, and with the entitlements
 * the profile allows. `myphp run` and `myphp build` find the profile for
 * the app in the profiles Xcode keeps (or take ios.provisioningProfile),
 * sign with the identity in the keychain whose certificate the profile
 * names (or ios.signingIdentity), and give codesign the entitlements the
 * app needs of it. Not the reference implementation's.
 *
 * @internal
 */
final class Provisioning
{
    /** Where Xcode keeps the profiles it downloads and makes: Xcode 16 and later, then before. */
    public const DIRS = [
        'Library/Developer/Xcode/UserData/Provisioning Profiles',
        'Library/MobileDevice/Provisioning Profiles',
    ];

    /**
     * What a profile ($bytes, a .mobileprovision: a property list in a CMS
     * signature) says, or null for no iOS profile: its name and UUID, its
     * team, the app identifier it is for (TEAM.com.example.app, or a
     * wildcard: TEAM.*, TEAM.com.example.*), when it expires, the devices
     * it lists (null: all, an enterprise profile's), the SHA-1 of the
     * certificates that may sign with it, its entitlements.
     *
     * @return array{name: string, uuid: string, team: string, appId: string, expires: int, devices: ?list<string>, certs: list<string>, entitlements: array<string, mixed>}|null
     */
    public static function read(string $bytes): ?array
    {
        return self::readPlatform($bytes, 'iOS', 'application-identifier');
    }

    /**
     * What a macOS provisioning profile ($bytes, a .provisionprofile) says, or
     * null for no macOS profile. macOS profiles name Platform "OSX" and carry
     * com.apple.application-identifier instead of iOS's application-identifier.
     *
     * @return array{name: string, uuid: string, team: string, appId: string, expires: int, devices: ?list<string>, certs: list<string>, entitlements: array<string, mixed>}|null
     */
    public static function readMac(string $bytes): ?array
    {
        return self::readPlatform($bytes, 'OSX', 'com.apple.application-identifier');
    }

    /**
     * @return array{name: string, uuid: string, team: string, appId: string, expires: int, devices: ?list<string>, certs: list<string>, entitlements: array<string, mixed>}|null
     */
    private static function readPlatform(string $bytes, string $platform, string $appIdKey): ?array
    {
        $from = strpos($bytes, '<?xml');
        $to = $from === false ? false : strpos($bytes, '</plist>', $from);
        if ($to === false) {
            return null;
        }
        try {
            $p = Plist::parse(substr($bytes, $from, $to + 8 - $from));
        } catch (RuntimeException) {
            return null;
        }
        $e = $p['Entitlements'] ?? null;
        $platforms = $p['Platform'] ?? ['iOS'];
        if (
            !is_array($p)
            || !is_array($e)
            || !is_string($e[$appIdKey] ?? null)
            || !in_array($platform, (array) $platforms, true)
        ) {
            return null;
        }
        $expires = strtotime((string) ($p['ExpirationDate'] ?? '')) ?: 0;
        $certs = array_map(
            fn(string $der) => strtoupper(sha1((string) base64_decode(preg_replace('/\s+/', '', $der) ?? '', true))),
            array_filter((array) ($p['DeveloperCertificates'] ?? []), 'is_string'),
        );
        return [
            'name' => (string) ($p['Name'] ?? ''),
            'uuid' => (string) ($p['UUID'] ?? ''),
            'team' => (string) (($p['TeamIdentifier'] ?? [])[0] ?? strtok($e[$appIdKey], '.')),
            'appId' => $e[$appIdKey],
            'expires' => $expires,
            'devices' => ($p['ProvisionsAllDevices'] ?? false) === true
                ? null
                : array_values(array_filter((array) ($p['ProvisionedDevices'] ?? []), 'is_string')),
            'certs' => array_values($certs),
            'entitlements' => $e,
        ];
    }

    /**
     * How well profile $p fits the app $bundleId, of team $team ('' any) on
     * the device $udid ('' none: a build for any): 0 not at all (another
     * app, team or device, or expired at $now); else more for the app's own
     * identifier than for a wildcard, the longer the wildcard the more.
     *
     * @param array{team: string, appId: string, expires: int, devices: ?list<string>} $p
     */
    public static function fit(array $p, string $bundleId, string $team, string $udid, int $now): int
    {
        if ($p['expires'] <= $now || $team !== '' && $p['team'] !== $team) {
            return 0;
        }
        if (
            $udid !== ''
            && $p['devices'] !== null
            && !in_array(strtoupper($udid), array_map('strtoupper', $p['devices']), true)
        ) {
            return 0;
        }
        $app = substr($p['appId'], strlen($p['team']) + 1); // after "TEAM."
        if ($app === $bundleId) {
            return 1000;
        }
        if (str_ends_with($app, '*') && str_starts_with($bundleId, substr($app, 0, -1))) {
            return 1 + strlen($app);
        }
        return 0;
    }

    /**
     * The profile among $profiles that fits best (fit()), the one that
     * expires last of those that fit as well; null for none.
     *
     * @param list<array{team: string, appId: string, expires: int, devices: ?list<string>}> $profiles
     */
    public static function choose(array $profiles, string $bundleId, string $team, string $udid, int $now): ?array
    {
        $best = null;
        $bestFit = 0;
        foreach ($profiles as $p) {
            $fit = self::fit($p, $bundleId, $team, $udid, $now);
            if ($fit > $bestFit || $fit > 0 && $fit === $bestFit && $p['expires'] > $best['expires']) {
                [$best, $bestFit] = [$p, $fit];
            }
        }
        return $best;
    }

    /**
     * The entitlements the app is signed with under profile $p, as Xcode's
     * for an app that asks for no capability: its identifier, its team,
     * whether a debugger may attach (a development profile's
     * get-task-allow, which `myphp run` needs to show the app's log), and
     * its keychain group where the profile has keychain groups (the
     * Keychain, Native\Keychain). What the profile allows beyond that (a
     * wildcard's "*" values among them) is not the app's to claim.
     *
     * @param array{team: string, entitlements: array<string, mixed>} $p
     * @return array<string, mixed>
     */
    public static function entitlements(array $p, string $bundleId): array
    {
        $id = "{$p['team']}.$bundleId";
        $e = [
            'application-identifier' => $id,
            'com.apple.developer.team-identifier' => $p['team'],
            'get-task-allow' => ($p['entitlements']['get-task-allow'] ?? false) === true,
        ];
        if (isset($p['entitlements']['keychain-access-groups'])) {
            $e['keychain-access-groups'] = [$id];
        }
        return $e;
    }

    /**
     * Whether profile $p authorizes keychain access group $group (either an
     * exact match or a trailing "*" wildcard such as "TEAM.*").
     *
     * @param array{entitlements: array<string, mixed>} $p
     */
    public static function allowsKeychainGroup(array $p, string $group): bool
    {
        $allowed = $p['entitlements']['keychain-access-groups'] ?? null;
        if (!is_array($allowed) || $group === '') {
            return false;
        }
        foreach ($allowed as $entry) {
            if (!is_string($entry) || $entry === '') {
                continue;
            }
            if ($entry === $group) {
                return true;
            }
            if (str_ends_with($entry, '*') && str_starts_with($group, substr($entry, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The macOS entitlements needed for Chromium WebAuthn Touch ID passkeys
     * under macOS profile $p: com.apple.application-identifier,
     * com.apple.developer.team-identifier, and keychain-access-groups holding
     * "<TEAM>.<bundleId>.webauthn" (matching Chrome's app-entitlements). Returns
     * an empty array when the profile does not authorize that keychain group.
     *
     * @param array{team: string, entitlements: array<string, mixed>} $p
     * @return array<string, mixed>
     */
    public static function macWebAuthnEntitlements(array $p, string $bundleId): array
    {
        $appId = "{$p['team']}.$bundleId";
        $group = "$appId.webauthn";
        if (!self::allowsKeychainGroup($p, $group)) {
            return [];
        }
        return [
            'com.apple.application-identifier' => $appId,
            'com.apple.developer.team-identifier' => $p['team'],
            'keychain-access-groups' => [$group],
        ];
    }

    /**
     * Merges generated entitlements $extra into an existing entitlements map $base
     * without clobbering existing values; array-valued keys (such as
     * keychain-access-groups) union unique entries preserving order.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function mergeEntitlements(array $base, array $extra): array
    {
        foreach ($extra as $key => $value) {
            if (!array_key_exists($key, $base)) {
                $base[$key] = $value;
            } elseif (is_array($base[$key]) && is_array($value)) {
                $base[$key] = array_values(array_unique([...$base[$key], ...$value]));
            }
        }
        return $base;
    }

    /**
     * Resolves signing identity $identity (a 40-hex SHA-1 hash or a certificate
     * display name) against `security find-identity -v -p codesigning` output to
     * its uppercase SHA-1 hash, or null if not found.
     */
    public static function identityHash(string $identity, string $found): ?string
    {
        if ($identity === '' || $identity === '-') {
            return null;
        }
        preg_match_all('/^\s*\d+\)\s+([0-9A-F]{40})\s+"([^"]+)"/mi', $found, $m, PREG_SET_ORDER);
        $upper = strtoupper($identity);
        foreach ($m as $row) {
            $hash = strtoupper($row[1]);
            if ($hash === $upper || $row[2] === $identity) {
                return $hash;
            }
        }
        return null;
    }

    /**
     * Whether profile $p authorizes signing with $identity (name or SHA-1 hash)
     * given `security find-identity -v -p codesigning` output.
     *
     * @param array{certs: list<string>} $p
     */
    public static function matchesIdentity(array $p, string $identity, string $found): bool
    {
        $hash = self::identityHash($identity, $found);
        return $hash !== null && in_array($hash, $p['certs'], true);
    }

    /**
     * Extracts this Mac's Provisioning UDID (falling back to Hardware UUID) from
     * `system_profiler SPHardwareDataType` output.
     */
    public static function macUdidFromProfiler(string $output): string
    {
        if (preg_match('/^\s*Provisioning UDID:\s*(\S+)/m', $output, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^\s*Hardware UUID:\s*(\S+)/m', $output, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    /**
     * Resolves signing identity $identity (a 40-hex SHA-1 hash or a certificate
     * display name) against `security find-identity -v -p codesigning` output to
     * its display name, or null if not found.
     */
    public static function identityName(string $identity, string $found): ?string
    {
        if ($identity === '' || $identity === '-') {
            return null;
        }
        preg_match_all('/^\s*\d+\)\s+([0-9A-F]{40})\s+"([^"]+)"/mi', $found, $m, PREG_SET_ORDER);
        $upper = strtoupper($identity);
        foreach ($m as $row) {
            if (strtoupper($row[1]) === $upper || $row[2] === $identity) {
                return $row[2];
            }
        }
        return null;
    }

    /**
     * Whether $identity resolves to a development signing certificate
     * ("Apple Development" or "Mac Developer") that Xcode automatic signing can
     * provision on demand.
     */
    public static function isDevelopmentIdentity(string $identity, string $found): bool
    {
        $name = self::identityName($identity, $found);
        return $name !== null && in_array(strstr($name, ':', true), Codesign::DEVELOPMENT, true);
    }

    /**
     * Finds the PEM certificate for SHA-1 $hash in `security find-certificate -a -Z -p`
     * output, or null if absent.
     */
    public static function certPemByHash(string $dump, string $hash): ?string
    {
        $upper = strtoupper($hash);
        if (preg_match('/^[0-9A-F]{40}$/', $upper) !== 1) {
            return null;
        }
        $pattern = '/SHA-1 hash:\s*' . $upper . '\b.*?(-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----)/si';
        return preg_match($pattern, $dump, $m) === 1 ? $m[1] . "\n" : null;
    }

    /**
     * Extracts the 10-character Apple Team ID from an X.509 certificate PEM's
     * Subject Organizational Unit (OU), or null if unavailable.
     */
    public static function teamIdFromCertPem(string $pem): ?string
    {
        if (!function_exists('openssl_x509_parse')) {
            return null;
        }
        $parsed = @openssl_x509_parse($pem);
        $ou = is_array($parsed) ? $parsed['subject']['OU'] ?? null : null;
        foreach (is_array($ou) ? $ou : [$ou] as $value) {
            if (is_string($value) && preg_match('/^[A-Z0-9]{10}$/', $value) === 1) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Builds the files of a minimal temporary Xcode project for automatic
     * provisioning (`xcodebuild -allowProvisioningUpdates`) on macOS or iOS.
     *
     * @param array<string, mixed> $entitlements
     * @return array<string, string>
     */
    public static function xcodeProvisionProject(
        string $platform,
        string $bundleId,
        string $teamId,
        array $entitlements = [],
    ): array {
        if ($platform !== 'macos' && $platform !== 'ios') {
            throw new RuntimeException("unsupported Xcode provisioning platform: $platform");
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*$/', $bundleId) !== 1) {
            throw new RuntimeException("invalid bundle identifier for Xcode provisioning: $bundleId");
        }
        if (preg_match('/^[A-Z0-9]{10}$/', $teamId) !== 1) {
            throw new RuntimeException("invalid Apple team identifier for Xcode provisioning: $teamId");
        }
        $settings = [
            'CODE_SIGN_IDENTITY = "Apple Development";',
            'CODE_SIGN_STYLE = Automatic;',
            "DEVELOPMENT_TEAM = $teamId;",
            'INFOPLIST_FILE = Info.plist;',
            "PRODUCT_BUNDLE_IDENTIFIER = \"$bundleId\";",
            'PRODUCT_NAME = Provision;',
        ];
        if ($platform === 'macos') {
            $settings[] = 'MACOSX_DEPLOYMENT_TARGET = 13.0;';
            $settings[] = 'SDKROOT = macosx;';
        } else {
            $settings[] = 'IPHONEOS_DEPLOYMENT_TARGET = 16.0;';
            $settings[] = 'SDKROOT = iphoneos;';
            $settings[] = 'TARGETED_DEVICE_FAMILY = "1,2";';
        }
        if ($entitlements !== []) {
            $settings[] = 'CODE_SIGN_ENTITLEMENTS = Provision.entitlements;';
        }
        sort($settings, SORT_STRING);
        $settingsBlock = implode("\n\t\t\t\t", $settings);

        $pbxproj = <<<PBXPROJ
        // !\$*UTF8*\$!
        {
        	archiveVersion = 1;
        	classes = {
        	};
        	objectVersion = 56;
        	objects = {

        /* Begin PBXBuildFile section */
        		AA0000000000000000000001 /* main.c in Sources */ = {isa = PBXBuildFile; fileRef = AA0000000000000000000002 /* main.c */; };
        /* End PBXBuildFile section */

        /* Begin PBXFileReference section */
        		AA0000000000000000000002 /* main.c */ = {isa = PBXFileReference; lastKnownFileType = sourcecode.c.c; path = main.c; sourceTree = "<group>"; };
        		AA0000000000000000000003 /* Provision.app */ = {isa = PBXFileReference; explicitFileType = wrapper.application; includeInIndex = 0; path = Provision.app; sourceTree = BUILT_PRODUCTS_DIR; };
        /* End PBXFileReference section */

        /* Begin PBXGroup section */
        		AA0000000000000000000004 = {
        			isa = PBXGroup;
        			children = (
        				AA0000000000000000000002 /* main.c */,
        				AA0000000000000000000003 /* Provision.app */,
        			);
        			sourceTree = "<group>";
        		};
        /* End PBXGroup section */

        /* Begin PBXNativeTarget section */
        		AA0000000000000000000005 /* Provision */ = {
        			isa = PBXNativeTarget;
        			buildConfigurationList = AA0000000000000000000008 /* Build configuration list for PBXNativeTarget "Provision" */;
        			buildPhases = (
        				AA0000000000000000000006 /* Sources */,
        			);
        			buildRules = (
        			);
        			dependencies = (
        			);
        			name = Provision;
        			productName = Provision;
        			productReference = AA0000000000000000000003 /* Provision.app */;
        			productType = "com.apple.product-type.application";
        		};
        /* End PBXNativeTarget section */

        /* Begin PBXProject section */
        		AA0000000000000000000009 /* Project object */ = {
        			isa = PBXProject;
        			attributes = {
        				TargetAttributes = {
        					AA0000000000000000000005 = {
        						DevelopmentTeam = $teamId;
        						ProvisioningStyle = Automatic;
        					};
        				};
        			};
        			buildConfigurationList = AA000000000000000000000A /* Build configuration list for PBXProject "Provision" */;
        			compatibilityVersion = "Xcode 14.0";
        			developmentRegion = en;
        			hasScannedForEncodings = 0;
        			knownRegions = (
        				en,
        			);
        			mainGroup = AA0000000000000000000004;
        			productRefGroup = AA0000000000000000000004;
        			projectDirPath = "";
        			projectRoot = "";
        			targets = (
        				AA0000000000000000000005 /* Provision */,
        			);
        		};
        /* End PBXProject section */

        /* Begin PBXSourcesBuildPhase section */
        		AA0000000000000000000006 /* Sources */ = {
        			isa = PBXSourcesBuildPhase;
        			buildActionMask = 2147483647;
        			files = (
        				AA0000000000000000000001 /* main.c in Sources */,
        			);
        			runOnlyForDeploymentPostprocessing = 0;
        		};
        /* End PBXSourcesBuildPhase section */

        /* Begin XCBuildConfiguration section */
        		AA000000000000000000000B /* Debug */ = {
        			isa = XCBuildConfiguration;
        			buildSettings = {
        				$settingsBlock
        			};
        			name = Debug;
        		};
        		AA000000000000000000000C /* Debug */ = {
        			isa = XCBuildConfiguration;
        			buildSettings = {
        			};
        			name = Debug;
        		};
        /* End XCBuildConfiguration section */

        /* Begin XCConfigurationList section */
        		AA0000000000000000000008 /* Build configuration list for PBXNativeTarget "Provision" */ = {
        			isa = XCConfigurationList;
        			buildConfigurations = (
        				AA000000000000000000000B /* Debug */,
        			);
        			defaultConfigurationIsVisible = 0;
        			defaultConfigurationName = Debug;
        		};
        		AA000000000000000000000A /* Build configuration list for PBXProject "Provision" */ = {
        			isa = XCConfigurationList;
        			buildConfigurations = (
        				AA000000000000000000000C /* Debug */,
        			);
        			defaultConfigurationIsVisible = 0;
        			defaultConfigurationName = Debug;
        		};
        /* End XCConfigurationList section */
        	};
        	rootObject = AA0000000000000000000009 /* Project object */;
        }
        PBXPROJ;

        $scheme = <<<'XCSCHEME'
        <?xml version="1.0" encoding="UTF-8"?>
        <Scheme
           LastUpgradeVersion = "1400"
           version = "1.7">
           <BuildAction
              parallelizeBuildables = "YES"
              buildImplicitDependencies = "YES">
              <BuildActionEntries>
                 <BuildActionEntry
                    buildForTesting = "YES"
                    buildForRunning = "YES"
                    buildForProfiling = "YES"
                    buildForArchiving = "YES"
                    buildForAnalyzing = "YES">
                    <BuildableReference
                       BuildableIdentifier = "primary"
                       BlueprintIdentifier = "AA0000000000000000000005"
                       BuildableName = "Provision.app"
                       BlueprintName = "Provision"
                       ReferencedContainer = "container:Provision.xcodeproj">
                    </BuildableReference>
                 </BuildActionEntry>
              </BuildActionEntries>
           </BuildAction>
        </Scheme>
        XCSCHEME;

        $files = [
            'Provision.xcodeproj/project.pbxproj' => $pbxproj . "\n",
            'Provision.xcodeproj/xcshareddata/xcschemes/Provision.xcscheme' => $scheme . "\n",
            'Info.plist' => Bundle::xml([
                'CFBundleExecutable' => '$(EXECUTABLE_NAME)',
                'CFBundleIdentifier' => '$(PRODUCT_BUNDLE_IDENTIFIER)',
                'CFBundleInfoDictionaryVersion' => '6.0',
                'CFBundleName' => '$(PRODUCT_NAME)',
                'CFBundlePackageType' => 'APPL',
                'CFBundleShortVersionString' => '1.0',
                'CFBundleVersion' => '1',
            ]),
            'main.c' => "int main(void) { return 0; }\n",
        ];
        if ($entitlements !== []) {
            $files['Provision.entitlements'] = Bundle::xml($entitlements);
        }
        return $files;
    }

    /**
     * Builds the `xcodebuild` command that creates/downloads an Xcode-managed
     * provisioning profile for the generated stub project in $projectDir.
     *
     * @return list<string>
     */
    public static function xcodeProvisionCommand(string $projectDir, string $platform, string $udid = ''): array
    {
        $dest = match ($platform) {
            'macos' => 'platform=macOS',
            'ios' => $udid !== '' ? "id=$udid" : 'generic/platform=iOS',
            default => throw new RuntimeException("unsupported Xcode provisioning platform: $platform"),
        };
        return [
            'xcodebuild',
            '-project',
            "$projectDir/Provision.xcodeproj",
            '-scheme',
            'Provision',
            '-configuration',
            'Debug',
            '-destination',
            $dest,
            '-derivedDataPath',
            "$projectDir/dd",
            '-allowProvisioningUpdates',
            '-allowProvisioningDeviceRegistration',
            'ONLY_ACTIVE_ARCH=YES',
            'build',
        ];
    }

    /**
     * The signing identity in the keychain for profile $p, by the SHA-1 of
     * its certificate, as codesign takes it: the first valid identity of
     * $found (`security find-identity -v -p codesigning`'s output) whose
     * certificate the profile names; null for none.
     *
     * @param array{certs: list<string>} $p
     */
    public static function identity(array $p, string $found): ?string
    {
        preg_match_all('/^\s*\d+\)\s+([0-9A-F]{40})\s+"/m', $found, $m);
        foreach ($m[1] as $hash) {
            if (in_array($hash, $p['certs'], true)) {
                return $hash;
            }
        }
        return null;
    }
}
