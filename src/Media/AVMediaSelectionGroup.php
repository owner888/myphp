<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\Native\PhonePlayback;
use WeakReference;

/** Mutually exclusive options on a prepared media item. Re-query after changing items. */
final readonly class AVMediaSelectionGroup
{
    /** @var list<AVMediaSelectionOption> */
    public array $options;
    public ?AVMediaSelectionOption $defaultOption;
    public bool $allowsEmptySelection;
    private WeakReference $owner;

    /** @internal */
    public function __construct(DesktopPlayback|PhonePlayback $engine, public AVMediaCharacteristic $characteristic)
    {
        $this->owner = WeakReference::create($engine);
        $audio = $characteristic === AVMediaCharacteristic::audible;
        $options = [];
        $default = null;
        if ($engine instanceof PhonePlayback) {
            $data = $engine->loadGroup($characteristic->name);
            $this->allowsEmptySelection = $data['empty'];
            foreach ($data['options'] as $track) {
                $option = new AVMediaSelectionOption($track['name'], $track['language'] ?: null, $track['playable'], $track['index']);
                $options[] = $option;
                if ($track['default']) {
                    $default = $option;
                }
            }
        } else {
            $this->allowsEmptySelection = !$audio;
            foreach ($audio ? $engine->audioTracks() : $engine->subtitleTracks() as $index => $track) {
                $playable = $audio ? DesktopPlayback::playable($track) : in_array($track->codec, Subtitles::CODECS, true);
                $language = $track->language !== '' && $track->language !== 'und' ? $track->language : null;
                $option = new AVMediaSelectionOption($track->name !== '' ? $track->name : ($language ?? $track->codec),
                    $language, $playable, $index);
                $options[] = $option;
                if ($track->isDefault) {
                    $default ??= $option;
                }
            }
        }
        $this->options = $options;
        $this->defaultOption = $default;
    }

    /** @internal */
    public function belongsTo(DesktopPlayback|PhonePlayback $engine): bool
    {
        return $this->owner->get() === $engine;
    }
}
