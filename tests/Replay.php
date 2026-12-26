<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use Closure;
use MyPHP\UI\AccessNode;

/** The same checkpoints on the fake clock and in a running Automation window. */
final class Replay
{
    public const SIZES = ['widgets' => [640, 760], 'logview' => [960, 600]];

    public static function log(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'replay');
        file_put_contents($path, implode("\n", array_map(static fn(int $i) => "line $i ok", range(1, 100))) . "\n");
        return $path;
    }

    /** $until supplies a Protocol tree matching the predicate; only the native window waits for I/O. */
    public static function run(string $example, ?string $path, Closure $until, Closure $act): array
    {
        $steps = [];
        $checkpoint = static function (string $step, string $role, string $label, ?bool $checked = null, bool $focus = false) use (&$steps, $until): int {
            $id = null;
            $until($step, static function (array $tree) use ($step, $role, $label, $checked, $focus, &$steps, &$id): bool {
                foreach ($tree['nodes'] as $node) {
                    if ($node['role'] !== $role || ($node['label'] ?? '') !== $label) {
                        continue;
                    }
                    if ($checked !== null && in_array('checked', $node['states'] ?? [], true) !== $checked) {
                        return false;
                    }
                    if ($focus && ($tree['focus'] ?? null) !== $node['id']) {
                        return false;
                    }
                    $id = (int) $node['id'];
                    $steps[$step] = ['focus' => $tree['focus'] ?? null, 'bounds' => []];
                    foreach ($tree['nodes'] as $item) {
                        $steps[$step]['bounds'][$item['id']] = $item['bounds'];
                    }
                    return true;
                }
                return false;
            });
            return $id ?? throw new \RuntimeException("Missing checkpoint: $step");
        };
        if ($example === 'widgets') {
            $id = $checkpoint('open', 'toggleButton', 'Bold', false);
            $act($id, AccessNode::FOCUS);
            $id = $checkpoint('focus', 'toggleButton', 'Bold', false, true);
            $act($id, AccessNode::PRESS);
            $checkpoint('toggle', 'toggleButton', 'Bold', true, true);
        } else {
            $checkpoint('open', 'text', 'line 100 ok');
            file_put_contents($path, "line 101 ok\n", FILE_APPEND);
            $checkpoint('append', 'text', 'line 101 ok');
        }
        return $steps;
    }
}
