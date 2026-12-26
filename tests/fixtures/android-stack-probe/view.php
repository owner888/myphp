<?php

declare(strict_types=1);

return function () {
    $label = '深层文字 ' . mb_chr(0x4e00 + $this->sample % 256) . ' #' . $this->sample;
    $leaf = Text(verbatim: $label)->lineLimit(1);
    for ($depth = 0; $depth < $this->depth; ++$depth) {
        $leaf = VStack(spacing: 0)($leaf);
    }

    return NavigationStack()(VStack(spacing: 16)(
        Text(verbatim: "Depth: {$this->depth}")->font(Font::headline),
        HStack(spacing: 12)(
            Button('8', action: fn() => $this->depth = 8),
            Button('32', action: fn() => $this->depth = 32),
            Button('96', action: fn() => $this->depth = 96),
            Button('192', action: fn() => $this->depth = 192),
        ),
        Button('Show fresh text', action: $this->next(...)),
        Text('中文 **中文**  ! ข  😀')->font(Font::system(24)),
        $leaf,
        Spacer(),
    )->padding(20))->navigationTitle('Stack Probe')->toast($this->toast);
};