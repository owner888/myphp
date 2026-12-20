<?php

declare(strict_types=1);

namespace MyPHP\Data;

use BackedEnum;
use Closure;
use DateTimeInterface;
use InvalidArgumentException;
use MyPHP\Plugins\Sqlite\Blob;
use MyPHP\UI\Reactive\ClosureSource;
use PhpToken;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * A predicate's closure as SQL, as SwiftData's #Predicate becomes its store's
 * query: fn(Note $n) => !$n->done && str_contains($n->title, $search) is
 * NOT ("done") AND (instr("title", ?) > 0), $search bound. The model's
 * properties are columns; what the closure captures ($search, $this->search)
 * is read each time it is turned, and bound; a part that reads no column is
 * worked out in PHP. What has no SQL throws, as #Predicate's errors are the
 * compiler's: the closure's body is one expression of literals, captured
 * values, the model's columns, ! && || === !== == != < <= > >= + - * / % .,
 * and str_contains, str_starts_with, str_ends_with, strtolower, strtoupper,
 * mb_strtolower, mb_strtoupper, mb_strlen, abs and in_array of a column. A
 * to-one relationship is compared as its id: $n->folder === $folder, which a
 * folder not saved yet is of no row's. A column kept as JSON or a BLOB is
 * compared with null alone.
 *
 * @internal
 */
final class Predicate
{
    /** SQL of the functions of a column: the arguments' SQL in for %1, %2. */
    private const FUNCTIONS = [
        'str_contains' => [2, 'instr(%1, %2) > 0'],
        'str_starts_with' => [2, 'substr(%1, 1, length(%2)) IS %2'],
        'str_ends_with' => [2, '(length(%2) = 0 OR substr(%1, -length(%2)) IS %2)'],
        'strtolower' => [1, 'lower(%1)'],
        'mb_strtolower' => [1, 'lower(%1)'],
        'strtoupper' => [1, 'upper(%1)'],
        'mb_strtoupper' => [1, 'upper(%1)'],
        'mb_strlen' => [1, 'length(%1)'],
        'abs' => [1, 'abs(%1)'],
    ];

    private static ?Blob $unsaved = null;

    private int $pos;

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, mixed> $vars what the closure captured, $this as 'this'
     */
    private function __construct(
        private readonly array $tokens,
        int $from,
        private readonly int $end,
        private readonly string $model,
        private readonly array $vars,
        private readonly string $at,
        private readonly Schema $schema,
    ) {
        $this->pos = $from;
    }

    /** @return array{0: string, 1: list<mixed>} the condition after WHERE, '' for every model, and its arguments */
    public static function sql(Closure $fn, Schema $schema): array
    {
        $rf = new ReflectionFunction($fn);
        $file = (string) $rf->getFileName();
        $line = (int) $rf->getStartLine();
        $at = "$file:$line";
        $params = $rf->getParameters();
        if (count($params) !== 1) {
            throw new InvalidArgumentException("data: the predicate at $at takes one parameter, the model");
        }
        $type = $params[0]->getType();
        if ($type !== null && !($type instanceof ReflectionNamedType && is_a($schema->class, $type->getName(), true))) {
            throw new InvalidArgumentException("data: the predicate at $at takes a $type, not a {$schema->class}");
        }
        $found = ClosureSource::at($file, $line, (int) $rf->getEndLine());
        if (count($found) !== 1) {
            throw new InvalidArgumentException(
                "data: the predicate at $at "
                . (
                    $found === []
                        ? 'has no source to read'
                        : 'shares its line with another closure: give it a line of its own'
                ),
            );
        }
        [$i, $from, $to] = $found[0];
        $tokens = ClosureSource::tokens($file);
        if ($tokens[$i]->is(T_FUNCTION)) { // function (Note $n) use (…) { return …; }
            if (!$tokens[$from]->is(T_RETURN) || $tokens[$to]->text !== ';') {
                throw new InvalidArgumentException(
                    "data: the predicate at $at is a function whose body is not one return",
                );
            }
            $from++;
            $to--;
        }
        $vars = $rf->getClosureUsedVariables();
        if (($this_ = $rf->getClosureThis()) !== null) {
            $vars['this'] = $this_;
        }
        $p = new self($tokens, $from, $to, '$' . $params[0]->getName(), $vars, $at, $schema);
        $node = $p->or();
        if ($p->pos <= $p->end) {
            throw $p->error($tokens[$p->pos]);
        }
        if ($node[0] === 'v') {
            return $node[1] ? ['', []] : ['0', []];
        }
        return [$node[1], $node[2]];
    }

    // A node: ['v', a PHP value] or ['s', SQL, its arguments].

    private function or(): array
    {
        $l = $this->and();
        while ($this->peek()?->is(T_BOOLEAN_OR)) {
            $this->pos++;
            $l = $this->logic('OR', $l, $this->and());
        }
        return $l;
    }

    private function and(): array
    {
        $l = $this->equality();
        while ($this->peek()?->is(T_BOOLEAN_AND)) {
            $this->pos++;
            $l = $this->logic('AND', $l, $this->equality());
        }
        return $l;
    }

    private function equality(): array
    {
        $l = $this->comparison();
        $t = $this->peek();
        if ($t !== null && $t->is([T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL])) {
            $this->pos++;
            $l = $this->binary($t->text === '<>' ? '!=' : $t->text, $l, $this->comparison());
        }
        return $l;
    }

    private function comparison(): array
    {
        $l = $this->concat();
        $t = $this->peek();
        if (
            $t !== null
            && ($t->is([T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL]) || $t->text === '<' || $t->text === '>')
        ) {
            $this->pos++;
            $l = $this->binary($t->text, $l, $this->concat());
        }
        return $l;
    }

    private function concat(): array
    {
        $l = $this->additive();
        while ($this->peek()?->text === '.') {
            $this->pos++;
            $l = $this->binary('.', $l, $this->additive());
        }
        return $l;
    }

    private function additive(): array
    {
        $l = $this->multiplicative();
        while (in_array($this->peek()?->text, ['+', '-'], true)) {
            $op = $this->tokens[$this->pos++]->text;
            $l = $this->binary($op, $l, $this->multiplicative());
        }
        return $l;
    }

    private function multiplicative(): array
    {
        $l = $this->unary();
        while (in_array($this->peek()?->text, ['*', '/', '%'], true)) {
            $op = $this->tokens[$this->pos++]->text;
            $l = $this->binary($op, $l, $this->unary());
        }
        return $l;
    }

    private function unary(): array
    {
        $t = $this->peek();
        if ($t?->text === '!') {
            $this->pos++;
            $x = $this->unary();
            return $x[0] === 'v' ? ['v', !$x[1]] : ['s', 'NOT ' . self::wrap($x[1]), $x[2]];
        }
        if ($t?->text === '-') {
            $this->pos++;
            $x = $this->unary();
            return $x[0] === 'v' ? ['v', -$x[1]] : ['s', '-' . self::wrap($x[1]), $x[2]];
        }
        return $this->primary();
    }

    private function primary(): array
    {
        $t = $this->peek() ?? throw new InvalidArgumentException(
            "data: the predicate at {$this->at} ends where an expression should be",
        );
        if ($t->text === '(') {
            $this->pos++;
            $x = $this->or();
            $this->expect(')');
            return $x;
        }
        if ($t->text === '[') {
            $this->pos++;
            return ['v', $this->values(']')];
        }
        if ($t->is(T_LNUMBER)) {
            $this->pos++;
            return ['v', intval(str_replace('_', '', $t->text), 0)];
        }
        if ($t->is(T_DNUMBER)) {
            $this->pos++;
            return ['v', (float) str_replace('_', '', $t->text)];
        }
        if ($t->is(T_CONSTANT_ENCAPSED_STRING)) {
            $this->pos++;
            return ['v', self::string($t)];
        }
        if ($t->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            $this->pos++;
            $name = strtolower(ltrim($t->text, '\\'));
            if ($this->peek()?->text === '(') {
                return $this->call($t, $name);
            }
            return match ($name) {
                'true' => ['v', true],
                'false' => ['v', false],
                'null' => ['v', null],
                default => throw $this->error(
                    $t,
                    $this->peek()?->is(T_DOUBLE_COLON)
                        ? 'capture the constant in a variable, as #Predicate does an enum case'
                        : '',
                ),
            };
        }
        if ($t->is(T_VARIABLE)) {
            $this->pos++;
            return $t->text === $this->model ? $this->column($t) : $this->value($t);
        }
        throw $this->error($t);
    }

    /** $n->title: a column of the model. */
    private function column(PhpToken $var): array
    {
        $op = $this->peek();
        $name = $this->tokens[$this->pos + 1] ?? null;
        if (
            $op === null
            || !$op->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
            || $name === null
            || !$name->is(T_STRING)
            || ($this->tokens[$this->pos + 2] ?? null)?->text === '('
        ) {
            throw $this->error($var, 'the model is read by its properties');
        }
        if ($name->text !== 'id' && !isset($this->schema->columns[$name->text])) {
            throw $this->error($name, "{$this->schema->class} has no column {$name->text}");
        }
        $this->pos += 2;
        if (
            $this->peek()?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
            || $this->peek()?->text === '['
        ) {
            throw $this->error($this->peek(), 'a column is compared as it is, not read into');
        }
        return ['s', Schema::quote($name->text), []];
    }

    /** $search, $this->search, $list[0], $obj->method(): a value the closure captured, read now. */
    private function value(PhpToken $var): array
    {
        $name = substr($var->text, 1);
        if (!array_key_exists($name, $this->vars)) {
            throw $this->error($var, "it does not capture \$$name");
        }
        $v = $this->vars[$name];
        while (($t = $this->peek()) !== null) {
            if ($t->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $member = $this->tokens[$this->pos + 1] ?? null;
                if ($member === null || !$member->is(T_STRING)) {
                    throw $this->error($t);
                }
                $this->pos += 2;
                if ($v === null && $t->is(T_NULLSAFE_OBJECT_OPERATOR)) {
                    if ($this->peek()?->text === '(') {
                        $this->pos++;
                        $this->values(')');
                    }
                    continue;
                }
                if ($this->peek()?->text === '(') {
                    $this->pos++;
                    $v = $v->{$member->text}(...$this->values(')'));
                } else {
                    $v = $v->{$member->text};
                }
            } elseif ($t->text === '[') {
                $this->pos++;
                $key = $this->or();
                $this->expect(']');
                if ($key[0] !== 'v') {
                    throw $this->error($t, 'a column cannot index a value');
                }
                $v = $v[$key[1]];
            } else {
                break;
            }
        }
        return ['v', $v];
    }

    /** A function: worked out in PHP when no argument reads a column, else its SQL. */
    private function call(PhpToken $t, string $name): array
    {
        $this->pos++; // (
        $args = [];
        while ($this->peek()?->text !== ')') {
            if (
                $this->peek()?->is(T_ELLIPSIS)
                || $this->peek()?->is(T_STRING) && ($this->tokens[$this->pos + 1] ?? null)?->text === ':'
            ) {
                throw $this->error($this->peek(), 'arguments are given in order');
            }
            $args[] = $this->or();
            if ($this->peek()?->text === ',') {
                $this->pos++;
            } elseif ($this->peek()?->text !== ')') {
                throw $this->error($this->peek() ?? $t);
            }
        }
        $this->pos++; // )
        if (array_filter($args, fn(array $a) => $a[0] !== 'v') === []) {
            return ['v', $name(...array_column($args, 1))];
        }
        if (
            $name === 'in_array'
            && (count($args) === 2 || count($args) === 3)
            && $args[1][0] === 'v'
            && is_array($args[1][1])
        ) {
            if ($args[1][1] === []) {
                return ['v', false];
            }
            $params = array_map(self::param(...), array_values($args[1][1]));
            return [
                's',
                self::wrap($args[0][1]) . ' IN (' . implode(', ', array_fill(0, count($params), '?')) . ')',
                [...$args[0][2], ...$params],
            ];
        }
        [$arity, $sql] = self::FUNCTIONS[$name] ?? throw $this->error($t, "$name has no SQL");
        if (count($args) !== $arity) {
            throw $this->error($t, "$name takes $arity arguments here");
        }
        $parts = array_map($this->sqlOf(...), $args);
        $out = [];
        $text = preg_replace_callback(
            '/%(\d)/',
            function (array $m) use ($parts, &$out): string {
                [$s, $a] = $parts[(int) $m[1] - 1];
                array_push($out, ...$a);
                return self::wrap($s);
            },
            $sql,
        );
        return ['s', $text, $out];
    }

    /** && and ||: a value on one side decides it, or leaves the other side. */
    private function logic(string $op, array $l, array $r): array
    {
        foreach ([[$l, $r], [$r, $l]] as [$a, $b]) {
            if ($a[0] === 'v') {
                if ($op === 'OR' ? (bool) $a[1] : !$a[1]) {
                    return ['v', $op === 'OR'];
                }
                return $b[0] === 'v' ? ['v', (bool) $b[1]] : $b;
            }
        }
        return ['s', self::wrap($l[1]) . " $op " . self::wrap($r[1]), [...$l[2], ...$r[2]]];
    }

    private function binary(string $op, array $l, array $r): array
    {
        if ($l[0] === 'v' && $r[0] === 'v') {
            [$a, $b] = [$l[1], $r[1]];
            return [
                'v',
                match ($op) {
                    '===' => $a === $b,
                    '!==' => $a !== $b,
                    '==' => $a == $b,
                    '!=' => $a != $b,
                    '<' => $a < $b,
                    '<=' => $a <= $b,
                    '>' => $a > $b,
                    '>=' => $a >= $b,
                    '+' => $a + $b,
                    '-' => $a - $b,
                    '*' => $a * $b,
                    '/' => $a / $b,
                    '%' => $a % $b,
                    '.' => $a . $b,
                },
            ];
        }
        [$ls, $la] = $this->sqlOf($l);
        [$rs, $ra] = $this->sqlOf($r);
        $sql = match ($op) {
            '===', '==' => 'IS',
            '!==', '!=' => 'IS NOT',
            '.' => '||',
            default => $op,
        };
        return ['s', self::wrap($ls) . " $sql " . self::wrap($rs), [...$la, ...$ra]];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function sqlOf(array $node): array
    {
        if ($node[0] === 's') {
            return [$node[1], $node[2]];
        }
        return $node[1] === null ? ['NULL', []] : ['?', [self::param($node[1])]];
    }

    /** A value as the store keeps it. */
    private static function param(mixed $v): mixed
    {
        return match (true) {
            $v instanceof DateTimeInterface => Schema::date($v),
            $v instanceof BackedEnum => $v->value,
            is_bool($v) => (int) $v,
            $v === null, is_int($v), is_float($v), is_string($v) => $v,
            // A model not saved yet has no row a key names: an empty BLOB, which no key's INTEGER or NULL is. One object,
            // as a Query compares the arguments of its last fetch with !==.
            is_object($v) && new \ReflectionClass($v)->getAttributes(Model::class) !== [] => Schema::of(
                $v::class,
            )->idOf($v) ?? (self::$unsaved ??= new Blob('')),
            default => throw new InvalidArgumentException(
                'data: a predicate compares a column with ' . get_debug_type($v) . ', which the store does not keep',
            ),
        };
    }

    /** @return list<mixed> the values up to $close, which it takes */
    private function values(string $close): array
    {
        $out = [];
        while ($this->peek()?->text !== $close) {
            $x = $this->or();
            if ($x[0] !== 'v') {
                throw $this->error($this->peek() ?? $this->tokens[$this->end], 'a column cannot be put in a value');
            }
            $out[] = $x[1];
            if ($this->peek()?->text === ',') {
                $this->pos++;
            } elseif ($this->peek()?->text !== $close) {
                throw $this->error($this->peek() ?? $this->tokens[$this->end]);
            }
        }
        $this->pos++;
        return $out;
    }

    private static function string(PhpToken $t): string
    {
        $body = substr($t->text, 1, -1);
        if ($t->text[0] === "'") {
            return strtr($body, ['\\\\' => '\\', "\\'" => "'"]);
        }
        if (str_contains($body, '\\u{')) {
            throw new InvalidArgumentException(
                "data: a predicate's \\u{…} escape on line {$t->line}: write the character",
            );
        }
        return stripcslashes($body);
    }

    /** SQL in parentheses unless it is one name, parameter or literal. */
    private static function wrap(string $sql): string
    {
        return preg_match('/^("(?:[^"]|"")*"|\?|NULL|\d+)$/', $sql) === 1 ? $sql : "($sql)";
    }

    private function peek(): ?PhpToken
    {
        return $this->pos <= $this->end ? $this->tokens[$this->pos] : null;
    }

    private function expect(string $text): void
    {
        $t = $this->peek();
        if ($t?->text !== $text) {
            throw $t === null
                ? new InvalidArgumentException("data: the predicate at {$this->at} ends where $text should be")
                : $this->error($t, "$text should be here");
        }
        $this->pos++;
    }

    private function error(?PhpToken $t, string $why = ''): InvalidArgumentException
    {
        $what = $t === null ? 'its end' : "'{$t->text}' on line {$t->line}";
        return new InvalidArgumentException(
            "data: the predicate at {$this->at} cannot become SQL at $what" . ($why === '' ? '' : ": $why"),
        );
    }
}
