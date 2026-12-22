<?php

declare(strict_types=1);

final class ProbeState
{
    public int $depth = 8;
    public int $sample = 0;
    public ?string $toast = null;

    public function next(): void
    {
        ++$this->sample;
        $this->toast = '新提示 ' . mb_chr(0x5000 + $this->sample % 256) . ' #' . $this->sample;
    }
}