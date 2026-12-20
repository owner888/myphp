<?php

// Explicit M0 development tool; no SDK downloads occur in an app or ordinary build.
declare(strict_types=1);

use MyPHP\Logger;
use MyPHP\Native\Build\CefSdk;
use MyPHP\Native\Build\Cmd;

require __DIR__ . '/../src/autoload.php';
Logger::console(true);
Logger::setLevel(Logger::INFO);
try {
    $mode = $argv[1] ?? '';
    $flags = array_slice($argv, 2);
    $runModes = [
        'smoke',
        'smoke-ui',
        'smoke-composition',
        'smoke-diagnostic',
        'smoke-idle',
        'smoke-navigation',
        'smoke-multi',
        'smoke-api',
        'smoke-http',
        'smoke-stop',
        'smoke-progressive',
        'smoke-find-scroll',
        'smoke-favicon',
        'smoke-profile',
        'smoke-site-data',
        'smoke-profile-reset',
        'smoke-profiles',
        'smoke-profiles-restart',
        'smoke-profiles-reset',
        'smoke-profiles-named-reset',
        'smoke-private',
        'smoke-permissions',
        'smoke-permissions-restart',
        'smoke-auth',
        'smoke-certificates',
        'smoke-upload',
    ];
    if (
        array_diff($flags, ['--diagnostic', '--fixture-keychain']) !== []
        || count(array_unique($flags)) !== count($flags)
        || $flags !== [] && !in_array($mode, $runModes, true)
        || !in_array($mode, ['probe', 'helper', 'smoke-build', 'smoke-package', ...$runModes], true)
    ) {
        throw new InvalidArgumentException(
            'Usage: php -d ffi.enable=1 scripts/cef-sdk.php probe|helper|smoke-build|smoke-package|smoke|smoke-ui|smoke-composition|smoke-diagnostic|smoke-idle|smoke-navigation|smoke-multi|smoke-api|smoke-http|smoke-stop|smoke-progressive|smoke-find-scroll|smoke-favicon|smoke-profile|smoke-site-data|smoke-profile-reset|smoke-profiles|smoke-profiles-restart|smoke-profiles-reset|smoke-profiles-named-reset|smoke-private|smoke-permissions|smoke-permissions-restart|smoke-auth|smoke-certificates|smoke-upload [--diagnostic] [--fixture-keychain]',
        );
    }
    $diagnosticFlag = in_array('--diagnostic', $flags, true);
    if (
        in_array(
            $mode,
            [
                'smoke-profile',
                'smoke-profile-reset',
                'smoke-profiles-restart',
                'smoke-profiles-reset',
                'smoke-profiles-named-reset',
                'smoke-permissions-restart',
            ],
            true,
        )
        && $diagnosticFlag
    ) {
        throw new InvalidArgumentException('smoke-profile retains separate phase logs; --diagnostic is not supported');
    }
    $fixtureKeychain = in_array('--fixture-keychain', $flags, true);
    if (
        in_array(
            $mode,
            [
                'smoke-http',
                'smoke-stop',
                'smoke-progressive',
                'smoke-favicon',
                'smoke-profile',
                'smoke-site-data',
                'smoke-profile-reset',
                'smoke-profiles',
                'smoke-profiles-restart',
                'smoke-profiles-reset',
                'smoke-profiles-named-reset',
                'smoke-private',
                'smoke-permissions',
                'smoke-permissions-restart',
                'smoke-auth',
                'smoke-certificates',
                'smoke-upload',
            ],
            true,
        )
        && $fixtureKeychain
    ) {
        throw new InvalidArgumentException(
            'HTTP(S) preview requires the real test keychain; do not use --fixture-keychain',
        );
    }
    $home = getenv('HOME');
    if (!is_string($home) || $home === '') {
        throw new RuntimeException('CEF: HOME is required for the SDK cache');
    }
    $cache = "$home/Library/Caches/myphp/cef";
    $sdk = CefSdk::prepare($cache);
    CefSdk::probe($sdk);
    Logger::info(
        'Verified ' . CefSdk::VERSION . ', API ' . CefSdk::API_VERSION . ' (' . CefSdk::API_HASH . ') via PHP FFI',
        'chromium',
    );
    if ($argv[1] === 'helper') {
        $output = "$cache/" . CefSdk::DIRECTORY . '-helper';
        CefSdk::buildHelper($sdk, $output);
        Logger::info('Built native macOS helper; not launched by this command', 'chromium');
    } elseif (in_array($argv[1], ['smoke-build', 'smoke-package', ...$runModes], true)) {
        // SDK cache is for development inputs, not application bundles. Launch
        // from a fresh ordinary temporary directory, with an isolated profile.
        $dir = rtrim(sys_get_temp_dir(), '/') . '/myphp-cef-smoke-' . bin2hex(random_bytes(6));
        $bundle = CefSdk::smokeBundle($sdk, $dir);
        Logger::info("Built smoke bundle: $bundle", 'chromium');
        // Exercise native block ownership before opening any AppKit/CEF GUI.
        $ownership = FFI::cdef(
            'int myphp_cef_test_favicon_queue_ownership(void);',
            "$bundle/Contents/Frameworks/myphp-cef-host.dylib",
        );
        if ($ownership->myphp_cef_test_favicon_queue_ownership() !== 1) {
            throw new RuntimeException('CEF queued favicon block did not retain its page');
        }
        Logger::info('CEF native queued favicon ownership passed', 'chromium');
        if ($argv[1] === 'smoke-build') {
            exit(0);
        }
        if ($argv[1] === 'smoke-package') {
            // Preserve the entire signed app (including framework symlinks),
            // verify the extracted copy, and keep the ZIP for interactive testing.
            $archive = "$dir/MyPHP CEF Probe.zip";
            Cmd::run(['ditto', '-c', '-k', '--sequesterRsrc', '--keepParent', $bundle, $archive]);
            $verify = "$dir/verify";
            mkdir($verify, 0700);
            Cmd::run(['ditto', '-x', '-k', $archive, $verify]);
            Cmd::run(['codesign', '--verify', '--deep', '--strict', "$verify/" . basename($bundle)]);
            Cmd::run(['rm', '-rf', $verify]); // only the freshly extracted verification copy
            Logger::info(
                'Verified portable test ZIP (not notarized): '
                    . $archive
                    . ', '
                    . round(filesize($archive) / 1048576, 1)
                    . ' MiB, SHA-256 '
                    . hash_file('sha256', $archive),
                'chromium',
            );
            exit(0);
        }
        $profile = "$dir/profile";
        mkdir($profile, 0700);
        Logger::info('Starting a local ad-hoc signed MyPHP micro bundle', 'chromium');
        $log = "$dir/smoke.log";
        $composition = $argv[1] === 'smoke-composition';
        $interactive = $composition || $argv[1] === 'smoke-ui';
        $diagnostic = $argv[1] === 'smoke-diagnostic' || $diagnosticFlag;
        $idle = $argv[1] === 'smoke-idle';
        $navigation = $argv[1] === 'smoke-navigation';
        $multi = $argv[1] === 'smoke-multi';
        $api = $argv[1] === 'smoke-api';
        $findScroll = $argv[1] === 'smoke-find-scroll';
        $favicon = $argv[1] === 'smoke-favicon';
        $resetProfile = in_array($mode, ['smoke-profile-reset', 'smoke-profiles-reset'], true);
        $profiles = $mode === 'smoke-profiles';
        $namedReset = $mode === 'smoke-profiles-named-reset';
        $profilesRestart = in_array(
            $mode,
            ['smoke-profiles-restart', 'smoke-profiles-reset', 'smoke-profiles-named-reset'],
            true,
        );
        $permissionRestart = $mode === 'smoke-permissions-restart';
        $profileSmoke = $mode === 'smoke-profile' || $resetProfile || $profilesRestart || $permissionRestart;
        $siteData = $mode === 'smoke-site-data';
        $private = $mode === 'smoke-private';
        $permissions = $mode === 'smoke-permissions' || $permissionRestart;
        $auth = $mode === 'smoke-auth';
        $certificates = $mode === 'smoke-certificates';
        $upload = $mode === 'smoke-upload';
        $uploadFixture = "$dir/upload-fixture";
        if ($upload) {
            mkdir($uploadFixture, 0700);
            file_put_contents("$uploadFixture/fixture-one.txt", "myphp synthetic one\n");
            file_put_contents("$uploadFixture/fixture-two.txt", "myphp synthetic two\n");
        }
        $http = $argv[1] === 'smoke-http';
        $stop = $argv[1] === 'smoke-stop';
        $progressive = $argv[1] === 'smoke-progressive';
        $server = null;
        $streamURL = '';
        if (
            $stop
            || $progressive
            || $favicon
            || $profileSmoke
            || $siteData
            || $profiles
            || $private
            || $permissions
            || $auth
            || $certificates
            || $upload
        ) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            if ($socket === false) {
                throw new RuntimeException('Cannot reserve local fixture port');
            }
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            if ($certificates) {
                // New untrusted test certificate; never install it in trust
                // stores or disable Chromium's normal certificate checks.
                file_put_contents(
                    "$dir/tls.cnf",
                    "[req]\nprompt=no\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\nCN=127.0.0.1\n[ext]\nsubjectAltName=IP:127.0.0.1\n",
                );
                Cmd::run([
                    'openssl',
                    'req',
                    '-x509',
                    '-newkey',
                    'rsa:2048',
                    '-nodes',
                    '-days',
                    '1',
                    '-config',
                    "$dir/tls.cnf",
                    '-keyout',
                    "$dir/tls-key.pem",
                    '-out',
                    "$dir/tls-cert.pem",
                ]);
                chmod("$dir/tls-key.pem", 0600);
                $serverCommand = [
                    'openssl',
                    's_server',
                    '-accept',
                    $address,
                    '-cert',
                    "$dir/tls-cert.pem",
                    '-key',
                    "$dir/tls-key.pem",
                    '-www',
                ];
            } else {
                $fixture = match (true) {
                    $auth => 'cef_auth_fixture.php',
                    $permissions => 'cef_permission_fixture.php',
                    $upload => 'cef_upload_fixture.php',
                    $profileSmoke || $siteData || $profiles || $private => 'cef_profile_fixture.php',
                    $favicon => 'cef_navigation_fixture.php',
                    default => 'cef_slow_fixture.php',
                };
                $serverCommand = [
                    PHP_BINARY,
                    '-d',
                    'output_buffering=0',
                    '-d',
                    'zlib.output_compression=0',
                    '-S',
                    $address,
                    __DIR__ . '/../tests/' . $fixture,
                ];
            }
            $server = proc_open(
                $serverCommand,
                [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', "$dir/http.log", 'w'], 2 => ['redirect', 1]],
                $pipes,
            );
            if ($server === false) {
                throw new RuntimeException('Cannot launch local streaming fixture');
            }
            register_shutdown_function(static function () use (&$server): void {
                if (is_resource($server)) {
                    proc_terminate($server);
                    proc_close($server);
                }
            });
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $probe = @stream_socket_client("tcp://$address", $errno, $error, 0.1);
                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                if (!proc_get_status($server)['running']) {
                    break;
                }
                usleep(100_000);
            }
            if (!$ready) {
                throw new RuntimeException('Local streaming fixture did not start');
            }
            $streamURL = ($certificates ? 'https://' : 'http://') . $address . '/';
            Logger::info(match ($mode) {
                'smoke-site-data' => 'Testing origin-scoped site data clearing (real test keychain)',
                'smoke-profile'
                    => 'Testing synthetic persistent profile across clean process restarts (real test keychain)',
                'smoke-profile-reset'
                    => 'Testing complete profile reset after shutdown and fresh relaunch (real test keychain)',
                'smoke-profiles',
                'smoke-profiles-restart',
                'smoke-profiles-reset',
                    => 'Testing independent native profile contexts (real test keychain)',
                'smoke-profiles-named-reset'
                    => 'Testing a single named profile reset and deletion (synthetic storage, real keychain)',
                'smoke-private' => 'Testing separate ephemeral private contexts and close acknowledgement',
                'smoke-permissions',
                'smoke-permissions-restart',
                    => 'Testing native site permission decisions with loopback fixture (no position/device or notification delivery)',
                'smoke-auth'
                    => 'Testing native HTTP Basic/Digest challenge lifecycle with synthetic loopback credentials',
                'smoke-certificates' => 'Testing strict rejection of a new self-signed loopback TLS certificate',
                'smoke-upload'
                    => 'Testing actual file-input single/multiple multipart uploads with isolated synthetic files',
                'smoke-favicon' => 'Testing native favicon PNG and document changes (real test keychain)',
                default => 'Testing a slow local page with an early rendering opportunity (real test keychain)',
            }, 'chromium');
        }
        if ($profileSmoke) {
            // Keep the same origin, signed bundle and profile between seed
            // and restore; a separate empty profile is the negative control.
            $empty = "$dir/empty-profile";
            if (!$resetProfile && !$profilesRestart && !$permissionRestart) {
                mkdir($empty, 0700);
            }
            $sentinel = "$dir/fixture-app-settings";
            if ($resetProfile || $namedReset) {
                file_put_contents($sentinel, 'keep');
            }
            $failedPhases = [];
            $phases = match ($mode) {
                'smoke-profile-reset' => ['reset' => $profile, 'reset-check' => $profile],
                'smoke-profiles-restart' => ['seed' => $profile, 'restore' => $profile],
                'smoke-profiles-reset' => ['reset' => $profile, 'empty' => $profile],
                'smoke-profiles-named-reset' => [
                    'named-reset' => $profile,
                    'named-delete' => $profile,
                    'named-check' => $profile,
                ],
                'smoke-permissions-restart' => ['seed' => $profile, 'restore' => $profile],
                default => ['seed' => $profile, 'restore' => $profile, 'empty' => $empty],
            };
            foreach ($phases as $phase => $path) {
                $phaseLog = "$dir/profile-$phase.log";
                $process = proc_open(
                    [
                        "$bundle/Contents/MacOS/MyPHP CEF Probe",
                        $path,
                        $permissionRestart ? '--permissions' : ($profilesRestart ? '--profiles' : '--profile'),
                        $streamURL,
                        $phase,
                    ],
                    [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $phaseLog, 'w'], 2 => ['redirect', 1]],
                    $pipes,
                );
                if ($process === false) {
                    throw new RuntimeException('Cannot launch profile smoke');
                }
                $deadline = hrtime(true) + 90_000_000_000;
                $timedOut = false;
                while (($status = proc_get_status($process))['running']) {
                    if (hrtime(true) >= $deadline) {
                        $timedOut = true;
                        proc_terminate($process);
                        usleep(500_000);
                        if (proc_get_status($process)['running']) {
                            proc_terminate($process, 9);
                        }
                        break;
                    }
                    usleep(100_000);
                }
                $code = proc_close($process);
                if (!$timedOut && $status['exitcode'] >= 0) {
                    $code = $status['exitcode'];
                }
                $output = (string) file_get_contents($phaseLog);
                Logger::info(trim($output), 'chromium');
                if (
                    $timedOut
                    || $code !== 0
                    || !str_contains(
                        $output,
                        $permissionRestart
                            ? 'CEF permission smoke passed; handlers 0/0'
                            : (
                                $profilesRestart
                                    ? 'CEF profile isolation passed; handlers 0/0'
                                    : "CEF profile $phase passed; handlers 0/0"
                            ),
                    )
                ) {
                    $failedPhases[] = $phase;
                    // Never reuse a timed-out or failed seed process's profile.
                    if ($phase === 'seed' || $phase === 'reset' || $namedReset) {
                        break;
                    }
                }
                if ($namedReset) {
                    clearstatcache();
                    $a = $profile . '/profile-' . str_repeat('a', 32);
                    $b = $profile . '/profile-' . str_repeat('b', 32);
                    $resultPath = $profile . '.named-reset-result';
                    $result = is_file($resultPath) ? json_decode((string) file_get_contents($resultPath), true) : null;
                    $ok = $phase === 'named-check'
                        ? $result === null
                        : is_array($result)
                        && $result['id'] === str_repeat('a', 32)
                        && $result['completed'] === true
                        && $result['deleteIdentity'] === ($phase === 'named-delete');
                    if (
                        !$ok
                        || file_exists($a)
                        || file_exists($a . '.reset-retired')
                        || !is_dir($b)
                        || !is_dir($profile . '/Default')
                        || file_get_contents($sentinel) !== 'keep'
                    ) {
                        $failedPhases[] = 'named reset filesystem';
                        break;
                    }
                    Logger::info('CEF named target removed; Default, B, and sibling settings preserved', 'chromium');
                }
                if ($phase === 'reset') {
                    clearstatcache();
                    if (
                        file_exists($profile)
                        || file_exists($profile . '.reset-retired')
                        || !is_file($profile . '.reset-result')
                        || file_get_contents($profile . '.reset-result') !== 'complete'
                        || file_get_contents($sentinel) !== 'keep'
                    ) {
                        $failedPhases[] = 'reset filesystem';
                        break;
                    }
                    Logger::info('CEF retired root removed; sibling settings preserved', 'chromium');
                }
            }
            if ($failedPhases !== []) {
                throw new RuntimeException(
                    'CEF profile failed: '
                    . implode(', ', $failedPhases)
                    . "; logs and isolated bundle retained in $dir",
                );
            }
            Logger::info(match ($mode) {
                'smoke-profile-reset' => 'CEF full profile reset smoke passed',
                'smoke-profiles-restart' => 'CEF persistent profile isolation restart passed',
                'smoke-profiles-reset' => 'CEF all profiles reset smoke passed',
                'smoke-profiles-named-reset' => 'CEF named profile reset/delete smoke passed',
                'smoke-permissions-restart' => 'CEF persistent site permission restart smoke passed',
                default => 'CEF persistent profile smoke passed',
            }, 'chromium');
            exit(0);
        }
        if ($http) {
            Logger::info(
                'Testing real HTTPS with no account input; dismiss the test keychain prompt promptly',
                'chromium',
            );
        }
        if ($api) {
            Logger::info('Testing public WebView/Page local Chromium preview', 'chromium');
        }
        if ($findScroll) {
            Logger::info(
                'Testing native find viewport scrolling (CEF #4372 is an open regression on M158)',
                'chromium',
            );
        }
        if ($diagnostic) {
            Logger::info('Shutdown diagnostics enabled (native watchdog remains unchanged)', 'chromium');
        }
        if ($fixtureKeychain) {
            Logger::info('Isolated fixture keychain: synthetic local test only; no real credentials', 'chromium');
        }
        if ($multi) {
            Logger::info(
                'Testing independent simultaneous pages and closing one without affecting the other',
                'chromium',
            );
        }
        if ($navigation) {
            Logger::info('Testing two local pages, history back/forward and reload', 'chromium');
        }
        if ($idle) {
            Logger::info(
                'Leave page untouched for the 15 second loaded interval; dismiss test keychain prompt promptly',
                'chromium',
            );
        }
        if ($interactive) {
            Logger::info('Try resize and keyboard/IME, then close the window (3 minute test limit)', 'chromium');
        }
        if ($composition) {
            Logger::info(
                'Open the native sheet, check it covers Chromium and accepts input, then dismiss it',
                'chromium',
            );
        }
        $smokeArgs = match ($mode) {
            'smoke-stop' => ['--stop', $streamURL],
            'smoke-progressive' => ['--progressive', $streamURL],
            'smoke-http' => ['--http'],
            'smoke-api' => ['--api'],
            'smoke-find-scroll' => ['--find-scroll'],
            'smoke-favicon' => ['--favicon', $streamURL],
            'smoke-site-data' => ['--site-data', $streamURL],
            'smoke-profiles' => ['--profiles', $streamURL, 'seed'],
            'smoke-private' => ['--private', $streamURL],
            'smoke-permissions' => ['--permissions', $streamURL],
            'smoke-auth' => ['--auth', $streamURL],
            'smoke-certificates' => ['--certificates', $streamURL],
            'smoke-upload' => ['--upload', $streamURL, $uploadFixture],
            'smoke-multi' => ['--multi'],
            'smoke-navigation' => ['--navigation'],
            'smoke-idle' => ['--idle'],
            'smoke-composition' => ['--composition'],
            'smoke-ui' => ['--interactive'],
            default => [],
        };
        $process = proc_open(
            [
                "$bundle/Contents/MacOS/MyPHP CEF Probe",
                $profile,
                ...$smokeArgs,
                ...($fixtureKeychain ? ['--fixture-keychain'] : []),
            ],
            [0 => ['file', Cmd::NULL, 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('CEF: could not launch smoke bundle');
        }
        // Also bound startup: AppKit/CEF can block before PHP's GUI timers run.
        $deadline = hrtime(true) + (($interactive ? 180 : 90) * 1_000_000_000); // three automated cycles or a manual test window
        $timedOut = false;
        $shutdownSeen = null;
        $sampled = false;
        $observedHelpers = [];
        $rssSamples = $cpuSamples = [];
        $nextTreeSample = 0;
        while (($status = proc_get_status($process))['running']) {
            if ($idle && hrtime(true) >= $nextTreeSample) {
                $nextTreeSample = hrtime(true) + 1_000_000_000;
                $tree = CefSdk::processTree(Cmd::run(['ps', '-axo', 'pid=,ppid=,rss=,%cpu=,comm=']), $status['pid']);
                foreach ($tree as $pid => $row) {
                    if ($pid !== $status['pid'] && str_contains($row['command'], 'MyPHP CEF Probe Helper')) {
                        $observedHelpers[$pid] = $row['command'];
                    }
                }
                $progress = (string) file_get_contents($log);
                if (
                    $tree !== []
                    && str_contains($progress, 'CEF real page title and load event received')
                    && !str_contains($progress, 'CEF shutdown requested')
                ) {
                    $rssSamples[] = array_sum(array_column($tree, 'rss')) / 1024;
                    $cpuSamples[] = array_sum(array_column($tree, 'cpu'));
                }
            }
            if ($diagnostic && !$sampled) {
                $progress = (string) file_get_contents($log);
                if (
                    str_contains($progress, 'CEF shutdown requested')
                    && !str_contains($progress, 'CEF shutdown returned')
                ) {
                    $shutdownSeen ??= hrtime(true);
                    if ((hrtime(true) - $shutdownSeen) >= 2_000_000_000) {
                        $sampled = true;
                        // Explicit diagnostic mode only: capture the stalled browser
                        // process before CEF's own watchdog. Never alter its timeout.
                        [$sampleCode, $sampleOutput] = Cmd::output([
                            '/usr/bin/sample',
                            (string) $status['pid'],
                            '2',
                            '10',
                            '-file',
                            "$dir/shutdown.sample.txt",
                        ]);
                        if ($sampleCode === 0) {
                            Logger::info("Shutdown sample: $dir/shutdown.sample.txt", 'chromium');
                        } else {
                            Logger::warn('Shutdown sample unavailable: ' . trim($sampleOutput), 'chromium');
                        }
                    }
                }
            }
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                usleep(500_000);
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                break;
            }
            usleep(100_000);
        }
        $code = proc_close($process);
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
            $server = null;
        }
        if (!$timedOut && $status['exitcode'] >= 0) {
            $code = $status['exitcode'];
        }
        $termination = !$timedOut && $status['signaled'] ? 'signal ' . $status['termsig'] : "exit $code";
        $output = (string) file_get_contents($log);
        Logger::info(trim($output), 'chromium');
        if ($idle) {
            if ($rssSamples !== []) {
                Logger::info(
                    sprintf(
                        'CEF process-tree %d loaded samples: RSS sum mean %.1f MiB, peak %.1f MiB (shared memory may be counted twice); ps CPU mean %.2f%% (rolling estimate)',
                        count($rssSamples),
                        array_sum($rssSamples) / count($rssSamples),
                        max($rssSamples),
                        array_sum($cpuSamples) / count($cpuSamples),
                    ),
                    'chromium',
                );
            } else {
                Logger::warn('No loaded process-tree samples captured', 'chromium');
            }
            $remaining = [];
            foreach ($observedHelpers as $pid => $command) {
                [$psCode, $psOut] = Cmd::output(['ps', '-p', (string) $pid, '-o', 'comm=']);
                if ($psCode === 0 && trim($psOut) === $command) {
                    $remaining[] = $pid;
                }
            }
            Logger::info(
                'CEF observed helper processes ' . count($observedHelpers) . ', still visible after browser exit '
                    . count($remaining),
                'chromium',
            );
            if ($remaining !== []) {
                Logger::warn('Observed helper cleanup incomplete (no helper was killed)', 'chromium');
            }
            if (!str_contains($output, 'CEF helper sandbox initializer succeeded: renderer')) {
                Logger::warn(
                    'Renderer sandbox initializer evidence was not captured; sandbox verification remains open',
                    'chromium',
                );
            }
        }
        $cycles = $interactive || $idle || $navigation ? 1 : 3;
        $passed = match ($mode) {
            'smoke-site-data' => str_contains($output, 'CEF site data smoke passed; handlers 0/0'),
            'smoke-profiles' => str_contains($output, 'CEF profile isolation passed; handlers 0/0'),
            'smoke-private' => str_contains($output, 'CEF private browsing smoke passed; handlers 0/0')
                && (glob($profile . '/profile-*') ?: []) === [],
            'smoke-permissions' => str_contains($output, 'CEF permission smoke passed; handlers 0/0'),
            'smoke-auth' => str_contains($output, 'CEF authentication smoke passed; handlers 0/0'),
            'smoke-certificates' => str_contains($output, 'CEF strict certificate smoke passed; handlers 0/0'),
            'smoke-upload' => str_contains($output, 'CEF file upload smoke passed; handlers 0/0'),
            'smoke-favicon' => str_contains($output, 'CEF native favicon smoke passed'),
            'smoke-find-scroll' => str_contains($output, 'CEF native find scroll smoke passed'),
            'smoke-stop' => str_contains($output, 'CEF public stop-load smoke passed'),
            'smoke-progressive' => str_contains($output, 'CEF public progressive-load smoke passed'),
            'smoke-http' => str_contains($output, 'CEF public HTTP(S) preview smoke passed'),
            'smoke-api' => str_contains($output, 'CEF public WebView API smoke passed'),
            'smoke-multi' => str_contains($output, 'CEF multi-page smoke passed; runtime shutdown complete'),
            default => substr_count($output, 'CEF real page title and load event received (cycle ') === $cycles
                && substr_count($output, 'CEF browser closed (cycle ') === $cycles
                && str_contains($output, 'CEF close callback and shutdown completed')
                && (!$navigation || str_contains($output, 'CEF navigation reload B and history smoke passed')),
        };
        if ($timedOut || $code !== 0 || !$passed) {
            throw new RuntimeException(
                'CEF GUI smoke '
                . ($timedOut ? 'timed out' : "failed ($termination)")
                . "; bundle and log retained in $dir for diagnosis",
            );
        }
        Logger::info('CEF GUI smoke passed', 'chromium');
    }
} catch (Throwable $e) {
    Logger::error($e->getMessage(), 'chromium');
    exit(1);
}
