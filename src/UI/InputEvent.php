<?php

declare(strict_types=1);

namespace MyPHP\UI;

/**
 * Input an element takes as it comes (the reference implementation's InputEvent, Node::handleInput):
 * keys, text and edit commands while the element has the keyboard focus,
 * the pointer pressed on it, moving over it or scrolling over it.
 */
final class InputEvent
{
    /** A key with the modifiers held; a key that types text comes before the text, which comes only when the node leaves the key. */
    public const KEY_DOWN = 1;
    /** A key released, with the modifiers held, to the node that has the keyboard focus. */
    public const KEY_UP = 2;
    /** Text typed, or committed by an input method. */
    public const TEXT = 3;
    /** The composition of an input method, $text, with its caret at character $caret, to a node taking text (Node::textCaret); TEXT commits it. */
    public const COMPOSE = 4;
    /** An edit command of the menus, as "copy", "cut", "paste", "selectAll", "undo", "redo" or "delete". */
    public const COMMAND = 5;
    /** The pointer's button pressed or released at x, y, with $clicks the count of quick successive presses (2 for a double click). Once the element takes a POINTER_DOWN, the pointer's moves and its release come to it wherever they are. */
    public const POINTER_DOWN = 6, POINTER_UP = 7;
    /** The pointer at x, y, with $button held, or -1 when none is. */
    public const POINTER_MOVE = 8;
    /** Scrolls by dx, dy points at x, y; $precise marks touchpads, which scroll by pixels rather than by lines, and $momentum what a touchpad sends on its own once the fingers left it. */
    public const SCROLL = 9;
    /** A pinch of a touchpad at x, y, to the node under the pointer that takes input: $scale is how much it grew the content since the last, 1.25 a quarter larger; no node zooms of its own. */
    public const ZOOM = 10;
    /** Assistive technology selecting characters $start to $end of the text a node taking its input as it comes shows, as a rich text editor. */
    public const SELECT = 11;
    /**
     * A SCROLL's $phase on a touchpad, as AppKit's NSEventPhase: fingers resting on it that may swipe, the swipe beginning,
     * going on, the fingers lifted, or the swipe taken from them. 0 for a wheel, and for the momentum after a swipe ($momentum).
     */
    public const PHASE_MAY_BEGIN = 32, PHASE_BEGAN = 1, PHASE_CHANGED = 4, PHASE_ENDED = 8, PHASE_CANCELLED = 16;

    public function __construct(
        public int $kind,
        /** The key's virtual key code (Key), by position on an ANSI keyboard, whatever the layout types. */
        public int $key = 0,
        public int $mods = 0,
        /** Text of TEXT, COMPOSE and COMMAND, and of KEY_DOWN the characters the key types. */
        public string $text = '',
        /** The pointer, relative to the element's box. */
        public float $x = 0.0,
        public float $y = 0.0,
        /** 0 the primary button, 1 the secondary, 2 the middle. */
        public int $button = 0,
        public int $clicks = 0,
        public float $dx = 0.0,
        public float $dy = 0.0,
        public bool $precise = false,
        /** Marks a KEY_DOWN as the auto-repeat of a key held down. */
        public bool $repeat = false,
        /** The character of a COMPOSE's text its caret is at. */
        public int $caret = 0,
        /** ZOOM's growth since the last. */
        public float $scale = 1.0,
        /** Marks a SCROLL a touchpad sends on its own, its momentum, once the fingers left it. */
        public bool $momentum = false,
        /** A SCROLL's touchpad phase, one of the PHASE_ constants; 0 for a mouse wheel and for momentum. */
        public int $phase = 0,
        /** The characters SELECT selects, from $start to $end. */
        public int $start = 0,
        public int $end = 0,
    ) {}
}
