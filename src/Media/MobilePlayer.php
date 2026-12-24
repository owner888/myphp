<?php

declare(strict_types=1);

namespace MyPHP\Media;

use Closure;
use MyPHP\{App, MediaPlayer};
use MyPHP\Native\PhoneMedia;
use MyPHP\UI\Runtime;

/** One system audio or video player. Keep this in app state, not in a view builder. Times in seconds. */
final class MobilePlayer implements MediaPlayer
{
    /** @var array<int,\WeakReference<self>> One fresh identity per open, so stale completions cannot target a new item. */
    private static array $live = [];
    private int $id = 0;
    private ?array $frame = null;
    private string $status = 'idle';
    private ?string $failure = null;
    private bool $fullscreen = false;
    private array $listeners = [];
    private int $nextListener = 0;

    public function open(string $source, float $startAt = 0, bool $autoplay = true): void
    {
        if ($source === '' || str_contains($source, "\0") || !is_finite($startAt) || $startAt < 0) {
            throw new \InvalidArgumentException('Use a nonempty source and nonnegative start time');
        }
        if (!preg_match('~^https?://~i', $source)) {
            if (!is_file($source) || !is_readable($source)) {
                throw new \InvalidArgumentException('Expected a local media file or HTTP(S) URL');
            }
            $source = realpath($source);
        }
        if (App::isAndroid() && \Fiber::getCurrent() !== null) {
            // Change the identity and the native peer together. A frame between the two
            // must not try to place a texture for a player that JNI hasn't created yet.
            \MyPHP\Native\Jni::onMain(fn() => $this->open($source, $startAt, $autoplay));
            return;
        }
        $this->close();
        $id = $this->id = PhoneMedia::id();
        self::$live[$id] = \WeakReference::create($this);
        $this->failure = null;
        $this->status = 'loading';
        try {
            PhoneMedia::call('open', compact('id', 'source', 'startAt', 'autoplay'));
            // Reopening in an unchanged view replaces its native surface. It needs placement
            // even when no PHP property observed by the view has changed.
            foreach (\MyPHP\Window::all() as $window) {
                $window->invalidate();
            }
        } catch (\Throwable $e) {
            unset(self::$live[$id]);
            $this->id = 0;
            $this->status = 'failed';
            $this->failure = $e->getMessage();
            throw $e;
        }
    }

    /** Receive (state, error), including loading, ready, buffering, playing, paused, ended, failed. Returns unsubscribe. */
    public function onChange(Closure $callback): Closure
    {
        $key = ++$this->nextListener;
        $this->listeners[$key] = $callback;
        return function () use ($key): void { unset($this->listeners[$key]); };
    }

    public function onEnd(Closure $callback): Closure
    {
        return $this->onChange(static function (string $state) use ($callback): void {
            if ($state === 'ended') {
                $callback();
            }
        });
    }

    /** @internal */
    public static function receive(array $event): void
    {
        $id = $event['id'];
        $self = (self::$live[$id] ?? null)?->get();
        if ($self === null) {
            return;
        }
        if (isset($event['fullscreen'])) {
            $self->fullscreen = $event['fullscreen'];
            return;
        }
        $self->status = $event['state'];
        $self->failure = $event['error'] ?? null;
        foreach ($self->listeners as $key => $unused) {
            App::after(0, static function () use ($self, $id, $key, $event): void {
                if ($self->id === $id && isset($self->listeners[$key])) {
                    ($self->listeners[$key])($event['state'], $event['error'] ?? null);
                }
            });
        }
    }

    /** @internal Place a native surface at the painter's final, clipped rectangle. Hide unmounted views. */
    public static function place(Runtime $rt): void
    {
        foreach (self::$live as $id => $ref) {
            $self = $ref->get();
            if ($self === null) {
                continue;
            }
            $rect = null;
            foreach ($rt->videoPlaces as $place) {
                if ($place['view'] === $self) {
                    $rect = [...$rt->windowRect($place['frame']), ...$rt->windowRect($place['clip'])];
                    break;
                }
            }
            if ($self->frame !== $rect) {
                PhoneMedia::call('place', ['id' => $id, 'rect' => $rect ?? []]);
                $self->frame = $rect;
            }
        }
    }

    private function command(string $op, float $value = 0): mixed
    {
        if (!$this->id) {
            throw new \LogicException('Open the player first');
        }
        return PhoneMedia::call($op, ['id' => $this->id, 'value' => $value]);
    }

    public function state(): string { return $this->status; }
    public function error(): ?string { return $this->failure; }
    public function playing(): bool { return $this->status === 'playing'; }
    public function ended(): bool { return $this->status === 'ended'; }
    public function play(): void { $this->command('play'); }
    public function pause(): void { $this->command('pause'); }
    public function stop(): void { $this->pause(); $this->seek(0); }
    public function position(): float { return $this->id ? (float) $this->command('position') : 0.0; }
    public function duration(): float { return $this->id ? (float) $this->command('duration') : 0.0; }
    public function isFullScreen(): bool { return $this->fullscreen; }
    public function enterFullScreen(): void { $this->command('fullscreen', 1); }
    public function exitFullScreen(): void { $this->command('fullscreen', 0); }

    public function seek(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new \InvalidArgumentException('Expected a nonnegative seek position');
        }
        $this->command('seek', $seconds);
    }

    public function setSpeed(float $speed): self
    {
        if (!is_finite($speed) || $speed < 0.5 || $speed > 2) {
            throw new \InvalidArgumentException('Playback speed must be between 0.5 and 2');
        }
        $this->command('speed', $speed);
        return $this;
    }

    public function close(): void
    {
        if ($this->id) {
            $id = $this->id;
            unset(self::$live[$id]);
            $this->id = 0;
            $this->status = 'idle';
            $this->failure = null;
            $this->frame = null;
            $this->fullscreen = false;
            PhoneMedia::call('close', ['id' => $id]);
        }
    }

    public function __destruct()
    {
        $id = $this->id;
        unset(self::$live[$id]);
        if ($id && App::running()) {
            App::later(static fn() => PhoneMedia::call('close', ['id' => $id]));
        }
    }
}
