<?php
declare(strict_types=1);

namespace MyPHP\Data;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * A #[Model]'s table: its columns, read from the class once, the SQL that
 * makes and changes the table, and its objects' values as the store keeps
 * them (a date as UTC ISO 8601 text, an enum as its value, a bool as 0 or 1).
 *
 * @internal
 */
final class Schema
{
    /** @var array<class-string, self> */
    private static array $of = [];

    /**
     * @param class-string $class
     * @param array<string, array{0: string, 1: bool, 2: string}> $columns name => [PHP type, nullable, SQL type], in the class's order
     * @param array<string, ReflectionProperty> $props
     * @param array<string, mixed> $defaults the default of each column's property that has one, for adding the column to a table made before it
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $columns,
        private readonly array $props,
        private readonly array $defaults,
        private readonly ReflectionClass $reflection,
    ) {}

    /** @param class-string $class */
    public static function of(string $class): self
    {
        return self::$of[$class] ??= self::read($class);
    }

    /** @param class-string $class */
    private static function read(string $class): self
    {
        $rc = new ReflectionClass($class);
        if ($rc->getAttributes(Model::class) === []) {
            throw new InvalidArgumentException("data: $class is not a #[Model]");
        }
        $traits = [];
        for ($r = $rc; $r !== false; $r = $r->getParentClass()) {
            $traits = [...$traits, ...$r->getTraitNames()];
        }
        if (!in_array(PersistentModel::class, $traits, true)) {
            throw new InvalidArgumentException("data: $class uses no PersistentModel: its objects have no id");
        }
        $columns = $props = $defaults = [];
        foreach ($rc->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
            if ($p->isStatic() || $p->isVirtual() || $p->name === 'id' || $p->getAttributes(Transient::class) !== []) {
                continue;
            }
            $where = "$class::\${$p->name}";
            if ($p->isReadOnly()) {
                throw new InvalidArgumentException("data: $where is readonly: a context sets it as it loads the model");
            }
            $t = $p->getType();
            if (!$t instanceof ReflectionNamedType) {
                throw new InvalidArgumentException("data: $where needs a type a column keeps: int, float, string, bool, DateTimeImmutable or a backed enum, nullable or not");
            }
            $type = $t->getName();
            $sql = match (true) {
                $type === 'int', $type === 'bool' => 'INTEGER',
                $type === 'float' => 'REAL',
                $type === 'string', $type === DateTimeImmutable::class => 'TEXT',
                enum_exists($type) && (new ReflectionEnum($type))->isBacked() => (string)(new ReflectionEnum($type))->getBackingType() === 'int' ? 'INTEGER' : 'TEXT',
                default => throw new InvalidArgumentException("data: $where is $type, which a column cannot keep: int, float, string, bool, DateTimeImmutable or a backed enum"),
            };
            $columns[$p->name] = [$type, $t->allowsNull(), $sql];
            $props[$p->name] = $p;
            if ($p->hasDefaultValue()) {
                $defaults[$p->name] = $p->getDefaultValue();
            }
        }
        return new self($class, $rc->getShortName(), $columns, $props, $defaults, $rc);
    }

    /** An identifier quoted for SQL. */
    public static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function create(): string
    {
        $cols = ['"id" INTEGER PRIMARY KEY'];
        foreach ($this->columns as $name => [, $null, $sql]) {
            $cols[] = self::quote($name) . " $sql" . ($null ? '' : ' NOT NULL');
        }
        return 'CREATE TABLE IF NOT EXISTS ' . self::quote($this->table) . ' (' . implode(', ', $cols) . ')';
    }

    /** Adds $name to a table made before the class had it: a column that is not nullable takes its property's default. */
    public function addColumn(string $name): string
    {
        [, $null, $sql] = $this->columns[$name];
        $add = 'ALTER TABLE ' . self::quote($this->table) . ' ADD COLUMN ' . self::quote($name) . " $sql";
        if ($null) {
            return $add;
        }
        if (($this->defaults[$name] ?? null) === null) {
            throw new InvalidArgumentException("data: {$this->class}::\$$name is new to the store and has no default: the rows it has need one");
        }
        $v = $this->defaults[$name] instanceof BackedEnum ? $this->defaults[$name]->value : $this->defaults[$name];
        return "$add NOT NULL DEFAULT " . match (true) {
            is_bool($v) => $v ? '1' : '0',
            is_int($v) => (string)$v,
            is_float($v) => json_encode($v, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            default => "'" . str_replace("'", "''", (string)$v) . "'",
        };
    }

    public function insert(): string
    {
        $names = array_keys($this->columns);
        return 'INSERT INTO ' . self::quote($this->table) . ' (' . implode(', ', array_map(self::quote(...), $names)) . ') VALUES ('
            . implode(', ', array_fill(0, count($names), '?')) . ')';
    }

    /** @param list<string> $names the columns that changed */
    public function update(array $names): string
    {
        return 'UPDATE ' . self::quote($this->table) . ' SET ' . implode(', ', array_map(fn(string $n) => self::quote($n) . ' = ?', $names)) . ' WHERE "id" = ?';
    }

    public function delete(): string
    {
        return 'DELETE FROM ' . self::quote($this->table) . ' WHERE "id" = ?';
    }

    /** A date as the store keeps it: UTC ISO 8601 text, to the microsecond, which sorts as the dates do. */
    public static function date(DateTimeInterface $d): string
    {
        return DateTimeImmutable::createFromInterface($d)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @return array{0: string, 1: list<mixed>} the SELECT of $d, the id first and then the columns, and its arguments */
    public function select(FetchDescriptor $d): array
    {
        $cols = ['"id"', ...array_map(self::quote(...), array_keys($this->columns))];
        [$where, $args] = $this->where($d);
        return ['SELECT ' . implode(', ', $cols) . ' FROM ' . self::quote($this->table) . $where . $this->order($d), $args];
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function count(FetchDescriptor $d): array
    {
        [$where, $args] = $this->where($d);
        return ['SELECT count(*) FROM ' . self::quote($this->table) . $where, $args];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function where(FetchDescriptor $d): array
    {
        [$sql, $args] = $d->predicate === null ? ['', []] : Predicate::sql($d->predicate, $this);
        return [$sql === '' ? '' : " WHERE $sql", $args];
    }

    private function order(FetchDescriptor $d): string
    {
        $sql = '';
        if ($d->sortBy !== []) {
            $sql .= ' ORDER BY ' . implode(', ', array_map(function (SortDescriptor $s): string {
                if ($s->keyPath !== 'id' && !isset($this->columns[$s->keyPath])) {
                    throw new InvalidArgumentException("data: {$this->class} has no column {$s->keyPath} to sort by");
                }
                return self::quote($s->keyPath) . ($s->order === SortOrder::reverse ? ' DESC' : ' ASC');
            }, $d->sortBy));
        }
        if ($d->fetchLimit !== null || $d->fetchOffset > 0) {
            $sql .= ' LIMIT ' . ($d->fetchLimit ?? -1) . ' OFFSET ' . $d->fetchOffset;
        }
        return $sql;
    }

    /** @return array<string, mixed> $m's columns as the store keeps them */
    public function encode(object $m): array
    {
        $out = [];
        foreach ($this->props as $name => $p) {
            if (!$p->isInitialized($m)) {
                throw new InvalidArgumentException("data: {$this->class}::\$$name has no value: give it one before the model is saved");
            }
            $v = $p->getValue($m);
            $out[$name] = match (true) {
                $v instanceof DateTimeImmutable => self::date($v),
                $v instanceof BackedEnum => $v->value,
                is_bool($v) => (int)$v,
                default => $v,
            };
        }
        return $out;
    }

    /** Sets $m's columns from $row, as the store keeps them (encode()'s). @param array<string, mixed> $row */
    public function decode(object $m, array $row): void
    {
        foreach ($this->columns as $name => [$type]) {
            $v = $row[$name];
            $this->props[$name]->setValue($m, $v === null ? null : match ($type) {
                'int' => (int)$v,
                'bool' => (bool)$v,
                'float' => (float)$v,
                'string' => (string)$v,
                DateTimeImmutable::class => (new DateTimeImmutable($v))->setTimezone(new DateTimeZone(date_default_timezone_get())),
                default => $type::from($v),
            });
        }
    }

    /** A model of the row $values (select()'s: the id, then the columns), made without its constructor, as loading it. @param list<mixed> $values */
    public function load(array $values): object
    {
        $m = $this->reflection->newInstanceWithoutConstructor();
        $id = (int)$values[0];
        (fn() => $this->id = $id)->call($m);
        $this->decode($m, array_combine(array_keys($this->columns), array_slice($values, 1)));
        return $m;
    }
}
