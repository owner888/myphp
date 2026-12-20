<?php

// A note of examples/data-notes, as the store keeps it.
declare(strict_types=1);

use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;

#[Model]
final class Note
{
    use PersistentModel;

    public string $title = '';
    public string $body = '';
    public DateTimeImmutable $created;
    /** The folder it is in, none for a note of no folder. */
    public ?Folder $folder = null;

    public function __construct()
    {
        $this->created = new DateTimeImmutable();
    }
}
