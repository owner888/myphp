<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\Native\iOS;
use MyPHP\RunLoop;

/** @internal One retained WebKit list. The controller retains its own copy on installation. */
final class ContentRuleList
{
    private static int $next = 1;
    /** @var array<string, true> Cache cleanup must finish before another version of the same ID compiles. */
    private static array $busy = [];

    private function __construct(
        public readonly int $handle,
    ) {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw new \LogicException('A WebKit rule handle is local to this process');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('A WebKit rule handle cannot be restored');
    }

    public function __destruct()
    {
        if (isset($this->handle)) {
            iOS::ffi()->myphp_ios_release_rules($this->handle);
        }
    }

    public static function compile(string $id, string $identifier, string $rules): self
    {
        if (str_contains($rules, "\0")) {
            throw new \InvalidArgumentException('WebKit rules cannot contain a NUL byte');
        }
        RunLoop::task();
        while (isset(self::$busy[$id])) {
            RunLoop::await(static fn() => !isset(self::$busy[$id]));
        }
        self::$busy[$id] = true;
        try {
            $ffi = iOS::ffi();
            $list = new self(self::$next++);
            $error = $ffi->new('char*');
            $ffi->myphp_ios_compile_rules($list->handle, $id, $identifier, $rules);
            RunLoop::await(static fn() => $ffi->myphp_ios_poll_rules($list->handle, \FFI::addr($error)) !== 0);
            if (!\FFI::isNull($error)) {
                $message = \FFI::string($error);
                $ffi->myphp_ios_free_string($error);
                throw new \RuntimeException($message);
            }
            return $list;
        } finally {
            unset(self::$busy[$id]);
            RunLoop::completed();
        }
    }
}
