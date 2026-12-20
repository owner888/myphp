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
 * As SwiftData's, one side says the inverse: the other is found from it as
 * the container is made. An array no relationship names has no class for
 * its models; one with only a delete rule says it, #[Relationship(deleteRule:
 * DeleteRule::cascade)]. On a to-one, it names the array alone:
 * #[Relationship(inverse: [Folder::class, 'notes'])] public ?Folder $folder.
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
    /**
     * @param ?DeleteRule $deleteRule nullify when none is given; none on a to-one
     * @param array{0: class-string, 1: string}|array{} $inverse the other model's class and its property, as SwiftData's \Note.folder
     */
    public function __construct(
        public readonly ?DeleteRule $deleteRule = null,
        public readonly array $inverse = [],
    ) {}
}
