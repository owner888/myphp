<?php

declare(strict_types=1);

use MyPHP\Native\Build\{AppImage, Resources};

require __DIR__ . '/../src/autoload.php';

[$script, $project, $destination, $platform, $arch] = $argv;
$configFile = "$project/myphp.json";
$config = is_file($configFile)
    ? json_decode((string) file_get_contents($configFile), true, flags: JSON_THROW_ON_ERROR)
    : [];
$resources = Resources::collect($project, 'myphp.json', $config['resources'] ?? [], $platform, $arch, reserved: [
    'src',
    'app.php',
    'myphp.json',
    '.myphp-assets-list',
    'Info.plist',
    'MyPHP',
    'Frameworks',
    'embedded.mobileprovision',
    '_CodeSignature',
]);
if (!is_dir($destination)) {
    mkdir($destination, 0755, true);
}
AppImage::installComposerEntry($project, $destination);
Resources::copy($resources, $destination);
