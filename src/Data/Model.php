<?php
declare(strict_types=1);

namespace MyPHP\Data;

use Attribute;

/**
 * Marks a class whose objects a ModelContainer stores, as SwiftData's @Model:
 * a table named after the class, a column for each public typed property
 * (int, float, string, bool, DateTimeImmutable or a backed enum, nullable or
 * not), and PersistentModel's id as its key. #[Transient] leaves a property out.
 *
 *     #[Model]
 *     final class Note
 *     {
 *         use PersistentModel;
 *         public string $title = '';
 *         public DateTimeImmutable $created;
 *         public function __construct() { $this->created = new DateTimeImmutable(); }
 *     }
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Model {}
