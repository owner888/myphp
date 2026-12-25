<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use MyPHP\Platform\iOS\ScheduledTasks;
use MyPHP\Platform\Unsupported;

/** System-scheduled work, distinct from UIApplication's short execution requests. */
final class BGTaskScheduler
{
    /** @var array<string, Closure(BGTask): void> */
    private array $handlers = [];
    /** @var array<int, BGTask> Keyed by delivery, not by the reusable request identifier. */
    private array $running = [];

    private function __construct() {}

    private function __clone() {}

    public static function shared(): self
    {
        static $scheduler = new self();
        return $scheduler;
    }

    /** Register once at startup before App::run(). Only using: null is supported; PHP runs on the app thread. */
    public function register(string $forTaskWithIdentifier, null $using, Closure $launchHandler): bool
    {
        $id = $forTaskWithIdentifier;
        if (!App::isIOS() || App::running() || isset($this->handlers[$id]) || !ScheduledTasks::register($id)) {
            return false;
        }
        if (!$this->handlers) {
            App::onQuit(function (): void {
                foreach ($this->running as $task) {
                    $task->expire();
                }
                $this->handlers = [];
            });
        }
        $this->handlers[$id] = $launchHandler;
        return true;
    }

    /** Replace the pending request for this identifier. A rejection throws. */
    public function submit(BGTaskRequest $taskRequest): void
    {
        if (!App::isIOS()) {
            throw new Unsupported('BGTaskScheduler requires iOS or iPadOS');
        }
        if (!isset($this->handlers[$taskRequest->identifier])) {
            throw new \LogicException('Register a launch handler before submitting a background task');
        }
        ScheduledTasks::submit($taskRequest);
    }

    /** Cancel pending work only. Already delivered tasks must still report completion. */
    public function cancel(string $taskRequestWithIdentifier): void
    {
        if (!App::isIOS()) {
            throw new Unsupported('BGTaskScheduler requires iOS or iPadOS');
        }
        ScheduledTasks::cancel($taskRequestWithIdentifier);
    }

    public function cancelAllTaskRequests(): void
    {
        if (!App::isIOS()) {
            throw new Unsupported('BGTaskScheduler requires iOS or iPadOS');
        }
        ScheduledTasks::cancel(null);
    }

    /** @internal The platform owns the token and receives exactly one result. */
    public function launch(int $token, string $id, bool $processing, Closure $complete): void
    {
        if (isset($this->running[$token])) {
            return;
        }
        $handler = $this->handlers[$id] ?? null;
        if ($handler === null) {
            $complete(false);
            return;
        }
        $finish = static function (bool $success) use ($token, $complete): void {
            unset(self::shared()->running[$token]);
            $complete($success);
        };
        $task = $this->running[$token] = $processing
            ? new BGProcessingTask($id, $finish)
            : new BGAppRefreshTask($id, $finish);
        App::go(static function () use ($task, $handler): void {
            try {
                $handler($task);
            } catch (\Throwable $e) {
                $task->setTaskCompleted(success: false);
                Logger::error((string) $e, 'background');
            }
        });
    }

    /** @internal */
    public function expire(int $token): void
    {
        ($this->running[$token] ?? null)?->expire();
    }
}
