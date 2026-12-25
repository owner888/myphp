<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;

/** A single system delivery. Complete it even when the operation fails. */
abstract class BGTask
{
    public ?Closure $expirationHandler = null;

    /** @internal Only the scheduler creates a delivery. */
    final public function __construct(public readonly string $identifier, private ?Closure $complete) {}

    private function __clone() {}

    final public function setTaskCompleted(bool $success): void
    {
        $complete = $this->complete;
        $this->complete = $this->expirationHandler = null;
        $complete?->__invoke($success);
    }

    /** @internal */
    final public function expire(): void
    {
        $handler = $this->expirationHandler;
        $this->expirationHandler = null;
        try {
            $handler?->__invoke();
        } catch (\Throwable $e) {
            Logger::error((string) $e, 'background');
        } finally {
            $this->setTaskCompleted(success: false);
        }
    }
}
