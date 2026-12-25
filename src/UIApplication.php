<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use MyPHP\Native\BackgroundTasks;

/** Short, process-local execution time for finishing work already in progress. */
final class UIApplication
{
    private function __construct() {}

    private function __clone() {}

    public static function shared(): self
    {
        static $app = new self();
        return $app;
    }

    /** Estimated seconds, not a deadline. PHP_FLOAT_MAX when no limit is reported. */
    public float $backgroundTimeRemaining {
        get => BackgroundTasks::remaining();
    }

    /** Request time, not a worker. Always pair a valid identifier with endBackgroundTask. */
    public function beginBackgroundTask(
        ?string $withName = null,
        ?Closure $expirationHandler = null,
    ): UIBackgroundTaskIdentifier {
        return BackgroundTasks::begin($withName, $expirationHandler);
    }

    public function endBackgroundTask(UIBackgroundTaskIdentifier $identifier): void
    {
        BackgroundTasks::end($identifier->rawValue);
    }
}
