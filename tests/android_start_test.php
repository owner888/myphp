<?php

// An Android app's start: what PHP and its shaders compile is kept in the install's code cache (opcache.file_cache,
// Shader::compile), the JIT waits for the first frame (opcache.jit_hold), and the system's certificates are read beside
// PHP. Kept code that a start dies of must not be met by the next one.
declare(strict_types=1);

namespace MyPHP\Tests;

$root = dirname(__DIR__);
$read = static fn(string $file): string => (string) file_get_contents("$root/$file");
$launcher = $read('src/Platform/Android/launcher/myphp_launcher.c');
$body = static function (string $signature) use ($launcher): string {
    $at = strpos($launcher, $signature);
    return $at === false ? '' : substr($launcher, $at, (int) strpos($launcher, "\n}\n", $at) + 3 - $at);
};

// OPcache: the JIT with its hold, the file cache only where there is a folder for it, both known before PHP starts.
$ini = $body('static void myphp_ini_defaults(');
check(preg_match('/#if MYPHP_ANDROID_JIT(?:(?!#endif).)*\{"opcache\.jit", "tracing"\}, \{"opcache\.jit_hold", "1"\}\s*#endif/s', $ini) === 1, 'the JIT counts from the start and waits with compiling');
check(str_contains($ini, 'if (g_code_dir[0]) ini_default(configuration_hash, "opcache.file_cache", g_code_dir);'), 'bytecode is kept where there is a folder for it');
$start = $body('static void start_php(void)');
$order = array_map(static fn(string $s) => strpos($start, $s), ['open_code_dir();', 'php_embed_module.ini_defaults =', 'php_embed_init(']);
check(!in_array(false, $order, true) && $order[0] < $order[1] && $order[1] < $order[2], 'the folder is opened before PHP asks for its settings');
check(!str_contains($launcher, '$i < 1000000'), 'no start runs the JIT\'s check before its first frame');

// The folder itself, by the launcher's own functions.
$cc = PHP_OS_FAMILY === 'Windows' ? '' : trim((string) shell_exec('command -v cc 2>/dev/null'));
if ($cc !== '') {
    $tmp = sys_get_temp_dir() . '/myphp-start-' . getmypid();
    mkdir($tmp);
    file_put_contents("$tmp/main.c", "#define _GNU_SOURCE\n#include <dlfcn.h>\n#include <errno.h>\n#include <fcntl.h>\n#include <stdint.h>\n#include <ftw.h>\n#include <stdio.h>\n#include <stdlib.h>\n#include <string.h>\n#include <sys/stat.h>\n#include <unistd.h>\n"
        . "#define LOGW(...) (printf(__VA_ARGS__), puts(\"\"))\nstatic char g_code_dir[1024];\nstatic int myphp_app_image_find(const uint8_t **a, const uint8_t **b) { (void) a; (void) b; return getenv(\"PACKAGED\") != NULL; }\n"
        . $body('static int remove_kept(') . $body('static void open_code_dir(') . $body('void myphp_started(')
        . "int main(int c, char **v) { snprintf(g_code_dir, sizeof g_code_dir, \"%s\", v[1]); open_code_dir(); printf(\"%s|%s\\n\", g_code_dir, getenv(\"MYPHP_CODE_DIR\") ? getenv(\"MYPHP_CODE_DIR\") : \"\"); if (c > 2) myphp_started(); return 0; }\n");
    $built = (string) shell_exec(escapeshellarg($cc) . ' -Wall -Werror -o ' . escapeshellarg("$tmp/main") . ' ' . escapeshellarg("$tmp/main.c") . ' 2>&1');
    same('', $built, 'the launcher\'s functions compile');
    $run = static fn(string $dir, bool $finishes, string $env = 'PACKAGED=1'): string => trim((string) shell_exec("$env " . escapeshellarg("$tmp/main") . ' ' . escapeshellarg($dir) . ($finishes ? ' x' : '') . ' 2>&1'));
    $dir = "$tmp/myphp-1";
    same('|', $run($dir, true, ''), 'what `myphp run` installs keeps nothing');
    check(!is_dir($dir), 'and makes no folder');
    same("$dir|$dir", $run($dir, true), 'a package has the folder, and PHP hears of it');
    same([[], 0700], [array_diff(scandir($dir), ['.', '..']), fileperms($dir) & 0777], 'for the app alone, without a mark once its first frame is there');
    mkdir("$dir/a/b", 0700, true);
    file_put_contents("$dir/a/b/x.php.bin", 'bytecode');
    file_put_contents("$dir/shader-1", 'code');
    same("$dir|$dir", $run($dir, false), 'the next start');
    check(is_file("$dir/a/b/x.php.bin") && is_file("$dir/shader-1") && is_file("$dir/.starting"), 'finds all of it, and dies before its first frame');
    $said = $run($dir, true);
    check(str_contains($said, 'did not come to its first frame') && str_ends_with($said, "$dir|$dir"), 'the one after it says so');
    same([], array_diff(scandir($dir), ['.', '..']), 'and has thrown all of it away');
    $said = $run("$tmp/none/myphp-1", true);
    check(str_ends_with($said, '|') && str_contains($said, 'Keeping no compiled PHP'), "a folder that cannot be made has the app start without: $said");
    array_map('unlink', ["$tmp/main", "$tmp/main.c"]);
    array_map('rmdir', [$dir, $tmp]);
}

// The Activity: the folder is this install's, and the system's; certificates that are there already are read again beside PHP.
$java = $read('bin/template/android/src/com/owner888/myphp/MyphpActivity.java');
check(str_contains($java, 'new File(getCodeCacheDir(), "myphp-" + installed)') && str_contains($java, 'getPackageInfo(getPackageName(), 0).lastUpdateTime'), 'code is kept for one install, in the folder the system empties as the app is updated');
check(preg_match('/boolean first = !certificates\.exists\(\);\s*if \(first\) writeCaCertificates\(certificates\);\s*new Thread\(\(\) -> \{\s*android\.os\.Process\.setThreadPriority\([^;]*THREAD_PRIORITY_BACKGROUND\);\s*if \(!first\) writeCaCertificates\(certificates\);\s*removeOldCode\(code\);/', $java) === 1, 'only a first start waits for the certificates');

// The end of a start: the first frame, or a while without one.
$window = $read('src/Platform/Android/Window.php');
check(preg_match('/eglSwapBuffers\(.*?if \(\$this->awaitingFirstFrame && !\$this->owner\) \{[^}]*Android::started\(\);/s', $window) === 1, 'the first frame ends the start');
check(str_contains($read('src/Platform/Android/Backend.php'), 'RunLoop::timer(3.0, Android::started(...));'), 'so does a while without one');
$started = (string) strstr((string) strstr($read('src/Native/Android.php'), 'public static function started(): void'), 'public static function egl()', true);
check(str_contains($started, 'self::ffi()->myphp_started();') && str_contains($started, "ini_set('opcache.jit_hold', '0');"), 'which lets the JIT go and keeps the code');

// The runtime that can do it: a changed patch makes the runtimes made before it stale.
$build = $read('scripts/build-android-php.sh');
check(str_contains($build, '"$(file_sha256 "$PATCH")" != "' . hash_file('sha256', "$root/scripts/php-opcache-jit.patch") . '"'), 'the build script names the patch it applies');
check(str_contains($build, '-fPIC -O2 -ffunction-sections'), 'PHP is compiled for speed');
