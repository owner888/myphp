<?php
declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;

/**
 * How a property of a #[Model] is stored, as SwiftData's @Attribute:
 * #[Attribute(Attribute::unique)] keeps its value unique among the models of
 * the class, and inserting a model of a value the store has already updates
 * that row (an upsert), as SwiftData's does. Being named as SwiftData's, it
 * hides PHP's own #[Attribute] in a file that imports it: declare attribute
 * classes there with #[\Attribute].
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Attribute
{
    /** The value is unique among the models of the class (SwiftData's .unique). */
    public const unique = 'unique';

    /** @var list<string> */
    public readonly array $options;

    public function __construct(string ...$options)
    {
        foreach ($options as $o) {
            if ($o !== self::unique) {
                throw new InvalidArgumentException("data: #[Attribute] takes Attribute::unique, not '$o'");
            }
        }
        $this->options = array_values($options);
    }
}
