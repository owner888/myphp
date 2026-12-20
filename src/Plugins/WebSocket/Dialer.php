<?php

declare(strict_types=1);

namespace MyPHP\Plugins\WebSocket;

use Generator;
use MyPHP\Channel;
use RuntimeException;

/** @internal Shared opening handshake for the page service and native client. */
final class Dialer
{
    private const POLL_BUSY = 0.001, POLL_IDLE = 0.025;
    private const MAX_HEAD = 1 << 20;

    /**
     * Opens a connection with the opening handshake: [the connection, the
     * subprotocol the server chose].
     *
     * @param list<string> $protocols
     * @param list<array{0: string, 1: string}> $headers
     * @return Generator<int, mixed, mixed, array{0: Conn, 1: string}>
     *
     */
    public static function connect(Options $options, string $raw, array $protocols, array $headers): Generator
    {
        $u = parse_url($raw);
        if ($u === false || !isset($u['scheme'])) {
            throw new RuntimeException("parse \"$raw\": invalid URL");
        }
        $scheme = match (strtolower($u['scheme'])) {
            'ws', 'http' => 'http',
            'wss', 'https' => 'https',
            default => throw new RuntimeException("unsupported URL scheme \"{$u['scheme']}\""),
        };
        if (($u['host'] ?? '') === '') {
            throw new RuntimeException("parse \"$raw\": no host");
        }
        $rest = substr($raw, strlen($u['scheme']));
        $hash = strpos($rest, '#');
        $url = $scheme . ($hash === false ? $rest : substr($rest, 0, $hash));
        $host = $u['host'] . (isset($u['port']) ? ":{$u['port']}" : '');
        $target = ($u['path'] ?? '') === '' ? '/' : $u['path'];
        if (isset($u['query'])) {
            $target .= "?{$u['query']}";
        }
        $own = [
            'upgrade',
            'connection',
            'sec-websocket-key',
            'sec-websocket-version',
            'sec-websocket-extensions',
            'sec-websocket-protocol',
        ];
        $list = [];
        foreach ($headers as $h) {
            [$name, $value] = [(string) $h[0], (string) $h[1]];
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
                throw new RuntimeException("net/http: invalid header field name \"$name\"");
            }
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new RuntimeException("net/http: invalid header field value for \"$name\"");
            }
            if (strcasecmp($name, 'host') === 0) {
                $host = $value;
            } elseif (!in_array(strtolower($name), $own, true)) {
                $list[] = [$name, $value];
            }
        }
        $key = base64_encode(random_bytes(16));
        array_push(
            $list,
            ['Upgrade', 'websocket'],
            ['Connection', 'Upgrade'],
            ['Sec-WebSocket-Key', $key],
            ['Sec-WebSocket-Version', '13'],
        );
        if ($protocols !== []) {
            $list[] = ['Sec-WebSocket-Protocol', implode(', ', $protocols)];
        }
        $req = new Request($url, $list);
        if ($options->allow !== null && !($options->allow)($req)) {
            throw new RuntimeException('the app does not allow connections to ' . $req->redacted());
        }

        // The connection outlives the request: no timeout, and like browsers, no redirects.
        $t = \MyPHP\Http::transport() === 'php' ? new PhpTransport($url) : new CurlTransport($url);
        $handedOff = false;
        try {
            while (($r = $t->connected()) === null) {
                yield Channel::wait(self::POLL_BUSY);
            }
            if ($r !== 0) {
                throw new RuntimeException("Get \"{$req->redacted()}\": " . $t->error($r));
            }
            $out = "GET $target HTTP/1.1\r\nHost: $host\r\n";
            foreach ($list as [$name, $value]) {
                $out .= "$name: $value\r\n";
            }
            $out .= "\r\n";
            while ($out !== '') {
                $n = $t->write($out);
                $out = (string) substr($out, $n);
                if ($out !== '') {
                    yield Channel::wait(self::POLL_BUSY);
                }
            }
            $in = '';
            $wait = self::POLL_BUSY;
            while (($end = strpos($in, "\r\n\r\n")) === false) {
                if (strlen($in) > self::MAX_HEAD) {
                    throw new RuntimeException('the server answered the handshake with too large a header');
                }
                $data = $t->read();
                if ($data === null) {
                    throw new RuntimeException("Get \"{$req->redacted()}\": EOF");
                }
                if ($data === '') {
                    yield Channel::wait($wait);
                    $wait = min($wait * 2, self::POLL_IDLE);
                }
                $in .= $data;
            }
            $lines = explode("\r\n", substr($in, 0, $end));
            if (preg_match('~^HTTP/\d\.\d (\d{3})(?: (.*))?$~', $lines[0], $m) !== 1) {
                throw new RuntimeException("malformed HTTP response \"{$lines[0]}\"");
            }
            $fields = [];
            foreach (array_slice($lines, 1) as $line) {
                $i = strpos($line, ':');
                if ($i !== false) {
                    $fields[strtolower(trim(substr($line, 0, $i)))] ??= trim(substr($line, $i + 1)); // the first of each, as Go's Header.Get
                }
            }
            $get = fn(string $name): string => $fields[$name] ?? '';
            if ($m[1] !== '101') {
                throw new RuntimeException(
                    'the server answered the handshake with ' . trim("{$m[1]} " . ($m[2] ?? '')),
                );
            }
            if (strcasecmp($get('upgrade'), 'websocket') !== 0 || !self::hasToken($get('connection'), 'upgrade')) {
                throw new RuntimeException('the server did not upgrade the connection to WebSocket');
            }
            if ($get('sec-websocket-accept') !== Conn::acceptKey($key)) {
                throw new RuntimeException('the server answered with a wrong Sec-WebSocket-Accept');
            }
            $protocol = $get('sec-websocket-protocol');
            if ($protocol !== '' && !in_array($protocol, $protocols, true)) {
                throw new RuntimeException("the server chose subprotocol \"$protocol\", which was not requested");
            }
            if ($get('sec-websocket-extensions') !== '') {
                throw new RuntimeException('the server chose extensions, which were not requested');
            }
            $handedOff = true;
            return [
                new Conn(
                    $t,
                    false,
                    $options->maxMessageSize > 0 ? $options->maxMessageSize : 64 << 20,
                    (string) substr($in, $end + 4),
                ),
                $protocol,
            ];
        } finally {
            // Cancelling a dialing client destroys the suspended generator.
            if (!$handedOff) {
                $t->close();
            }
        }
    }

    private static function hasToken(string $header, string $token): bool
    {
        foreach (explode(',', $header) as $t) {
            if (strcasecmp(trim($t), $token) === 0) {
                return true;
            }
        }
        return false;
    }
}
