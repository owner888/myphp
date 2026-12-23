<?php

declare(strict_types=1);

namespace MyPHP\Net;

use Closure;
use MyPHP\{App, Logger, RunLoop};
use MyPHP\Native\{Android, iOS, StreamDescriptor};
use MyPHP\Platform;
use MyPHP\Net\Async\{AsyncError, Loop, Scheduler};

/** @internal A PHP transport scheduler backed by the UI thread’s native socket sources and RunLoop. */
final class StreamScheduler implements Scheduler
{
    private int $sequence = 0;
    /** @var array<string, int> scheduler id => RunLoop timer */
    private array $timers = [];
    /** @var array<string, int> watcher id => borrowed fd */
    private array $fds = [];
    /** @var array<int, array<string, array{int, resource, Closure}>> */
    private array $watchers = [];

    public function __construct(private readonly Closure $descriptor, private readonly Closure $watch) {}

    public static function install(): void
    {
        $backend = App::backend();
        if ($backend instanceof Platform\Android\Backend || $backend instanceof Platform\iOS\Backend) {
            $f = App::isAndroid() ? Android::ffi() : iOS::ffi();
            $scheduler = App::isAndroid()
                ? new self(static fn($stream) => $f->myphp_stream_fd(get_resource_id($stream)), static fn(int $fd, int $mask) => $f->myphp_watch_socket($fd, $mask))
                : new self(static fn($stream) => $f->myphp_ios_stream_fd(get_resource_id($stream)), static fn(int $fd, int $mask) => $f->myphp_ios_watch_socket($fd, $mask));
        } else {
            try {
                StreamDescriptor::api();
            } catch (\FFI\Exception $e) {
                Logger::warn('PHP stream API unavailable; using compatibility network loop: ' . $e->getMessage(), 'http');
                return;
            }
            $watch = match (true) {
                $backend instanceof Platform\Windows\Backend => $backend->watchSocket(...),
                $backend instanceof Platform\Linux\Backend => Platform\Linux\StreamWatch::watch(...),
                $backend instanceof Platform\Darwin\Backend => Platform\Darwin\StreamWatch::watch(...),
            };
            $scheduler = new self(StreamDescriptor::get(...), $watch);
        }
        try {
            Loop::useScheduler($scheduler);
        } catch (AsyncError $e) {
            // A request before App::run may already own live watchers. Never migrate them.
            Logger::warn($e->getMessage() . '; retaining the pre-launch network scheduler', 'http');
            return;
        }
        if ($backend instanceof Platform\Windows\Backend) {
            require_once __DIR__ . '/../Platform/Windows/dns_pipe.php';
        }
    }

    public static function shutdown(): void
    {
        $scheduler = Loop::scheduler();
        if ($scheduler instanceof self) {
            foreach (array_keys($scheduler->fds) as $id) {
                $scheduler->cancel($id);
            }
            $scheduler->timers = []; // RunLoop::stop drops the corresponding callbacks
        }
    }

    public function defer(Closure $callback): void
    {
        RunLoop::later($callback);
    }

    public function delay(float $seconds, Closure $callback): string
    {
        $id = 't' . ++$this->sequence;
        $this->timers[$id] = RunLoop::timer($seconds, function () use ($id, $callback): void {
            unset($this->timers[$id]);
            $callback();
        });
        return $id;
    }

    public function repeat(float $seconds, Closure $callback): string
    {
        $id = 't' . ++$this->sequence;
        $this->scheduleRepeat($id, $seconds, $callback);
        return $id;
    }

    private function scheduleRepeat(string $id, float $seconds, Closure $callback): void
    {
        $this->timers[$id] = RunLoop::timer($seconds, function () use ($id, $seconds, $callback): void {
            $this->scheduleRepeat($id, $seconds, $callback);
            $callback();
        });
    }

    public function onReadable($stream, Closure $callback): string
    {
        return $this->register($stream, 1, $callback);
    }

    public function onWritable($stream, Closure $callback): string
    {
        return $this->register($stream, 2, $callback);
    }

    private function register($stream, int $bit, Closure $callback): string
    {
        $fd = ($this->descriptor)($stream);
        if ($fd < 0) {
            throw new AsyncError('Cannot watch a stream without a selectable descriptor');
        }
        $mask = $this->mask($fd);
        if (!($mask & $bit) && !($this->watch)($fd, $mask | $bit)) {
            throw new AsyncError("Cannot watch descriptor $fd");
        }
        $id = 's' . ++$this->sequence;
        $this->fds[$id] = $fd;
        $this->watchers[$fd][$id] = [$bit, $stream, $callback];
        return $id;
    }

    private function mask(int $fd): int
    {
        $mask = 0;
        foreach ($this->watchers[$fd] ?? [] as [$bit]) {
            $mask |= $bit;
        }
        return $mask;
    }

    public function cancel(string $id): void
    {
        if (isset($this->timers[$id])) {
            RunLoop::cancel($this->timers[$id]);
            unset($this->timers[$id]);
        } elseif (isset($this->fds[$id])) {
            $fd = $this->fds[$id];
            $bit = $this->watchers[$fd][$id][0];
            unset($this->fds[$id], $this->watchers[$fd][$id]);
            $mask = $this->mask($fd);
            if (!$mask) {
                unset($this->watchers[$fd]);
            }
            if (!($mask & $bit) && !($this->watch)($fd, $mask)) {
                throw new AsyncError("Cannot update descriptor $fd");
            }
        }
    }

    /** A live source knows the ready direction. Recheck bare fd notifications after possible fd reuse. */
    public static function ready(int $fd, ?int $events = null): bool
    {
        try {
            return self::deliver($fd, $events);
        } catch (\Throwable $e) {
            // Never unwind an FFI callback through the OS dispatcher.
            Logger::error((string) $e, 'http');
            return true;
        }
    }

    private static function deliver(int $fd, ?int $events): bool
    {
        $self = Loop::scheduler();
        if (!$self instanceof self || !isset($self->watchers[$fd])) {
            return false;
        }
        $batch = $self->watchers[$fd];
        if ($events === null) {
            $stream = reset($batch)[1];
            $mask = $self->mask($fd);
            $read = $mask & 1 ? [$stream] : [];
            $write = $mask & 2 ? [$stream] : [];
            $except = PHP_OS_FAMILY === 'Windows' ? [$stream] : null; // failed nonblocking connect
            if (is_resource($stream) && !stream_select($read, $write, $except, 0)) {
                return true;
            }
            $events = $except ? $mask : (($read ? 1 : 0) | ($write ? 2 : 0));
        }
        foreach ($batch as $id => [$bit, $stream, $callback]) {
            if (!isset($self->fds[$id])) {
                continue;
            }
            if (!is_resource($stream)) {
                $self->cancel($id);
            } elseif (!($events & $bit)) {
                continue;
            }
            $callback($stream);
        }
        return true;
    }
}
