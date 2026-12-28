<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use Closure;
use MyPHP\MemoryTrace;
use MyPHP\Native\CpuTrace;
use MyPHP\Net\HttpTrace;
use MyPHP\Plugins\Automation\Protocol;
use MyPHP\UI\FrameTrace;
use RuntimeException;

/** @internal A bounded local Automation client. Scenario data never selects a command, method, path or script. */
final class Scenario
{
    private const MAX_STEPS = 200, MAX_CAPTURES = 32;
    private array $steps = [], $result, $expected = [];
    private int $timeoutMs, $step = 0;
    private ?int $budgetNs;
    private string $reason = 'launchFailed';
    private bool $emptyBaseline = false;
    private ?array $region = null;
    private const REGION_NAME = '/^[A-Za-z][A-Za-z0-9_]{0,47}$/D';
    private const LIMITS = [
        'frame' => FrameTrace::LIMIT, 'cpu' => CpuTrace::LIMIT, 'memory' => MemoryTrace::LIMIT, 'http' => HttpTrace::LIMIT,
    ];

    public function __construct(
        string $file, private readonly string $out, private readonly ?string $baseline,
        private readonly bool $views, private readonly bool $gpu,
        private readonly string $kind = 'frame',
    ) {
        self::valid(isset(self::LIMITS[$kind]));
        $plan = self::read($file);
        self::valid(($plan['v'] ?? null) === 1 && !array_diff(array_keys($plan), ['v', 'steps', 'budgetMs', 'timeoutMs']));
        $plan += ['timeoutMs' => 3000, 'budgetMs' => null];
        self::valid(is_int($plan['timeoutMs']) && $plan['timeoutMs'] >= 100 && $plan['timeoutMs'] <= 10000);
        $this->timeoutMs = $plan['timeoutMs'];
        $budget = $plan['budgetMs'];
        self::valid($budget === null || (is_int($budget) || is_float($budget)) && $budget >= 0.000001 && $budget <= 60000);
        $this->budgetNs = $budget === null ? null : (int) round($budget * 1e6);
        $this->expand($plan['steps'] ?? null);
        $last = array_last($this->steps);
        self::valid(isset($last['expect']) || isset($last['endProfile']));
        $digest = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
        if ($this->region !== null) {
            self::valid(isset($this->region['endStep']), 'missing endProfile');
            $this->region['scenarioSha256'] = $digest;
            $action = false;
            foreach ($this->steps as $i => $s) {
                if ($i + 1 > $this->region['beginStep'] && $i + 1 < $this->region['endStep']) {
                    $action = $action || isset($s['press']) || isset($s['scroll']);
                } else {
                    self::valid(!isset($s['memory']), 'memory markers must be inside the profile region');
                }
            }
            self::valid($action, 'profile region needs an action');
        }
        $captures = array_filter($this->steps, static fn($s) => $s['capture'] ?? false);
        self::valid(count($captures) <= self::MAX_CAPTURES);
        if ($kind !== 'frame') {
            $captures = [];
        }
        if ($kind === 'memory') {
            $markers = array_column($this->steps, 'memory');
            self::valid(count($markers) < MemoryTrace::LIMIT, 'too many memory checkpoints');
            if (!$markers && $this->region !== null) {
                $this->steps[$this->region['beginStep'] - 1]['memory'] = 'checkpoint';
                $this->steps[$this->region['endStep'] - 1]['memory'] = 'checkpoint';
            } elseif (!$markers) {
                // Only sample the same position on each iteration of a trailing loop.
                $tail = array_last($plan['steps']);
                $count = $tail['repeat'] ?? 1;
                $stride = count($tail['steps'] ?? [$tail]);
                for ($i = 0; $i < $count; $i++) {
                    $this->steps[count($this->steps) - 1 - $i * $stride]['memory'] = 'checkpoint';
                }
            }
        }
        $this->result = [
            'v' => 1, 'complete' => false, 'scenarioSha256' => $digest,
            'platform' => PHP_OS_FAMILY, 'php' => PHP_VERSION, 'views' => $views, 'gpu' => $gpu,
            'baseline' => $baseline !== null, 'steps' => [], 'captures' => 0,
        ];
        if ($this->region !== null) {
            $this->result['region'] = $this->region;
        }
        if ($kind !== 'frame') {
            $this->result['kind'] = $kind;
        }
        if ($baseline !== null) {
            self::valid($baseline !== '' && !str_contains($baseline, '://') && is_dir($baseline), 'expected a baseline directory');
            $prior = self::read("$baseline/report.json");
            foreach (['v', 'scenarioSha256', 'platform', 'php', 'views', 'gpu'] as $field) {
                self::valid(($prior[$field] ?? null) === $this->result[$field], 'baseline settings or scenario differ');
            }
            self::valid(($prior['region'] ?? null) === $this->region, 'baseline region differs');
            self::valid(($prior['kind'] ?? 'frame') === $kind && ($prior['complete'] ?? null) === true
                && is_array($prior['steps'] ?? null) && array_is_list($prior['steps'])
                && count($prior['steps']) === count($this->steps), 'incomplete baseline');
            $this->emptyBaseline = $kind === 'http' && ($prior['noRequests'] ?? false) === true;
            if ($this->emptyBaseline) {
                self::valid(($prior['trace']['seq'] ?? null) === 0 && !file_exists("$baseline/profile.json"),
                    'invalid empty HTTP baseline');
            } else {
                $profile = ProfileInput::load("$baseline/profile.json");
                self::valid(($profile['kind'] ?? null) === $kind && ($profile['region'] ?? null) === $this->region
                    && ($prior['profileSha256'] ?? null) === hash_file('sha256', "$baseline/profile.json"),
                    'incomplete baseline');
            }
            foreach ($captures as $index => $_) {
                $name = self::filename($index + 1);
                $hash = $prior['steps'][$index]['sha256'] ?? null;
                self::valid(is_string($hash) && is_file("$baseline/$name") && $hash === hash_file('sha256', "$baseline/$name"),
                    'missing or modified baseline PNG');
                $this->expected[$index + 1] = $hash;
            }
        }
        self::valid(!str_contains($out, '://') && @mkdir($out, 0700), 'expected a new local output directory');
    }

    private static function valid(bool $ok, string $error = 'invalid replay scenario'): void
    {
        if (!$ok) {
            throw new RuntimeException($error);
        }
    }

    private static function read(string $file): array
    {
        self::valid(!str_contains($file, '://') && is_file($file)
            && ($bytes = @file_get_contents($file, length: 65537)) !== false && strlen($bytes) <= 65536,
            'expected a local scenario or report up to 64 KiB');
        $json = json_decode($bytes, true, 12);
        self::valid(is_array($json));
        return $json;
    }

    private function expand(mixed $steps, bool $inside = false): void
    {
        self::valid(is_array($steps) && array_is_list($steps) && $steps !== []);
        foreach ($steps as $s) {
            self::valid(is_array($s) && count($this->steps) < self::MAX_STEPS);
            if (isset($s['repeat'])) {
                self::valid(!$inside && count($s) === 2 && is_int($s['repeat']) && $s['repeat'] >= 1 && $s['repeat'] <= 20);
                for ($i = 0; $i < $s['repeat']; $i++) {
                    $this->expand($s['steps'] ?? null, true);
                }
                continue;
            }
            if (isset($s['beginProfile']) || isset($s['endProfile'])) {
                self::valid(!$inside && count($s) === 1 && isset(array_last($this->steps)['expect']),
                    'profile markers must follow an expect outside repeat');
                if (isset($s['beginProfile'])) {
                    $name = $s['beginProfile'];
                    self::valid($this->region === null && is_string($name) && preg_match(self::REGION_NAME, $name) === 1,
                        'expected one named profile region');
                    $this->region = ['name' => $name, 'beginStep' => count($this->steps) + 1];
                } else {
                    self::valid($this->region !== null && !isset($this->region['endStep'])
                        && $s['endProfile'] === $this->region['name'], 'unmatched endProfile');
                    $this->region['endStep'] = count($this->steps) + 1;
                }
            } elseif (isset($s['scroll'])) {
                $p = $s['scroll'];
                self::valid(count($s) === 1 && is_array($p) && !array_diff(array_keys($p), ['x', 'y', 'dx', 'dy'])
                    && isset($p['x'], $p['y']) && (($p['dx'] ?? 0) !== 0 || ($p['dy'] ?? 0) !== 0));
                foreach ($p as $n) {
                    self::valid(is_int($n) && abs($n) <= 10000);
                }
            } else {
                $op = isset($s['expect']) ? 'expect' : 'press';
                self::valid(count($s) === 1 || ($op === 'expect'
                    && !array_diff(array_keys($s), ['expect', 'capture', 'memory'])
                    && (!array_key_exists('capture', $s) || is_bool($s['capture']))
                    && (!array_key_exists('memory', $s) || in_array($s['memory'], ['mounted', 'closed'], true))));
                $target = $s[$op] ?? null;
                self::valid(is_array($target) && (isset($target['key']) || isset($target['role'], $target['label'])));
                foreach ($target as $field => $v) {
                    self::valid(match ($field) {
                        'role' => in_array($v, Protocol::ROLES, true),
                        'key' => is_int($v) || is_string($v) && $v !== '',
                        'label', 'value' => is_string($v),
                        'checked', 'disabled', 'selected', 'focused' => is_bool($v),
                        default => false,
                    });
                }
            }
            $this->steps[] = $s;
        }
    }

    /** Only a bounded symbolic name and the expanded marker positions may enter offline reports. */
    public static function validRegion(mixed $r): bool
    {
        return is_array($r) && count($r) === 4
            && is_string($r['name'] ?? null) && preg_match(self::REGION_NAME, $r['name']) === 1
            && is_int($r['beginStep'] ?? null) && $r['beginStep'] >= 2
            && is_int($r['endStep'] ?? null) && $r['endStep'] <= self::MAX_STEPS && $r['endStep'] - $r['beginStep'] >= 3
            && is_string($r['scenarioSha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $r['scenarioSha256']) === 1;
    }

    public function region(): ?array
    {
        return $this->region;
    }

    public function digest(): string
    {
        return $this->result['scenarioSha256'];
    }

    public function environment(string $dir): array
    {
        $env = [
            'MYPHP_TIMED_CAPTURE' => $this->kind === 'frame' ? '1' : '',
            'MYPHP_REPLAY_REGION' => $this->region === null ? '' : $this->kind,
            'MYPHP_REPLAY_MEMORY' => $this->kind === 'memory' ? '1' : '',
            'MYPHP_FRAME_GPU' => $this->kind === 'frame' && $this->gpu ? '1' : '',
        ];
        foreach (self::LIMITS as $kind => $limit) {
            $prefix = 'MYPHP_' . strtoupper($kind);
            $source = in_array($kind, ['frame', 'memory'], true) ? 'VIEWS' : 'SOURCE';
            $env[$prefix . '_TRACE'] = $kind === $this->kind ? (string) $limit : '';
            $env[$prefix . '_' . $source] = $kind === $this->kind && $this->views ? $dir : '';
        }
        return $env;
    }

    private static function filename(int $index): string
    {
        return sprintf('step-%03d.png', $index);
    }

    private function stop(string $reason): never
    {
        $this->reason = $reason;
        throw new RuntimeException($reason);
    }

    private function node(array $tree, array $target): ?array
    {
        $found = null;
        foreach ($tree['nodes'] as $node) {
            foreach ($target as $field => $value) {
                $actual = match ($field) {
                    'checked', 'disabled', 'selected' => in_array($field, $node['states'] ?? [], true),
                    'focused' => ($tree['focus'] ?? null) === $node['id'],
                    default => $node[$field] ?? null,
                };
                if ($actual !== $value) {
                    continue 2;
                }
            }
            if ($found !== null) {
                $this->stop('ambiguousTarget');
            }
            $found = $node;
        }
        return $found;
    }

    private function boundary(Closure $call, ?array $previous = null, bool $finish = false): array
    {
        $mark = $call('frameTrace', ['finish' => $finish]);
        if (!is_string($mark['session'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $mark['session'])
            || !is_int($mark['seq'] ?? null) || $mark['seq'] < 0 || ($mark['limit'] ?? null) !== FrameTrace::LIMIT
            || !is_bool($mark['closed'] ?? null) || count($mark) !== 4
            || ($previous !== null && ($mark['session'] !== $previous['session'] || $mark['seq'] < $previous['seq']))) {
            $this->stop('invalidTraceBoundary');
        }
        if ($mark['seq'] >= $mark['limit']) {
            $this->stop('frameLimitReached');
        }
        if ($mark['closed'] !== $finish) {
            $this->stop('invalidTraceBoundary');
        }
        return $mark;
    }

    /** Only the external CLI waits. The app continues dispatching native events. */
    public function run(array $window, Closure $call, float $deadline): void
    {
        if ($window['kind'] !== 'content') {
            $this->stop('nativeWindowRequired');
        }
        $w = ['window' => $window['id']];
        $this->result += $w;
        $this->reason = 'automationFailed';
        $frames = $this->kind === 'frame';
        $recording = $this->region === null;
        $previous = $frames && $recording ? $this->boundary($call) : null;
        $memorySeq = 0;
        foreach ($this->steps as $index => $step) {
            $this->step = $index + 1;
            if (isset($step['beginProfile'])) {
                $entry = ['step' => $this->step, 'op' => 'beginProfile'];
                $previous = $this->traceMark($call, true);
                $recording = true;
            } elseif (isset($step['endProfile'])) {
                $entry = ['step' => $this->step, 'op' => 'endProfile'];
            } else {
                $entry = $this->perform($call, $deadline, $w, $step);
                if ($frames && $recording) {
                    $previous = $this->boundary($call, $previous);
                }
            }
            if ($this->kind === 'memory' && isset($step['memory'])) {
                $entry['phase'] = $step['memory'];
                $seq = $call('memory', ['phase' => $entry['phase']])['seq'] ?? null;
                if ($seq !== $memorySeq + 1 || $seq >= MemoryTrace::LIMIT) {
                    $this->stop('invalidMemoryCheckpoint');
                }
                $memorySeq = $entry['memorySeq'] = $seq;
            }
            if (isset($step['endProfile'])) {
                $previous = $this->result['trace'] = $this->closeTrace($call, $previous);
            }
            if ($frames && $recording) {
                $entry['throughSeq'] = $previous['seq'];
            }
            $this->result['steps'][] = $entry;
            if (isset($step['endProfile'])) {
                $recording = false;
            }
        }
        $this->step = 0;
        if ($recording) {
            $this->result['trace'] = $this->closeTrace($call, $previous);
        }
    }

    private function traceMark(Closure $call, bool $begin): array
    {
        $this->reason = 'traceUnavailable';
        $mark = $call($begin ? 'beginTrace' : 'finishTrace', ['kind' => $this->kind]);
        if (!is_string($mark['session'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $mark['session'])
            || ($mark['limit'] ?? null) !== self::LIMITS[$this->kind] || count($mark) !== 3
            || !is_int($mark['seq'] ?? null) || $mark['seq'] < 0 || $mark['seq'] > $mark['limit']
            || ($begin && $mark['seq'] !== 0)) {
            $this->stop('invalidTraceBoundary');
        }
        $this->reason = 'automationFailed';
        return $mark;
    }

    private function closeTrace(Closure $call, ?array $previous): array
    {
        if ($this->kind === 'frame') {
            return $this->boundary($call, $previous, true);
        }
        $mark = $this->traceMark($call, false);
        if ($previous !== null && $mark['session'] !== $previous['session']) {
            $this->stop('invalidTraceBoundary');
        }
        if ($mark['seq'] === $mark['limit']) {
            if ($this->kind !== 'cpu') {
                $this->stop('captureLimitReached');
            }
            $this->result['captureLimitReached'] = true;
        }
        return $mark + ['closed' => true];
    }

    private function perform(Closure $call, float $deadline, array $w, array $step): array
    {
        $frames = $this->kind === 'frame';
        $op = isset($step['expect']) ? 'expect' : (isset($step['press']) ? 'press' : 'scroll');
        $until = min($deadline, microtime(true) + $this->timeoutMs / 1000);
        $entry = ['step' => $this->step, 'op' => $op];
        while (true) {
            $left = (int) (($until - microtime(true)) * 1000);
            if ($left <= 0 || isset($call('idle', $w + ['timeout' => $left], ['timeout'])['error'])) {
                $this->stop('stepTimeout');
            }
            // Occluded Metal windows may be idle with an old tree. Drive a fresh offscreen draw.
            if (PHP_OS_FAMILY === 'Darwin') {
                $call($frames ? 'capture' : 'refresh', $w);
            }
            if ($op === 'scroll') {
                $event = ['type' => 'wheel', 'precise' => true] + $step['scroll'] + ['dx' => 0, 'dy' => 0];
                $call('input', $w + ['events' => [$event]]);
                break;
            }
            $node = $this->node($call('tree', $w), $step[$op]);
            if ($node === null) {
                usleep(20_000);
                continue;
            }
            if ($op === 'press') {
                if (!in_array('press', $node['actions'] ?? [], true) || in_array('disabled', $node['states'] ?? [], true)) {
                    $this->stop('notPressable');
                }
                $call('act', $w + ['id' => $node['id'], 'action' => 'press']);
            } elseif ($frames && ($step['capture'] ?? false)) {
                $image = $call('capture', $w);
                $again = $this->node($call('tree', $w), $step[$op]);
                if (($again['id'] ?? null) !== $node['id']) {
                    $this->stop('unstableCapture');
                }
                $png = base64_decode($image['png'] ?? '', true);
                $size = $png ? @getimagesizefromstring($png) : false;
                if (!$size || $size[2] !== IMAGETYPE_PNG || $image['width'] !== $size[0] || $image['height'] !== $size[1]) {
                    $this->stop('invalidCapture');
                }
                $entry['png'] = self::filename($this->step);
                $this->save($entry['png'], $png);
                $this->result['captures']++;
                $entry['sha256'] = hash('sha256', $png);
                if ($this->baseline !== null) {
                    $entry['matchesBaseline'] = $this->expected[$this->step] === $entry['sha256'];
                }
            }
            break;
        }
        return $entry;
    }

    public function profile(string $log): void
    {
        $this->reason = 'incompleteProfile';
        $stream = @fopen($log, 'rb');
        if ($stream === false) {
            $this->stop('incompleteProfile');
        }
        try {
            $r = match ($this->kind) {
                'frame' => FrameProfile::read($stream, $this->budgetNs, true),
                'memory' => MemoryProfile::read($stream),
                'http' => HttpProfile::read($stream),
                'cpu' => CpuProfile::read($stream),
            };
        } finally {
            fclose($stream);
        }
        $trace = $this->result['trace'];
        $frames = $this->kind === 'frame';
        $version = $frames ? 1 + (int) $this->views + 2 * (int) $this->gpu : 1;
        if (count($r['sessions']) !== 1 || $r['sessions'][0]['version'] !== $version
            || $r['sessions'][0]['session'] !== $trace['session'] || $r['sessions'][0]['limit'] !== $trace['limit']
            || !$r['sessions'][0]['complete'] || $r['invalid'] + $r['unsupported'] + $r['duplicates'] !== 0
            || $r['samples'] !== $trace['seq'] || !$trace['closed']) {
            $this->stop('incompleteProfile');
        }
        if ($this->kind === 'cpu' && $r['samples'] === 0) {
            $this->stop('noCpuSamples');
        }
        if ($this->kind === 'http' && $r['samples'] === 0) {
            $this->result['noRequests'] = true;
            return;
        }
        if (!$r['complete'] || ($frames && !in_array($this->result['window'], array_column($r['groups'], 'window'), true))) {
            $this->stop('incompleteProfile');
        }
        if ($this->kind === 'memory') {
            $marks = [];
            foreach ($r['groups'] as $group) {
                foreach ($group['snapshots'] as $row) {
                    if ($row['phase'] !== 'periodic') {
                        $marks[$row['seq']] = $row['phase'];
                    }
                }
            }
            ksort($marks);
            if ($marks !== array_column($this->result['steps'], 'phase', 'memorySeq')) {
                $this->stop('invalidMemoryCheckpoint');
            }
        }
        if ($this->region !== null) {
            $r['region'] = $this->region;
        }
        $profile = json_encode($r, JSON_THROW_ON_ERROR) . "\n";
        $this->save('profile.json', $profile);
        $this->result['profileSha256'] = hash('sha256', $profile);
    }

    public function finish(): void
    {
        if (!isset($this->result['profileSha256']) && !isset($this->result['noRequests'])) {
            $this->stop('incompleteProfile');
        }
        if (isset($this->result['noRequests']) || $this->emptyBaseline) {
            if ($this->baseline !== null) {
                $this->result['comparison'] = $this->emptyBaseline && isset($this->result['noRequests'])
                    ? 'noRequests' : 'activityChanged';
            }
            $this->result['complete'] = true;
            return;
        }
        if ($this->baseline !== null) {
            $this->reason = 'comparisonFailed';
            $diff = ProfileCompare::files("$this->baseline/profile.json", "$this->out/profile.json", false);
            $this->save('comparison.json', json_encode($diff, JSON_THROW_ON_ERROR) . "\n");
            foreach ($this->result['steps'] as $entry) {
                if (($entry['matchesBaseline'] ?? true) === false) {
                    $this->step = $entry['step'];
                    $this->stop('screenshotChanged');
                }
            }
            if (!$diff['complete']) {
                $this->stop('incompatibleProfiles');
            }
        }
        $this->result['complete'] = true;
    }

    private function save(string $name, string $bytes): void
    {
        if (@file_put_contents("$this->out/$name", $bytes) !== strlen($bytes)) {
            $this->stop('writeFailed');
        }
    }

    public function failed(): void
    {
        $this->result['failure'] = ['step' => $this->step ?: null, 'reason' => $this->reason];
    }

    public function report(): array
    {
        $this->save('report.json', json_encode($this->result, JSON_THROW_ON_ERROR) . "\n");
        return $this->result;
    }
}
