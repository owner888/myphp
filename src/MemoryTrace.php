<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use MyPHP\UI\{Atlas, Image, ViewTrace};
use MyPHP\UI\Declarative\Computed;
use MyPHP\UI\Reactive\Scope;
use WeakMap;

/** @internal Process-wide development checkpoints. Never hold the observed objects or inspect their values. */
final class MemoryTrace
{
    public const PREFIX = 'MYPHP_MEMORY ';
    public const LIMIT = 120;
    public const MAX_OBJECTS = 16384;
    public static ?self $active = null;

    private readonly WeakMap $live;
    private readonly string $id;
    private readonly int $origin;
    private readonly ?ViewTrace $sources;
    private int $seq = 0, $skipped = 0;

    private function __construct(private readonly int $limit)
    {
        $this->id = bin2hex(random_bytes(8));
        if (getenv('MYPHP_REPLAY_REGION') !== 'memory') {
            $this->origin = hrtime(true);
        }
        $this->live = new WeakMap();
        $root = ViewTrace::root('MYPHP_MEMORY_VIEWS');
        $this->sources = $root === null ? null : new ViewTrace($root);
        // The listener must not keep the map alive after the capture limit.
        App::onQuit(static fn() => self::$active?->finish());
    }

    public static function start(): void
    {
        $value = getenv('MYPHP_MEMORY_TRACE');
        if (!$value || !App::isDev() || self::$active !== null) {
            return;
        }
        if (!preg_match('/^[1-9][0-9]{0,2}$/D', $value) || (int) $value > self::LIMIT) {
            Logger::warn('MYPHP_MEMORY_TRACE expects 1 to ' . self::LIMIT . ' snapshots', 'memory');
            return;
        }
        self::$active = new self((int) $value);
    }

    /** Track live objects from launch so both boundaries include objects created during setup. */
    public static function beginReplay(): ?array
    {
        $trace = self::$active;
        if ($trace === null || isset($trace->origin)) {
            return null;
        }
        $trace->origin = hrtime(true);
        return ['session' => $trace->id, 'seq' => 0, 'limit' => $trace->limit];
    }

    public function track(Computed|Scope|Closure|Image|Atlas $object): void
    {
        if (count($this->live) < self::MAX_OBJECTS) {
            $this->live[$object] = true;
        } elseif (!isset($this->live[$object])) {
            $this->skipped++;
        }
    }

    /** Called outside drawing. A periodic checkpoint reuses MemoryWatch's collection. */
    public function checkpoint(string $phase, ?int $collected = null): int
    {
        if (self::$active !== $this || !isset($this->origin)) {
            throw new \LogicException('Memory trace is not recording');
        }
        $collected ??= gc_collect_cycles();
        $heap = memory_get_usage();
        $allocated = memory_get_usage(true);
        $peak = memory_get_peak_usage();
        $elapsed = hrtime(true) - $this->origin;
        $computed = $scopes = $builders = $images = $imageBytes = $atlases = $atlasBytes = $atlasSlots = 0;
        $sites = [];
        foreach ($this->live as $object => $_) {
            if ($object instanceof Closure) {
                $builders++;
                if ($this->sources !== null && ($source = $this->sources->source($object)) !== false) {
                    $key = "{$source['file']}:{$source['line']}:{$source['endLine']}";
                    $sites[$key] ??= $source + ['count' => 0];
                    $sites[$key]['count']++;
                }
            } elseif ($object instanceof Scope) {
                $scopes++;
            } elseif ($object instanceof Computed) {
                $computed++;
            } elseif ($object instanceof Image) {
                $images++;
                $imageBytes += $object->residentPixelBytes();
            } else {
                $atlases++;
                $atlasBytes += $object->w * $object->h * $object->bpp;
                $atlasSlots += $object->count();
            }
        }
        uasort($sites, static fn(array $a, array $b) => $b['count'] <=> $a['count']);
        $this->emit([
            'seq' => ++$this->seq, 'phase' => $phase, 'elapsedNs' => $elapsed, 'collected' => $collected,
            'heapBytes' => $heap, 'allocatedBytes' => $allocated, 'peakHeapBytes' => $peak,
            'computed' => $computed, 'scopes' => $scopes, 'builders' => $builders,
            'images' => $images, 'imageBytes' => $imageBytes, 'atlases' => $atlases,
            'atlasBytes' => $atlasBytes, 'atlasSlots' => $atlasSlots, 'skipped' => $this->skipped,
            'sites' => $this->sources === null ? null : array_slice(array_values($sites), 0, ViewTrace::TOP),
        ]);
        if ($this->seq === $this->limit) {
            $this->finish();
        }
        return $this->seq;
    }

    public static function finishReplay(): ?array
    {
        return isset(self::$active->origin) ? self::$active->finish() : null;
    }

    private function finish(): array
    {
        self::$active = null;
        $this->emit(['end' => $this->seq, 'limit' => $this->limit]);
        return ['session' => $this->id, 'seq' => $this->seq, 'limit' => $this->limit];
    }

    private function emit(array $event): void
    {
        Logger::memorySample(self::PREFIX . json_encode(
            ['v' => 1, 'session' => $this->id] + $event,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ));
    }
}
