<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\{ImageIO, Mem};
use RuntimeException;

/** Comparisons for trusted local replay artifacts, independent of the application process. */
final class RegressionReport
{
    public static function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($file, $json) !== strlen($json)) {
            throw new RuntimeException("Could not write $file");
        }
    }

    public static function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Backend-local numeric IDs are only used to resolve focus and parent links. */
    private static function elements(array $tree, bool $geometry): array
    {
        if (empty($tree['nodes']) || !array_is_list($tree['nodes'])) {
            throw new RuntimeException('Missing checkpoint elements');
        }
        $names = $seen = $elements = [];
        foreach ($tree['nodes'] as $node) {
            $key = isset($node['key']) ? 'key:' . $node['key'] : 'label:' . ($node['label'] ?? $node['role']);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $name = $key . '#' . $seen[$key];
            if (!isset($node['id'], $node['role'], $node['bounds']) || isset($names[$node['id']])) {
                throw new RuntimeException("Missing fields or duplicate element ID at $name");
            }
            $names[$node['id']] = $name;
            $actions = $node['actions'] ?? [];
            $states = $node['states'] ?? [];
            sort($actions);
            sort($states);
            $elements[$name] = [
                'role' => $node['role'], 'actions' => $actions, 'states' => $states,
                'focus' => $node['id'] === ($tree['focus'] ?? null),
                'parent' => $names[$node['parent'] ?? ''] ?? null,
                'label' => $node['label'] ?? null, 'value' => $node['value'] ?? null,
            ];
            if ($geometry) {
                $elements[$name]['bounds'] = $node['bounds'];
            }
        }
        if (isset($tree['focus']) && !isset($names[$tree['focus']])) {
            throw new RuntimeException('Unresolved focus target');
        }
        return $elements;
    }

    public static function trees(array $base, array $candidate): array
    {
        $env = $base['environment'] ?? [];
        $pixels = ($env['backend'] ?? '') === 'macOS-Metal' && !empty($env['fonts'])
            && isset($env['os'], $env['scale'], $env['theme'], $env['smoothing'])
            && $env === ($candidate['environment'] ?? null);
        $a = self::elements($base, $pixels);
        $b = self::elements($candidate, $pixels);
        $changes = [];
        foreach ($a + $b as $name => $node) {
            if (!isset($a[$name], $b[$name])) {
                $changes[$name] = isset($a[$name]) ? 'removed' : 'added';
                continue;
            }
            foreach ($node as $field => $value) {
                if ($value !== $b[$name][$field]) {
                    $changes[$name][$field] = [$value, $b[$name][$field]];
                }
            }
        }
        $order = array_keys($b);
        if (array_keys($a) !== $order && !array_diff_key($a, $b) && !array_diff_key($b, $a)) {
            foreach (array_keys($a) as $i => $name) {
                if ($name !== $order[$i]) {
                    $changes[$name]['order'] = [$i, array_search($name, $order, true)];
                    break;
                }
            }
        }
        return ['comparablePixels' => $pixels, 'changes' => $changes];
    }

    private static function decode(string $png, int $max): string
    {
        $image = ImageIO::decode($png, $max);
        try {
            return \FFI::string($image['pix'], $image['w'] * $image['h'] * 4);
        } finally {
            Mem::free($image['pix']);
        }
    }

    /** Exact RGBA differences. Identical PNGs and unchanged runs avoid per-pixel PHP work. */
    public static function pixels(string $a, string $b, string $diff): array
    {
        $size = getimagesizefromstring($a);
        $other = getimagesizefromstring($b);
        if (!$size || !$other || $size[2] !== IMAGETYPE_PNG || $other[2] !== IMAGETYPE_PNG) {
            throw new RuntimeException('Invalid PNG capture');
        }
        [$w, $h] = $size;
        if ($w !== $other[0] || $h !== $other[1]) {
            return ['sizeChanged' => [[$w, $h], [$other[0], $other[1]]]];
        }
        if ($a === $b) {
            return ['changed' => 0];
        }
        $max = max($w, $h);
        $xor = self::decode($a, $max) ^ self::decode($b, $max);
        $mask = str_repeat("\0\0\0\xff", $w * $h);
        $x0 = $w;
        $y0 = $h;
        $x1 = $y1 = $count = 0;
        for ($offset = 0, $end = strlen($xor); $offset < $end;) {
            $offset += strspn($xor, "\0", $offset);
            if ($offset === $end) {
                break;
            }
            $pixel = intdiv($offset, 4);
            $x = $pixel % $w;
            $y = intdiv($pixel, $w);
            $x0 = min($x0, $x);
            $x1 = max($x1, $x);
            $y0 = min($y0, $y);
            $y1 = max($y1, $y);
            $mask[$pixel * 4] = $mask[$pixel * 4 + 2] = "\xff";
            $offset = ($pixel + 1) * 4;
            $count++;
        }
        if (!$count) {
            return ['changed' => 0];
        }
        $png = ImageIO::pngFromBGRA($mask, $w, $h);
        if (file_put_contents($diff, $png) !== strlen($png)) {
            throw new RuntimeException("Could not save $diff");
        }
        return ['changed' => $count, 'bounds' => [$x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1], 'diff' => basename($diff)];
    }

    /** Compare distributions, not single samples. Timing is advisory even for disjoint ranges. */
    public static function profiles(array $base, array $candidate): array
    {
        if (count($base) < 3 || count($base) !== count($candidate)) {
            throw new RuntimeException('At least three complete sample pairs required');
        }
        $steps = array_keys($base[0]['frames']);
        if (!$steps) {
            throw new RuntimeException('Empty benchmark');
        }
        $results = [];
        foreach (['base' => $base, 'candidate' => $candidate] as $side => $samples) {
            foreach ($samples as $sample) {
                if ($sample['backend'] !== 'headless-php' || $sample['viewport'] !== $base[0]['viewport']
                    || array_keys($sample['frames']) !== $steps || $sample['php'] !== $base[0]['php']) {
                    throw new RuntimeException('Incompatible benchmark workload or PHP version');
                }
            }
            foreach ($steps as $step) {
                $times = [];
                $frames = array_column(array_column($samples, 'frames'), $step);
                foreach ($frames as $frame) {
                    if (array_keys($frame['ns']) !== ['build', 'layout', 'runtime', 'paint']
                        || min($frame['ns']) < 0 || $frame['scrollY'] !== $base[0]['frames'][$step]['scrollY']) {
                        throw new RuntimeException("Different scroll position or invalid phase data: $step");
                    }
                    $times[] = array_sum($frame['ns']);
                }
                sort($times);
                $n = count($times);
                $results[$step][$side] = [
                    'medianNs' => ($times[intdiv($n - 1, 2)] + $times[intdiv($n, 2)]) / 2,
                    'rangeNs' => [$times[0], $times[$n - 1]],
                    'work' => $frames[0]['work'],
                    'stableWork' => count(array_filter($frames, static fn($f) => $f['work'] !== $frames[0]['work'])) === 0,
                ];
            }
        }
        foreach ($results as &$row) {
            $a = $row['base'];
            $b = $row['candidate'];
            $row['timing'] = match (true) {
                $b['rangeNs'][0] > $a['rangeNs'][1] => 'slower',
                $b['rangeNs'][1] < $a['rangeNs'][0] => 'faster',
                default => 'overlap',
            };
            $row['workDelta'] = [];
            if ($a['stableWork'] && $b['stableWork']) {
                foreach (array_intersect_key($b['work'], $a['work']) as $key => $value) {
                    $row['workDelta'][$key] = $value - $a['work'][$key];
                }
            }
        }
        return $results;
    }
}
