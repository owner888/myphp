<?php

// A phone's system looks hosts up beside the UI thread (src/Native/phone_lookup.h): PHP's own call, which a connect makes
// on that thread, then has its answer at once. The launchers' C is compiled and run here, with the system's resolver.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, RunLoop};
use MyPHP\Native\HostLookup;
use MyPHP\Net\Async\SocketError;

$root = dirname(__DIR__);
$cc = PHP_OS_FAMILY === 'Windows' ? '' : trim((string) shell_exec('command -v cc 2>/dev/null'));
if ($cc !== '') {
    $tmp = sys_get_temp_dir() . '/myphp-lookup-' . getmypid();
    mkdir($tmp);
    file_put_contents("$tmp/main.c", <<<'C'
#define _GNU_SOURCE
#include <stdio.h>
#include <unistd.h>
#include "phone_lookup.h"
static atomic_int wakes;
static void phone_wake_ui(void) { atomic_fetch_add(&wakes, 1); }
static const char *look(const char *host) {
    myphp_lookup *job = myphp_lookup_start(host);
    if (!job) return "refused";
    int before = atomic_load(&wakes) >= 0;
    for (int i = 0; i < 60000 && !myphp_lookup_done(job); i++) usleep(1000);
    const char *said = !before || !myphp_lookup_done(job) ? "no answer" : myphp_lookup_error(job) ? "no address" : "known";
    for (int i = 0; i < 1000 && atomic_load(&wakes) == 0; i++) usleep(1000); // it is done before it wakes
    myphp_lookup_free(job);
    return said;
}
int main(void) {
    char longest[300];
    memset(longest, 'a', sizeof longest);
    longest[299] = 0;
    const char *there = look("localhost"); // on its own: a compiler may read the wakes before it
    printf("%s|%s|", there, atomic_load(&wakes) == 1 ? "woken" : "asleep");
    printf("%s|%s|", look("no-such-host.invalid"), look(longest));
    for (int i = 0; i < 200; i++) { // given up at once, or a little later: whoever is last frees the job
        myphp_lookup *job = myphp_lookup_start("localhost");
        if (i & 1) usleep(300);
        if (job) myphp_lookup_free(job);
    }
    usleep(300000);
    puts("left");
    return 0;
}
C);
    foreach (['-fsanitize=address,undefined', ''] as $flags) { // a compiler without the sanitizers still runs it
        $said = (string) shell_exec(escapeshellarg($cc) . " -Wall -Werror $flags -I" . escapeshellarg("$root/src/Native") . ' -o ' . escapeshellarg("$tmp/main") . ' ' . escapeshellarg("$tmp/main.c") . ' -lpthread 2>&1');
        if ($said === '') {
            break;
        }
    }
    same('', $said, 'the launchers\' lookup compiles');
    same('known|woken|no address|refused|left', trim((string) shell_exec(escapeshellarg("$tmp/main") . ' 2>&1')), 'a host that is there, one that is not, one that cannot be, and lookups given up');

    // The PHP side, as its launcher's functions are declared to it, over a system that answers when it is told to.
    file_put_contents("$tmp/lib.c", <<<'C'
#include <netdb.h>
#include <stdatomic.h>
#include <string.h>
#include <unistd.h>
static atomic_int asks, answers, wakes;
static int ask(const char *host, const char *port, const struct addrinfo *hints, struct addrinfo **found) {
    atomic_fetch_add(&asks, 1);
    while (!atomic_load(&answers)) usleep(1000);
    return strcmp(host, "known.test") ? EAI_NONAME : 0;
}
#define getaddrinfo ask
#include "phone_lookup.h"
static void phone_wake_ui(void) { atomic_fetch_add(&wakes, 1); }
int test_asks(void) { return atomic_load(&asks); }
int test_wakes(void) { return atomic_load(&wakes); }
void test_answer(int on) { atomic_store(&answers, on); }
C);
    same('', (string) shell_exec(escapeshellarg($cc) . ' -Wall -Werror -shared -fPIC -I' . escapeshellarg("$root/src/Native") . ' -o ' . escapeshellarg("$tmp/lib.so") . ' ' . escapeshellarg("$tmp/lib.c") . ' -lpthread 2>&1'), 'compiles as a library');
    preg_match('/typedef struct myphp_lookup.*?myphp_lookup_free\([^;]*;/s', (string) file_get_contents("$root/src/Native/Android.php"), $declared);
    $f = \FFI::cdef($declared[0] . ' int test_asks(void); int test_wakes(void); void test_answer(int on);', "$tmp/lib.so");
    require_once __DIR__ . '/RunLoopHost.php';
    withRunLoop(static function () use ($f): void {
        $shared = new \ReflectionMethod(HostLookup::class, 'shared');
        $running = new \ReflectionProperty(HostLookup::class, 'running');
        $said = [];
        $ask = static function (string $who, string $host, float $timeout = 30.0) use ($f, $shared, &$said): void {
            App::go(static function () use ($f, $shared, $who, $host, $timeout, &$said): void {
                try {
                    $shared->invoke(null, $f, $host, $timeout);
                    $said[$who] = 'known';
                } catch (SocketError $e) {
                    $said[$who] = $e->getMessage();
                }
            });
        };
        $until = static function (\Closure $met): void {
            for ($i = 0; $i < 5000 && !$met(); $i++) {
                usleep(1000);
            }
        };
        $ask('first', 'known.test');
        $ask('second', 'known.test');
        $ask('hasty', 'known.test', 0.1);
        $ask('lost', 'unknown.test');
        $until(static fn(): bool => $f->test_asks() === 2);
        usleep(20_000);
        same([2, []], [$f->test_asks(), $said], 'four tasks wait for two lookups, one for each host');
        usleep(100_000);
        RunLoop::dispatch(true);
        same(['hasty' => 'Cannot connect to known.test: looking up the address took longer than 0.1s'], $said, 'each for its own time');
        $f->test_answer(1);
        $until(static fn(): bool => $f->test_wakes() === 2);
        RunLoop::notify();
        ksort($said);
        same(['first', 'hasty', 'lost', 'second'], array_keys($said), 'every task has its answer');
        same(['known', 'known', true], [$said['first'], $said['second'], str_starts_with($said['lost'], 'Cannot connect to unknown.test: ')], 'the one its host has');
        same([], $running->getValue(), 'and nothing is left of the lookups');
        $f->test_answer(0);
        $ask('alone', 'known.test', 0.01);
        usleep(20_000);
        RunLoop::dispatch(true);
        same([3, []], [$f->test_asks(), $running->getValue()], 'a lookup nobody waits for is the thread\'s to free');
        $f->test_answer(1);
        $ask('again', 'known.test');
        $until(static fn(): bool => $f->test_wakes() === 3);
        RunLoop::notify();
        same([4, 'known'], [$f->test_asks(), $said['again'] ?? null], 'a later task asks anew');
    });
    array_map('unlink', glob("$tmp/*"));
    rmdir($tmp);
}
$read = static fn(string $file): string => (string) file_get_contents("$root/$file");
foreach (['src/Platform/Android/launcher/myphp_launcher.c', 'src/Platform/iOS/launcher/main.m'] as $launcher) {
    check(str_contains($read($launcher), 'Native/phone_lookup.h"') && str_contains($read($launcher), 'static void phone_wake_ui(void) {'), "$launcher looks hosts up");
}
foreach (['src/Native/Android.php', 'src/Native/iOS.php'] as $ffi) {
    check(str_contains($read($ffi), 'myphp_lookup *myphp_lookup_start(const char *host);'), "$ffi knows it");
}
check(str_contains($read('scripts/package-ios-app.sh'), "echo '_myphp_lookup_*'"), 'iOS exports it');
$asksBefore = static fn(string $file, string $then): bool => ($ask = strpos($read($file), 'HostLookup::await(')) !== false && $ask < strpos($read($file), $then);
check($asksBefore('src/Net/PhpHttp.php', 'new HttpClient('), 'a request looks its host up before it connects');
check($asksBefore('src/Plugins/WebSocket/PhpTransport.php', 'Socket::connect('), 'so does a WebSocket');
check($asksBefore('src/Plugins/Mysql/Connection.php', 'Socket::connect('), 'and a MySQL connection');
HostLookup::await('example.invalid', 0.1);
check(true, 'on the desktop there is nothing to wait for');
