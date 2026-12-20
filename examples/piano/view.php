<?php

// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads.
declare(strict_types=1);

use MyPHP\Audio\Audio;
use MyPHP\UI\Context;

// The songs' buttons, the keyboard (drawn and played by the example's own input, as an NSView in a representable), and
// its keys.
return fn() => GeometryReader(function (GeometryProxy $g) {
    [$w] = $g->size;
    $compact = $w < 600;
    $keysWidth = $compact ? max(1, $w - 40) : min(max(1, $w - 40), keyboardWidth());
    $keysHeight = (KEYBOARD_HEIGHT * $keysWidth) / ($compact ? 8 * WHITE_WIDTH : keyboardWidth());
    $songs = $compact ? FlowLayout(spacing: 8) : HStack(spacing: 8);
    return VStack(spacing: 18)(
        $songs(
            Each(SONGS)(fn(array $song, int $i) => Button($song[0], action: fn() => $this->play($i))->id($song[0])),
            Button('Stop', action: fn() => $this->stop())->disabled($this->song === null)->id('stop'),
        )->id('songs'),
        $compact
            ? HStack(spacing: 8)(
                Button('‹', action: fn() => $this->octave--)
                    ->accessibilityLabel('Previous octave')
                    ->disabled($this->octave <= 3),
                Text(verbatim: "C{$this->octave}"),
                Button('›', action: fn() => $this->octave++)
                    ->accessibilityLabel('Next octave')
                    ->disabled($this->octave >= 5),
            )->id('octaves')
            : null,
        Representable(function (Context $c) use ($keysWidth, $keysHeight, $compact) {
            $kb = $c
                ->box($keysWidth, $keysHeight, 0)
                ->focusable()
                ->autoFocus()
                ->label('Piano')
                ->handleInput($this->input(...))
                ->draw(fn($p, $r) => $this->draw($p, $r, $compact));
            $kb->color = null;
            return $kb;
        })->id('keyboard'),
        Text(
            verbatim: $this->preparing
                ? 'Preparing sounds…'
                : (
                    $compact
                        ? 'Tap or slide across the keys'
                        : "Keys Z–M and Q–I play from C{$this->octave} · Space sustains · ← → change octaves"
                ),
        )
            ->font(Font::system(size: 12))
            ->foregroundStyle(Color::secondary)
            ->id('instructions'),
        ($err = Audio::err()) === null
            ? null
            : Text(verbatim: $err->getMessage())
                ->font(Font::system(size: 12))
                ->foregroundStyle(Color::secondary)
                ->id('audio-error'),
    )
        ->padding(20)
        ->frame(maxWidth: INF, maxHeight: INF);
});
