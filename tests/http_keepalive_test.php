<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Net\Async\{Async, Loop};
use MyPHP\Net\Http\{Http1Pool, HttpClient, Proxy, Request};
use MyPHP\Net\PhpHttp;

// A persistent loopback peer. PHP's development server always closes its responses.
(static function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $origin = 'http://' . stream_socket_get_name($server, false);
    $loop = Loop::get();
    $peers = [];
    $watchers = [];
    $watchers[] = $loop->onReadable($server, static function () use ($loop, $server, &$peers, &$watchers): void {
        $socket = $peers[] = stream_socket_accept($server, 0);
        $number = count($peers);
        stream_set_blocking($socket, false);
        $head = '';
        $watchers[] = $loop->onReadable($socket, static function () use ($socket, $number, &$head): void {
            $head .= fread($socket, 8192);
            if (!str_contains($head, "\r\n\r\n")) {
                return;
            }
            $hint = str_starts_with($head, 'GET /short ') ? "Keep-Alive: timeout=3\r\n" : '';
            $head = '';
            fwrite($socket, "HTTP/1.1 200 OK\r\n{$hint}Content-Length: 1\r\n\r\n$number");
        });
    });

    // Age the pool entries instead of slowing every CI run by 90 seconds.
    $idle = new \ReflectionProperty(Http1Pool::class, 'idle');
    $age = static function (float $seconds) use ($idle, $origin): void {
        $entries = $idle->getValue();
        $entries[$origin][0][1] -= $seconds;
        $idle->setValue(null, $entries);
    };
    $get = static fn(string $path): string => Async::run(static function () use ($origin, $path): string {
        $response = new HttpClient(3)->send(new Request('GET', "$origin/$path"));
        return implode('', iterator_to_array($response->body, false));
    });
    // A phone looks a host up before it connects (HostLookup), and only then.
    $kept = static fn(?Proxy $via = null): bool => new \ReflectionMethod(PhpHttp::class, 'kept')->invoke(null, "$origin/page?a=1", $via);
    try {
        same(false, $kept(), 'no connection before the first request');
        same('1', $get('first'), 'first page');
        same([true, true], [$kept(), $kept()], 'the request after it has one, which asking does not take');
        same(false, $kept(Proxy::parse('http://127.0.0.1:1')), 'not through a proxy');
        $age(5);
        same('1', $get('second'), 'reuse beyond the old four-second idle limit');
        $age(85);
        same('1', $get('later'), 'reuse through a longer reading pause');
        $age(91);
        same(false, $kept(), 'a connection idle longer than 90 seconds is none');
        same('2', $get('short'), 'expire a connection idle longer than 90 seconds');
        $age(5);
        same('3', $get('end'), 'respect a shorter server keep-alive hint');
        same(true, $kept(), 'kept');
        stream_socket_shutdown($peers[2], STREAM_SHUT_RDWR);
        usleep(50_000);
        same(false, $kept(), 'until its server closes it');
    } finally {
        Http1Pool::clear();
        foreach ($watchers as $id) {
            $loop->cancel($id);
        }
        foreach ($peers as $peer) {
            fclose($peer);
        }
        fclose($server);
    }
})();
