<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\TextState;

/**
 * Persistent editing state for a TextField, searchable() or findNavigator() bar. @internal
 */
final class FieldKept
{
    public TextState $state;

    public function __construct(
        public string $app = '',
        bool $selectAll = false,
    ) {
        $this->state = new TextState($app);
        if ($selectAll) {
            $this->state->selectAll();
        }
    }
}
