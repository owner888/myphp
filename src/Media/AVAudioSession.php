<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\App;
use MyPHP\Native\PhoneMedia;
use MyPHP\Platform\Unsupported;

/** Explicit iOS/iPadOS session policy. Normal playback needs no manual activation. */
final class AVAudioSession
{
    private function __construct() {}

    public static function isSupported(): bool { return App::isIOS(); }

    public static function sharedInstance(): self
    {
        if (!self::isSupported()) {
            throw new Unsupported('Explicit AVAudioSession policy requires iOS or iPadOS');
        }
        static $session = new self();
        return $session;
    }

    public function setCategory(AVAudioSessionCategory $category, AVAudioSessionMode $mode = AVAudioSessionMode::default): void
    {
        if ($category === AVAudioSessionCategory::playAndRecord && $mode !== AVAudioSessionMode::default) {
            throw new \InvalidArgumentException('Movie playback mode requires the playback category');
        }
        PhoneMedia::call('sessionCategory', ['category' => $category->name, 'mode' => $mode->name]);
    }

    /** Hold or release the app's own activation without interrupting active players or a microphone. */
    public function setActive(bool $active): void
    {
        PhoneMedia::call('sessionActive', ['active' => $active]);
    }
}
