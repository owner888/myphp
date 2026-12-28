<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/**
 * Backdrop state shared between a page's scroll view and the enclosing
 * NavigationStack / TabView bars on mobile. @internal
 */
final class Backdrop
{
    /** The phone tab bar's reserved space and the visible share of pages hiding it. */
    public float $tabInset = 0.0, $safeBottom = 0.0, $tabSlide = 0.0;
    public bool $pageInsets = false;

    public function __construct(
        public ?int $color = null,
        public bool $tabBarHidden = false,
        public bool $navBarHidden = false,
        /** A phone's bar with more than five tabs: the index from which the tabs are in its "More" list. */
        public ?int $moreFrom = null,
        /** The tab the list chose this frame. */
        public ?int $morePick = null,
    ) {}
}
