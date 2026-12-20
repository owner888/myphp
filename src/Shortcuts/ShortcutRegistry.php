<?php

declare(strict_types=1);

namespace MyPHP\Shortcuts;

/** Reusable keyboard accelerator normalization, conflict detection, and resolution for any MyPHP desktop app. */
final class ShortcutRegistry
{
    /** Normalizes and validates a menu accelerator (requires at least one modifier + key). */
    public static function normalize(string $input): ?string
    {
        $raw = trim($input);
        if ($raw === '' || strlen($raw) > 40) {
            return null;
        }
        $parts = array_values(array_filter(array_map('trim', explode('+', $raw)), static fn(string $p) => $p !== ''));
        if (count($parts) < 2) {
            return null;
        }
        $key = array_pop($parts);
        $mods = [];
        foreach ($parts as $m) {
            $canon = match (strtolower($m)) {
                'cmd', 'command', 'cmdorctrl', 'super' => 'CmdOrCtrl',
                'ctrl', 'control' => 'Ctrl',
                'alt', 'opt', 'option' => 'Alt',
                'shift' => 'Shift',
                default => null,
            };
            if ($canon === null) {
                return null;
            }
            $mods[$canon] = true;
        }
        if ($mods === []) {
            return null;
        }
        $keyNorm = strlen($key) === 1 ? strtoupper($key) : ucfirst(strtolower($key));
        if (preg_match('/^(?:[A-Z0-9.,\/\[\]\-;=]|Tab|Escape|Return|Space|Up|Down|Left|Right)$/', $keyNorm) !== 1) {
            return null;
        }
        $ordered = [];
        foreach (['CmdOrCtrl', 'Ctrl', 'Alt', 'Shift'] as $ord) {
            if (isset($mods[$ord])) {
                $ordered[] = $ord;
            }
        }
        $ordered[] = $keyNorm;
        return implode('+', $ordered);
    }

    /** Returns the conflicting action ID if another action in $actions already uses $accel, else null.
     * @param array<string, array{label:string,default:string}> $actions
     * @param array<string, string> $overrides */
    public static function conflict(string $actionId, string $accel, array $actions, array $overrides): ?string
    {
        $norm = self::normalize($accel);
        if ($norm === null) {
            return null;
        }
        foreach ($actions as $id => $meta) {
            if ($id === $actionId) {
                continue;
            }
            $effective = $overrides[$id] ?? $meta['default'];
            if (strcasecmp($effective, $norm) === 0) {
                return $id;
            }
        }
        return null;
    }

    /** @param array<string, array{label:string,default:string}> $actions
     * @param array<string, string> $overrides */
    public static function resolve(string $actionId, array $actions, array $overrides): string
    {
        return $overrides[$actionId] ?? $actions[$actionId]['default'] ?? '';
    }
}
