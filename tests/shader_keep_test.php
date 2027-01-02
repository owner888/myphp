<?php

// Shader::compile keeps a shader's code where the launcher names a folder for it (MYPHP_CODE_DIR, Android's code cache):
// the next start has the same shader without the compiler. Each start is a process of its own here.
declare(strict_types=1);

namespace MyPHP\Tests;

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/myphp-shader-' . getmypid();
mkdir($dir);
$source = "package main\n\nvar Time float\nvar Tint vec3\n\nfunc Fragment(dst vec4, pos vec2) vec4 {\n\tv := 0.5 + 0.5*sin(pos.x/20+Time)\n\treturn vec4(Tint*v, 1)\n}\n";
file_put_contents("$dir/start.php", '<?php require ' . var_export("$root/src/autoload.php", true) . ';
$s = MyPHP\UI\Shader\Shader::compile(stream_get_contents(STDIN));
$code = $s->code;
echo json_encode(["source" => hash("sha256", $code->source), "lanes" => $code->lanes, "size" => $code->size, "bytes" => bin2hex($code->bytes(range(1, count($code->lanes)))),
    "uniform" => [$s->uniform("Time")::class, $s->uniform("Tint")::class], "compiler" => class_exists("MyPHP\UI\Shader\Compiler\Compiler", false), "log" => MyPHP\Logger::count()]);');
$start = static function (string $src, string $keep) use ($dir): ?array {
    $p = proc_open([PHP_BINARY, '-d', 'ffi.enable=1', "$dir/start.php"], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['MYPHP_CODE_DIR' => $keep] + getenv());
    fwrite($pipes[0], $src);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    proc_close($p);
    return json_decode($out, true) ?? ['failed' => "$out $err"];
};
$kept = static fn(): array => array_values(array_map('basename', glob("$dir/shader-*") ?: []));

$plain = $start($source, '');
same([true, []], [$plain['compiler'] ?? null, $kept()], 'without a folder it is compiled and nothing is kept');
$first = $start($source, $dir);
same([$plain, ['shader-' . hash('sha256', $source)]], [$first, $kept()], 'with one the first start compiles it, to the same, and keeps it');
$second = $start($source, $dir);
same(['compiler' => false] + $first, ['compiler' => false] + $second, 'the next start has the same shader');
same(false, $second['compiler'] ?? null, 'without the compiler');
same(true, $start(str_replace('/20', '/30', $source), $dir)['compiler'] ?? null, 'another source is another shader');
same(2, count($kept()), 'kept beside it');
$file = "$dir/shader-" . hash('sha256', $source);
$whole = (string) file_get_contents($file);
foreach (['cut short' => substr($whole, 0, -5), 'empty' => '', 'with a byte changed' => substr($whole, 0, 60) . chr(ord($whole[60]) ^ 1) . substr($whole, 61)] as $how => $bytes) {
    file_put_contents($file, $bytes);
    same([$first, $whole], [$start($source, $dir), (string) file_get_contents($file)], "a file $how is not trusted: compiled, and kept again");
}
same([true, 1], [($r = $start($source, "$dir/none"))['compiler'] ?? null, $r['log'] ?? null], 'a folder that is gone costs the time and a line in the log');
array_map('unlink', glob("$dir/*"));
rmdir($dir);
