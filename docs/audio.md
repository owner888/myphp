# Audio

`MyPHP\Audio` plays sound from PHP: effects decoded into memory, music
streamed as it plays, and sound an app makes itself. It mixes everything
playing in PHP and sends it to the system's audio output, in apps of
native UI or web pages.

```php
use MyPHP\Audio\Audio;

$hoe = Audio::decodeSound(file_get_contents(__DIR__ . '/sounds/hoe.wav')); // decoded once

$hoe->play(); // as often as it sounds, over itself

$music = Audio::openStream(__DIR__ . '/sounds/spring.ogg'); // decoded as it plays
$music->setLoop(true)->setVolume(0.6)->play();
```

Android ARM64 uses the system AAudio output through FFI (48 kHz stereo float PCM). The PHP mixer feeds it with nonblocking writes from the app loop, requests low-latency mode, and follows the actual buffer size the system grants. The usual `Audio::newSound()`, WAV/Vorbis playback, custom decoders and `PcmStream` use the same mixer. Android-specific compressed codecs, microphone capture, output-device selection and `Media\Player` video decoding are not implemented by this backend. See `examples/piano` for synthesized notes and automatic songs; narrow screens show one octave at a time.

## Live Translation on macOS

The [Live Translation example](https://github.com/owner888/myphp/tree/main/examples/airpods-translate)
shows bilingual captions and can speak translations through the Mac's
current output, including AirPods. Its app code is entirely PHP: `Capture`
records through FFI and `PcmStream` feeds the existing mixer. With
`GEMINI_API_KEY` set, run `bin/myphp dev examples/airpods-translate` from
the MyPHP checkout. Select the source language hint, target language and
system output (default Mandarin Chinese to English), opt in to translated
audio playback if wanted, click Start and grant microphone access. Source
`auto` leaves recognition unrestricted; a selected language sends a
`languageCodes` hint, not a guarantee of recognition.
Apple `Speech.framework` (`MyPHP\Audio\SpeechRecognizer`) transcribes 16 kHz PCM locally for instant captions while Gemini Flash streams text translations asynchronously; or the `gemini-3.5-live-translate-preview` model receives continuous 16 kHz PCM
in 100 ms chunks over a WebSocket and returns translated 24 kHz audio and
independent input/output captions. The target language is fixed for a session;
in single translation mode, stop and restart to change direction. Wear headphones during playback to
avoid acoustic feedback, as capture continues. Audio, including silence,
goes to Gemini while connected; each caption stream keeps its last 20 rows in
memory only by default. `GEMINI_LIVE_MODEL` may override the model with a short ID for
a Live Translation model; the ordinary `GEMINI_MODEL` is not used.
The opt-in synthetic-speech smoke check reports separate setup, source
caption, translated caption and PCM arrival times; these do not include
microphone or Bluetooth playback delay.
The two caption headings show the last `languageCode` returned by Gemini
(or `-` if absent). Development logs record source/output language codes
separately from the requested source hint and target. Set `GEMINI_LIVE_LOG_TRANSCRIPTS=1`
only if you also want transcript fragments printed; the terminal/logs may
then retain speech text. Audio and API keys are never logged.


### Face-to-face conversation

The app opens directly to a full-window bilingual chat feed and preconnects two reciprocal
Live sessions with separate language hints, captions and audio streams.
Select the speaker for each turn and end the turn with the same button.
Only that direction receives real microphone PCM; the other receives
equal-duration silence to keep the stream continuous. Both sessions may
consume API quota. This is explicit turn-taking, not automatic diarization.

Choose the output for yourself (e.g. AirPods) and the output for the other
person (e.g. the Mac's speakers), or leave either at captions only. The
headphone route streams translation as it arrives; the partner's
loudspeaker route buffers up to 30 seconds during a turn and plays after
End Turn to reduce acoustic feedback. Wait for playback to finish before
the next turn. Use short utterances. Neither route changes the system
default; an unavailable selected device stops the conversation.

## Microphone capture and live PCM

`MyPHP\Audio\Capture` records signed little-endian mono PCM16 on Apple Silicon
macOS (`Capture::supported()` checks availability). Provide
`NSMicrophoneUsageDescription` in `macos.infoPlist` in `myphp.json`. Only
request permission from an explicit recording action:

```php
use MyPHP\Audio\{Capture, CapturePermission, PcmStream};

Capture::requestPermission(); // asynchronous; poll Capture::permission() in an App::go fiber
// Once permission() is CapturePermission::Authorized:
$capture = Capture::open(16000);
$pcm = $capture->read(); // nonblocking; '' while no recorded bytes have arrived
$capture->close();
```

Audio Queue delivers callbacks on the main run loop; PHP copies completed
buffers, not calling application or network code from the callback. Read
regularly to avoid a two-second recording backlog; a stopped device or
overflow throws. Close on Stop and before quitting.

A `PcmStream` feeds the regular MyPHP mixer on any supported audio-output
platform. Samples can be mono or stereo, signed little-endian PCM16; the mixer
resamples to its output rate. An empty stream waits in silence, accepting later
bytes without ending. `bufferedFrames()` counts queued input frames, not the
mixer's/device's own buffers.

```php
$stream = new PcmStream(24000, channels: 1, maxBufferSeconds: 5.0);
$stream->play();
$stream->append($translatedPcm); // PCM16 at 24 kHz, from a live server
$stream->finish();     // play out queued data and end, or close() to stop now
```

Append whole frames; an overflow throws rather than dropping audio. For a
continuous session, keep appending and use `close()` when finished instead.


### On-device streaming speech recognition (macOS)

`MyPHP\Audio\SpeechRecognizer` wraps Apple's `Speech.framework` on Apple Silicon
macOS, running callbacks on the main `NSOperationQueue` and preferring on-device
offline recognition (`requiresOnDeviceRecognition = true`) with punctuation.
Add `NSSpeechRecognitionUsageDescription` to `macos.infoPlist` in `myphp.json`:

```php
use MyPHP\Audio\{CapturePermission, SpeechRecognizer};

SpeechRecognizer::requestPermission(); // poll SpeechRecognizer::permission() in App::go
$rec = SpeechRecognizer::open('zh-CN', function (string $text, bool $isFinal): void {
    // Runs on the main thread; Observer::sync() triggers reactive UI updates automatically.
});
$rec->appendPCM($pcm); // 16 kHz mono PCM16 from Capture::read()
$rec->endAudio();
$rec->close();
```
### Output to an independent device (macOS)

`MyPHP\Audio\DevicePcmStream` is for PCM16 addressed to a specific Core Audio
output on Apple Silicon macOS. `DevicePcmStream::devices()` returns actual
device UIDs mapped to names; select a UID from that list. It shares the
bounded PCM source with `PcmStream`, but uses a separate native queue rather
than the global mixer. Each instance can use a different output.

```php
use MyPHP\Audio\DevicePcmStream;

$devices = DevicePcmStream::devices();
$out = new DevicePcmStream($selectedUID, sampleRate: 24000);
$out->play();
$out->append($translatedPcm);
$out->check(); // poll regularly to surface native callback errors
$out->close();
```

A selected device must exist, and its UID is verified when the queue opens.
No silent default-device fallback is used. `bufferedFrames()` counts
pending input frames; close on Stop or device removal.

## Sounds and streams

A `Sound` holds decoded samples for effects that play often: `play()`
starts a new player each time, so a sound plays over itself, and
`newPlayer()` returns one paused, to set up before it plays:

```php
$hoe->newPlayer()->setPan(-0.4)->setSpeed(0.95 + mt_rand() / mt_getrandmax() * 0.1)->play();
```

`Audio::openStream` decodes a file, or a seekable stream, about a second
ahead as it plays, for music and other long audio, and
`Audio::newPlayer` does the same with any `Decoder`. Close a stream's
player when you are done with it: it closes the file. A sound's players
need no closing.

## Players

A `Player` plays, pauses (`pause()`), and goes back to the start
(`stop()`); `play()` after its end plays it again from the start.
`seek()` moves it, `position()` and `duration()` say where it is and how
long it is, in seconds, and `playing()` turns false at its end, so a
game can wait for a sound.

`position()` is where the player is heard. The output mixes ahead of what
the speakers play (see [the output](#the-output)), and `position()` lags
what it mixed by that much, so lyrics, a progress bar or a visualizer
drawn from it keep time with the sound: after `pause()` it goes on while
the output plays what it held, and after `play()` it waits until the
player is heard. `seek()` and `stop()` move it at once.

`onEnd($fn)` calls `$fn` each time the player plays to its end, as a
playlist plays the next track then (a looping player never ends), on the
main thread once its last frames are mixed; it returns a function that
removes it.

| setting | effect |
|---|---|
| `setVolume($v)` | a gain: 1 as decoded, 0 silent |
| `setPan($p)` | from the left speaker (-1) to the right (1): mono keeps its power, stereo both channels, as Web Audio's `StereoPannerNode` |
| `setSpeed($s)` | speed and pitch together, as a record's: 2 is twice as fast and an octave higher |
| `setLoop(true)` | starts again at the end, without a gap |
| `setLoopRange($start, $end)` | loops from `$end` back to `$start`, in seconds: a tune's intro plays once, then its loop (`$end` 0 is the end) |

The setters return the player, to chain them. Volume changes, pauses and
resumes ramp over 5 ms, so none clicks. `Audio::setVolume` sets the
volume of everything.

## Media keys and Now Playing

`NowPlaying::control()` lets the media keys and Control Center's media
controls play, pause, stop and seek a player, and shows its state there:

```php
$release = NowPlaying::control($music);
NowPlaying::set(new NowPlayingInfo(title: 'Spring', artist: 'Vivaldi', commands: MediaCommand::NEXT));
$music->play();
NowPlaying::sync(); // after playing it from the app
NowPlaying::onCommand(function (int $cmd, float $position): void { /* MediaCommand::NEXT: the next track */ });
```

`NowPlaying::set()`, `setPlayback()` and `onCommand()` serve an app that
plays by other means; `clear()` takes the app out of the controls.

## Formats

| format | decoder |
|---|---|
| WAV (integer PCM of 8 to 32 bits, 32 or 64 bit floats) | PHP |
| Ogg Vorbis | PHP |
| MP3, AAC and ALAC in M4A, FLAC, AIFF, CAF | the system's (AudioToolbox) |

Prefer Ogg Vorbis for music that loops: MP3 files begin and end with the
encoder's padding, a few milliseconds of silence that a loop would play
too, unless `setLoopRange` leaves it out.

```php
// 12.5 s of intro, then bars from 12.5 s to 1 min 40 s, again and again.
$music->setLoopRange(12.5, 100)->play();
```

`Audio::registerFormat` adds a format of your own, and a `Decoder` you
write plays sound an app makes as it plays, such as a synthesizer:

```php
final class Tone implements Decoder
{
    private int $pos = 0;
    public function sampleRate(): int { return 48000; }
    public function channels(): int { return 1; }
    public function len(): int { return -1; } // endless
    public function setPosition(int $frame): void { $this->pos = $frame; }
    public function read(int $frames): array
    {
        $out = [];
        for ($i = 0; $i < $frames; $i++, $this->pos++) { $out[] = 0.2 * sin(2 * M_PI * 440 * $this->pos / 48000); }
        return $out;
    }
}

Audio::newPlayer(new Tone())->play();
```

`Audio::newSound` takes samples an app computed once.

## The output

The output opens when something first plays and closes five seconds
after everything stopped, so an app that plays nothing keeps no audio
device busy. `Audio::hold()` keeps it open through silences until
`Audio::release()`, as a game wants (`GameAudio` holds it while it lives):
opening the device again for the sound after a silence keeps the main
thread 50 to 100 ms, a stop a game shows. It plays at 48 kHz in stereo, about 85 ms ahead, through an
Audio Queue on the default output, which follows it; players of other
rates are resampled as they play. PHP mixes on the main thread, as the
app runs (`App::run`): work that keeps the main thread busy for longer
than that makes the sound break up.

A device that does not open, or opens and will not start (macOS refuses
an Audio Queue for a moment while the output changes or the machine
wakes), is stood in for by one that plays nothing and tries the device
again two seconds later; `Audio::err()` tells why. Nothing is thrown:
the app goes on, silent for those seconds.

`Audio::setLatency` sets how far ahead it mixes, as Web Audio's
`latencyHint` (mygo's `SetLatency`):

| latency | ahead | for |
|---|---|---|
| `Latency::Interactive` (the default) | about 85 ms | games and interfaces: sounds start, stop and change as soon as asked |
| `Latency::Playback` | about 256 ms | music players: playback rides out the moments the system keeps the app waiting, as macOS does for up to 0.2 s while its appearance changes |

With `Latency::Playback`, plays, pauses, seeks and volume changes are
heard that much later; players' `position()` follows what is heard. Set it before playing: an output open opens again,
which drops what it held.

Where no output opens, as on a machine with no audio device, players
still play on time, unheard, and `Audio::err()` says why.

[examples/piano](../examples/piano/main.php) is a piano of synthesized
keys that plays from the pointer and the keyboard, with a sustain pedal,
dampers that fade its strings out, and a few tunes it plays by itself.
