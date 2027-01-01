<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use MyPHP\Native\Jni;
use MyPHP\UI\Declarative\{DialogSession, Localized, Presentation};

/** A single Activity presentation. Positive callback IDs belong to Dialog::message. @internal */
final class AlertDialog extends DialogSession
{
    private const ACTIVITY = 'com/owner888/myphp/MyphpActivity';
    private static int $nextId = -1;
    public readonly int $id;

    public function __construct(Presentation $request)
    {
        parent::__construct($request);
        $this->id = self::$nextId--;
    }

    public function payload(): string
    {
        $p = $this->request;
        $choices = count($this->labels) - (int) ($this->cancel >= 0);
        $focus = $this->default;
        if ($focus < 0) {
            $focus = $this->destructive || ($p->kind === 'confirm' && $choices > 1) ? $this->cancel : 0;
        }
        // Keep JSON ASCII: JNI's NewStringUTF takes modified UTF-8, not four-byte UTF-8.
        return json_encode([
            'title' => Localized::say($p->title, $p->locale),
            'message' => Localized::say($p->message, $p->locale),
            'labels' => $this->labels,
            'cancel' => $this->cancel,
            'focus' => $focus,
        ], JSON_THROW_ON_ERROR);
    }

    public function present(): void
    {
        Jni::callStatic(self::ACTIVITY, 'showViewDialog', '(ILjava/lang/String;)V', $this->id, $this->payload());
    }

    public function dismiss(?Presentation $next = null): void
    {
        $this->withdraw($next);
        Jni::callStatic(self::ACTIVITY, 'dismissViewDialog', '(I)V', $this->id);
    }
}
