<?php

declare(strict_types=1);

// Loopback only. The server sees a GET only when WebKit lets the script load.
use MyPHP\{App, ContentRules, DevTools, PageOptions, RunLoop, WebView, WebViewOptions};
use MyPHP\Net\Async\Loop;
use MyPHP\Platform\PhoneHost;

$window = require __DIR__ . '/../ios-webkit-window.php';
App::whenReady(static function () use ($window): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $host = stream_socket_get_name($server, false);
    $requests = [];
    $loop = Loop::scheduler();
    $watch = $loop->onReadable($server, static function ($server) use ($loop, &$requests): void {
        $client = stream_socket_accept($server, 0);
        stream_set_blocking($client, false);
        $watcher = $loop->onReadable($client, static function ($client) use ($loop, &$watcher, &$requests): void {
            $loop->cancel($watcher);
            $request = fgets($client);
            if (!preg_match('~^GET /(a|b)\\.js ~', (string) $request, $match)) {
                throw new RuntimeException('Unexpected loopback request');
            }
            $requests[] = $match[1];
            $js = "window.loaded.push('$match[1]')";
            fwrite(
                $client,
                "HTTP/1.1 200 OK\r\nContent-Type: text/javascript\r\nCache-Control: no-store\r\n"
                . "Connection: close\r\nContent-Length: "
                . strlen($js)
                . "\r\n\r\n$js",
            );
            fclose($client);
        });
    });
    $create = static fn(array $rules, bool $isolated = true) => $window->newWebView(new WebViewOptions(
        page: new PageOptions(untrusted: $isolated, devTools: DevTools::Disabled, contentRules: $rules),
    ));
    $test = static function (WebView $view, string $expected, bool $isolated = true) use ($host, &$requests): void {
        $requests = [];
        $page = $view->page();
        $done = false;
        $started = false;
        $off = $page->on('loadingChanged', static function (bool $loading) use (&$started, &$done): void {
            $started = $started || $loading;
            $done = $started && !$loading;
        });
        $page->loadHTML(<<<HTML
        <!doctype html><title>Fixture</title><script>window.loaded=[]</script>
        <script src="http://$host/a.js"></script><script src="http://$host/b.js"></script>
        HTML);
        RunLoop::await(static function () use (&$done): bool {
            return $done;
        }, 4);
        $off();
        $observed = $page->eval("[window.loaded.join(''), typeof window.myphp === 'undefined']");
        sort($requests);
        if (!$done || implode('', $requests) !== $expected || $observed !== [$expected, $isolated]) {
            throw new RuntimeException('Expected ' . $expected . ' got ' . json_encode([$requests, $observed]));
        }
    };
    $source = static fn(string $name) => json_encode([[
        'trigger' => ['url-filter' => "/$name\\.js$"],
        'action' => ['type' => 'block'],
    ]], JSON_THROW_ON_ERROR);
    $audit = FFI::cdef('
        int fixture_rule_handles(void);
        void fixture_check_cache(const char *identifier);
        int fixture_cache_result(void);
    ');
    $compiled = (object) ['lists' => []];
    foreach (['a', 'a', 'b'] as $index => $name) {
        App::go(static function () use ($compiled, $index, $name, $source): void {
            $compiled->lists[$index] = ContentRules::compile('fixture', $source($name));
        });
    }
    RunLoop::await(static fn() => count($compiled->lists) === 3, 4);
    if (array_keys($compiled->lists) !== [0, 1, 2] || $audit->fixture_rule_handles() !== 3) {
        throw new RuntimeException('Same-id compiles did not finish in order');
    }
    [$a, $cached, $b] = $compiled->lists;
    unset($compiled);
    $first = $create([$a]);
    $test($first, 'b');
    $second = $create([]);
    $test($second, 'ab');
    $second->page()->setContentRules($cached);
    unset($cached);
    $test($second, 'b');
    try {
        $first->page()->setContentRules(ContentRules::compile('fixture', '[{}]'));
        throw new LogicException('Invalid filter accepted');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'content rules fixture:')) {
            throw $error;
        }
    }
    $audit->fixture_check_cache(ContentRules::identifier('fixture', $source('b')));
    RunLoop::await(static fn() => $audit->fixture_cache_result() !== 0, 4);
    if ($audit->fixture_cache_result() !== 1) {
        throw new RuntimeException('Wrong revision in the WebKit rule store');
    }
    $test($first, 'b');
    $first->page()->setContentRules($b);
    $test($first, 'a');
    $test($second, 'b');
    $trusted = $create([$a], false);
    $test($trusted, 'b', false);
    $trusted->page()->setContentRules();
    $test($trusted, 'ab', false);
    $trusted->destroy();
    $second->page()->setContentRules($a, null, $b);
    unset($a, $b);
    $test($second, '');
    $first->page()->setContentRules();
    $test($first, 'ab');
    $first->destroy();
    $test($second, '');
    $second->destroy();
    $loop->cancel($watch);
    fclose($server);
    App::later(static function () use ($audit): void {
        gc_collect_cycles();
        if ($audit->fixture_rule_handles() !== 0) {
            throw new RuntimeException('Leaked native rule ticket');
        }
        echo
            "PASS: first-load rules, concurrent compilation, cache, failed update, replacement, removal and isolation\n";
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
