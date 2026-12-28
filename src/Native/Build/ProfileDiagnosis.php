<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\Net\HttpTrace;
use RuntimeException;

/** @internal Rebuild findings from bounded profiles, never from cached hints, deltas or arbitrary manifest paths. */
final class ProfileDiagnosis
{
    public static function run(string $path, ?string $baseline = null, ?array $manifest = null): array
    {
        $result = ['v' => 1, 'advisory' => true, 'baseline' => $baseline !== null];
        $input = self::input($path, $manifest);
        $prior = $baseline === null ? null : self::input($baseline);
        $problem = match (true) {
            $input === null => 'incompleteEvidence',
            $baseline !== null && $prior === null => 'incompleteBaseline',
            $prior !== null && $input['settings'] !== $prior['settings'] => 'differentSettings',
            $prior !== null && $input['scenario'] !== $prior['scenario'] => 'differentScenarios',
            $prior !== null && array_keys($input['profiles']) !== array_keys($prior['profiles']) => 'differentKinds',
            default => null,
        };
        $findings = new ProfileFindings();
        if ($problem === null) {
            foreach ($input['profiles'] as $kind => $profile) {
                $before = $prior['profiles'][$kind] ?? null;
                if ($profile !== null && count($profile['sessions']) !== 1) {
                    $problem = 'singleSessionRequired';
                    break;
                }
                if ($before !== null && $profile !== null) {
                    $diff = ProfileCompare::reports($before, $profile, false);
                    if (!$diff['complete']) {
                        $problem = $diff['reason'];
                        break;
                    }
                }
                $findings->collect($kind, $profile, $before, $prior !== null);
            }
        }
        if ($problem !== null) {
            return $result + ['complete' => false, 'reason' => $problem, 'findings' => []];
        }
        return $result + ['complete' => true, 'region' => $input['region']] + $findings->report();
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Invalid or inconsistent replay evidence');
        }
    }

    private static function document(string $path, int $limit, ?string $hash = null): array
    {
        self::check(!is_link($path) && is_file($path)
            && ($json = @file_get_contents($path, length: $limit + 1)) !== false && strlen($json) <= $limit
            && ($hash === null || hash('sha256', $json) === $hash));
        $data = json_decode($json, true, 24);
        self::check(is_array($data));
        return $data;
    }

    private static function input(string $path, ?array $manifest = null): ?array
    {
        self::check(!str_contains($path, '://') && !str_contains($path, "\0"));
        if (!is_dir($path)) {
            $p = ProfileInput::load($path);
            return $p === null ? null : [
                'settings' => null, 'scenario' => null, 'region' => $p['region'] ?? null, 'profiles' => [$p['kind'] => $p],
            ];
        }
        $m = $manifest ?? self::document("$path/diagnostics.json", 4 * 1024 * 1024);
        $settings = $m['settings'] ?? null;
        $scenario = $m['scenarioSha256'] ?? null;
        $region = $m['region'] ?? null;
        $kinds = $settings['kinds'] ?? null;
        self::check(($settings['v'] ?? null) === 1 && is_bool($m['complete'] ?? null)
            && is_string($settings['platform'] ?? null) && is_string($settings['php'] ?? null)
            && is_bool($settings['views'] ?? null) && is_bool($settings['gpu'] ?? null) && is_bool($settings['sources'] ?? null)
            && in_array($kinds, [['frame', 'memory', 'http'], ['frame', 'memory', 'http', 'cpu']], true)
            && is_string($scenario) && preg_match('/^[a-f0-9]{64}$/D', $scenario) === 1
            && ($region === null || Scenario::validRegion($region) && $region['scenarioSha256'] === $scenario));
        $probe = $settings['cpuProbeSha256'] ?? null;
        self::check(in_array('cpu', $kinds, true) ? is_string($probe) && preg_match('/^[a-f0-9]{64}$/D', $probe) : $probe === null);
        if (!$m['complete']) {
            return null;
        }
        $profiles = [];
        foreach ($kinds as $kind) {
            $run = $m['runs'][$kind] ?? null;
            $dir = "$path/$kind";
            self::check(is_string($run['reportSha256'] ?? null) && !is_link($dir));
            $r = self::document("$dir/report.json", 65536, $run['reportSha256']);
            $trace = $r['trace'] ?? null;
            self::check(($r['v'] ?? null) === 1 && ($r['complete'] ?? null) === true && ($r['kind'] ?? 'frame') === $kind
                && ($r['scenarioSha256'] ?? null) === $scenario && ($r['region'] ?? null) === $region
                && is_array($r['steps'] ?? null) && ($run['steps'] ?? null) === count($r['steps'])
                && ($trace['closed'] ?? null) === true && is_string($trace['session'] ?? null)
                && preg_match('/^[a-f0-9]{16}$/D', $trace['session']) === 1 && is_int($trace['seq'] ?? null)
                && ($run['observed'] ?? null) === $trace['seq'] && !is_link("$dir/profile.json"));
            foreach (['platform', 'php', 'views', 'gpu'] as $field) {
                $expected = match ($field) {
                    'views' => $settings[$kind === 'frame' ? 'views' : 'sources'] ?? null,
                    'gpu' => $kind === 'frame' && ($settings['gpu'] ?? false),
                    default => $settings[$field] ?? null,
                };
                self::check(isset($r[$field]) && $r[$field] === $expected);
            }
            if ($kind === 'http' && ($r['noRequests'] ?? false) === true) {
                self::check(($run['status'] ?? null) === 'noRequests' && $trace['seq'] === 0
                    && ($trace['limit'] ?? null) === HttpTrace::LIMIT && !file_exists("$dir/profile.json"));
                $profiles[$kind] = null;
                continue;
            }
            self::check(is_string($r['profileSha256'] ?? null));
            $p = ProfileInput::load("$dir/profile.json", $r['profileSha256']);
            self::check($p !== null && $p['kind'] === $kind && count($p['sessions']) === 1 && ($p['region'] ?? null) === $region);
            $s = $p['sessions'][0];
            if ($kind === 'frame') {
                self::check($p['detailedFrames'] && $s['version'] === 1 + (int) $settings['views'] + 2 * (int) $settings['gpu']);
            }
            $capped = $s['end'] === $s['limit'];
            self::check($s['session'] === $trace['session'] && $s['end'] === $trace['seq'] && $s['limit'] === ($trace['limit'] ?? null)
                && (!$capped || $kind === 'cpu') && ($run['status'] ?? null) === ($capped ? 'captureLimitReached' : 'recorded'));
            $profiles[$kind] = $p;
        }
        return compact('settings', 'scenario', 'region', 'profiles');
    }
}
