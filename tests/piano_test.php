<?php

// The piano example: its buttons, its
// keys' geometry, its tunes on the keyboard, and A4 at 440 Hz. Keys are
// not pressed, which would sound.
declare(strict_types=1);

namespace MyPHP\Tests;

use function MyPHP\Examples\Piano\events;
use function MyPHP\Examples\Piano\keyAt;
use function MyPHP\Examples\Piano\keyboardWidth;
use function MyPHP\Examples\Piano\noteNumber;
use function MyPHP\Examples\Piano\synthSamples;
use function MyPHP\Examples\Piano\whites;

use const MyPHP\Examples\Piano\BLACK_HEIGHT; // the example's constants, in its namespace
use const MyPHP\Examples\Piano\BLACK_WIDTH;
use const MyPHP\Examples\Piano\COMPUTER_KEYS;
use const MyPHP\Examples\Piano\HIGHEST;
use const MyPHP\Examples\Piano\KEYBOARD_HEIGHT;
use const MyPHP\Examples\Piano\LOWEST;
use const MyPHP\Examples\Piano\SONGS;
use const MyPHP\Examples\Piano\SYNTH_RATE;
use const MyPHP\Examples\Piano\WHITE_WIDTH;

[$view, $piano] = Headless::piano();
$t = new Headless($view, keyboardWidth() + 48, 330);
$t->frame();
foreach (SONGS as [$name]) {
    check($t->byText($name) !== null, "a button of $name");
}

same(22, whites(), 'white keys');
same(49, keyAt(WHITE_WIDTH - 2, 10), 'the left half of C#3\'s black key');
same(48, keyAt(WHITE_WIDTH - 2, BLACK_HEIGHT + 10), 'C3 below it');
same(50, keyAt(WHITE_WIDTH + BLACK_WIDTH, 10), 'D3 right of it');
same(-1, keyAt(keyboardWidth() + 5, 10), 'past the keyboard');

$phone = new Headless($view, 390, 844);
$phone->frame();
foreach (SONGS as [$name]) {
    $button = $phone->byText($name);
    check($button !== null, "phone: $name button");
    if ($button !== null) {
        [$x, , $w] = $phone->rect($button);
        check($x >= 0 && ($x + $w) <= 390, "phone: $name fits the screen");
    }
}
$phone->clickText('›');
same(5, $piano->octave, 'phone: next octave');
$phone->clickText('‹');
same(4, $piano->octave, 'phone: previous octave');
$piano->play(0);
check(
    $piano->preparing && $piano->song === 0,
    'a cold tune waits for its samples instead of synthesizing them during playback',
);
$phone->frame();
check($phone->byText('Preparing sounds…') !== null, 'preparation is visible');
$piano->stop();
check(!$piano->preparing && $piano->song === null, 'stopping cancels preparation');
same(72, keyAt((15 * WHITE_WIDTH) - 2, 10, 60, 72), 'last visible C is not covered by a hidden C sharp');

$off = [];
foreach (SONGS as [$name, , $notes]) {
    foreach (events($notes) as [$ns]) {
        foreach ($ns as $n) {
            if ($n < LOWEST || $n > HIGHEST) {
                $off[] = "$name $n";
            }
        }
    }
}
same([], $off, 'the tunes keep to the keyboard');
check(noteNumber('A4') === 69 && noteNumber('C#4') === 61, 'note numbers');

// A4 sounds at 440 Hz, after its hammer: the lag it best correlates with itself at, between 300 and 600 Hz.
$s = synthSamples(69);
$d = count($s) / SYNTH_RATE;
check($d >= 1.4 && $d <= 4, "A4 lasts $d s");
$best = 0.0;
$lag = 0;
for ($l = intdiv(SYNTH_RATE, 600); $l <= intdiv(SYNTH_RATE, 300); $l++) {
    $c = 0.0;
    for ($i = intdiv(SYNTH_RATE, 10), $n = intdiv(SYNTH_RATE * 6, 10); $i < $n; $i++) {
        $c += $s[$i] * $s[$i + $l];
    }
    if ($c > $best) {
        $best = $c;
        $lag = $l;
    }
}
$f = SYNTH_RATE / $lag;
check($f >= 430 && $f <= 450, "A4 at $f Hz");
