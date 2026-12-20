<?php

declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;

/**
 * How a property of a #[Model] is stored, as SwiftData's @Attribute:
 * #[Attribute(Attribute::unique)] keeps its value unique among the models of
 * the class, and inserting a model of a value the store has already updates
 * that row (an upsert), as SwiftData's does; #[Attribute(originalName:
 * 'title')] is a property renamed, whose column the container renames, its
 * values kept; #[Attribute(Attribute::externalStorage)] keeps a Blob in a
 * file of its own beside the store, read the first time it is, as SwiftData's
 * .externalStorage. On an array, #[Attribute] says it keeps values, as JSON,
 * as SwiftData's [String]: an array without it is a to-many relationship,
 * PHP's arrays saying nothing of what they hold. Being named as SwiftData's,
 * it hides PHP's own #[Attribute] in a file that imports it: declare
 * attribute classes there with #[\Attribute].
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Attribute
{
    /** The value is unique among the models of the class (SwiftData's .unique). */
    public const unique = 'unique';
    /** A Blob kept in a file beside the store, read as it is first used (SwiftData's .externalStorage). */
    public const externalStorage = 'externalStorage';

    /** @var list<string> */
    public readonly array $options;
    /** The name the property had, whose column is renamed to its own. */
    public readonly ?string $originalName;

    /** @param string ...$options Attribute::unique, Attribute::externalStorage, and originalName: by name */
    public function __construct(string ...$options)
    {
        $named = array_filter($options, 'is_string', ARRAY_FILTER_USE_KEY);
        foreach (array_keys($named) as $name) {
            if ($name !== 'originalName') {
                throw new InvalidArgumentException("data: #[Attribute] takes originalName:, not $name:");
            }
        }
        $this->originalName = $named['originalName'] ?? null;
        $this->options = array_values(array_filter($options, 'is_int', ARRAY_FILTER_USE_KEY));
        foreach ($this->options as $o) {
            if ($o !== self::unique && $o !== self::externalStorage) {
                throw new InvalidArgumentException(
                    "data: #[Attribute] takes Attribute::unique or Attribute::externalStorage, not '$o'",
                );
            }
        }
    }
}
