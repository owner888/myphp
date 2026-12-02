<?php
declare(strict_types=1);

namespace MyPHP\Data;

/**
 * A to-many relationship of a #[Model], as SwiftData's @Relationship: an
 * array of the models whose to-one property $inverse names this one. That
 * to-one, a nullable property of the other model's class, is the stored
 * side (a column of its id); the array is what the context loads of it, and
 * keeps in step with it as it saves. $deleteRule says what deleting this
 * model does to them. When $inverse is an array whose inverse is this one,
 * the two are a many-to-many, its pairs a table of their own.
 *
 *     #[Model]
 *     final class Folder
 *     {
 *         use PersistentModel;
 *         public string $name = '';
 *         #[Relationship(deleteRule: DeleteRule::cascade, inverse: [Note::class, 'folder'])]
 *         public array $notes = [];
 *     }
 *
 *     #[Model]
 *     final class Note { use PersistentModel; public ?Folder $folder = null; }
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Relationship
{
    /** @param array{0: class-string, 1: string} $inverse the class of the models and their to-one property, as SwiftData's \Note.folder */
    public function __construct(
        public readonly DeleteRule $deleteRule = DeleteRule::nullify,
        public readonly array $inverse = [],
    ) {}
}
