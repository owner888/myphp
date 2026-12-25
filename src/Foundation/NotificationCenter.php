<?php

declare(strict_types=1);

namespace MyPHP\Foundation;

use Closure;
use WeakReference;

/** Synchronous, in-process notifications on the app's UI loop. */
final class NotificationCenter
{
    private array $observers = [];

    public static function default(): self
    {
        static $center = new self();
        return $center;
    }

    public function publisher(string $for, ?object $object = null): NotificationPublisher
    {
        return new NotificationPublisher($this, $for, $object);
    }

    /** Observe a name and optional sender by identity. Retain the returned token for removeObserver. */
    public function addObserver(?string $forName, ?object $object = null, null $queue = null, ?Closure $using = null): object
    {
        if ($using === null) {
            throw new \InvalidArgumentException('A notification observer needs a callback');
        }
        $token = new \stdClass();
        $this->observers[spl_object_id($token)] = [$token, $forName, $object ? WeakReference::create($object) : null, $using];
        return $token;
    }

    public function removeObserver(object $observer): void
    {
        unset($this->observers[spl_object_id($observer)]);
    }

    public function post(string $name, ?object $object = null, ?array $userInfo = null): void
    {
        $note = null;
        foreach ($this->observers as $id => [, $filter, $sender, $action]) {
            if ($sender !== null && $sender->get() === null) {
                unset($this->observers[$id]);
                continue;
            }
            if (isset($this->observers[$id]) && ($filter === null || $filter === $name)
                && ($sender === null || $sender->get() === $object)) {
                $action($note ??= new Notification($name, $object, $userInfo));
            }
        }
    }
}
