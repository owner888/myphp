<?php

// AsyncImage keeps its pictures on disk (AsyncImageStore): the next run of the app shows them in its first frame and asks
// the server, as the server's Cache-Control, Expires, ETag and Last-Modified say, whether they changed. A server of the
// test's own answers; a run is the class's static state anew.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{Logger, RunLoop};
use MyPHP\UI\Declarative\{AsyncImage, AsyncImagePhase, AsyncImageStore};

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-async-image-' . getmypid();
    mkdir($dir);
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $png = static fn(int $w): string => "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, 2, 8, 2, 0, 0, 0))
        . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x20\x80\xE0", $w), 2))) . $chunk('IEND', '');
    foreach ([2, 3, 4, 5] as $w) { // pictures told apart by their width
        file_put_contents("$dir/$w.png", $png($w));
    }
    file_put_contents("$dir/page.html", '<h1>Not a picture</h1>');
    $answer = static function (string $body, array $headers = [], int $status = 200) use ($dir): void {
        file_put_contents("$dir/answer.json", json_encode(['status' => $status, 'headers' => (object) $headers, 'body' => $body]));
    };
    $asked = static function () use ($dir): array { // the requests since it was last called
        $lines = is_file("$dir/log") ? file("$dir/log", FILE_IGNORE_NEW_LINES) : [];
        @unlink("$dir/log");
        return $lines;
    };
    $files = static fn(): array => array_values(array_diff(is_dir("$dir/cache") ? scandir("$dir/cache") : [], ['.', '..']));
    $static = [];
    foreach (['cache', 'asked', 'loading', 'lists', 'waited'] as $name) {
        $static[$name] = new \ReflectionProperty(AsyncImage::class, $name);
    }
    $default = new \ReflectionProperty(AsyncImageStore::class, 'default');
    $before = [array_map(static fn($p) => $p->getValue(), $static), $default->getValue()];
    $timers = new \ReflectionProperty(RunLoop::class, 'timers');
    // A run of the app: what its frames show until nothing is loading, a picture by its width, else the phase; and how
    // many frames the window was asked to draw. $later: the view comes after the window's first frame. Linux's decoder
    // does not wait, so that a picture is there while the frame is still built: the runtime then asks for another.
    $h = null;
    $wakes = $frames = 0;
    $draw = static function () use (&$h, &$wakes, &$frames, &$now, &$shown, $static): void {
        $frames = 0;
        do {
            $drawn = $wakes;
            $frames++;
            $h->frame(1);
            if ($now !== null && end($shown) !== $now) {
                $shown[] = $now;
            }
            for ($end = hrtime(true) + 5_000_000_000; $static['loading']->getValue() !== [] && $wakes === $drawn && !$h->rt->needsFrame && hrtime(true) < $end;) {
                RunLoop::dispatch();
                RunLoop::dispatch(true);
                usleep(300);
            }
        } while ($wakes > $drawn || $h->rt->needsFrame);
    };
    $run = static function (string $url, bool $later = false, string $store = 'cache') use ($dir, $static, $default, $draw, &$h, &$wakes, &$now, &$shown): array {
        foreach ($static as $name => $p) {
            $p->setValue(null, in_array($name, ['lists', 'waited'], true) ? null : []);
        }
        $default->setValue(null, new AsyncImageStore("$dir/$store"));
        $open = !$later;
        $now = null;
        $shown = [];
        $wakes = 0;
        $h = new Headless(static function () use ($url, &$open, &$now) {
            return VStack()($open ? AsyncImage($url, phase: static function (AsyncImagePhase $p) use (&$now) {
                $now = $p->image?->image->w ?? $p->state;
                return Text($p->state);
            }) : Text('-'));
        }, 200, 200);
        $h->rt->requestFrame = static function () use (&$wakes): void {
            $wakes++;
        };
        if ($later) {
            $h->frame(1);
            $open = true;
        }
        $draw();
        return $shown;
    };
    [$base, $stop] = rangeServer($dir, 'picture_server.php');
    try {
        // A server that says nothing of caching, as many do.
        $url = "$base/me.png?key=secret";
        $answer('2.png');
        same(['empty', 2], $run($url), 'the first run loads it');
        same(['- -'], $asked(), 'with one request');
        same([hash('sha256', $url)], $files(), 'a file, which does not tell its address');
        check(!str_contains((string) file_get_contents("$dir/cache/{$files()[0]}"), 'secret'), 'nor does what is in it');
        same([2], $run($url), 'the next run has it in its first frame');
        same(['- -'], $asked(), 'and asks whether it changed');
        same(1, $frames, 'which draws nothing again, as it did not');
        same(['empty', 2], $run($url, later: true), 'a view that comes later: decoded beside the frames');
        same(2, $frames, 'and one more frame shows it');
        $asked();

        $answer('3.png');
        same([2, 3], $run($url), 'a picture that changed at its address: the one kept, then the new one');
        same(['empty', 3], $run($url, later: true), 'which is kept now');
        $asked();

        // Once more in the same run: what the server answered holds. clearCache() has it asked anew.
        $static['cache']->setValue(null, []);
        $draw();
        same([['empty', 3, 'empty', 3], []], [$shown, $asked()], 'the server is asked once a run');
        $answer('2.png');
        AsyncImage::clearCache();
        $draw();
        same([['empty', 3, 'empty', 3, 'empty', 3, 2], ['- -']], [$shown, $asked()], 'and again after clearCache(), what is kept showing meanwhile');

        // What the server says of its pictures.
        $answer('3.png', ['ETag' => '"three"', 'Last-Modified' => 'Fri, 01 Jan 2027 00:00:00 GMT']);
        same([2, 3], $run($url), 'another');
        $asked();
        $answer('3.png', status: 304);
        same([[3], 1], [$run($url), $frames], 'the server says it is the same');
        same(['"three" Fri, 01 Jan 2027 00:00:00 GMT'], $asked(), 'asked by its ETag and date');
        $run($url);
        same(['"three" Fri, 01 Jan 2027 00:00:00 GMT'], $asked(), 'which outlive that answer');
        $answer('4.png', ['Cache-Control' => 'public, max-age=600']);
        same([3, 4], $run($url), 'another');
        $asked();
        same([[4], []], [$run($url), $asked()], 'holds for its max-age: no request');
        foreach (['expires' => ['Expires' => gmdate('D, d M Y H:i:s', time() + 86400) . ' GMT'], 'long' => ['Cache-Control' => 'max-age=99999999999999999999']] as $name => $headers) {
            $answer('4.png', $headers);
            $run("$base/$name.png");
            $asked();
            same([[4], []], [$run("$base/$name.png"), $asked()], "$name: no request either");
        }
        $answer('5.png', ['Cache-Control' => 'no-cache', 'ETag' => '"five"']);
        $run("$base/ask.png");
        $asked();
        $answer('5.png', ['Cache-Control' => 'no-cache'], 304);
        same([['empty', 5], ['"five" -']], [$run("$base/ask.png"), $asked()], 'no-cache: it waits for the answer, which need not send it');
        $file = "$dir/cache/" . hash('sha256', "$base/ask.png");
        $whole = (string) file_get_contents($file);
        file_put_contents($file, substr($whole, 0, 27) . str_repeat('?', strlen($whole) - 27)); // after its head and "five"
        same(['empty', 'failure'], $run("$base/ask.png"), 'the same as a file at fault');
        $answer('5.png', ['Cache-Control' => 'no-cache', 'ETag' => '"five"']);
        $asked();
        same([['empty', 5], ['- -']], [$run("$base/ask.png"), $asked()], 'is loaded whole the next time');
        $count = count($files());
        $answer('5.png', ['Cache-Control' => 'private, no-store']);
        same(['empty', 5], $run("$base/private.png"), 'no-store: it shows');
        same($count, count($files()), 'and is not kept');
        $run("$base/ask.png");
        same($count - 1, count($files()), 'nor one kept until the server says so');

        // What is no picture, or gone.
        $answer('page.html');
        same(['empty', 'failure'], $run("$base/page.png"), 'a page in place of a picture fails');
        same($count - 1, count($files()), 'and is not kept');
        $answer('2.png');
        $run("$base/gone.png");
        $answer('page.html');
        same([2], $run("$base/gone.png"), 'nor does it take the place of one kept');
        $answer('page.html', status: 503);
        same([2], $run("$base/gone.png"), 'nor does a server at fault');
        $answer('page.html', status: 404);
        same([2], $run("$base/gone.png"), 'one deleted at the server stays for the run');
        same(['empty', 'failure'], $run("$base/gone.png"), 'and is gone in the next');

        // A disk at fault.
        $answer('2.png');
        $run("$base/cut.png");
        $file = "$dir/cache/" . hash('sha256', "$base/cut.png");
        $whole = (string) file_get_contents($file);
        foreach (['cut short' => substr($whole, 0, -3), 'of another version' => 'MIC' . chr(9) . substr($whole, 4), 'empty' => '', 'that is no picture' => substr($whole, 0, 21) . str_repeat('?', strlen($whole) - 21)] as $how => $bytes) {
            file_put_contents($file, $bytes);
            same(['empty', 2], $run("$base/cut.png"), "a file $how is loaded again");
            same($whole, (string) file_get_contents($file), 'and kept');
        }
        file_put_contents("$dir/taken", 'a file where the folder should be');
        $logged = Logger::count();
        same(['empty', 2], $run("$base/cut.png", store: 'taken'), 'a folder that cannot be made costs no picture');
        check(Logger::count() > $logged && str_contains((string) json_encode(array_slice(Logger::entries(), -3)), 'AsyncImage keeps nothing on disk'), 'the log tells');

        // A first frame waits so long in all, not for every picture of a long page.
        $run("$base/cut.png");
        check(($static['waited']->getValue()[$h->rt] ?? 0) > 0, 'a first frame counts how long it waited');
        $static['cache']->setValue(null, []);
        $limit = new \ReflectionClassConstant(AsyncImage::class, 'FIRST_FRAME_NS')->getValue();
        $static['waited']->getValue()[$h->rt] = $limit;
        same(null, new \ReflectionMethod(AsyncImage::class, 'atOnce')->invoke(AsyncImage("$base/cut.png"), $h->rt, "$base/cut.png", '0:1024:x'), 'and takes no more after that');

        // No connection.
        $timers->setValue(null, []);
        $stop();
        same([4], $run("$base/long.png"), 'without a connection: one that holds');
        same([2], $run("$base/cut.png"), 'one the server would be asked about');
        same([1, 0], [$frames, count($timers->getValue())], 'without retries');
        same(['empty', 'failure'], $run("$base/never.png"), 'only what was never loaded fails');
    } finally {
        $stop();
        $timers->setValue(null, []);
        foreach ($static as $name => $p) {
            $p->setValue(null, $before[0][$name]);
        }
        $default->setValue(null, $before[1]);
    }

    // Past its size, the least recently shown go until half of it is free.
    $store = new AsyncImageStore("$dir/small", 1000);
    foreach (range(1, 9) as $i) { // 121 bytes each
        $store->put("u$i", str_repeat((string) $i, 100), []);
        $f = "$dir/small/" . hash('sha256', "u$i");
        is_file($f) && touch($f, time(), time() - 100 + $i);
    }
    $left = array_values(array_filter(range(1, 9), static fn($i) => is_file("$dir/small/" . hash('sha256', "u$i"))));
    same([6, 7, 8, 9], $left, 'the oldest go');
    same(str_repeat('6', 100), $store->get('u6')?->bytes, 'one is shown');
    foreach ([10, 11, 12, 13, 14] as $i) {
        $store->put("u$i", str_repeat('x', 100), []);
        touch("$dir/small/" . hash('sha256', "u$i"), time(), time() - 50 + $i);
    }
    $left = array_values(array_filter(range(1, 14), static fn($i) => is_file("$dir/small/" . hash('sha256', "u$i"))));
    same([6, 12, 13, 14], $left, 'so that it outlives those kept after it');
    $again = new AsyncImageStore("$dir/small", 1000);
    $again->put('big', str_repeat('b', 479), []);
    $sum = static fn(): int => (int) array_sum(array_map('filesize', glob("$dir/small/*")));
    same(984, $sum(), 'another run has room for one more');
    $again->put('u15', str_repeat('x', 100), []);
    check($again->get('u15') !== null && $sum() <= 500, 'and counted what was there before');
    $again->put('bigger', str_repeat('b', 480), []);
    check($again->get('bigger') === null && $again->get('u15') !== null, 'a picture of more than half the room is not kept');

    // In memory too the least recently shown goes first, not a picture in view.
    $saved = $static['cache']->getValue();
    $images = [];
    foreach (range(1, 64) as $i) {
        $images["0:1024:https://example.test/$i.png"] = \MyPHP\UI\Image::fromPixels(1, 1, "\0\0\0\xFF");
    }
    $generation = new \ReflectionProperty(AsyncImage::class, 'generation');
    $was = $generation->getValue();
    $generation->setValue(null, 0);
    $static['cache']->setValue(null, $images);
    new Headless(static fn() => VStack()(AsyncImage('https://example.test/1.png')), 100, 100)->frame(1);
    new \ReflectionMethod(AsyncImage::class, 'hold')->invoke(null, 'one more', \MyPHP\UI\Image::fromPixels(1, 1, "\0\0\0\xFF"), 0);
    $keys = array_map(static fn($k) => basename((string) $k, '.png'), array_keys($static['cache']->getValue()));
    same([64, '3', '1', 'one more'], [count($keys), $keys[0], $keys[62], $keys[63]], 'the second goes, the first being in view');
    $generation->setValue(null, $was);
    $static['cache']->setValue(null, $saved);

    array_map('unlink', [...glob("$dir/cache/*"), ...glob("$dir/small/*"), ...array_filter(glob("$dir/*"), 'is_file')]);
    array_map('rmdir', [...array_filter(["$dir/cache", "$dir/small"], 'is_dir'), $dir]);
});
