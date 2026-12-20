<?php

declare(strict_types=1);

namespace MyPHP\Data;

/** The identity of a #[Model], as SwiftData's PersistentModel: its row's key, a list's id: 'id'. */
trait PersistentModel
{
    /** Null until a context saves the model, and again once a save deletes it. */
    public private(set) ?int $id = null;
}
