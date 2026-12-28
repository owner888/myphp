<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use MyPHP\Logger;
use ReflectionFunction;
use WeakMap;

/** @internal Per-window, development-only attribution of declarative builder calls. */
final class ViewTrace
{
    // Bound collection even for large lists. Keep each emitted event small enough for device logs.
    private const MAX_SITES = 512;
    public const TOP = 5;
    public const KINDS = ['root', 'Computed', 'ListView', 'TableColumn', 'ScrollViewReader'];

    private WeakMap $sources;
    private array $children = [], $sites = [];
    private int $omitted = 0;

    public function __construct(private readonly string $prefix)
    {
        $this->sources = new WeakMap();
    }

    public static function root(string $variable = 'MYPHP_FRAME_VIEWS'): ?string
    {
        $path = getenv($variable);
        if ($path === false || $path === '') {
            return null;
        }
        $root = realpath($path);
        if ($root === false || !is_dir($root) || dirname($root) === $root) {
            $subsystem = match ($variable) {
                'MYPHP_CPU_SOURCE' => 'cpu',
                'MYPHP_HTTP_SOURCE' => 'http',
                'MYPHP_MEMORY_VIEWS' => 'memory',
                default => 'frames',
            };
            Logger::warn($variable . ' needs an application source directory; source locations disabled', $subsystem);
            return null;
        }
        return $root . DIRECTORY_SEPARATOR;
    }

    public static function validPath(string $file): bool
    {
        return strlen($file) <= 144 && preg_match('~^(?:[\pL\pN_-][\pL\pN_. -]*/)*[\pL\pN_-][\pL\pN_. -]*\.php$~uD', $file) === 1;
    }

    /** Resolve only an app-relative location. Never retain the closure. */
    public function source(Closure $body): array|false
    {
        $ref = new ReflectionFunction($body);
        $file = $ref->getFileName();
        if (!$file || !str_starts_with($file, $this->prefix)) {
            return false;
        }
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($this->prefix)));
        if ($relative === 'app.php' && (\MyPHP\App::isIOS() || \MyPHP\App::isAndroid())) {
            $entry = getenv('MYPHP_FRAME_ENTRY');
            if ($entry !== false) {
                $relative = $entry;
            }
        }
        if (!self::validPath($relative)) {
            return false;
        }
        return ['file' => $relative, 'line' => $ref->getStartLine(), 'endLine' => $ref->getEndLine()];
    }

    private static function name(mixed $result): string
    {
        if ($result instanceof Declarative\Stack) {
            return $result->axis === Node::COLUMN ? 'VStack' : 'HStack';
        }
        if ($result instanceof Declarative\View && str_starts_with($result::class, __NAMESPACE__ . '\\Declarative\\')) {
            $name = substr($result::class, strlen(__NAMESPACE__ . '\\Declarative\\'));
            if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/D', $name)) {
                return $name;
            }
        }
        return 'other';
    }

    /** Time the actual call, not subsequent layout or painting. A throwing builder still unwinds the stack. */
    public function call(string $kind, Closure $body, mixed ...$args): mixed
    {
        $depth = count($this->children);
        $this->children[] = 0;
        $start = hrtime(true);
        try {
            return $result = $body(...$args);
        } finally {
            $elapsed = hrtime(true) - $start;
            $self = $elapsed - array_pop($this->children);
            $source = $this->sources[$body] ?? null;
            if ($source === null) {
                $source = $this->source($body);
                if (count($this->sources) < self::MAX_SITES) {
                    $this->sources[$body] = $source;
                }
            }
            if ($source === false) {
                $this->omitted++;
            } else {
                $view = self::name($result ?? null);
                $key = "$kind:$view:{$source['file']}:{$source['line']}:{$source['endLine']}";
                if (!isset($this->sites[$key]) && count($this->sites) >= self::MAX_SITES) {
                    $this->omitted++;
                } else {
                    $this->sites[$key] ??= $source + [
                        'kind' => $kind, 'view' => $view, 'calls' => 0, 'selfNs' => 0, 'maxNs' => 0,
                    ];
                    $site = &$this->sites[$key];
                    $site['calls']++;
                    $site['selfNs'] += $self;
                    $site['maxNs'] = max($site['maxNs'], $self);
                }
            }
            if ($depth > 0) {
                $this->children[$depth - 1] += hrtime(true) - $start;
            }
        }
    }

    /** Select by total exclusive wall time in this draw, across all passes. */
    public function take(): array
    {
        uasort($this->sites, static fn(array $a, array $b) => $b['selfNs'] <=> $a['selfNs']);
        $hot = [];
        foreach ($this->sites as $site) {
            if (count($hot) < self::TOP) {
                $hot[] = $site;
            } else {
                $this->omitted += $site['calls'];
            }
        }
        $result = ['views' => $hot, 'omittedCalls' => $this->omitted];
        $this->sites = [];
        $this->omitted = 0;
        return $result;
    }
}
