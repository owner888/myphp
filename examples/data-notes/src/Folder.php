<?php

// A folder of examples/data-notes: its notes go with it when it is deleted.
declare(strict_types=1);

use MyPHP\Data\DeleteRule;
use MyPHP\Data\Model;
use MyPHP\Data\PersistentModel;
use MyPHP\Data\Relationship;

#[Model]
final class Folder
{
    use PersistentModel;

    public string $name = '';
    #[Relationship(deleteRule: DeleteRule::cascade, inverse: [Note::class, 'folder'])]
    public array $notes = [];

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }
}
