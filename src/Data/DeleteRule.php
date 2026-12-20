<?php

declare(strict_types=1);

namespace MyPHP\Data;

/** What deleting a model does to the models of its to-many relationship, as SwiftData's Schema.Relationship.DeleteRule. */
enum DeleteRule
{
    /** They stay, no longer related to it: their to-one becomes null. SwiftData's default. */
    case nullify;
    /** They are deleted with it. */
    case cascade;
    /** It cannot be deleted while it has any: the save throws. */
    case deny;
    /** Nothing: their to-one keeps naming the row that is gone, as the store does not check it. */
    case noAction;
}
