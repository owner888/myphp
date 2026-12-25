<?php

declare(strict_types=1);

namespace MyPHP\Media;

enum AVAudioSessionCategory
{
    case playback;
    case playAndRecord;
}
