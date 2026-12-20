<?php

declare(strict_types=1);

namespace MyPHP\Data;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use MyPHP\Plugins\Sqlite\Blob;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use UnitEnum;
use WeakMap;

/**
 * A #[Model]'s table: its columns, read from the class once, its
 * relationships, unique sets and indexes, the SQL that makes and changes the
 * table, and its objects' values as the store keeps them (a date as UTC ISO
 * 8601 text, an enum as its value, a bool as 0 or 1, a related model as its id,
 * a Blob as a BLOB or the name of its file, an array or a value object as JSON).
 *
 * @internal
 */
final class Schema
{
    /** @var array<class-string, self> */
    private static array $of = [];
    /** @var ?WeakMap<object, array<string, array{0: Blob, 1: string}>> each model's Blobs kept in files, and their files' names */
    private static ?WeakMap $files = null;

    /**
     * @param class-string $class
     * @param array<string, array{0: string, 1: bool, 2: string}> $columns name => [PHP type, nullable, SQL type], in the class's order
     * @param array<string, class-string> $toOne the columns that are to-one relationships, and the class they relate to
     * @param array<string, array{0: class-string, 1: string, 2: DeleteRule}> $toMany the arrays that are to-many relationships: the class, its property back (a to-one, or an array of a many-to-many), the delete rule
     * @param list<list<string>> $uniques
     * @param list<list<string>> $indexes
     * @param array<string, ReflectionProperty> $props
     * @param array<string, mixed> $defaults the default of each column's property that has one, for adding the column to a table made before it
     * @param array<string, string> $originalNames the column each renamed property had (#[Attribute(originalName:)])
     * @param array<string, DeleteRule> $pending the arrays whose inverse the other side says: their delete rule, until closure() finds their class
     * @param array<string, array{0: class-string, 1: string}> $toOneInverse the to-ones that name their array
     * @param array<string, 'json'|'blob'|'external'> $encodings the columns kept as JSON, as a BLOB, or as the name of a file of their bytes
     */
    private function __construct(
        public readonly string $class,
        public readonly string $table,
        public readonly array $columns,
        public readonly array $toOne,
        public private(set) array $toMany, // closure() adds the arrays whose inverse the other side says
        public readonly array $uniques,
        public readonly array $indexes,
        private readonly array $props,
        private readonly array $defaults,
        public readonly array $originalNames,
        private array $pending,
        private readonly array $toOneInverse,
        public readonly array $encodings,
        public readonly ReflectionClass $reflection,
        private readonly ReflectionProperty $id,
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
        $columns =
            $toOne =
                $toMany = $uniques = $props = $defaults = $originalNames = $pending = $toOneInverse = $encodings = [];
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
                throw new InvalidArgumentException(
                    "data: $where needs a type a column keeps: " . self::TYPES . ', nullable or not',
                );
            }
            $type = $t->getName();
            $rel = $p->getAttributes(Relationship::class);
            $attributes = array_map(static fn($a) => $a->newInstance(), $p->getAttributes(Attribute::class));
            $unique = array_any($attributes, static fn(Attribute $a) => in_array(Attribute::unique, $a->options, true));
            $external = array_any($attributes, static fn(Attribute $a) => in_array(
                Attribute::externalStorage,
                $a->options,
                true,
            ));
            if ($external && $type !== Blob::class) {
                throw new InvalidArgumentException(
                    "data: $where is $type: Attribute::externalStorage keeps a " . Blob::class . "'s bytes in a file",
                );
            }
            foreach ($attributes as $a) {
                if ($a->originalName !== null) {
                    $originalNames[$p->name] = $a->originalName;
                }
            }
            if ($type === 'array' && $rel !== [] && $attributes !== []) {
                throw new InvalidArgumentException(
                    "data: $where is a to-many relationship, #[Relationship], or keeps values, #[Attribute]: not both",
                );
            }
            if ($type === 'array' && $attributes === []) {
                $r = $rel === [] ? null : $rel[0]->newInstance();
                if ($unique) {
                    throw new InvalidArgumentException(
                        "data: $where is a to-many relationship, which has no value to keep unique",
                    );
                }
                if ($r !== null && count($r->inverse) === 2) {
                    [$other, $back] = array_values($r->inverse);
                    $toMany[$p->name] = [$other, $back, $r->deleteRule ?? DeleteRule::nullify];
                } else {
                    $pending[$p->name] = $r?->deleteRule ?? DeleteRule::nullify; // its inverse's relationship says its class
                }
                $props[$p->name] = $p;
                continue;
            }
            if ($rel !== []) {
                $r = $rel[0]->newInstance();
                if (count($r->inverse) !== 2 || $r->deleteRule !== null) {
                    throw new InvalidArgumentException(
                        "data: $where: on a to-one, #[Relationship] names its to-many inverse alone, inverse: [Other::class, 'array'], whose delete rule the array says",
                    );
                }
                $toOneInverse[$p->name] = array_values($r->inverse);
            }
            if (
                !$t->isBuiltin()
                && class_exists($type)
                && new ReflectionClass($type)->getAttributes(Model::class) !== []
            ) {
                if (!$t->allowsNull()) {
                    throw new InvalidArgumentException(
                        "data: $where relates to one $type: it is nullable, as SwiftData's optional relationship, since the model it names can be deleted",
                    );
                }
                $columns[$p->name] = [$type, true, 'INTEGER'];
                $toOne[$p->name] = $type;
            } else {
                $sql = match (true) {
                    $type === 'int', $type === 'bool' => 'INTEGER',
                    $type === 'float' => 'REAL',
                    $type === 'string', $type === DateTimeImmutable::class => 'TEXT',
                    enum_exists($type) && new ReflectionEnum($type)->isBacked() => (string) new ReflectionEnum(
                        $type,
                    )->getBackingType() === 'int'
                            ? 'INTEGER'
                            : 'TEXT',
                    $type === Blob::class => $external ? 'TEXT' : 'BLOB',
                    $type === 'array',
                    !enum_exists($type) && class_exists($type) && self::checkValue($type, $where),
                        => 'TEXT',
                    default => throw new InvalidArgumentException(
                        "data: $where is $type, which a column cannot keep: " . self::TYPES,
                    ),
                };
                if ($type === Blob::class) {
                    $encodings[$p->name] = $external ? 'external' : 'blob';
                } elseif (
                    $type === 'array'
                    || class_exists($type) && !enum_exists($type) && $type !== DateTimeImmutable::class
                ) {
                    $encodings[$p->name] = 'json';
                }
                $columns[$p->name] = [$type, $t->allowsNull(), $sql];
            }
            if ($unique) {
                $uniques[] = [$p->name];
            }
            $props[$p->name] = $p;
            if ($p->hasDefaultValue()) {
                $defaults[$p->name] = $p->getDefaultValue();
            } elseif (
                $p->isPromoted()
                && ($param = array_find(
                    $rc->getConstructor()?->getParameters() ?? [],
                    static fn(\ReflectionParameter $x) => $x->name === $p->name,
                )) !== null
                && $param->isDefaultValueAvailable()
            ) {
                $defaults[$p->name] = $param->getDefaultValue(); // a promoted property's default is its parameter's
            }
        }
        foreach ($rc->getAttributes(Unique::class) as $a) {
            array_push($uniques, ...$a->newInstance()->constraints);
        }
        $indexes = [];
        foreach ($rc->getAttributes(Index::class) as $a) {
            array_push($indexes, ...$a->newInstance()->indexes);
        }
        foreach ([...$uniques, ...$indexes] as $set) {
            foreach ($set === [] ? [''] : $set as $name) {
                if ($name !== 'id' && !isset($columns[$name])) {
                    throw new InvalidArgumentException("data: $class has no column '$name' to make unique or index");
                }
            }
        }
        foreach (array_keys($originalNames) as $name) {
            if (!isset($columns[$name])) {
                throw new InvalidArgumentException("data: $class::\$$name has no column to rename");
            }
        }
        return new self(
            $class,
            $rc->getShortName(),
            $columns,
            $toOne,
            $toMany,
            $uniques,
            $indexes,
            $props,
            $defaults,
            $originalNames,
            $pending,
            $toOneInverse,
            $encodings,
            $rc,
            $rc->getProperty('id'),
        );
    }

    /** What a column keeps, for the errors that say it. */
    private const TYPES = 'int, float, string, bool, DateTimeImmutable, a backed enum, a Blob, a #[Model], an array of values (#[Attribute]) or a value object';

    /**
     * Whether $class is a value object a column keeps as JSON, as SwiftData's Codable struct, or it throws: made again
     * by its constructor, whose parameters are its public properties, each of a type it keeps too.
     *
     * @param list<class-string> $seen the value objects it is checked within, which hold themselves
     */
    private static function checkValue(string $class, string $where, array $seen = []): bool
    {
        if (in_array($class, $seen, true)) {
            return true;
        }
        $rc = new ReflectionClass($class);
        if (
            $rc->getAttributes(Model::class) !== []
            || !$rc->isInstantiable()
            || $rc->isInternal()
            || $class === Blob::class
        ) {
            throw new InvalidArgumentException(
                "data: $where is $class, which a column cannot keep: a value object is a class of the app's that its constructor makes",
            );
        }
        $params = $rc->getConstructor()?->getParameters() ?? [];
        $names = array_map(static fn($p) => $p->name, $params);
        $public = array_map(
            static fn(ReflectionProperty $p) => $p->name,
            array_filter(
                $rc->getProperties(ReflectionProperty::IS_PUBLIC),
                static fn(ReflectionProperty $p) => !$p->isStatic() && !$p->isVirtual(),
            ),
        );
        if (array_diff($names, $public) !== [] || array_diff($public, $names) !== []) {
            throw new InvalidArgumentException(
                "data: $where is $class, kept as JSON: its constructor's parameters are its public properties, which make it again, as a Codable struct's",
            );
        }
        foreach ($params as $p) {
            $t = $p->getType();
            $type = $t instanceof ReflectionNamedType ? $t->getName() : null;
            if (
                $type === null
                || $t->isBuiltin() && $type !== 'object'
                || $type === DateTimeImmutable::class
                || enum_exists($type) && new ReflectionEnum($type)->isBacked()
            ) {
                continue;
            }
            if (enum_exists($type) || !class_exists($type)) {
                throw new InvalidArgumentException(
                    "data: $where is $class, whose \${$p->name} is $type, which JSON cannot keep",
                );
            }
            self::checkValue($type, "$where's \${$p->name}", [...$seen, $class]);
        }
        return true;
    }

    /**
     * The classes $classes relate to, with them, each once: a container is made for some and keeps them all, as
     * SwiftData's takes the models a model relates to. Each to-many's inverse is checked to be a to-one of its class,
     * or an array whose inverse is the to-many itself (many-to-many).
     *
     * @param list<class-string> $classes
     * @return list<class-string>
     */
    public static function closure(array $classes): array
    {
        $out = [];
        for ($queue = $classes; $queue !== [];) {
            $class = array_shift($queue);
            if (isset($out[$class])) {
                continue;
            }
            $s = self::of($class);
            $out[$class] = true;
            foreach ($s->toOne as $other) {
                $queue[] = $other;
            }
            foreach ($s->toMany as [$other]) {
                $queue[] = $other;
            }
        }
        // The arrays whose inverse the other side says, as SwiftData's: their class is the side that names them.
        foreach (array_keys($out) as $class) {
            $s = self::of($class);
            $named = [];
            foreach ($s->toMany as $name => [$other, $back]) {
                $named[] = [$name, $other, $back];
            }
            foreach ($s->toOneInverse as $name => [$other, $back]) {
                if ($other !== $s->toOne[$name]) {
                    throw new InvalidArgumentException(
                        "data: $class::\$$name relates to {$s->toOne[$name]}, but names $other::\$$back its inverse",
                    );
                }
                $named[] = [$name, $other, $back];
            }
            foreach ($named as [$name, $other, $back]) {
                $os = self::of($other);
                if (isset($os->pending[$back])) {
                    $os->toMany[$back] = [$class, $name, $os->pending[$back]];
                    unset($os->pending[$back]);
                } elseif (
                    isset($os->toMany[$back])
                    && ($os->toMany[$back][0] !== $class || $os->toMany[$back][1] !== $name)
                    && !isset($s->toMany[$name])
                ) {
                    throw new InvalidArgumentException(
                        "data: $class::\$$name names $other::\$$back its inverse, whose inverse is {$os->toMany[$back][0]}::\${$os->toMany[$back][1]}",
                    );
                }
            }
        }
        foreach (array_keys($out) as $class) {
            $s = self::of($class);
            foreach (array_keys($s->pending) as $name) {
                throw new InvalidArgumentException(
                    "data: $class::\$$name is an array no relationship of the container's names its inverse: give it #[Relationship(inverse: [Other::class, 'property'])], or make the container for the class whose relationship does; an array of values is #[Attribute], kept as JSON",
                );
            }
            foreach ($s->toMany as $name => [$other, $back]) {
                $os = self::of($other);
                $manyToMany =
                    isset($os->toMany[$back]) && $os->toMany[$back][0] === $class && $os->toMany[$back][1] === $name;
                if (($os->toOne[$back] ?? null) !== $class && !$manyToMany) {
                    throw new InvalidArgumentException(
                        "data: $class::\$$name's inverse $other::\$$back is not a nullable $class, nor an array whose inverse is $class::\$$name",
                    );
                }
                if ($manyToMany && $other === $class && $back === $name) {
                    throw new InvalidArgumentException(
                        "data: $class::\$$name is its own inverse: a many-to-many's two sides are two arrays",
                    );
                }
            }
        }
        return array_keys($out);
    }

    /** An identifier quoted for SQL. */
    public static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** A date as the store keeps it: UTC ISO 8601 text, to the microsecond, which sorts as the dates do. */
    public static function date(DateTimeInterface $d): string
    {
        return DateTimeImmutable::createFromInterface($d)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.u\Z');
    }

    public function create(): string
    {
        $cols = ['"id" INTEGER PRIMARY KEY'];
        foreach (array_keys($this->columns) as $name) {
            $cols[] = $this->column($name);
        }
        return 'CREATE TABLE IF NOT EXISTS ' . self::quote($this->table) . ' (' . implode(', ', $cols) . ')';
    }

    /** Renames the column of $name's original name to it (#[Attribute(originalName:)]), its values kept. */
    public function renameColumn(string $name): string
    {
        return (
            'ALTER TABLE '
            . self::quote($this->table)
            . ' RENAME COLUMN '
            . self::quote($this->originalNames[$name])
            . ' TO '
            . self::quote($name)
        );
    }

    /** Adds $name to a table made before the class had it: a column that is not nullable takes its property's default. */
    public function addColumn(string $name): string
    {
        $add = 'ALTER TABLE ' . self::quote($this->table) . ' ADD COLUMN ' . $this->column($name);
        [, $null] = $this->columns[$name];
        if ($null) {
            return $add;
        }
        if (($this->defaults[$name] ?? null) === null) {
            throw new InvalidArgumentException(
                "data: {$this->class}::\$$name is new to the store and has no default: the rows it has need one",
            );
        }
        $v = match (true) {
            ($this->encodings[$name] ?? null) === 'json' => self::json(
                $this->defaults[$name],
                "{$this->class}::\$$name",
            ),
            $this->defaults[$name] instanceof BackedEnum => $this->defaults[$name]->value,
            default => $this->defaults[$name],
        };
        return (
            "$add DEFAULT " . match (true) {
                is_bool($v) => $v ? '1' : '0',
                is_int($v) => (string) $v,
                is_float($v) => json_encode($v, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                default => "'" . str_replace("'", "''", (string) $v) . "'",
            }
        );
    }

    /** A column's definition: a to-one's names the table it relates to, and what deleting a row there does, its inverse's delete rule. */
    private function column(string $name): string
    {
        [, $null, $sql] = $this->columns[$name];
        $def = self::quote($name) . " $sql" . ($null ? '' : ' NOT NULL');
        if (!isset($this->toOne[$name])) {
            return $def;
        }
        $other = self::of($this->toOne[$name]);
        $rule = DeleteRule::nullify;
        foreach ($other->toMany as [$class, $back, $r]) {
            if ($class === $this->class && $back === $name) {
                $rule = $r;
            }
        }
        $action = match ($rule) {
            DeleteRule::nullify => 'SET NULL',
            DeleteRule::cascade => 'CASCADE',
            DeleteRule::deny => 'RESTRICT',
            DeleteRule::noAction => null,
        };
        return $action === null ? $def : "$def REFERENCES " . self::quote($other->table) . "(\"id\") ON DELETE $action";
    }

    /** Whether the to-many $name is a many-to-many: its inverse an array too, the pairs in a table of their own. */
    public function isManyToMany(string $name): bool
    {
        [$other, $back] = $this->toMany[$name];
        return !isset(self::of($other)->toOne[$back]);
    }

    /**
     * The table of the pairs of the many-to-many $name, the same for its two sides: named after them in order, a
     * column for each side's model, named after its side, deleted with either model.
     *
     * @return array{0: string, 1: string, 2: string} the table, the column of this side's model, the column of the other's
     */
    public function joinTable(string $name): array
    {
        [$other, $back] = $this->toMany[$name];
        $mine = $this->table . '_' . $name;
        $theirs = self::of($other)->table . '_' . $back;
        return [strcmp($mine, $theirs) <= 0 ? "{$mine}_$theirs" : "{$theirs}_$mine", $mine, $theirs];
    }

    /** @return list<string> the tables of the pairs of its many-to-manys, and their indexes */
    public function joinDefinitions(): array
    {
        $out = [];
        foreach (array_keys($this->toMany) as $name) {
            if (!$this->isManyToMany($name)) {
                continue;
            }
            [$table, $mine, $theirs] = $this->joinTable($name);
            $other = self::of($this->toMany[$name][0]);
            $out[] =
                'CREATE TABLE IF NOT EXISTS '
                . self::quote($table)
                . ' ('
                . self::quote($mine)
                . ' INTEGER NOT NULL REFERENCES '
                . self::quote($this->table)
                . '("id") ON DELETE CASCADE, '
                . self::quote($theirs)
                . ' INTEGER NOT NULL REFERENCES '
                . self::quote($other->table)
                . '("id") ON DELETE CASCADE, '
                . 'PRIMARY KEY ('
                . implode(', ', array_map(
                    self::quote(...),
                    strcmp($mine, $theirs) <= 0 ? [$mine, $theirs] : [$theirs, $mine],
                ))
                . ')) WITHOUT ROWID';
            $out[] =
                'CREATE INDEX IF NOT EXISTS '
                . self::quote("{$table}_$mine")
                . ' ON '
                . self::quote($table)
                . ' ('
                . self::quote($mine)
                . ')';
        }
        return $out;
    }

    /** @return list<string> the indexes of the table: its unique sets, its #[Index]es, and its to-one columns, which the to-many loads and deletes look up */
    public function indexDefinitions(): array
    {
        $out = [];
        $sets = [
            ...array_map(fn($s) => [$s, true], $this->uniques),
            ...array_map(fn($s) => [$s, false], $this->indexes),
            ...array_map(fn($n) => [[$n], false], array_keys($this->toOne)),
        ];
        foreach ($sets as [$names, $unique]) {
            $out[] =
                'CREATE '
                . ($unique ? 'UNIQUE ' : '')
                . 'INDEX IF NOT EXISTS '
                . self::quote($this->table . '_' . implode('_', $names) . ($unique ? '_unique' : ''))
                . ' ON '
                . self::quote($this->table)
                . ' ('
                . implode(', ', array_map(self::quote(...), $names))
                . ')';
        }
        return array_values(array_unique($out));
    }

    /** An INSERT of all the columns giving back the row's id; with unique sets, an upsert: a row of the same values is updated, as SwiftData's. */
    public function insert(): string
    {
        $names = array_keys($this->columns);
        if ($names === []) { // a model of relationships alone: only its id is stored
            return 'INSERT INTO ' . self::quote($this->table) . ' DEFAULT VALUES RETURNING "id"';
        }
        $sql =
            'INSERT INTO '
            . self::quote($this->table)
            . ' ('
            . implode(', ', array_map(self::quote(...), $names))
            . ') VALUES ('
            . implode(', ', array_fill(0, count($names), '?'))
            . ')';
        foreach ($this->uniques as $set) {
            $sql .=
                ' ON CONFLICT ('
                . implode(', ', array_map(self::quote(...), $set))
                . ') DO UPDATE SET '
                . implode(', ', array_map(fn(string $n) => self::quote($n) . ' = excluded.' . self::quote($n), $names));
        }
        return "$sql RETURNING \"id\"";
    }

    /** @param list<string> $names the columns that changed */
    public function update(array $names): string
    {
        return (
            'UPDATE '
            . self::quote($this->table)
            . ' SET '
            . implode(', ', array_map(fn(string $n) => self::quote($n) . ' = ?', $names))
            . ' WHERE "id" = ?'
        );
    }

    public function delete(): string
    {
        return 'DELETE FROM ' . self::quote($this->table) . ' WHERE "id" = ?';
    }

    /**
     * @param list<int> $without ids of rows left out: those the context deleted or changed, not saved yet
     * @param ?list<string> $columns the columns after the id, null for all of them
     * @return array{0: string, 1: list<mixed>} the SELECT of $d, the id first and then the columns, and its arguments
     */
    public function select(FetchDescriptor $d, array $without = [], ?array $columns = null): array
    {
        [$where, $args] = $this->where($d, $without);
        return [$this->selectWhere($where, $columns) . $this->order($d), $args];
    }

    /** The SELECT of the id and the columns (null for all of them) of the rows $where finds, '' for all. @param ?list<string> $columns */
    public function selectWhere(string $where, ?array $columns = null): string
    {
        $cols = ['"id"', ...array_map(self::quote(...), $columns ?? array_keys($this->columns))];
        return (
            'SELECT '
            . implode(', ', $cols)
            . ' FROM '
            . self::quote($this->table)
            . ($where === '' ? '' : " WHERE $where")
        );
    }

    /** @param list<int> $without @return array{0: string, 1: list<mixed>} */
    public function count(FetchDescriptor $d, array $without = []): array
    {
        [$where, $args] = $this->where($d, $without);
        return ['SELECT count(*) FROM ' . self::quote($this->table) . ($where === '' ? '' : " WHERE $where"), $args];
    }

    /** @param list<int> $without @return array{0: string, 1: list<mixed>} */
    private function where(FetchDescriptor $d, array $without): array
    {
        [$where, $args] = $d->predicate === null ? ['', []] : Predicate::sql($d->predicate, $this);
        if ($without !== []) { // one argument however many: a JSON list
            $not = '"id" NOT IN (SELECT "value" FROM json_each(?))';
            $where = $where === '' ? $not : "($where) AND $not";
            $args[] = json_encode($without, JSON_THROW_ON_ERROR);
        }
        return [$where, $args];
    }

    /** The order of $d's sort descriptors, then of the id, which ModelContext::fetch sorts the models not saved yet in as well. */
    private function order(FetchDescriptor $d): string
    {
        $sql = ' ORDER BY ' . implode(', ', [...array_map(function (SortDescriptor $s): string {
            if ($s->keyPath !== 'id' && !isset($this->columns[$s->keyPath])) {
                throw new InvalidArgumentException("data: {$this->class} has no column {$s->keyPath} to sort by");
            }
            return self::quote($s->keyPath) . ($s->order === SortOrder::reverse ? ' DESC' : ' ASC');
        }, $d->sortBy), '"id" ASC']);
        if ($d->fetchLimit !== null || $d->fetchOffset > 0) {
            $sql .= ' LIMIT ' . ($d->fetchLimit ?? -1) . ' OFFSET ' . $d->fetchOffset;
        }
        return $sql;
    }

    /** @return array<string, mixed> $m's columns as the store keeps them: a related model as its id, null while it has none */
    public function encode(object $m): array
    {
        $out = [];
        foreach ($this->columns as $name => $_) {
            $p = $this->props[$name];
            if (!$p->isInitialized($m)) {
                throw new InvalidArgumentException(
                    "data: {$this->class}::\$$name has no value: give it one before the model is saved or fetched",
                );
            }
            $v = $p->getValue($m);
            $out[$name] = match (true) {
                $v === null => null,
                isset($this->toOne[$name]) => self::of($this->toOne[$name])->idOf($v),
                ($this->encodings[$name] ?? null) === 'json' => self::json($v, "{$this->class}::\$$name"),
                ($this->encodings[$name] ?? null) === 'blob' => $v->bytes, // compared as bytes, bound as a Blob (bind())
                ($this->encodings[$name] ?? null) === 'external' => ($f = self::files()[$m][$name] ?? null) !== null
                    && $f[0] === $v
                        ? $f[1]
                        : $v, // a Blob not in a file yet: the save writes one
                $v instanceof DateTimeImmutable => self::date($v),
                $v instanceof BackedEnum => $v->value,
                is_bool($v) => (int) $v,
                default => $v,
            };
        }
        return $out;
    }

    /**
     * Sets $m's columns from $row, as the store keeps them (encode()'s): a related model is $ref($class, $id)'s, a Blob
     * kept in a file a ghost reading $file($name) the first time it is used.
     *
     * @param array<string, mixed> $row
     * @param Closure(class-string, int): object $ref
     * @param Closure(string): string $file
     */
    public function decode(object $m, array $row, Closure $ref, Closure $file): void
    {
        foreach ($this->columns as $name => [$type]) {
            $v = $row[$name];
            $kept = $this->encodings[$name] ?? null;
            $this->props[$name]->setValue(
                $m,
                $v === null
                    ? null
                    : match (true) {
                        $kept === 'json' => self::made($type, json_decode($v, true, flags: JSON_THROW_ON_ERROR)),
                        $kept === 'blob' => $v instanceof Blob ? $v : new Blob($v), // a row encode() made has the bytes
                        $kept === 'external' => $this->kept(
                            $m,
                            $name,
                            new ReflectionClass(Blob::class)->newLazyGhost(static function (Blob $b) use (
                                $file,
                                $v,
                            ): void {
                                $b->__construct($file($v));
                            }),
                            $v,
                        ),
                        isset($this->toOne[$name]) => $ref($type, (int) $v),
                        $type === 'int' => (int) $v,
                        $type === 'bool' => (bool) $v,
                        $type === 'float' => (float) $v,
                        $type === 'string' => (string) $v,
                        $type === DateTimeImmutable::class => new DateTimeImmutable($v)->setTimezone(
                            new DateTimeZone(date_default_timezone_get()),
                        ),
                        default => $type::from($v),
                    },
            );
        }
    }

    /** @return list<string> the columns of Blobs kept in files */
    public function externals(): array
    {
        return array_keys(array_filter($this->encodings, static fn(string $e) => $e === 'external'));
    }

    /** Says $b, $m's $name, is in the file $file: encode() gives the name while $m keeps it. */
    public function kept(object $m, string $name, Blob $b, string $file): Blob
    {
        $files = self::files();
        $files[$m] = [...($files[$m] ?? []), $name => [$b, $file]];
        return $b;
    }

    /** @param array<string, mixed> $row an encode()'s, its Blobs kept in files named @return list<mixed> its values to bind: the BLOBs' bytes as Blobs */
    public function bind(array $row): array
    {
        foreach ($this->encodings as $name => $e) {
            if ($e === 'blob' && $row[$name] !== null) {
                $row[$name] = new Blob($row[$name]);
            }
        }
        return array_values($row);
    }

    /** @return WeakMap<object, array<string, array{0: Blob, 1: string}>> */
    private static function files(): WeakMap
    {
        return self::$files ??= new WeakMap();
    }

    /** $v as JSON text, as Codable encodes: a value object by its public properties, a date as the store keeps dates, an enum as its value. */
    private static function json(mixed $v, string $where): string
    {
        return json_encode(
            self::plain($v, $where),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    private static function plain(mixed $v, string $where): mixed
    {
        return match (true) {
            $v === null, is_scalar($v) => $v,
            is_array($v) => array_map(static fn(mixed $x) => is_object($x)
                ? throw new InvalidArgumentException(
                    "data: $where keeps an array of plain values, as JSON: its "
                    . get_debug_type($x)
                    . ' has no type to be made again from; make it a value object\'s property',
                )
                : self::plain($x, $where), $v),
            $v instanceof DateTimeInterface => self::date($v),
            $v instanceof BackedEnum => $v->value,
            $v instanceof UnitEnum, $v instanceof Blob, !is_object($v) => throw new InvalidArgumentException(
                "data: $where keeps " . get_debug_type($v) . ', which JSON cannot',
            ),
            default => array_map(static fn(mixed $x) => self::plain($x, $where), get_object_vars($v)), // its public properties: this is not its class
        };
    }

    /** A value of $type made again from what plain() made of it: a value object by its constructor, a parameter missing its default. */
    private static function made(string $type, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if ($type === DateTimeImmutable::class) {
            return new DateTimeImmutable($v)->setTimezone(new DateTimeZone(date_default_timezone_get()));
        }
        if (enum_exists($type)) {
            return $type::from($v);
        }
        if ($type === 'float') {
            return (float) $v;
        }
        if (!class_exists($type)) {
            return $v;
        }
        $args = [];
        foreach (new ReflectionClass($type)->getConstructor()?->getParameters() ?? [] as $p) {
            if (array_key_exists($p->name, $v)) {
                $t = $p->getType();
                $args[$p->name] = self::made($t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $v[$p->name]);
            } elseif (!$p->isOptional()) {
                throw new InvalidArgumentException(
                    "data: a $type the store keeps has no {$p->name}, which its constructor needs: give the parameter a default",
                );
            }
        }
        return new $type(...$args);
    }

    /** The columns of select()'s row $values, by name: the id first, then the columns. @param list<mixed> $values @return array<string, mixed> */
    public function row(array $values): array
    {
        return array_combine(array_keys($this->columns), array_slice($values, 1));
    }

    /** A model made without its constructor, as loading one, of the id $id. */
    public function make(int $id): object
    {
        $m = $this->reflection->newInstanceWithoutConstructor();
        $this->setId($m, $id);
        return $m;
    }

    /**
     * A model not loaded yet, as SwiftData's fault: its id set, its columns loaded by $load the first time anything
     * else of it is read or written (PHP's lazy ghost).
     *
     * @param Closure(object): void $load
     */
    public function ghost(int $id, Closure $load): object
    {
        $g = $this->reflection->newLazyGhost($load);
        $this->id->setRawValueWithoutLazyInitialization($g, $id);
        return $g;
    }

    /** Whether $m is a ghost not loaded yet. */
    public function isGhost(object $m): bool
    {
        return $this->reflection->isUninitializedLazyObject($m);
    }

    /** Makes a ghost a loaded model without loading it: the caller sets its columns. */
    public function loaded(object $m): void
    {
        $this->reflection->markLazyObjectAsInitialized($m);
    }

    /** $m's id, a ghost's without loading it. */
    public function idOf(object $m): ?int
    {
        return $this->id->getRawValue($m);
    }

    /** Sets $m's id, a ghost's without loading it. */
    public function setId(object $m, ?int $id): void
    {
        if ($this->isGhost($m)) {
            $this->id->setRawValueWithoutLazyInitialization($m, $id);
        } else {
            (function (?int $id): void {
                $this->id = $id;
            })->call($m, $id); // in the model's scope: its id is private(set)
        }
    }

    /** @return array<string, mixed> the values of $m's stored properties, its columns and to-many arrays, as PHP has them: those set */
    public function values(object $m): array
    {
        $out = [];
        foreach ($this->props as $name => $p) {
            if ($p->isInitialized($m)) {
                $out[$name] = $p->getValue($m);
            } // a model made for an insert may set one later
        }
        return $out;
    }

    /** The value of $name, a to-one or to-many property. */
    public function get(object $m, string $name): mixed
    {
        return $this->props[$name]->getValue($m);
    }

    public function set(object $m, string $name, mixed $value): void
    {
        $this->props[$name]->setValue($m, $value);
    }
}
