<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Animation, Context, Runtime};
use WeakReference;

/**
 * What withAnimation() changes the state under, as SwiftUI's transaction:
 * the animation the views take what changed to with, for the rest of the
 * frame it is called in (an action runs as a frame builds) and the next,
 * which builds anew with what it changed. @internal
 */
final class Transaction
{
    /** Last frame/input and animation target are not owners of a closed window. @var ?WeakReference<Runtime> */
    private static ?WeakReference $runtime = null;
    private static ?Animation $animation = null;
    /** @var ?WeakReference<Runtime> */
    private static ?WeakReference $set = null;
    private static int $until = -1;

    /** A frame of $c's window starts building: withAnimation in it is that window's. */
    public static function frame(Context $c): void
    {
        if (self::$runtime?->get() !== $c->runtime) {
            self::$runtime = $c->runtime === null ? null : WeakReference::create($c->runtime);
        }
    }

    /** An event of $rt's window goes to a view that takes its input as it comes, between frames: withAnimation in its action is that window's, not the window's that built a frame last. */
    public static function input(Runtime $rt): void
    {
        if (self::$runtime?->get() !== $rt) {
            self::$runtime = WeakReference::create($rt);
        }
    }

    /** Runs $body, the views animating what it changes with $animation (null: none, at once). */
    public static function with(?Animation $animation, \Closure $body): mixed
    {
        $rt = self::$runtime?->get();
        [$was, $wasSet, $wasUntil] = [self::$animation, self::$set, self::$until];
        self::$animation = $animation ?? new Animation(Animation::NONE);
        self::$set = self::$runtime;
        self::$until = ($rt?->frameNumber ?? 0) + 1;
        try {
            return $body();
        } finally {
            $rt?->invalidate(); // the next frame builds what it changed, animated
            if ($rt === null) {
                [self::$animation, self::$set, self::$until] = [$was, $wasSet, $wasUntil];
            }
        }
    }

    /** The animation the views of $c's frame take a change with, withAnimation's; null for none. */
    public static function current(Context $c): ?Animation
    {
        $rt = $c->runtime;
        if (self::$animation === null || $rt === null || self::$set?->get() !== $rt) {
            return null;
        }
        if ($rt->frameNumber > self::$until) {
            self::$animation = null;
            return null;
        }
        return self::$animation;
    }
}
