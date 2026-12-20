<?php

declare(strict_types=1);

namespace MyPHP\UI\Reactive;

use PhpToken;

/**
 * Where a closure is in its file's source: the file's tokens (whitespace and
 * comments left out), read once, and the closures that start on a line.
 * Observer reads the properties a view's closure uses from them; Data turns
 * a predicate's closure into SQL.
 *
 * @internal
 */
final class ClosureSource
{
    /** @var array<string, list<PhpToken>> by file */
    private static array $tokens = [];

    /** @return list<PhpToken> $file's tokens, whitespace and comments left out */
    public static function tokens(string $file): array
    {
        return self::$tokens[$file] ??= array_values(array_filter(
            PhpToken::tokenize((string) file_get_contents($file)),
            static fn(PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /** Forgets $file's tokens: it was loaded again. */
    public static function forget(string $file): void
    {
        unset(self::$tokens[$file]);
    }

    /**
     * The closures (fn or function) that start on line $start of $file and end on $end, as ReflectionFunction
     * gives them: each [the index of its fn or function token, its body's first token, its body's last]. Empty
     * for code that is in no file (eval, the command line).
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    public static function at(string $file, int $start, int $end): array
    {
        if (
            $file === ''
            || str_contains($file, "eval()'d code")
            || str_contains($file, 'Command line code')
            || !is_file($file)
        ) {
            return [];
        }
        $tokens = self::tokens($file);
        $found = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t->line < $start) {
                continue;
            }
            if ($t->line > $start) {
                break;
            }
            if ($t->is(T_FN) || $t->is(T_FUNCTION) && self::isAnonymousFunction($tokens, $i)) {
                [$bodyStart, $bodyEnd, $endLine] = self::bounds($tokens, $i);
                if ($bodyStart !== null && ($endLine === $end || $start === $end)) {
                    $found[] = [$i, $bodyStart, $bodyEnd];
                }
            }
        }
        return $found;
    }

    /** Whether the function token at $i begins a closure, not a named function. @param list<PhpToken> $tokens */
    public static function isAnonymousFunction(array $tokens, int $i): bool
    {
        $next = $tokens[$i + 1] ?? null;
        if ($next?->text === '&') {
            $next = $tokens[$i + 2] ?? null;
        }
        return $next?->text === '(';
    }

    /**
     * The body of the closure at $i: [its first token, its last token, the line it ends on]; the first is null
     * when the tokens there are not a closure's.
     *
     * @param list<PhpToken> $tokens
     * @return array{0: ?int, 1: int, 2: int}
     */
    public static function bounds(array $tokens, int $i): array
    {
        $n = count($tokens);
        $isArrow = $tokens[$i]->is(T_FN);
        $j = $i + 1;
        if ($j < $n && $tokens[$j]->text === '&') {
            $j++;
        }
        if ($j >= $n || $tokens[$j]->text !== '(') {
            return [null, $i, $tokens[$i]->line];
        }
        for ($d = 0; $j < $n; $j++) {
            if ($tokens[$j]->text === '(') {
                $d++;
            } elseif ($tokens[$j]->text === ')' && --$d === 0) {
                $j++;
                break;
            }
        }
        if ($isArrow) {
            while ($j < $n && !$tokens[$j]->is(T_DOUBLE_ARROW)) {
                $j++;
            }
            if ($j >= $n) {
                return [null, $i, $tokens[$i]->line];
            }
            $bodyStart = $j + 1;
            $d = 0;
            for ($k = $bodyStart; $k < $n; $k++) {
                $tk = $tokens[$k];
                if (
                    in_array($tk->text, ['(', '['], true)
                    || $tk->id === 123
                    || $tk->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])
                ) {
                    $d++;
                } elseif (in_array($tk->text, [')', ']'], true) || $tk->id === 125) {
                    if ($d === 0) {
                        return [$bodyStart, $k - 1, $tokens[max($bodyStart, $k - 1)]->line];
                    }
                    $d--;
                } elseif (($tk->text === ',' || $tk->text === ';') && $d === 0) {
                    return [$bodyStart, $k - 1, $tokens[max($bodyStart, $k - 1)]->line];
                }
            }
            return [$bodyStart, $n - 1, $tokens[$n - 1]->line];
        }
        while ($j < $n && $tokens[$j]->id !== 123) {
            $j++;
        }
        if ($j >= $n) {
            return [null, $i, $tokens[$i]->line];
        }
        $bodyStart = $j + 1;
        $d = 1;
        for ($k = $bodyStart; $k < $n; $k++) {
            $tk = $tokens[$k];
            if ($tk->id === 123 || $tk->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $d++;
            } elseif ($tk->id === 125 && --$d === 0) {
                return [$bodyStart, $k - 1, $tk->line];
            }
        }
        return [$bodyStart, $n - 1, $tokens[$n - 1]->line];
    }
}
