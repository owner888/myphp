<?php

declare(strict_types=1);

namespace MyPHP\Plugins\WebSocket;

use Generator;
use MyPHP\CallContext;
use MyPHP\Channel;
use MyPHP\ChannelClosed;
use RuntimeException;
use Throwable;

/**
 * The WebSocket plugin's service, bound as
 * "plugin:websocket": connect() opens a connection and streams what
 * happens to it, send() writes the page's messages on it in the order the
 * page sent them.
 *
 * @internal
 */
final class Service
{
    /** How soon a connection is looked at again while data flows, and at most while it is quiet. */
    private const POLL_BUSY = 0.001, POLL_IDLE = 0.025;

    /** @var array<string, Conn> the open connections, by their page and the id the page chose */
    private array $conns = [];
    private Options $opts;

    public function __construct(Options $opts)
    {
        $this->opts = clone $opts;
        if ($this->opts->closeTimeout <= 0) {
            $this->opts->closeTimeout = 5.0;
        }
    }

    /** Identifies a connection: each page chooses ids for itself. */
    private static function key(CallContext $ctx, string $id): string
    {
        return spl_object_id($ctx) . "\0" . $id;
    }

    /**
     * Opens the connection and streams its events to the page until it
     * closes: {type: "open", protocol}, then "text" (text), "binary"
     * (data, base64) and finally "close" (code, reason, clean, error).
     *
     * @param array{id?: string, url?: string, protocols?: list<string>, headers?: list<array{0: string, 1: string}>} $opts
     * @param Channel $events
     */
    public function connect(CallContext $ctx, array $opts, Channel $events): Generator
    {
        try {
            yield from $this->run($ctx, $opts);
        } catch (ChannelClosed) {
            // the page stopped it
        }
    }

    /**
     * Sends the $seq-th message of the page on the connection $id, after
     * those before it, and returns once it is written: {type: "text",
     * text}, "binary" (data, base64), "close" (code, reason) or "skip" (a
     * message the page could not read).
     *
     * @param array{type?: string, text?: string, data?: string, code?: int, reason?: string} $m
     */
    public function send(CallContext $ctx, string $id, int $seq, array $m): Generator
    {
        $c = $this->conns[self::key($ctx, $id)] ?? throw new ErrClosed();
        while ($c->next !== $seq && !$c->done()) {
            yield Channel::wait(self::POLL_BUSY);
        }
        if ($c->done()) {
            throw new ErrClosed();
        }
        try {
            $end = match ($m['type'] ?? '') {
                'text' => $c->writeFrame(Conn::OP_TEXT, (string) ($m['text'] ?? '')),
                'binary' => $c->writeFrame(Conn::OP_BINARY, self::bytes($m['data'] ?? '')),
                'skip' => null,
                'close' => $this->close($c, (int) ($m['code'] ?? 0), (string) ($m['reason'] ?? '')),
                default => throw new RuntimeException('unknown message type "' . ($m['type'] ?? '') . '"'),
            };
        } finally {
            $c->next++;
        }
        // Written once the connection took it.
        while ($end !== null && $c->written() < $end) {
            if ($c->done()) {
                throw new ErrClosed();
            }
            yield Channel::wait(self::POLL_BUSY);
            $c->flush();
        }
        return null;
    }

    /** Starts the closing handshake the page asked for. */
    private function close(Conn $c, int $code, string $reason): null
    {
        if ($code !== Conn::CLOSE_NO_STATUS && $code !== Conn::CLOSE_NORMAL && ($code < 3000 || $code > 4999)) {
            throw new RuntimeException("invalid close code $code");
        }
        if (strlen($reason) > 123) {
            throw new RuntimeException('close reason over 123 bytes');
        }
        $c->close($code, $reason, $this->opts->closeTimeout);
        return null;
    }

    /** Bytes the page sent as base64, as Go's JSON carries []byte. */
    private static function bytes(mixed $data): string
    {
        $bytes = base64_decode((string) $data, true);
        if ($bytes === false) {
            throw new RuntimeException('websocket: data is not base64');
        }
        return $bytes;
    }

    /** @param array<string, mixed> $opts */
    private function run(CallContext $ctx, array $opts): Generator
    {
        $id = (string) ($opts['id'] ?? '');
        $k = self::key($ctx, $id);
        try {
            [$c, $protocol] = yield from Dialer::connect(
                $this->opts,
                (string) ($opts['url'] ?? ''),
                array_map('strval', $opts['protocols'] ?? []),
                $opts['headers'] ?? [],
            );
            if (isset($this->conns[$k])) {
                $c->terminate();
                throw new RuntimeException("connection \"$id\" is already open");
            }
        } catch (ChannelClosed $e) {
            throw $e;
        } catch (Throwable $e) {
            yield ['type' => 'close', 'code' => Conn::CLOSE_ABNORMAL, 'error' => $e->getMessage()];
            return;
        }
        $this->conns[$k] = $c;
        // The page going away closes the connection.
        $stop = $ctx->afterFunc(function () use ($c): void {
            try {
                $c->writeClose(Conn::CLOSE_GOING_AWAY);
            } catch (ErrClosed) {
            }
            $c->terminate();
        });
        try {
            yield ['type' => 'open'] + ($protocol !== '' ? ['protocol' => $protocol] : []);
            $wait = self::POLL_BUSY;
            while (true) {
                try {
                    $c->pump();
                    $msg = $c->readMessage();
                } catch (Failure $f) {
                    try {
                        $c->writeClose($f->closeCode);
                    } catch (ErrClosed) {
                    }
                    yield ['type' => 'close', 'code' => Conn::CLOSE_ABNORMAL, 'error' => $f->getMessage()];
                    return;
                } catch (Throwable $e) {
                    // Not the server missing the closing handshake the page started.
                    yield ['type' => 'close', 'code' => Conn::CLOSE_ABNORMAL]
                        + ($c->closing() ? [] : ['error' => $e->getMessage()]);
                    return;
                }
                if ($msg === null) {
                    yield Channel::wait($wait);
                    $wait = min($wait * 2, self::POLL_IDLE);
                    continue;
                }
                $wait = self::POLL_BUSY;
                [$op, $data] = $msg;
                if ($op === Conn::OP_TEXT) {
                    yield ['type' => 'text'] + ($data !== '' ? ['text' => $data] : []);
                } elseif ($op === Conn::OP_BINARY) {
                    yield ['type' => 'binary'] + ($data !== '' ? ['data' => base64_encode($data)] : []);
                } else {
                    try {
                        [$code, $reason] = Conn::parseClose($data);
                    } catch (Failure $f) {
                        try {
                            $c->writeClose($f->closeCode);
                        } catch (ErrClosed) {
                        }
                        yield ['type' => 'close', 'code' => Conn::CLOSE_ABNORMAL, 'error' => $f->getMessage()];
                        return;
                    }
                    // Echo the code, unless the page closed first.
                    try {
                        $c->writeClose($code);
                    } catch (ErrClosed) {
                    }
                    yield ['type' => 'close', 'code' => $code]
                        + ($reason !== '' ? ['reason' => $reason] : [])
                        + ['clean' => true];
                    return;
                }
            }
        } finally {
            $stop();
            unset($this->conns[$k]);
            $c->flush();
            $c->terminate();
        }
    }
}
