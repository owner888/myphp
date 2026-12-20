<?php

// Generated declarations must match this checkout (including its CLI version) at every CI/release.
declare(strict_types=1);

namespace MyPHP\Tests;

$root = dirname(__DIR__);
$dir = "$root/bin/skills/myphp-app/references/api";
$p = proc_open(
    [PHP_BINARY, "$root/scripts/generate-api-reference.php", '--check'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
);
$out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
foreach ($pipes as $pipe) {
    fclose($pipe);
}
same(0, proc_close($p), 'bundled generated API reference matches SDK: ' . trim($out));
$manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
check(
    $manifest['functions'] > 100 && $manifest['view_modifiers'] > 100 && $manifest['global_enums'] > 40,
    'public declarative catalogue is populated',
);
same('MyPHP\\UI\\Router', $manifest['aliases']['NavigationPath'] ?? null, 'NavigationPath is the actual SDK alias');
same('MyPHP\\UI\\Declarative\\PlottableValue', $manifest['aliases']['PlottableValue'] ?? null, 'chart value alias');
foreach ($manifest['pages_sha256'] as $name => $hash) {
    same(
        $hash,
        hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents("$dir/$name"))),
        "generated page digest: $name",
    );
}
$forms = (string) file_get_contents("$dir/forms.md");
$navigation = (string) file_get_contents("$dir/navigation.md");
$charts = (string) file_get_contents("$dir/charts.md");
$dialogs = (string) file_get_contents("$dir/dialogs.md");
check(str_contains($forms, 'mixed &$selection') && str_contains($forms, '&$text'), 'named reference bindings retained');
check(
    str_contains($navigation, 'navigationDestination(string $for, string|Closure $destination)'),
    'typed path destination',
);
check(
    str_contains($charts, 'function value(string $label, string|int|float|\\DateTimeInterface $value)'),
    'real PlottableValue factory',
);
check(
    str_contains($dialogs, 'sheet(bool &$isPresented, Closure $content)')
    && str_contains($dialogs, 'interactiveDismissDisabled(bool $isDisabled = true)'),
    'sheet and dismissal signatures',
);
