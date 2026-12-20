<?php

declare(strict_types=1);

namespace MyPHP\Data;

/**
 * Sets of properties of a #[Model] whose values together are unique, as
 * SwiftData's #Unique<Person>([\.givenName, \.familyName]): each a list of
 * property names. Inserting a model whose set the store has already updates
 * that row, as #[Attribute(Attribute::unique)] does for one property.
 *
 *     #[Model, Unique(['givenName', 'familyName'])]
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Unique
{
    /** @var list<list<string>> */
    public readonly array $constraints;

    /** @param list<string> ...$constraints */
    public function __construct(array ...$constraints)
    {
        $this->constraints = array_values(array_map(array_values(...), $constraints));
    }
}
