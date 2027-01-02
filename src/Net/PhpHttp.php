<?php
declare(strict_types=1);

namespace MyPHP\Net;

use Closure;
use Fiber;
use MyPHP\{App, HttpResponse, Logger, RunLoop, URLError};
use MyPHP\Native\{HostLookup, NetProxy};
use MyPHP\Net\Async\{Loop, SocketError};
use MyPHP\Net\Http\{Http1Pool, HttpClient, Proxy, Request};
use MyPHP\Net\Http\Http2\Http2Pool;
use RuntimeException;
use Throwable;

/**
 * Http's requests over MyPHP's own network stack (src/Net/Async and src/Net/Http: an event loop over
 * stream_select and fibers, TLS by PHP's openssl, HTTP/1.1 and HTTP/2 in PHP), in place of the system's libcurl:
 * chosen with Http::useTransport('php') or MYPHP_HTTP=php. StreamScheduler connects the transport to
 * the native UI loop. Only a preselected standalone loop or PHP without exported stream functions
 * needs compatibility turns. A standalone script drives its own loop.
 *
 * @internal Http
 */
final class PhpHttp
{
    /** Seconds between turns of the stack's loop while a request is in flight, and while only kept connections are open. */
    private const TURN = 0.002, IDLE = 0.25;
    /** The most often a progress callback is called, in seconds: 30 times a second, as Http's. */
    private const PROGRESS_INTERVAL = 1 / 30;

    /** Requests in flight: sent, their bodies not yet read to the end. */
    private static int $inFlight = 0;
    /** The next compatibility loop turn; zero when no wake is scheduled. */
    private static int $timer = 0;

    /**
     * Http::send(), its arguments and its answer the same. $timeout is of each step (connecting, the head, each piece
     * of the body), not of the whole transfer as curl's; $progress runs in the fiber that asks, between pieces.
     * @param array<string, string> $headers
     * @param list<string> $protocols the URL schemes allowed, the redirects' too
     */
    public static function send(
        string $method, string $url, array $headers, ?string $body, float $timeout, array $protocols,
        string $agent, string $who, ?Closure $progress, ?string $saveTo, ?Closure $onData,
        bool $followRedirects = true, ?HttpTrace $trace = null,
    ): HttpResponse {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        in_array($scheme, $protocols, true) || throw new RuntimeException("$who: unsupported protocol \"$scheme\"");
        $scheme !== 'https' || extension_loaded('openssl') || throw new RuntimeException("$who: https over the php transport needs PHP's openssl extension");
        $lower = array_change_key_case($headers, CASE_LOWER);
        if (!isset($lower['user-agent'])) { $headers['User-Agent'] = $agent; }
        if (!isset($lower['accept-encoding'])) { $headers['Accept-Encoding'] = 'gzip'; } // undone by the stack (InflatedBody)
        return self::drive(static function () use (
            $method, $url, $headers, $body, $timeout, $who, $progress, $saveTo, $onData, $followRedirects, $trace,
        ): HttpResponse {
            try {
                return self::exchange(
                    new Request($method, $url, $headers, $body), $timeout, $who, $progress, $saveTo, $onData, $followRedirects, $trace,
                );
            } catch (URLError $e) {
                throw $e;
            } catch (Async\AsyncError | Async\SocketError | Http\HttpError $e) { // the stack's own: told as Http's failures are
                throw new RuntimeException("$who: " . $e->getMessage(), 0, $e);
            }
        });
    }

    /** The request sent, redirects followed, and its body read to the end: kept, written to $saveTo, each piece given to $onData. */
    private static function exchange(
        Request $request, float $timeout, string $who, ?Closure $progress, ?string $saveTo, ?Closure $onData,
        bool $followRedirects, ?HttpTrace $trace,
    ): HttpResponse {
        $proxy = match ($p = NetProxy::decide($request->url)) { // the system's proxy, as curl's requests take it
            null => null,
            false => Proxy::fromEnvironment(getenv()),
            default => Proxy::parse($p),
        };
        $host = (string) parse_url($request->url, PHP_URL_HOST);
        $via = $proxy === null || $proxy->bypasses($host) ? null : $proxy;
        if (!self::kept($request->url, $via)) {
            HostLookup::await($via->host ?? $host, $timeout);
        }
        $sent = strlen($request->body ?? '');
        $told = 0.0;
        $tell = static function (int $upNow, int $downTotal, int $downNow, bool $last) use ($progress, $sent, &$told): void {
            if ($progress === null || (!$last && hrtime(true) / 1e9 - $told < self::PROGRESS_INTERVAL)) { return; }
            $told = hrtime(true) / 1e9;
            if ($progress($sent, $upNow, $downTotal, $downNow) === false) { throw URLError::cancelled(); }
        };
        if ($sent > 0 && $progress !== null) {
            $request = new Request($request->method, $request->url, $request->headers, $request->body, static function (int $upNow, int $upTotal) use ($tell): void {
                $tell($upNow, 0, 0, $upNow >= $upTotal);
            });
        }
        $client = new HttpClient($timeout > 0 ? $timeout : null, $proxy);
        $response = $followRedirects ? $client->follow($request) : $client->send($request);
        $trace?->headers();
        $out = null;
        try {
            if ($saveTo !== null) {
                $out = fopen($saveTo, 'wb') ?: throw new RuntimeException("$who: cannot write $saveTo");
            }
            $total = (int)($response->header('content-length') ?? 0);
            $text = '';
            $got = 0;
            foreach ($response->body as $chunk) {
                $trace?->chunk(strlen($chunk));
                $got += strlen($chunk);
                if ($out === null) {
                    $text .= $chunk;
                } elseif (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("$who: cannot write $saveTo");
                }
                if ($onData !== null) { $onData($chunk); \MyPHP\UI\Reactive\Observer::sync(); }
                $tell($sent, $total, $got, false);
            }
            $tell($sent, max($total, $got), $got, true);
            return new HttpResponse($response->status, $text, $response->headers);
        } catch (Throwable $e) {
            $response->body->close(); // a body left part way: its stream, or its connection, let go
            throw $e;
        } finally {
            if ($out !== null) { fclose($out); }
        }
    }

    /**
     * Whether HttpClient::exchange() has a connection for $url, through $via, left from an earlier request: it looks no
     * host up then. Its pools cannot be asked without taking the connection.
     */
    private static function kept(string $url, ?Proxy $via): bool
    {
        $at = parse_url($url) ?: [];
        $scheme = strtolower((string) ($at['scheme'] ?? ''));
        $origin = "$scheme://" . ($at['host'] ?? '') . ':' . ($at['port'] ?? ($scheme === 'https' ? 443 : 80)) . ($via === null ? '' : ' via ' . $via->describe());
        if (Http2Pool::acquire($origin) !== null) { // stays in the pool
            return true;
        }
        foreach (new \ReflectionProperty(Http1Pool::class, 'idle')->getValue()[$origin] ?? [] as [$socket, $until]) {
            if ($until <= microtime(true) || $socket->isClosed()) {
                continue;
            }
            try {
                if ($socket->readAvailable() === '') {
                    return true;
                }
                $socket->close(); // by its server, as Http1Pool::acquire() finds it
            } catch (SocketError) { // reset, and closed with that
            }
        }
        return false;
    }

    /**
     * Runs $request, which waits on the stack's loop, to its end. In a fiber of the running app it is that fiber that
     * waits, the app's timer scheduling nonblocking turns. Without the
     * app, the stack's own loop is turned here until the request is done.
     * @param Closure(): HttpResponse $request
     */
    private static function drive(Closure $request): HttpResponse
    {
        self::$inFlight++;
        try {
            if (App::running()) {
                RunLoop::task(); // reject a blocking request before starting any network work
                if (Loop::scheduler() instanceof Loop) {
                    self::kick(true);
                }
                return $request();
            }
            $done = false;
            $result = $error = null;
            new Fiber(static function () use ($request, &$done, &$result, &$error): void {
                try {
                    $result = $request();
                } catch (Throwable $e) {
                    $error = $e;
                }
                $done = true;
            })->start();
            while (!$done) { Loop::get()->tick(); }
            return $error === null ? $result : throw $error;
        } finally {
            self::$inFlight--;
        }
    }

    /** Has the app's run loop turn the stack's loop while it has work: soon while a request is in flight, now and then otherwise. */
    private static function kick(bool $starting = false): void
    {
        $fast = self::$inFlight > 0;
        if (!$starting && self::$timer !== 0) {
            return; // a new transfer already requested a turn
        }
        if (self::$timer !== 0) {
            RunLoop::cancel(self::$timer);
        }
        $loop = Loop::get();
        // On entry the request has not installed its socket watcher yet.
        // Do not let an older, timer-only wait postpone the new connection.
        $next = $starting ? 0.0 : $loop->nextTimerIn();
        $delay = $fast ? self::TURN : self::IDLE;
        if ($next !== null) {
            $delay = $loop->isWatchingStreams() ? min($delay, $next) : $next;
        }
        self::$timer = RunLoop::timer($delay, static function (): void {
            self::$timer = 0;
            try {
                Loop::get()->turn();
            } catch (Throwable $e) { // a callback of the loop's that threw: not out of the run loop's timer
                Logger::error('the network loop: ' . $e->getMessage(), 'http');
            }
            if (!Loop::get()->isIdle()) { self::kick(); }
            \MyPHP\UI\Reactive\Observer::sync();
        });
    }
}
