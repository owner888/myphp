<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** Outcome of a named store operation, not the app's display metadata.
 * A deleteIdentity request can be applied to the app's catalog only when
 * completed is true; acknowledge the token after its catalog is saved. */
final readonly class NamedProfileResetResult
{
    public function __construct(
        public string $id,
        public string $token,
        public bool $deleteIdentity,
        public bool $completed,
    ) {
        if (!Profile::validId($id) || !Profile::validId($token)) {
            throw new \InvalidArgumentException('Invalid named profile reset identity');
        }
    }

    public function complete(): self
    {
        return new self($this->id, $this->token, $this->deleteIdentity, true);
    }
}
