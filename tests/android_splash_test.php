<?php

declare(strict_types=1);

namespace MyPHP\Tests;

// Exercise the same color resolution and template as the APK/AAB packager without an Android SDK.
$root = dirname(__DIR__);
$template = "$root/bin/template/android";
$project = sys_get_temp_dir() . '/myphp-splash-' . bin2hex(random_bytes(6));
mkdir("$project/resources", 0700, true);
try {
    $build = static function (array $android) use ($root, $template, $project): array {
        file_put_contents("$project/myphp.json", json_encode(['android' => $android]));
        copy("$template/res/values/colors.xml", "$project/colors.xml");
        $cmd = [PHP_BINARY, "$root/scripts/android-colors.php", $project, "$project/colors.xml"];
        exec(implode(' ', array_map(escapeshellarg(...), $cmd)) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            return [$code, implode("\n", $out)];
        }
        preg_match_all('/<color name="([^"]+)">([^<]+)</', file_get_contents("$project/colors.xml"), $m);
        $colors = array_combine($m[1], $m[2]);
        return [$colors['ic_launcher_background'], $colors['splash_background']];
    };
    same(['#1E1B4B', '#FFFFFF'], $build([]), 'built-in icon keeps its own background');
    touch("$project/resources/icon_foreground.png");
    same(['#FFFFFF', '#FFFFFF'], $build([]), 'custom icon and splash default to white');
    same(['#123456', '#123456'], $build(['iconBackground' => '#123456']), 'inherit the configured icon color');
    same(['#FFFFFF', '#1E1B4B'], $build(['iconBackground' => '#FFFFFF', 'splashBackground' => '#1E1B4B']),
        'an explicit splash color is independent of both icon defaults');
    same(['#00123456', '#FFFFFF'], $build(['iconBackground' => '#00123456']), 'do not inherit transparency');
    foreach (['#80123456', 'invalid', ['#123456']] as $invalid) {
        [$code, $message] = $build(['splashBackground' => $invalid]);
        check($code === 1 && str_contains($message, 'android.splashBackground'), 'reject invalid splash backgrounds');
    }
} finally {
    removeTree($project);
}

$theme = file_get_contents("$template/res/values/styles.xml");
$activity = file_get_contents("$template/src/com/owner888/myphp/MyphpActivity.java");
$window = file_get_contents("$root/src/Platform/Android/Window.php");
check(str_contains($theme, 'android:windowBackground">@color/splash_background')
    && str_contains($theme, 'android:windowSplashScreenBackground">@color/splash_background')
    && str_contains($theme, 'android:windowSplashScreenAnimatedIcon">@drawable/ic_launcher_foreground')
    && !str_contains($activity, 'getWindow().setBackgroundDrawable('), 'opaque matching system splash and window');
check(str_contains($activity, 'addOnPreDrawListener(mSplashGate)')
    && str_contains($activity, 'postDelayed(mSplashTimeout, SPLASH_TIMEOUT_MS)')
    && str_contains($activity, 'removeOnPreDrawListener(mSplashGate)')
    && str_contains($activity, 'removeCallbacks(mSplashTimeout)'), 'the first-draw gate has a cancellable timeout');
check(preg_match('/eglSwapBuffers\(.*?if \(!\$ret\).*?else \{\s*if \(\$this->awaitingFirstFrame && !\$this->owner\).*?Jni::callStatic\(.*?\'onFirstFrame\', \'\(\)V\'\);\s*\$this->awaitingFirstFrame = false;/s', $window) === 1
    && str_contains($activity, 'public static void onFirstFrame()'), 'notify Java once on successful swap, not on failure');
check(str_contains($window, 'public function destroySurface(): void' . "\n    {\n        \$this->awaitingFirstFrame = true;"),
    'activity recreation can reuse the PHP window');
check(preg_match('/setMainWebView\(.*?if \(visible\) \{\s*onFirstFrame\(\);/s', $activity) === 1,
    'HTML-only windows do not depend on a GLES swap');
