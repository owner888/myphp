<?php

declare(strict_types=1);

namespace MyPHP\Native;

use MyPHP\{App, Logger};
use MyPHP\UI\ViewTrace;

/** @internal Only an explicitly instrumented development CLI loads the host observer. */
final class CpuTrace
{
    public const PREFIX = 'MYPHP_CPU ';
    public const LIMIT = 128, DEPTH = 16, INTERVAL_NS = 1_000_000;

    private static ?self $active = null;
    private static ?string $session = null;

    private function __construct(private readonly int $limit, private readonly ?string $root) {}

    public static function start(bool $region = false): ?array
    {
        $limit = getenv('MYPHP_CPU_TRACE');
        if (!$limit || !App::isDev() || App::isPackaged() || self::$session !== null
            || $region !== (getenv('MYPHP_REPLAY_REGION') === 'cpu')) {
            return null;
        }
        if (!preg_match('/^[1-9][0-9]{0,2}$/D', $limit) || (int) $limit > self::LIMIT) {
            Logger::warn('MYPHP_CPU_TRACE expects 1 to ' . self::LIMIT . ' samples', 'cpu');
            return null;
        }
        if (PHP_SAPI !== 'cli' || phpversion('myphp_cpu') !== '1' || !function_exists('myphp_cpu_start')
            || !function_exists('myphp_cpu_take')) {
            Logger::warn('CPU sampling needs the development CLI probe; see myphp profile --help', 'cpu');
            return null;
        }
        $trace = new self((int) $limit, ViewTrace::root('MYPHP_CPU_SOURCE'));
        $id = bin2hex(random_bytes(8));
        if (!myphp_cpu_start((int) $limit, $trace->root !== null)) {
            Logger::warn('Cannot start thread CPU sampling', 'cpu');
            return null;
        }
        self::$active = $trace;
        App::onQuit($trace->finish(...));
        register_shutdown_function($trace->finish(...));
        self::$session = $id;
        return ['session' => self::$session, 'seq' => 0, 'limit' => $trace->limit];
    }

    public static function finishReplay(): ?array
    {
        return self::$active?->finish();
    }

    private function finish(): ?array
    {
        if (self::$active !== $this) {
            return null;
        }
        self::$active = null;
        $rows = myphp_cpu_take();
        $id = self::$session;
        foreach ($rows as $i => $row) {
            $row['stack'] = array_map($this->frame(...), $row['stack']);
            self::emit($id, ['seq' => $i + 1] + $row);
        }
        self::emit($id, ['end' => count($rows), 'limit' => $this->limit]);
        return ['session' => $id, 'seq' => count($rows), 'limit' => $this->limit];
    }

    private function frame(array $frame): array
    {
        $name = $frame['name'] ?? '{main}';
        if (isset($frame['scope'])) {
            $name = $frame['scope'] . '::' . $name;
        }
        $result = ['name' => self::validName($name) ? $name : '{other}', 'file' => null, 'line' => null];
        if ($this->root !== null && str_starts_with($frame['file'] ?? '', $this->root) && $frame['line'] > 0) {
            $relative = substr($frame['file'], strlen($this->root));
            if (ViewTrace::validPath($relative)) {
                $result['file'] = $relative;
                $result['line'] = $frame['line'];
            }
        }
        return $result;
    }

    public static function validName(string $name): bool
    {
        return strlen($name) <= 96 && (in_array($name, ['{main}', '{closure}', '{other}'], true)
            || preg_match('~^[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*(?:::[A-Za-z_]\w*)?$~D', $name) === 1);
    }

    private static function emit(string $id, array $row): void
    {
        Logger::info(self::PREFIX . json_encode(['v' => 1, 'session' => $id] + $row,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'cpu');
    }
}
