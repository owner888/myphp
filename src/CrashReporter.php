<?php
declare(strict_types=1);

namespace MyPHP;

use MyPHP\Native\{Bundle, CrashQueue, CrashReportData};
use Throwable;

/** Opt-in crash capture and next-launch upload. No PHP runs in native signal handlers. */
final class CrashReporter
{
    private static ?self $active = null;
    private string $reserve = '';
    private bool $recorded = false, $uploading = false, $exceptionSeen = false;
    private mixed $marker = null;
    private mixed $previousExceptionHandler = null;

    private function __construct(private readonly CrashReporterOptions $options, private readonly CrashQueue $queue, private readonly array $session) {}

    /** Call after setting the app identity and before App::run to capture native startup failures. */
    public static function start(CrashReporterOptions $options = new CrashReporterOptions): void
    {
        if (!$options->enabled || self::$active !== null || getenv('MYPHP_GENERATE')) { return; }
        try {
            $app = ['name' => CrashReportData::label(App::name(), 64) ?: 'MyPHP App',
                'package' => CrashReportData::label(Bundle::info('CFBundleIdentifier') ?? '', 128) ?: 'myphp.dev',
                'version' => CrashReportData::label(App::version(), 32),
                'build' => CrashReportData::label(Bundle::info('CFBundleVersion') ?? '', 32),
                'git' => preg_match('/\A[a-fA-F0-9]{7,64}\z/D', $options->appGit) ? strtolower($options->appGit) : '',
                'framework' => CrashReportData::label(Bundle::info('MyPHPFrameworkVersion') ?? App::VERSION, 64),
                'engine' => CrashReportData::label(Bundle::info('MyPHPChromiumVersion') ?? '', 128),
                'php' => CrashReportData::label(PHP_VERSION, 32)];
            $session = ['id' => bin2hex(random_bytes(16)), 'pid' => getmypid(), 'started' => time(),
                'executable' => CrashReportData::label(Bundle::info('CFBundleExecutable') ?? '', 128), 'app' => $app,
                'device' => ['platform' => CrashReportData::label(PHP_OS_FAMILY, 32), 'os' => CrashReportData::label(php_uname('r'), 64), 'arch' => CrashReportData::label(php_uname('m'), 32)]];
            $queue = new CrashQueue(App::path(PathName::Cache) . '/CrashReporter');
            $diagnostics = PHP_OS_FAMILY === 'Darwin' && Bundle::path() !== null ? App::path(PathName::Home) . '/Library/Logs/DiagnosticReports' : null;
            $queue->recover($diagnostics, $app['package']);
            $instance = new self($options, $queue, $session);
            $instance->marker = $queue->begin($session);
            self::$active = $instance;
            $instance->reserve = str_repeat(' ', 131072); // emergency allocation for PHP OOM shutdown
            $instance->previousExceptionHandler = set_exception_handler($instance->exception(...));
            register_shutdown_function($instance->shutdown(...));
            if ($options->upload) { App::whenReady(static fn() => self::flush()); }
        } catch (Throwable $e) { Logger::warn('Crash reporter initialization failed; capture not guaranteed', 'crash'); }
    }

    private function exception(Throwable $error): void
    {
        $this->exceptionSeen = true;
        $this->reserve = '';
        try { $this->recorded = $this->queue->store(CrashReportData::exception($this->session, $error)); }
        catch (Throwable $e) { /* keep run marker for next launch */ }
        if ($this->previousExceptionHandler !== null) { ($this->previousExceptionHandler)($error); return; }
        // Keep uncaught-exception exit semantics without exposing the raw
        // exception message or its arguments to the upload pipeline.
        try { Logger::fault('Uncaught ' . CrashReportData::symbol(get_class($error)) . ' at line ' . $error->getLine(), 'crash'); } catch (Throwable $e) {}
        exit(255);
    }

    private function shutdown(): void
    {
        $this->reserve = '';
        if (!is_resource($this->marker)) { return; }
        try {
            $last = error_get_last();
            $report = $last === null ? null : CrashReportData::fatal($this->session, $last);
            if (!$this->recorded && $report !== null) { $this->recorded = $this->queue->store($report); }
            // Native crashes never run this callback. If recording fails,
            // retain the marker so recovery reports an unclean exit.
            if ($this->recorded || ($report === null && !$this->exceptionSeen)) { $this->queue->finish($this->session['id'], $this->marker); $this->marker = null; }
        } catch (Throwable $e) { /* reporting must not prevent app shutdown */ }
    }

    /** Local sanitized reports waiting for upload; applications may show this in privacy settings. */
    public static function pendingCount(): int { return self::$active === null ? 0 : count(self::$active->queue->reports()); }

    /** Delete queued reports without uploading (not the live session marker). */
    public static function discardPending(): void
    {
        $self = self::$active;
        if ($self === null || $self->uploading) { return; }
        foreach ($self->queue->reports() as $file) { @unlink($file); }
    }

    /** Retry up to eight retained records; no redirects, delete only a matching ACK. */
    public static function flush(): void
    {
        $self = self::$active;
        if ($self === null || !$self->options->upload || $self->uploading) { return; }
        $self->uploading = true;
        try {
            $token = ($self->options->token)();
            if (!is_string($token) || strlen($token) < 32 || strlen($token) > 512 || !preg_match('/\A[A-Za-z0-9._~-]+\z/D', $token)) { Logger::warn('Crash upload token unavailable', 'crash'); return; }
            foreach (array_slice($self->queue->reports(), 0, 8) as $file) {
                $raw = @file_get_contents($file, false, null, 0, CrashQueue::MAX_REPORT_BYTES + 1);
                if (!is_string($raw) || strlen($raw) > CrashQueue::MAX_REPORT_BYTES) { continue; }
                $report = json_decode($raw, true);
                $id = $report['id'] ?? null;
                if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D', $id) || basename($file) !== 'report-' . $id . '.json' || ($report['app']['package'] ?? null) !== $self->session['app']['package']) { continue; }
                try {
                    $response = Http::send('POST', $self->options->endpoint, ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
                        $raw, 10.0, 'https', 'MyPHP CrashReporter', 'crash', followRedirects: false);
                    if (!$response->ok() || !$self->queue->acknowledge($file, $response->json())) { break; }
                } catch (Throwable $e) { Logger::debug('Crash upload deferred', 'crash'); break; }
            }
        } catch (Throwable $e) { Logger::debug('Crash upload deferred', 'crash'); }
        finally { $self->uploading = false; }
    }
}
