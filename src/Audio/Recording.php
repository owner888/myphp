<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use MyPHP\Native\PhoneMedia;

/** An exclusive, foreground mono AAC recording. Await stop() before opening or uploading the M4A. */
final class Recording
{
    private bool $closed = false;
    private int $started;
    private ?float $elapsed = null;

    /** @internal Capture::record */
    public function __construct(public readonly string $path, private readonly int $id)
    {
        $this->started = hrtime(true);
    }

    /** Elapsed recording time, not the sample-accurate encoded duration. */
    public function duration(): float
    {
        return $this->elapsed ?? (hrtime(true) - $this->started) / 1e9;
    }

    public function level(): float
    {
        return $this->closed ? 0.0 : (float) PhoneMedia::call('level', ['id' => $this->id]);
    }

    public function stop(): void
    {
        if (!$this->closed) {
            \MyPHP\RunLoop::task();
            $this->elapsed = $this->duration();
            $this->closed = true;
            PhoneMedia::wait('finish', ['id' => $this->id]);
            clearstatcache(true, $this->path);
            if (!is_file($this->path) || filesize($this->path) === 0) {
                throw new \RuntimeException('No recording produced');
            }
        }
    }

    public function __destruct()
    {
        if (!$this->closed && \MyPHP\App::running()) {
            $id = $this->id;
            \MyPHP\App::later(static fn() => PhoneMedia::call('discard', ['id' => $id]));
        }
    }
}
