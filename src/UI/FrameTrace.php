<?php

declare(strict_types=1);

namespace MyPHP\UI;

use MyPHP\{App, Logger, RunLoop};
use MyPHP\Native\MetalTiming;

/** @internal A short development trace shared by all native windows. No application values; relative source locations only when requested. */
final class FrameTrace
{
    public const PREFIX = 'MYPHP_FRAME ';
    public const LIMIT = 600;
    private const BATCH = 16;
    private const GPU_POLL_SECONDS = 0.005; // Only while buffers are in flight; not a measurement interval.
    private static ?self $session = null;
    private readonly string $id;
    private readonly int $origin;
    public readonly ?string $viewRoot;
    private int $sequence = 0;
    private array $pending = [];
    private bool $scheduled = false, $closed = false;
    private readonly bool $gpu;
    private int $retry = 0;
    /** @var array<int, MetalTiming> */
    private array $timings = [];

    private function __construct(private readonly int $limit)
    {
        $this->id = bin2hex(random_bytes(8));
        $this->viewRoot = ViewTrace::root();
        $requested = getenv('MYPHP_FRAME_GPU') === '1';
        $this->gpu = $requested && (App::isMacOS() || App::isIOS());
        if ($requested && !$this->gpu) {
            Logger::warn('MYPHP_FRAME_GPU requires Metal on macOS or iOS; recording CPU phases only', 'frames');
        }
        if (getenv('MYPHP_REPLAY_REGION') !== 'frame') {
            $this->origin = hrtime(true);
        }
        $finish = fn() => $this->flush(true);
        App::onQuit($finish);
        if (App::isAndroid() || App::isIOS()) {
            // A phone may be suspended and killed without a quit callback.
            App::onDidResignActive($finish);
        }
    }

    public static function fromEnv(): ?self
    {
        $value = getenv('MYPHP_FRAME_TRACE');
        if ($value === false || $value === '' || $value === '0' || !App::isDev()) {
            return null;
        }
        $limit = filter_var($value, FILTER_VALIDATE_INT);
        if ($limit < 1 || $limit > self::LIMIT) {
            Logger::warn('MYPHP_FRAME_TRACE expects a frame count from 1 to ' . self::LIMIT, 'frames');
            return null;
        }
        self::$session ??= new self($limit);
        return self::$session->full() ? null : self::$session;
    }

    /** The window has installed its callbacks, but setup draws have not consumed any samples. */
    public static function beginReplay(): ?array
    {
        $trace = self::$session;
        if ($trace === null || isset($trace->origin) || $trace->closed) {
            return null;
        }
        $trace->origin = hrtime(true);
        return ['session' => $trace->id, 'seq' => 0, 'limit' => $trace->limit];
    }

    /** Process-wide draw boundary for a development Automation client, even after the cap was reached. */
    public static function checkpoint(bool $finish): ?array
    {
        $trace = self::$session;
        if ($trace === null || !isset($trace->origin) || !App::isDev()) {
            return null;
        }
        if ($finish) {
            $trace->flush(true);
        }
        return ['session' => $trace->id, 'seq' => $trace->sequence, 'limit' => $trace->limit, 'closed' => $trace->closed];
    }

    public function full(): bool
    {
        return $this->sequence >= $this->limit || $this->closed;
    }

    /** Record before returning to the renderer. A timed offscreen draw has no submit callback. */
    public function draw(
        int $window, int $frame, FrameStats $stats, int $layouts, int $quads, ?ViewTrace $views = null,
        ?DisplayList $list = null, ?FrameCounters $work = null,
    ): int
    {
        if ($this->full()) {
            return 0;
        }
        $sites = $views?->take();
        if (!isset($this->origin)) {
            return 0; // Discard setup sites as well; never charge them to the first measured draw.
        }
        $seq = ++$this->sequence;
        $this->pending[$seq] = [
            'seq' => $seq, 'window' => $window, 'frame' => $frame, 'quads' => $quads,
            'submitNs' => null,
        ] + $stats->sample($this->origin, $layouts);
        if ($work !== null) {
            $this->pending[$seq]['work'] = get_object_vars($work);
        }
        if ($sites !== null) {
            $this->pending[$seq] += $sites;
        }
        if ($this->gpu) {
            $timing = $this->timings[$seq] = new MetalTiming();
            if ($list !== null) {
                $list->gpuTiming = $timing;
            }
        }
        if (!$this->scheduled && ($this->gpu || $this->full() || count($this->pending) >= self::BATCH)) {
            $this->scheduled = true;
            App::later($this->flush(...));
        }
        return $seq;
    }

    /** CPU wall time until the backend callback, not GPU time or proof of presentation. */
    public function submitted(int $seq): void
    {
        if (isset($this->pending[$seq])) {
            $row = &$this->pending[$seq];
            $row['submitNs'] = hrtime(true) - $this->origin - $row['startNs'] - $row['drawNs'];
        }
    }

    private function emit(array $event): void
    {
        $version = ($this->viewRoot === null ? 1 : 2) + ($this->gpu ? 2 : 0);
        $header = ['v' => $version, 'session' => $this->id];
        Logger::info(self::PREFIX . json_encode($header + $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'frames');
    }

    private function flush(bool $finish = false): void
    {
        $this->scheduled = false;
        if ($finish && $this->retry !== 0) {
            RunLoop::cancel($this->retry);
        }
        $this->retry = 0;
        foreach ($this->pending as $seq => $row) {
            if ($this->gpu) {
                $result = $this->timings[$seq]->poll($finish);
                if ($result === null) {
                    continue;
                }
                $row += $result;
                unset($this->timings[$seq]);
            }
            $this->emit($row);
            unset($this->pending[$seq]);
        }
        if ($this->pending !== []) {
            // One timer for all outstanding buffers. Keep a slow draw from delaying other results.
            $this->scheduled = true;
            $this->retry = RunLoop::timer(self::GPU_POLL_SECONDS, $this->flush(...));
            return;
        }
        if (($finish || $this->full()) && !$this->closed) {
            $this->closed = true;
            $this->emit(['end' => $this->sequence, 'limit' => $this->limit]);
        }
    }
}
