<?php

// The packaged app ID (not the template Java package) owns the camera URI.
// Keep the platform's network defaults unless the project explicitly names HTTP hosts.
declare(strict_types=1);

use MyPHP\Logger;

require __DIR__ . '/../src/autoload.php';
Logger::console(true);
[, $project, $appId, $template, $stage] = $argv;
$manifest = str_replace(
    'MY_APP_ID.myphp.camera',
    htmlspecialchars($appId, ENT_XML1) . '.myphp.camera',
    file_get_contents("$template/AndroidManifest.xml"),
);
$config = $project !== '' && is_file("$project/myphp.json")
    ? json_decode(file_get_contents("$project/myphp.json"), true, flags: JSON_THROW_ON_ERROR)
    : [];
$pip = $config['android']['pictureInPicture'] ?? false;
if (!is_bool($pip)) {
    Logger::error('android.pictureInPicture must be a boolean', 'build');
    exit(1);
}
if ($pip) {
    $manifest = str_replace(
        ['<activity' . "\n", 'android:configChanges="orientation|', '<intent-filter>'],
        ['<activity android:supportsPictureInPicture="true"' . "\n",
            'android:configChanges="smallestScreenSize|orientation|',
            '<meta-data android:name="myphp.pictureInPicture" android:value="true" />' . "\n            <intent-filter>"],
        $manifest,
    );
}
$hosts = $config['android']['cleartextDomains'] ?? [];
if (!is_array($hosts) || !array_is_list($hosts)) {
    Logger::error('android.cleartextDomains must be a list of host names', 'build');
    exit(1);
}
if ($hosts !== []) {
    $xml = '<network-security-config><base-config cleartextTrafficPermitted="false"/>'
        . '<domain-config cleartextTrafficPermitted="true">';
    foreach ($hosts as $host) {
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || str_ends_with($host, '.')) {
            Logger::error('android.cleartextDomains accepts host names only, without scheme, port or wildcard', 'build');
            exit(1);
        }
        $xml .= '<domain includeSubdomains="false">' . strtolower($host) . '</domain>';
    }
    $xml .= '</domain-config></network-security-config>';
    $manifest = str_replace('<application', '<application android:networkSecurityConfig="@xml/myphp_network"', $manifest);
    $dir = "$stage/res/xml";
    if ((!is_dir($dir) && !mkdir($dir, 0755, true)) || file_put_contents("$dir/myphp_network.xml", $xml) === false) {
        exit(1);
    }
}
if (file_put_contents("$stage/AndroidManifest.xml", $manifest) === false) {
    exit(1);
}
