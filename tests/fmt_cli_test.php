<?php

// myphp fmt (alias: format): formats PHP files with mago, respects project mago.toml,
// preserves file permissions, and supports --check, --diff, --stdin and error cases.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\Cmd;

$bin = realpath(__DIR__ . '/../bin/myphp');
check(is_string($bin) && is_file($bin), 'bin/myphp exists');

$run = static function (array $args, ?string $cwd = null, ?string $stdin = null) use ($bin): array {
    $spec = [
        0 => $stdin === null ? ['file', Cmd::NULL, 'r'] : ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $p = proc_open([PHP_BINARY, $bin, ...$args], $spec, $pipes, $cwd);
    if (!is_resource($p)) {
        return [-1, '', 'proc_open failed'];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), (string) $out, (string) $err];
};

// Help works for both fmt and format alias.
[$code, $out] = $run(['fmt', '-h']);
same(0, $code, 'myphp fmt -h exits 0');
check(str_contains($out, 'Usage: myphp fmt'), 'myphp fmt -h prints usage');
[$code, $out] = $run(['format', '-h']);
same(0, $code, 'myphp format -h exits 0');
check(str_contains($out, '--check'), 'myphp format -h prints flags');

// Error cases: unknown flag and missing path.
[$code, , $err] = $run(['fmt', '--no-such-flag']);
same(1, $code, 'unknown flag fails with exit 1');
check(str_contains($err, 'unknown flag'), 'unknown flag explains the error');

[$code, , $err] = $run(['fmt', '/nonexistent/myphp-fmt-missing.php']);
same(1, $code, 'missing path fails with exit 1');
check(str_contains($err, 'path not found'), 'missing path explains the error');

// Formatting tests run when mago is already available (PATH or MYPHP_MAGO or ~/.myphp cache);
// tests never hit the network if mago is absent in an offline environment.
$hasMago = Cmd::look('mago') !== '' || (string) getenv('MYPHP_MAGO') !== '' && is_file((string) getenv('MYPHP_MAGO'));
if ($hasMago) {
    $tmp = sys_get_temp_dir() . '/myphp-fmt-test-' . bin2hex(random_bytes(6));
    mkdir($tmp . '/sub', 0755, true);
    try {
        // 1. Format relative file with PHP 8.5 property hooks + declarative view, preserving 0755 permissions.
        $file = "$tmp/sub/sample.php";
        $raw = "<?php\ndeclare(strict_types=1);\nfinal class Demo { public ?string \$x=null { set { \$this->x=\$value; } } public function view(): mixed { return VStack(spacing: 8)(Text(\"hi\")->padding(4), Spacer())->frame(width: 200); } }\n";
        file_put_contents($file, $raw);
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($file, 0755);
        }

        [$code] = $run(['fmt', '--check', 'sub/sample.php'], $tmp);
        check($code !== 0, 'myphp fmt --check returns non-zero on unformatted relative file');
        same($raw, file_get_contents($file), '--check does not modify the file');

        [$code, $diffOut] = $run(['fmt', '--diff', 'sub/sample.php'], $tmp);
        check(
            $code !== 0 && str_contains($diffOut, '--- original'),
            'myphp fmt --diff prints diff and exits non-zero when unformatted',
        );
        same($raw, file_get_contents($file), '--diff does not modify the file');

        [$code] = $run(['fmt', 'sub/sample.php'], $tmp);
        same(0, $code, 'myphp fmt formats relative file cleanly');
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $file);
            same(0755, fileperms($file) & 0777, 'myphp fmt preserves executable file permissions');
        }
        [$lintCode] = Cmd::output([PHP_BINARY, '-l', $file]);
        same(0, $lintCode, 'formatted PHP 8.5 property hook + declarative view passes php -l');

        [$code] = $run(['fmt', '--check', 'sub/sample.php'], $tmp);
        same(0, $code, 'myphp fmt --check exits 0 once formatted');

        // 2. --stdin formats from stdin to stdout.
        [$code, $formatted] = $run(['fmt', '--stdin'], $tmp, "<?php \$a=1+2;\n");
        same(0, $code, 'myphp fmt --stdin exits 0');
        same("<?php\n\n\$a = 1 + 2;\n", $formatted, 'myphp fmt --stdin writes formatted PHP to stdout');

        // 2b. Default config preserves PHP group use imports (expand-use-groups = false).
        [$code, $grouped] = $run(
            ['fmt', '--stdin'],
            $tmp,
            "<?php\nuse MyPHP\\UI\\Declarative\\{AnyTransition, ColorValue, StrokeStyle, View};\n",
        );
        same(0, $code, 'myphp fmt --stdin preserves group use');
        check(
            str_contains($grouped, 'use MyPHP\UI\Declarative\{AnyTransition, ColorValue, StrokeStyle, View};'),
            'myphp fmt keeps PHP group use imports by default',
        );

        // 3. Project mago.toml is respected automatically.
        file_put_contents("$tmp/mago.toml", "php-version = \"8.5.0\"\n\n[formatter]\nsingle-quote = false\n");
        $dqFile = "$tmp/sub/quotes.php";
        file_put_contents($dqFile, "<?php\n\$s = 'hello';\n");
        [$code] = $run(['fmt', 'sub/quotes.php'], $tmp);
        same(0, $code, 'myphp fmt succeeds with project mago.toml');
        check(
            str_contains((string) file_get_contents($dqFile), '"hello"'),
            'myphp fmt respects project mago.toml single-quote = false',
        );
    } finally {
        @unlink("$tmp/sub/sample.php");
        @unlink("$tmp/sub/quotes.php");
        @unlink("$tmp/mago.toml");
        @rmdir("$tmp/sub");
        @rmdir($tmp);
    }
}
