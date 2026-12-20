<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;

/**
 * How a value goes to a new target: along an easing
 * curve for $duration seconds, or, when $duration is zero, with a spring,
 * which keeps the value's velocity when the target changes again on the
 * way. new Animation() is smooth()'s spring:
 *
 *     $x = $c->animateTo($card, 'x', $target, Animation::snappy());
 *     $fade = $c->animateTo($card, 'fade', $target, new Animation(0.15, Easing::easeInOut(...)));
 */
final class Animation
{
    /** The duration, in seconds, of an animation that is none: what changes outside withAnimation and animation(_:value:) is there at once. */
    public const NONE = 0.0001;

    public function __construct(
        /** With $ease, a curve: $ease, easeOut when null, over $duration seconds. */
        public readonly float $duration = 0.0,
        public readonly ?Closure $ease = null,
        /** The spring of an Animation without a duration. */
        public readonly SpringOptions $spring = new SpringOptions(),
        /** How long, in seconds, the value keeps going as it was after its target changes, before it heads for the new one, as a list's rows do one after another with a delay of $i * 0.03. */
        public readonly float $delay = 0.0,
        /** What an interpolating spring adds to the value's velocity as it heads for a new target, in changes per second: times how far the target moved (interpolatingSpring()). */
        public readonly float $initialVelocity = 0.0,
    ) {}

    /** A spring that settles without bouncing, as SwiftUI's smooth; new Animation()'s. */
    public static function smooth(): self
    {
        return new self(spring: new SpringOptions(SpringOptions::DEFAULT_DURATION));
    }

    /** A spring with a little bounce, as SwiftUI's snappy. */
    public static function snappy(): self
    {
        return new self(spring: new SpringOptions(SpringOptions::DEFAULT_DURATION, 0.15));
    }

    /** A spring with a visible bounce, as SwiftUI's bouncy. */
    public static function bouncy(): self
    {
        return new self(spring: new SpringOptions(SpringOptions::DEFAULT_DURATION, 0.3));
    }

    /** SwiftUI's default animation, a smooth spring (withAnimation without one). */
    public static function default(): self
    {
        return self::smooth();
    }

    /** A spring of $duration seconds (SwiftUI's perceptual duration) and $bounce, from 0 (none) to 1, as SwiftUI's spring(duration:bounce:). */
    public static function spring(float $duration = SpringOptions::DEFAULT_DURATION, float $bounce = 0.0): self
    {
        return new self(spring: new SpringOptions($duration, $bounce));
    }

    /**
     * A spring whose initial velocity is a rate of the change, as SwiftUI's interpolatingSpring(duration:bounce:initialVelocity:).
     *
     * Its animations add up: a value retargeted on the way goes on from its own velocity, and $initialVelocity is
     * added to it, in changes per second, each value's times how far its own target moved. What a finger lets go
     * at $v points a second with $left points to go carries on at $v, and what fades with it at the same rate:
     *
     *     withAnimation(Animation::interpolatingSpring(duration: 0.25, initialVelocity: $v / $left), fn() => $this->open = true);
     *
     * SwiftUI's Spring(response:dampingRatio:) is duration: response, bounce: 1 - dampingRatio.
     */
    public static function interpolatingSpring(
        float $duration = SpringOptions::DEFAULT_DURATION,
        float $bounce = 0.0,
        float $initialVelocity = 0.0,
    ): self {
        Motion::finite('animation', $initialVelocity);
        return new self(spring: new SpringOptions($duration, $bounce), initialVelocity: $initialVelocity);
    }

    /** Easing in and out over $duration seconds, along SwiftUI's curve (a cubic Bézier of 0.42, 0, 0.58, 1). */
    public static function easeInOut(float $duration = 0.35): self
    {
        return new self($duration, Easing::cubicBezier(0.42, 0, 0.58, 1));
    }

    /** Easing in over $duration seconds, along SwiftUI's curve (0.42, 0, 1, 1). */
    public static function easeIn(float $duration = 0.35): self
    {
        return new self($duration, Easing::cubicBezier(0.42, 0, 1, 1));
    }

    /** Easing out over $duration seconds, along SwiftUI's curve (0, 0, 0.58, 1). */
    public static function easeOut(float $duration = 0.35): self
    {
        return new self($duration, Easing::cubicBezier(0, 0, 0.58, 1));
    }

    /** At an even pace over $duration seconds. */
    public static function linear(float $duration = 0.35): self
    {
        return new self($duration, Easing::linear(...));
    }

    /** This animation, after $seconds, as SwiftUI's .delay(). */
    public function delay(float $seconds): self
    {
        return new self($this->duration, $this->ease, $this->spring, $this->delay + $seconds, $this->initialVelocity);
    }
}
