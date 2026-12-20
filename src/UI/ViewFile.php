<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use MyPHP\App;
use MyPHP\Logger;
use MyPHP\Window;
use PhpToken;

/**
 * A file that returns a view (`return function (Context $c, …): void
 * { … };`), loaded bound to a state: in it, and in the closures it makes,
 * `$this` is the state, private members and `self::` included. In
 * development (App::isDev) it loads again when `myphp run` or `myphp dev`
 * say it changed (a hot reload: r, or a save), the state kept. A file that
 * declares a named class, function, interface, trait or enum cannot be
 * loaded twice: its change is said in the log and waits for a restart (R);
 * a file that fails to load keeps the view it had, the error in the log.
 * Content::file() is a window's; a Router's table of pages takes them too.
 */
final class ViewFile
{
    /** The view as the file last loaded. */
    private Closure $loaded;

    /** @var \WeakMap<object, array<string, self>>|null the files loaded bound to a state, by path: gone with the state */
    private static ?\WeakMap $bound = null;
    /** @var array<string, self> the files loaded bound to nothing, by path */
    private static array $unbound = [];
    /** The hot reload's request (hotReloadFile()) as last seen: its time and size. */
    private static string $seen = '';
    private static bool $watching = false;

    private function __construct(
        public readonly string $path,
        private readonly ?object $state,
    ) {
        $this->loaded = $this->load();
    }

    /** The file at $path bound to $state, loaded the first time it is asked for, the same after. */
    public static function of(string $path, ?object $state = null): self
    {
        $real = str_starts_with($path, 'phar://') ? (is_file($path) ? $path : false) : realpath($path);
        if ($real === false && is_file($path)) {
            $real = self::cleanPath($path);
        }
        if ($real === false) {
            throw new \InvalidArgumentException("myphp: no view file $path");
        }
        if ($state === null) {
            return self::$unbound[$real] ??= self::made($real, null);
        }
        self::$bound ??= new \WeakMap();
        $files = self::$bound[$state] ?? [];
        if (!isset($files[$real])) {
            $files[$real] = self::made($real, $state);
            self::$bound[$state] = $files;
        }
        return $files[$real];
    }

    /** Normalized path when $path comes from a read-only native app image (libapp.so / embedded section) where realpath() sees no disk inode. */
    private static function cleanPath(string $path): string
    {
        $abs = \MyPHP\Native\Paths::absolute($path);
        $parts = [];
        foreach (explode('/', strtr($abs, [chr(92) => '/'])) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
            } else {
                $parts[] = $seg;
            }
        }
        return (str_starts_with($abs, '/') ? '/' : '') . implode('/', $parts);
    }

    private static function made(string $path, ?object $state): self
    {
        $file = new self($path, $state);
        self::watch();
        return $file;
    }

    /** @return list<self> the files loaded */
    private static function all(): array
    {
        $all = array_values(self::$unbound);
        foreach (self::$bound ?? [] as $files) {
            array_push($all, ...array_values($files));
        }
        return $all;
    }

    /** The view as the file last loaded. */
    public function view(): Closure
    {
        return $this->loaded;
    }

    /** The file's view, run in $state's scope. */
    private function load(): Closure
    {
        require_once __DIR__ . '/Declarative/functions.php'; // VStack, Text, Button…: global, as SwiftUI's need no import
        $path = $this->path;
        $require = static fn(): mixed => require $path;
        if ($this->state !== null) {
            $scope = new \ReflectionClass($this->state)->isInternal() ? null : $this->state::class; // a stdClass (object) [...]: $this alone, as PHP binds no closure to an internal class's scope
            $require = Closure::bind(
                function () use ($path): mixed {
                    return require $path;
                },
                $this->state,
                $scope,
            );
        }
        $view = $require();
        if (!$view instanceof Closure) {
            throw new \UnexpectedValueException(
                "myphp: $path returns "
                . get_debug_type($view)
                . ', not a view: return function (Context $c): void { … };',
            );
        }
        return $view;
    }

    /** Reload one bound view. On failure the previously loaded view stays in place. */
    private function reload(): string
    {
        $source = @file_get_contents($this->path);
        if ($source === false) {
            Logger::error(basename($this->path) . ' cannot be read, the view stays as it was', 'ui');
            return 'rejected';
        }
        $declared = self::declared($source);
        if ($declared !== []) {
            Logger::warn(
                basename($this->path)
                . ' declares '
                . implode(', ', $declared)
                . ': PHP cannot load it twice, so the change waits for a restart (R); keep the view a file of closures',
                'ui',
            );
            return 'restart';
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
        Reactive\Observer::forgetFile($this->path); // its closures' dependencies parsed from the new source, not the one it replaced
        try {
            $this->loaded = $this->load();
            return 'applied';
        } catch (\Throwable $e) {
            Logger::error(
                basename($this->path)
                . ' did not load, the view stays as it was: '
                . $e->getMessage()
                . ' ('
                . basename($e->getFile())
                . ':'
                . $e->getLine()
                . ')',
                'ui',
            );
            return 'rejected';
        }
    }

    /**
     * The named classes, interfaces, traits, enums and functions $code
     * declares at its top level, which a second require would declare again
     * (anonymous classes and closures are not). @internal
     * @return list<string>
     */
    public static function declared(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            fn(PhpToken $t) => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $out = [];
        $depth = 0;
        foreach ($tokens as $i => $t) {
            if ($t->id === 123 || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
                continue;
            } // {, not a { inside a string
            if ($t->id === 125) {
                $depth--;
                continue;
            }
            if ($depth > 0 || !$t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION])) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($t->is(T_FUNCTION) && $next?->text === '&') {
                $next = $tokens[$i + 2] ?? null;
            }
            if (
                $next !== null
                && $next->is(T_STRING)
                && ($tokens[$i - 1] ?? null)?->is([T_NEW, T_DOUBLE_COLON]) !== true
            ) {
                $out[] = strtolower($t->text) . ' ' . $next->text;
            }
        }
        return $out;
    }

    /**
     * The file through which `myphp run` and `myphp dev` ask for a hot
     * reload: MYPHP_HOT_RELOAD (which `myphp dev` sets, and the phones'
     * launchers, beside app.php), or .myphp-reload beside the script PHP
     * runs. Its lines are the changed files, absolute or from its own
     * directory, or * for every view of a file; a line of # a comment, as
     * the time of the request. Desktop requests with a `# request <id>` line
     * receive a JSON result at the same path with `.result` appended. @internal
     */
    public static function hotReloadFile(): string
    {
        $env = (string) getenv('MYPHP_HOT_RELOAD');
        return $env !== ''
            ? $env
            : dirname((string) (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: getcwd() . '/.'))
            . '/.myphp-reload';
    }

    /** The directory the hot reload's relative lines start from: its file's. */
    private static function root(): string
    {
        return dirname(self::hotReloadFile());
    }

    /** In development, looks at the hot reload's file three times a second, from when the app is ready. @internal */
    public static function watch(): void
    {
        if (self::$watching || !App::isDev()) {
            return;
        }
        self::$watching = true;
        // A desktop session removes old requests at launch. Accept one sent during startup.
        if (getenv('MYPHP_HOT_RELOAD_ACK') !== '1') {
            $file = self::hotReloadFile();
            clearstatcache(true, $file);
            self::$seen = hash('xxh3', (string) @file_get_contents($file));
        }
        $tick = null;
        $tick = static function () use (&$tick): void {
            self::check();
            App::after(0.3, $tick);
        };
        App::whenReady(static fn() => App::after(0.3, $tick));
    }

    /** Loads again the views of the files the hot reload's file names, if it changed, and draws the windows; says which other files changed, which a restart takes. @internal */
    public static function check(): void
    {
        $trigger = self::hotReloadFile();
        clearstatcache(true, $trigger);
        $data = is_file($trigger) ? @file_get_contents($trigger) : false;
        if ($data === false || $data === '' || ($stamp = hash('xxh3', $data)) === self::$seen) {
            return;
        }
        self::$seen = $stamp;
        $root = self::root();
        $changed = [];
        $all = false;
        $request = null;
        foreach (explode("\n", $data) as $line) {
            $line = rtrim($line, "\r");
            if (preg_match('/^# request ([a-f0-9]{16})$/D', $line, $match) === 1) {
                $request = $match[1];
            }
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if ($line === '*') {
                $all = true;
                continue;
            } // r with nothing changed: every view of a file
            $p = \MyPHP\Native\Paths::absolute($line, $root);
            $changed[realpath($p) ?: $p] = $line;
        }
        $loaded = $rejected = $restart = $views = [];
        foreach (self::all() as $file) {
            $path = $file->path;
            $views[$path] = true;
            if (!$all && !isset($changed[$path])) {
                continue;
            }
            match ($file->reload()) {
                'applied' => $loaded[$path] = true,
                'rejected' => $rejected[$path] = true,
                'restart' => $restart[$path] = true,
            };
        }
        $others = array_values(array_diff_key($changed, $views));
        if ($loaded !== []) {
            Logger::info('hot reload: ' . implode(', ', array_map('basename', array_keys($loaded))), 'ui');
            foreach (Window::all() as $w) {
                $w->invalidate();
            }
        }
        if ($others !== []) {
            Logger::warn(
                'changed outside the views of files (ViewFile): '
                . implode(', ', array_slice($others, 0, 3))
                . (count($others) > 3 ? ' and ' . (count($others) - 3) . ' more' : '')
                . '; a restart (R) takes them',
                'ui',
            );
        }
        if ($request !== null) {
            $result = json_encode([
                'id' => $request,
                'applied' => array_keys(array_diff_key($loaded, $rejected, $restart)),
                'rejected' => array_keys($rejected),
                'restart' => array_values(array_unique([...array_keys($restart), ...$others])),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $tmp = "$trigger.result.tmp";
            if (@file_put_contents($tmp, $result) !== strlen($result) || !@rename($tmp, "$trigger.result")) {
                @unlink($tmp);
                Logger::warn('could not confirm the hot reload to myphp dev', 'ui');
            }
        }
    }
}
