<?php

// Resolve the packaged launcher and starting-window colors for both APK and AAB builds.
declare(strict_types=1);

use MyPHP\Logger;

require __DIR__ . '/../src/autoload.php';
Logger::console(true);
[, $project, $file] = $argv;
$config = $project !== '' && is_file("$project/myphp.json")
    ? json_decode(file_get_contents("$project/myphp.json"), true, flags: JSON_THROW_ON_ERROR)
    : [];
$android = $config['android'] ?? [];
$icon = $android['iconBackground'] ?? '';
if (!is_string($icon)) {
    Logger::error('android.iconBackground must be an Android color string', 'build');
    exit(1);
}
$opaque = static fn(mixed $value): bool => is_string($value)
    && preg_match('/^#(?:F?[0-9a-f]{3}|(?:FF)?[0-9a-f]{6})$/iD', $value) === 1;
$splash = $android['splashBackground'] ?? ($opaque($icon) ? $icon : '#FFFFFF');
if (!$opaque($splash)) {
    Logger::error('android.splashBackground must be an opaque Android hex color, e.g. #123456', 'build');
    exit(1);
}

// Keep the built-in icon's own background, but default custom artwork to white.
if ($icon === '' && $project !== '' && (is_file("$project/resources/icon.png")
    || is_file("$project/resources/icon_foreground.png") || is_file("$project/resources/icon_monochrome.png"))) {
    $icon = '#FFFFFF';
}
$colors = ['splash_background' => $splash];
if ($icon !== '') {
    $colors['ic_launcher_background'] = htmlspecialchars($icon, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
$xml = preg_replace_callback(
    '/(<color name="([^"]+)">)[^<]+/',
    static fn(array $m): string => isset($colors[$m[2]]) ? $m[1] . $colors[$m[2]] : $m[0],
    file_get_contents($file),
);
if (file_put_contents($file, $xml) === false) {
    exit(1);
}
