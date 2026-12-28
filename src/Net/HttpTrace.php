<?php

declare(strict_types=1);

namespace MyPHP\Net;

use MyPHP\{App, Logger};
use MyPHP\UI\ViewTrace;

/** @internal One logical Http::send, including redirects. No request or response contents in the record. */
final class HttpTrace
{
    public const PREFIX = 'MYPHP_HTTP ';
    public const LIMIT = 600;
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'OTHER'];

    private static ?string $session = null, $root = null;
    private static int $origin, $limit, $issued = 0, $finished = 0;
    private static bool $closed = false;
    private static string $key;
    private static array $targets = [];

    private readonly int $start;
    private ?int $headers = null, $firstBody = null;
    private int $bytes = 0;

    private function __construct(private readonly array $record)
    {
        $this->start = hrtime(true);
    }

    public static function begin(string $transport, string $method, string $url, int $requestBytes): ?self
    {
        if (self::$closed) {
            return null;
        }
        if (self::$session === null && !self::start()) {
            return null;
        }
        if (self::$issued >= self::$limit) {
            return null;
        }
        // Retain neither URLs nor a stable identifier across launches. Only the first request number leaves the process.
        $digest = hash_hmac('sha256', $url, self::$key, true);
        $seq = ++self::$issued;
        return new self([
            'seq' => $seq, 'transport' => $transport, 'target' => self::$targets[$digest] ??= $seq,
            'method' => in_array($method, self::METHODS, true) ? $method : 'OTHER',
            'requestBytes' => $requestBytes, 'site' => self::$root === null ? null : self::site(self::$root),
        ]);
    }

    public static function beginReplay(): ?array
    {
        if (self::$closed || self::$session !== null || !self::start(true)) {
            return null;
        }
        return ['session' => self::$session, 'seq' => 0, 'limit' => self::$limit];
    }

    private static function start(bool $region = false): bool
    {
        $value = getenv('MYPHP_HTTP_TRACE');
        if (!$value || !App::isDev() || $region !== (getenv('MYPHP_REPLAY_REGION') === 'http')) {
            return false;
        }
        if (!preg_match('/^[1-9][0-9]{0,2}$/D', $value) || (int) $value > self::LIMIT) {
            self::$closed = true;
            Logger::warn('MYPHP_HTTP_TRACE expects 1 to ' . self::LIMIT . ' requests', 'http');
            return false;
        }
        self::$root = ViewTrace::root('MYPHP_HTTP_SOURCE');
        self::$limit = (int) $value;
        self::$session = bin2hex(random_bytes(8));
        self::$key = random_bytes(32);
        self::$origin = hrtime(true);
        App::onQuit(self::close(...));
        register_shutdown_function(self::close(...)); // standalone PHP may never call App::run
        return true;
    }

    /** A zero-request replay still needs positive evidence that tracing worked. */
    public static function finishReplay(): ?array
    {
        if (self::$session === null && (self::$closed || !self::start())) {
            return null;
        }
        if (self::$closed && self::$issued < self::$limit) {
            return null;
        }
        self::close();
        return ['session' => self::$session, 'seq' => self::$issued, 'limit' => self::$limit];
    }

    private static function site(string $root): ?array
    {
        $framework = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
            $file = $frame['file'] ?? '';
            if (!str_starts_with($file, $root) || str_starts_with($file, $framework)) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root)));
            if (ViewTrace::validPath($relative) && ($frame['line'] ?? 0) > 0) {
                return ['file' => $relative, 'line' => $frame['line']];
            }
        }
        return null;
    }

    /** A new curl status line supersedes redirects, proxy handshakes and informational responses. */
    public function resetResponse(): void
    {
        $this->headers = $this->firstBody = null;
        $this->bytes = 0;
    }

    public function headers(): void
    {
        $this->headers ??= hrtime(true) - $this->start;
    }

    public function chunk(int $size): void
    {
        if ($size > 0) {
            $this->firstBody ??= hrtime(true) - $this->start;
            $this->bytes += $size;
        }
    }

    public function finish(?int $status, bool $cancelled = false): void
    {
        if (self::$closed) {
            return;
        }
        self::emit($this->record + [
            'startNs' => $this->start - self::$origin, 'durationNs' => hrtime(true) - $this->start,
            'outcome' => $status !== null ? 'response' : ($cancelled ? 'cancelled' : 'failed'),
            'status' => $status, 'headersNs' => $status === null ? null : $this->headers,
            'firstBodyNs' => $status === null ? null : $this->firstBody,
            'responseBytes' => $status === null ? null : $this->bytes,
        ]);
        // A later Fiber can finish before an earlier one. The limit counts starts, not completions.
        if (++self::$finished === self::$limit) {
            self::close();
        }
    }

    private static function close(): void
    {
        if (!self::$closed) {
            self::$closed = true;
            self::$targets = [];
            self::$key = '';
            self::emit(['end' => self::$issued, 'limit' => self::$limit]);
        }
    }

    private static function emit(array $event): void
    {
        Logger::info(self::PREFIX . json_encode(
            ['v' => 1, 'session' => self::$session] + $event,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ), 'http');
    }
}
