<?php

declare(strict_types=1);

namespace MyPHP\Data;

/** Which way a SortDescriptor sorts, as SwiftData's SortOrder. */
enum SortOrder
{
    /** Smallest first: A to Z, oldest first. */
    case forward;
    /** Largest first: Z to A, newest first. */
    case reverse;
}
