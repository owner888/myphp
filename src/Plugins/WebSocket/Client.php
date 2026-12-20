<?php

declare(strict_types=1);

namespace MyPHP\Plugins\WebSocket;

use Generator;
use MyPHP\ChannelWait;
use Throwable;

/** A native PHP WebSocket client, using the plugin's handshake and framing without a web page. */
final class Client
{
    private ?Generator $dial;
    private ?Conn $connection = null;
    private bool $started = false, $closed = false;
    private int $nextStep = 0;

    /** @param list<array{0:string,1:string}> $headers @param list<string> $protocols */
    public function __construct(string $url, array $headers = [], array $protocols = [], ?Options $options = null)
    {
        $this->dial = Dialer::connect(clone ($options ?? new Options()), $url, $protocols, $headers);
    }

    /** Nonblocking progress, for use in an App::go fiber or an existing event loop.
     * @return list<array{type:string, protocol?:string, data?:string, code?:int}>
     */
    public function poll(): array
    {
        if ($this->closed) {
            return [];
        }
        $events = [];
        try {
            if ($this->dial !== null) {
                if (hrtime(true) < $this->nextStep) {
                    return [];
                }
                if ($this->started) {
                    $this->dial->next();
                } else {
                    $this->started = true;
                }
                if ($this->dial->valid()) {
                    $wait = $this->dial->current();
                    $this->nextStep = hrtime(true) + (int) (($wait instanceof ChannelWait ? $wait->seconds : 0) * 1e9);
                    return [];
                }
                [$this->connection, $protocol] = $this->dial->getReturn();
                $this->dial = null;
                $events[] = ['type' => 'open', 'protocol' => $protocol];
            }
            $c = $this->connection;
            $c->pump();
            while (($message = $c->readMessage()) !== null) {
                [$op, $data] = $message;
                if ($op === Conn::OP_CLOSE) {
                    [$code] = Conn::parseClose($data);
                    if (!$c->closing()) {
                        $c->writeClose($code);
                    }
                    $this->close();
                    $events[] = ['type' => 'close', 'code' => $code];
                    break;
                }
                $events[] = ['type' => $op === Conn::OP_BINARY ? 'binary' : 'text', 'data' => $data];
            }
            return $events;
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    private function send(int $opcode, string $bytes): void
    {
        $c = $this->connection ?? throw new ErrClosed();
        $c->writeFrame($opcode, $bytes);
    }

    public function sendText(string $text): void
    {
        $this->send(Conn::OP_TEXT, $text);
    }

    public function sendBinary(string $bytes): void
    {
        $this->send(Conn::OP_BINARY, $bytes);
    }

    public function pendingBytes(): int
    {
        return $this->connection?->pendingBytes() ?? 0;
    }

    public function closed(): bool
    {
        return $this->closed;
    }

    /** Stop dialing or send a normal close and release the transport immediately. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->dial = null;
        $c = $this->connection;
        $this->connection = null;
        if ($c !== null) {
            try {
                if (!$c->closing()) {
                    $c->writeClose(Conn::CLOSE_NORMAL);
                }
            } catch (Throwable) {
            } // connection may have already failed
            finally {
                $c->terminate();
            }
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
