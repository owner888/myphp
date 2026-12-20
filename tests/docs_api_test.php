<?php

// Every ```php block of the public guides, the bundled Skill and the
// Chinese website docs is read against the API that ships: the classes,
// static methods, constants and constructor arguments it names exist, with
// the arguments it passes, and the calls its chains make on what those
// return. docs_examples_test.php runs the blocks it can; this one reads the
// ones that need a window or the app's run loop as well, which is where an
// older API hides. A block's own classes and functions are the app's, and
// APP_CLASSES names those the pages document without declaring.
declare(strict_types=1);

namespace MyPHP\Tests;

require_once dirname(__DIR__) . '/src/autoload.php';

/** A name the pages give a class they document from elsewhere: the accessors `myphp generate` writes into an app's catalogs. */
const DOC_APP_CLASSES = ['Locales'];

/** @return list<string> the guide pages, the Skill's own and, when the checkout is beside this one, the website's Chinese docs */
function docApiPages(): array
{
    $root = dirname(__DIR__);
    $pages = [];
    foreach (["$root/docs", "$root/bin/skills/myphp-app"] as $dir) {
        foreach (glob("$dir/*.md") ?: [] as $page) {
            if (basename($page) === 'architecture.md' || basename($page) === 'native-architecture.md') {
                continue;
            }
            $pages[] = $page;
        }
        foreach (glob("$dir/*/*.md") ?: [] as $page) {
            if (str_contains($page, '/references/api/')) {
                continue; // generated from the source, and api_reference_test.php checks it is current
            }
            $pages[] = $page;
        }
    }
    $pages[] = "$root/README.md";
    $zh = dirname($root) . '/agc-server/app/Views/myphp/docs/zh-cn';
    foreach (glob("$zh/*.md") ?: [] as $page) {
        if (!in_array(basename($page), ['architecture.md', 'manual-checks.md', 'upstream-deviations.md'], true)) {
            $pages[] = $page;
        }
    }
    foreach (glob("$zh/*/*.md") ?: [] as $page) {
        $pages[] = $page;
    }
    return $pages;
}

/** The framework's classes by short name, as the pages name them. @return array<string, list<\ReflectionClass<object>>> */
function docApiClasses(): array
{
    $root = dirname(__DIR__) . '/src';
    $map = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || !ctype_upper($file->getBasename()[0])) {
            continue;
        }
        $name = 'MyPHP\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
        if (!class_exists($name) && !interface_exists($name) && !enum_exists($name) && !trait_exists($name)) {
            continue;
        }
        $map[new \ReflectionClass($name)->getShortName()][] = new \ReflectionClass($name);
    }
    foreach (array_merge(get_declared_classes(), get_declared_interfaces()) as $name) {
        if (!str_contains($name, '\\')) {
            $map[$name][] = new \ReflectionClass($name);
        }
    }
    return $map;
}

/** The global views of functions.php, by lower-case name. @return array<string, \ReflectionFunction> */
function docApiViews(): array
{
    $views = [];
    foreach (get_defined_functions()['user'] as $name) {
        $fn = new \ReflectionFunction($name);
        if (str_contains((string) $fn->getFileName(), '/UI/Declarative/')) {
            $views[strtolower($name)] = $fn;
        }
    }
    return $views;
}

/** The tokens of $code, comments and whitespace left out. @return list<\PhpToken> */
function docApiTokens(string $code): array
{
    $tokens = \PhpToken::tokenize('<?php ' . preg_replace('/^\s*<\?php\s*/', '', $code));
    return array_values(array_filter(
        $tokens,
        static fn(\PhpToken $t): bool => !in_array(
            $t->id,
            [T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE],
            true,
        ),
    ));
}

/** The index of the parenthesis closing the one at $start. */
function docApiEnd(array $t, int $start): int
{
    $depth = 0;
    for ($i = $start, $n = count($t); $i < $n; $i++) {
        if (in_array($t[$i]->id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            continue;
        }
        if ($t[$i]->text === '(') {
            $depth++;
        } elseif ($t[$i]->text === ')' && --$depth === 0) {
            return $i;
        }
    }
    return $start;
}

/** The arguments of the call whose parenthesis is at $start, each a list of tokens. @return list<list<\PhpToken>> */
function docApiArgs(array $t, int $start): array
{
    $args = [];
    $arg = [];
    $depth = 0;
    for ($i = $start + 1, $n = count($t); $i < $n; $i++) {
        $token = $t[$i];
        if (in_array($token->id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $arg[] = $token;
            continue;
        }
        if ($depth === 0 && ($token->text === ',' || $token->text === ')')) {
            if ($arg !== []) {
                $args[] = $arg;
            }
            $arg = [];
            if ($token->text === ')') {
                return $args;
            }
            continue;
        }
        if (in_array($token->text, ['(', '[', '{', '#[', '${'], true)) {
            $depth++;
        } elseif (in_array($token->text, [')', ']', '}'], true)) {
            $depth--;
        }
        $arg[] = $token;
    }
    return $args;
}

/** What is wrong with passing $args to $fn, or []. @param list<list<\PhpToken>> $args @return list<string> */
function docApiArgsError(\ReflectionFunctionAbstract $fn, array $args): array
{
    $params = $fn->getParameters();
    $names = array_map(static fn(\ReflectionParameter $p): string => $p->name, $params);
    $variadic = $fn->isVariadic();
    $errors = [];
    $named = [];
    $positional = 0;
    foreach ($args as $arg) {
        if (($arg[0]->id ?? 0) === T_ELLIPSIS) {
            return []; // an unpacked list: what it holds is not read here
        }
        if (($arg[1]->text ?? '') === ':' && ($arg[0]->id ?? 0) === T_STRING) {
            $named[] = $arg[0]->text;
            if (!$variadic && !in_array($arg[0]->text, $names, true)) {
                $errors[] = 'no argument ' . $arg[0]->text . '()';
            }
            continue;
        }
        $positional++;
    }
    if (!$variadic && $positional > count($params)) {
        $errors[] = "$positional arguments, at most " . count($params);
    }
    foreach (array_slice($params, $positional) as $param) {
        if (!$param->isOptional() && !in_array($param->name, $named, true)) {
            $errors[] = 'missing ' . $param->name;
        }
    }
    return $errors;
}

/** The class a call returns, to read what is called on it next. */
function docApiReturns(\ReflectionFunctionAbstract $fn, ?\ReflectionClass $owner = null): ?\ReflectionClass
{
    $type = $fn->getReturnType();
    if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
        return null;
    }
    $name = $type->getName();
    if (in_array($name, ['self', 'static'], true)) {
        return $owner;
    }
    try {
        return new \ReflectionClass($name);
    } catch (\Throwable) {
        return null;
    }
}

/** Reads a chain (`->m(…)->n(…)`) on $class from $i, adding what is wrong to $errors. */
function docApiChain(array $t, int $i, ?\ReflectionClass $class, string $where, array &$errors): void
{
    for ($n = count($t); $class !== null && $i < $n;) {
        if ($t[$i]->text === '(') {
            $i = docApiEnd($t, $i) + 1;
            continue;
        }
        if (!in_array($t[$i]->text, ['->', '?->'], true) || ($t[$i + 2]->text ?? '') !== '(') {
            return;
        }
        $method = $t[$i + 1]->text;
        if (!$class->hasMethod($method) || !$class->getMethod($method)->isPublic()) {
            $errors[] = "$where {$class->getShortName()}->{$method}(): no such method";
            return;
        }
        $m = $class->getMethod($method);
        foreach (docApiArgsError($m, docApiArgs($t, $i + 2)) as $why) {
            $errors[] = "$where {$class->getShortName()}->{$method}(): $why";
        }
        $class = docApiReturns($m, $class);
        $i = docApiEnd($t, $i + 2) + 1;
    }
}

$apiClasses = docApiClasses();
$apiViews = docApiViews();
$issues = [];
$blocks = 0;
foreach (docApiPages() as $page) {
    $text = (string) file_get_contents($page);
    $short = str_starts_with($page, dirname(__DIR__))
        ? substr($page, strlen(dirname(__DIR__)) + 1)
        : 'agc-server/' . basename(dirname($page)) . '/' . basename($page);
    // The page's own classes are the app's, whichever block declares them.
    preg_match_all(
        '/\b(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)|\bfunction\s+(\w+)\s*\(/i',
        $text,
        $declared,
        PREG_SET_ORDER,
    );
    $own = [];
    foreach ($declared as $d) {
        $own[$d[1] !== '' ? $d[1] : $d[2]] = true;
    }
    preg_match_all('/^\s*```php\s*\R(.*?)^\s*```\s*$/ms', $text, $fences, PREG_OFFSET_CAPTURE);
    foreach ($fences[1] as [$code, $offset]) {
        $blocks++;
        $line = substr_count(substr($text, 0, $offset), "\n") + 1;
        $imports = [];
        preg_match_all('/^\s*use\s+([^;]+);/m', $code, $uses);
        foreach ($uses[1] as $use) {
            $parts = str_contains($use, '{')
                ? array_map(
                    static fn(string $p): string => trim(strstr($use, '{', true) . trim($p)),
                    explode(',', rtrim(strstr($use, '{'), '}')),
                )
                : explode(',', $use);
            foreach ($parts as $part) {
                $part = trim($part);
                if (preg_match('/^(.+)\s+as\s+(\w+)$/i', $part, $alias)) {
                    $imports[$alias[2]] = ltrim($alias[1], '\\');
                } else {
                    $imports[substr(strrchr('\\' . $part, '\\'), 1)] = ltrim($part, '\\');
                }
            }
        }
        $t = docApiTokens($code);
        $vars = [];
        foreach ($t as $i => $token) {
            $where = "$short:" . ($line + $token->line - 1);
            $previous = $t[$i - 1]->text ?? '';
            $next = $t[$i + 1]->text ?? '';
            if (in_array($token->text, DOC_APP_CLASSES, true) || isset($own[$token->text])) {
                continue; // the app's own: a model, a service or the generated catalogs' accessors
            }
            // A view of the framework, called by name.
            if (
                $next === '('
                && isset($apiViews[strtolower($token->text)])
                && !in_array($previous, ['->', '?->', '::', 'new', 'function', 'fn'], true)
                && ($token->id === T_STRING || $token->id === T_NAME_FULLY_QUALIFIED)
            ) {
                $fn = $apiViews[strtolower($token->text)];
                foreach (docApiArgsError($fn, docApiArgs($t, $i + 1)) as $why) {
                    $issues[] = "$where {$token->text}(): $why";
                }
                docApiChain($t, docApiEnd($t, $i + 1) + 1, docApiReturns($fn), $where, $issues);
                continue;
            }
            // A class the pages name: its static methods, constants and constructor.
            $class = null;
            if (
                isset($imports[$token->text])
                && isset($apiClasses[substr(strrchr('\\' . $imports[$token->text], '\\'), 1)])
            ) {
                $class = $apiClasses[substr(strrchr('\\' . $imports[$token->text], '\\'), 1)];
            } elseif (
                str_contains($token->text, '\\') && isset($apiClasses[substr(strrchr('\\' . $token->text, '\\'), 1)])
            ) {
                $class = $apiClasses[substr(strrchr('\\' . $token->text, '\\'), 1)];
            } else {
                $class = $apiClasses[$token->text] ?? null;
            }
            if ($class === null) {
                continue;
            }
            if ($previous === 'new' && $next === '(') {
                $error = [];
                foreach ($class as $candidate) {
                    if (!$candidate->isInstantiable()) {
                        continue;
                    }
                    $constructor = $candidate->getConstructor();
                    $why = $constructor === null
                        ? (docApiArgs($t, $i + 1) === [] ? [] : ['no constructor'])
                        : docApiArgsError($constructor, docApiArgs($t, $i + 1));
                    if ($why === []) {
                        $class = [$candidate];
                        $error = [];
                        break;
                    }
                    $error[] = $candidate->getName() . ': ' . implode(', ', $why);
                }
                if ($error !== []) {
                    $issues[] = "$where new {$token->text}: " . implode(' | ', $error);
                    continue;
                }
                docApiChain($t, docApiEnd($t, $i + 1) + 1, $class[0], $where, $issues);
                if (($t[$i - 3]->id ?? 0) === T_VARIABLE && ($t[$i - 2]->text ?? '') === '=') {
                    $vars[$t[$i - 3]->text] = $class[0];
                }
                continue;
            }
            if (isset($vars[$token->text]) && in_array($next, ['->', '?->'], true)) {
                docApiChain($t, $i + 1, $vars[$token->text], $where, $issues);
                continue;
            }
            if ($next !== '::' || !isset($t[$i + 2])) {
                continue;
            }
            $member = $t[$i + 2]->text;
            if (strtolower($member) === 'class' || str_starts_with($member, '$')) {
                continue;
            }
            $isCall = ($t[$i + 3]->text ?? '') === '(';
            $error = [];
            foreach ($class as $candidate) {
                if ($isCall) {
                    if (
                        !$candidate->hasMethod($member)
                        || !$candidate->getMethod($member)->isStatic()
                        || !$candidate->getMethod($member)->isPublic()
                    ) {
                        $error[] = "{$candidate->getShortName()}::{$member}(): no such static method";
                        continue;
                    }
                    $method = $candidate->getMethod($member);
                    $why = docApiArgsError($method, docApiArgs($t, $i + 3));
                    if ($why === []) {
                        docApiChain($t, docApiEnd($t, $i + 3) + 1, docApiReturns($method, $candidate), $where, $issues);
                        if (($t[$i - 2]->id ?? 0) === T_VARIABLE && ($t[$i - 1]->text ?? '') === '=') {
                            $vars[$t[$i - 2]->text] = docApiReturns($method, $candidate);
                        }
                        $error = [];
                        break;
                    }
                    $error[] = "{$candidate->getShortName()}::{$member}(): " . implode(', ', $why);
                } elseif ($candidate->hasConstant($member)) {
                    $error = [];
                    break;
                } elseif ($candidate->hasMethod($member)) {
                    $error[] = "{$candidate->getShortName()}::{$member} is a method, not a constant";
                } else {
                    $error[] = "{$candidate->getShortName()}::{$member}: no such constant";
                }
            }
            if ($error !== []) {
                $issues[] = "$where {$token->text}::{$member}: " . implode(' | ', $error);
            }
        }
    }
}

same(
    [],
    array_values(array_unique($issues)),
    "$blocks example blocks of the guides, the Skill and the website docs match the API",
);
check($blocks > 200, "the docs' example blocks were read");
