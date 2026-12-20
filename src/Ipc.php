<?php

declare(strict_types=1);

namespace MyPHP;

use Generator;
use JsonException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

/**
 * Bound services: PHP objects whose public methods pages call by
 * "Service.method", with JSON arguments and results, as the reference implementation's Bind.
 * Calls run on the main thread, one at a time, in the order they arrive.
 * A Channel parameter streams values to the page (see Channel); a method
 * returning a Generator streams each yield through its first Channel
 * parameter and replies with the generator's return value, the run loop
 * turning between yields. A generator without a Channel yields only
 * Channel::wait(), for a method whose result comes later (one of the reference implementation's
 * that blocks on its goroutine). "myphp:window.*" calls are the page's
 * window controls (window.myphp.window in the page).
 */
final class Ipc
{
    /** @var array<string, array{object: object, methods: array<string, ReflectionMethod>, doc: string, plugin: bool}> */
    private static array $services = [];
    /** @var array<string, true> the names of the plugins App::use took */
    private static array $plugins = [];

    /** Exposes the public methods of $service under its short class name, or $name. */
    public static function bind(object $service, ?string $name = null): void
    {
        self::add($service, $name, false);
    }

    /** @internal App::use's: notes the plugin used, and binds its service as "plugin:<name>", which the TypeScript client leaves to the plugin's own */
    public static function usePlugin(string $name, ?object $service): void
    {
        if ($service !== null) {
            self::add($service, "plugin:$name", true);
        }
        self::$plugins[$name] = true;
    }

    /** @internal whether App::use took a plugin of this name */
    public static function pluginUsed(string $name): bool
    {
        return isset(self::$plugins[$name]);
    }

    private static function add(object $service, ?string $name, bool $plugin): void
    {
        $rc = new ReflectionClass($service);
        $name ??= $rc->getShortName();
        if (isset(self::$services[$name])) {
            throw new RuntimeException("Ipc: service $name is bound twice");
        }
        $methods = [];
        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->isStatic() || $m->isConstructor() || str_starts_with($m->getName(), '__')) {
                continue;
            }
            $channels = false;
            foreach ($m->getParameters() as $p) {
                $t = $p->getType();
                if ($t instanceof ReflectionNamedType && $t->getName() === Channel::class) {
                    $channels = true;
                    continue;
                }
                if ($t instanceof ReflectionNamedType && $t->getName() === CallContext::class) {
                    continue; // the call's, not the page's
                }
                self::checkType($t, "$name.{$m->getName()}(\${$p->getName()})");
            }
            $rt = $m->getReturnType();
            if (!$rt instanceof ReflectionNamedType || $rt->getName() !== Generator::class) {
                self::checkType($rt, "$name.{$m->getName()}()");
            }
            $methods[$m->getName()] = $m;
        }
        self::$services[$name] = [
            'object' => $service,
            'methods' => $methods,
            'doc' => (string) $rc->getDocComment(),
            'plugin' => $plugin,
        ];
    }

    private static function checkType($type, string $where): void
    {
        if (
            $type instanceof ReflectionNamedType
            && in_array($type->getName(), ['callable', 'Closure', 'resource', 'iterable', 'Generator'], true)
        ) {
            throw new RuntimeException("Ipc: $where uses {$type->getName()}, which JSON cannot carry");
        }
    }

    /** @return array<string, array{object: object, methods: array<string, ReflectionMethod>, doc: string, plugin: bool}> */
    public static function services(): array
    {
        return self::$services;
    }

    /**
     * Handles one message a page posted. Returns the reply to deliver, or
     * null for messages that need none.
     */
    public static function handle(string $raw, string $secret, Page $page): ?array
    {
        try {
            $msg = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return null;
        }
        $t = $msg['t'] ?? null;
        if ($t !== 'call' && $t !== 'chan-close' && $t !== 'chan-ack') {
            return null;
        }
        $id = $msg['id'] ?? 0;
        if (!hash_equals($secret, (string) ($msg['k'] ?? ''))) {
            return (
                $t === 'call'
                    ? ['t' => 'reply', 'id' => $id, 'k' => $secret, 'ok' => false, 'e' => 'rejected: wrong secret']
                    : null
            );
        }
        if ($t === 'call' && $page->isUntrusted()) {
            return self::reply(
                $id,
                $secret,
                null,
                'this page is untrusted (PageOptions::$untrusted) and may not call PHP methods',
            );
        }
        if ($t === 'call' && !$page->isTrusted()) {
            return self::reply(
                $id,
                $secret,
                null,
                'this page is not allowed to call PHP methods (see PageOptions::$trustedOrigins)',
            );
        }
        if ($t === 'chan-close') {
            $page->channel((int) ($msg['c'] ?? 0))?->closedByPage();
            return null;
        }
        if ($t === 'chan-ack') {
            $page->channel((int) ($msg['c'] ?? 0))?->ack((int) ($msg['n'] ?? 0));
            return null;
        }
        $method = (string) ($msg['m'] ?? '');
        $args = array_values($msg['a'] ?? []);
        if (str_starts_with($method, 'myphp:window.')) {
            [$result, $error] = self::windowCall($page->window(), substr($method, strlen('myphp:window.')), $args);
            return self::reply($id, $secret, $result, $error);
        }
        [$service, $name] = array_pad(explode('.', $method, 2), 2, '');
        $m = self::$services[$service]['methods'][$name] ?? null;
        if ($m === null) {
            return self::reply($id, $secret, null, self::notBound($method));
        }
        $channels = [];
        try {
            $args = self::arguments($m, $args, $page->callContext(), function (int $chan) use (
                $page,
                $secret,
                &$channels,
            ): Channel {
                return $channels[] = $page->openChannel($chan, $secret);
            }); // an argument that is no case of its enum fails the call
            $result = $m->invokeArgs(self::$services[$service]['object'], $args);
        } catch (Throwable $e) {
            self::closeAll($channels);
            return self::reply($id, $secret, null, $e->getMessage());
        } finally {
            UI\Reactive\Observer::sync(); // what the call changed of the state native views read shows
        }
        if ($result instanceof Generator) {
            self::pump($result, $channels, $page, $id, $secret);
            return null; // the reply comes when the generator ends
        }
        self::closeAll($channels);
        return self::reply($id, $secret, $result, null);
    }

    /**
     * @internal the arguments of a call of $m: the page's, in order, with a
     * Channel made for each Channel parameter from the id the page passed,
     * and $ctx for a CallContext parameter, for which the page passes none;
     * a null for an optional parameter that takes none is its default (an
     * argument the generated client's caller left out), and the parameters
     * after the last argument take theirs
     * @param list<mixed> $args
     * @param \Closure(int): Channel $channel
     * @return list<mixed>
     */
    public static function arguments(ReflectionMethod $m, array $args, CallContext $ctx, \Closure $channel): array
    {
        $out = [];
        $j = 0;
        foreach ($m->getParameters() as $p) {
            $pt = $p->getType();
            $type = $pt instanceof ReflectionNamedType ? $pt->getName() : '';
            if ($type === CallContext::class) {
                $out[] = $ctx;
            } elseif ($type === Channel::class) {
                $out[] = $channel((int) ($args[$j++] ?? 0));
            } elseif ($p->isVariadic()) {
                array_push($out, ...array_slice($args, $j));
                $j = count($args);
            } elseif ($j < count($args)) {
                $v = $args[$j++];
                if ($v === null && $p->isDefaultValueAvailable() && $pt !== null && !$pt->allowsNull()) {
                    // An optional argument the page left out comes as null (JSON has no undefined): it takes its default, as the reference implementation's
                    // takes the zero value for a null or a missing argument.
                    $out[] = $p->getDefaultValue();
                    continue;
                }
                // A backed enum comes as its value, as it goes: one not among its cases fails the call.
                $out[] =
                    $pt instanceof ReflectionNamedType
                    && !$pt->isBuiltin()
                    && is_subclass_of($type, \BackedEnum::class)
                    && (is_int($v) || is_string($v))
                        ? $type::from($v)
                        : $v;
            } else {
                break; // the defaults of the rest
            }
        }
        return $out;
    }

    /** Why the method a page called is missing. */
    private static function notBound(string $method): string
    {
        if (str_starts_with($method, 'plugin:')) {
            $plugin = explode('.', substr($method, strlen('plugin:')), 2)[0];
            if (!isset(self::$plugins[$plugin])) {
                return "the $plugin plugin is not used: call App::use with it before App::run";
            }
        }
        return "no bound method $method";
    }

    private static function reply(int $id, string $secret, mixed $result, ?string $error): array
    {
        return (
            $error === null
                ? ['t' => 'reply', 'id' => $id, 'k' => $secret, 'ok' => true, 'v' => $result]
                : ['t' => 'reply', 'id' => $id, 'k' => $secret, 'ok' => false, 'e' => $error]
        );
    }

    /** @param list<Channel> $channels */
    private static function closeAll(array $channels): void
    {
        foreach ($channels as $ch) {
            $ch->close();
        }
    }

    /**
     * Runs a generator one yield per run-loop turn: each yield goes to the
     * first channel, waiting while the page is a window behind (the reference implementation's flow
     * control); a Channel::wait() goes on that much later; a channel the
     * page closed is thrown into the generator; the return value is the
     * call's reply. A generator without channels may only wait.
     * @param list<Channel> $channels
     */
    private static function pump(Generator $gen, array $channels, Page $page, int $id, string $secret): void
    {
        $out = $channels[0] ?? null;
        $step = function () use (&$step, $gen, $channels, $out, $page, $id, $secret) {
            try {
                if ($out !== null && $out->isClosed() && $gen->valid()) {
                    $gen->throw(new ChannelClosed("channel {$out->id} is closed"));
                }
                if (!$gen->valid()) {
                    self::closeAll($channels);
                    $page->deliver(self::reply($id, $secret, $gen->getReturn(), null));
                    return;
                }
                $current = $gen->current();
                if ($current instanceof ChannelWait) { // nothing to send yet: go on later
                    $gen->next();
                    App::after($current->seconds, $step);
                    return;
                }
                if ($out === null) {
                    throw new RuntimeException(
                        'Ipc: a generator without a Channel parameter may only yield Channel::wait()',
                    );
                }
                if ($out->full()) { // the page is behind: go on once it took some
                    $out->whenRoom(fn() => App::later($step));
                    return;
                }
                $out->send($current);
                $gen->next();
            } catch (Throwable $e) {
                self::closeAll($channels);
                $page->deliver(self::reply($id, $secret, null, $e->getMessage()));
                return;
            }
            App::later($step);
        };
        App::later($step);
    }

    /** The page's window controls: window.myphp.window.minimize() and friends. */
    private static function windowCall(Window $w, string $name, array $args): array
    {
        try {
            return [
                match ($name) {
                    'Minimize' => $w->minimize(),
                    'Maximize' => $w->maximize(),
                    'Unmaximize' => $w->unmaximize(),
                    'ToggleMaximize' => $w->toggleMaximize(),
                    'IsMaximized' => $w->isMaximized(),
                    'ToggleFullScreen' => $w->toggleFullScreen(),
                    'Close' => $w->close(),
                    'SetTitle' => $w->setTitle((string) ($args[0] ?? '')),
                    default => throw new RuntimeException("no window control $name"),
                },
                null,
            ];
        } catch (Throwable $e) {
            return [null, $e->getMessage()];
        }
    }
}
