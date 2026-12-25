<?php

declare(strict_types=1);

namespace MyPHP\Native;

use Closure;
use MyPHP\App;
use MyPHP\UI\Runtime;
use WeakReference;

/** @internal One native peer per AVPlayerItem. AVPlayer owns the state and all observers. */
final class PhonePlayback
{
    /** @var array<int,WeakReference<self>> */
    private static array $live = [];
    private int $id = 0;
    private ?array $frame = null;
    private array $boundaries = [];
    public private(set) bool $fullscreen = false;
    private bool $systemControls = true;

    public function __construct(\MyPHP\Media\AVURLAsset $asset, private readonly Closure $event, bool $hasFallback = false)
    {
        $source = $asset->url;
        if (!preg_match('~^https?://~i', $source)) {
            if (!is_file($source) || !is_readable($source)) {
                throw new \InvalidArgumentException('Expected a local media file or HTTP(S) URL');
            }
            $source = realpath($source);
        }
        $id = PhoneMedia::id();
        $request = compact('id', 'source', 'hasFallback');
        if ($asset->userAgent !== null) {
            $request['userAgent'] = $asset->userAgent;
        }
        if ($asset->httpCookies) {
            $request['cookies'] = $asset->httpCookies;
        }
        // Older Android launchers must not silently treat a protected request as an ordinary URL.
        PhoneMedia::call($asset->httpCookies && App::isAndroid() ? 'openScoped' : 'open', $request);
        $this->id = $id;
        self::$live[$id] = WeakReference::create($this);
    }

    public static function receive(array $event): void
    {
        $id = $event['id'];
        $self = (self::$live[$id] ?? null)?->get();
        if ($self === null) {
            return;
        }
        if (isset($event['warning'])) {
            \MyPHP\Logger::warn($event['warning'], 'player');
            return;
        }
        if (isset($event['fullscreen'])) {
            $self->fullscreen = $event['fullscreen'];
            if (!$self->fullscreen) {
                ($self->event)('exitFullScreen', null);
            }
            foreach (\MyPHP\Window::all() as $window) {
                $window->invalidate();
            }
            return;
        }
        App::after(0, static function () use ($id, $event): void {
            $peer = (self::$live[$id] ?? null)?->get();
            if (isset($event['boundary'])) {
                ($peer?->boundaries[$event['boundary']] ?? null)?->__invoke();
            } elseif ($peer !== null) {
                ($peer->event)($event['state'], $event['caption'] ?? $event['error'] ?? null);
            }
        });
    }

    /** Place a native surface at the painter's final, clipped rectangle. Hide unmounted views. */
    public static function place(Runtime $rt): bool
    {
        $fullscreen = false;
        foreach (self::$live as $id => $ref) {
            $self = $ref->get();
            if ($self === null) {
                continue;
            }
            $fullscreen = $fullscreen || ($self->fullscreen && $self->systemControls);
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
        return $fullscreen;
    }

    public function query(string $op): bool { return (bool) $this->command($op); }
    public function setPictureInPicture(bool $show): void { $this->command('pip', (int) $show); }

    private function command(string $op, float $value = 0): mixed
    {
        return PhoneMedia::call($op, ['id' => $this->id, 'value' => $value]);
    }

    public function loadGroup(string $type): array
    {
        $args = ['id' => $this->id, 'type' => $type];
        return App::isIOS() ? PhoneMedia::wait('mediaGroup', $args) : PhoneMedia::call('mediaGroup', $args);
    }

    public function selectedOption(string $type): int
    {
        return PhoneMedia::call('selectedOption', ['id' => $this->id, 'type' => $type]);
    }

    public function selectOption(string $type, ?int $index): void
    {
        PhoneMedia::call('selectOption', ['id' => $this->id, 'type' => $type, 'index' => $index ?? -1]);
    }

    public function at(float $seconds, Closure $crossed): Closure
    {
        $token = PhoneMedia::id();
        PhoneMedia::call('boundary', ['id' => $this->id, 'token' => $token, 'value' => $seconds]);
        $this->boundaries[$token] = $crossed;
        return function () use ($token): void {
            unset($this->boundaries[$token]);
            PhoneMedia::call('removeBoundary', ['id' => $this->id, 'token' => $token]);
        };
    }

    public function play(): void { $this->command('play'); }
    public function pause(): void { $this->command('pause'); }
    public function time(): float { return (float) $this->command('position'); }
    public function duration(): float { return (float) $this->command('duration'); }
    public function seek(float $seconds): void { $this->command('seek', $seconds); }
    public function setVolume(float $volume): void { $this->command('volume', $volume); }
    public function setRate(float $rate): void { $this->command('speed', $rate); }
    public function setFullScreen(bool $show, bool $systemControls = true): void
    {
        if (!$this->id) {
            return;
        }
        $this->systemControls = $systemControls;
        PhoneMedia::call('fullscreen', ['id' => $this->id, 'value' => (int) $show, 'systemControls' => $systemControls]);
    }

    /** @return array{int, int} */
    public function size(): array { return $this->command('size'); }

    public function close(): void
    {
        $id = $this->id;
        unset(self::$live[$id]);
        $this->id = 0;
        PhoneMedia::call('close', ['id' => $id]);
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
