<?php

declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;
use MyPHP\App;
use MyPHP\Logger;
use MyPHP\PathName;
use MyPHP\Plugins\Sqlite\DB;
use MyPHP\Plugins\Sqlite\Sqlite;
use RuntimeException;

/**
 * The store of an app's models, as SwiftData's ModelContainer: a SQLite
 * database (Plugins\Sqlite) with a table for each #[Model] class it is made
 * for and each class they relate to. It makes the tables and their indexes,
 * adds the columns a class has gained since and renames those of a property
 * renamed (#[Attribute(originalName:)]), as SwiftData's lightweight
 * migration does; the columns a class lost stay. The Blobs kept in files
 * (Attribute::externalStorage) are in a folder beside the store, as Core
 * Data's: .default_SUPPORT/_EXTERNAL_DATA for default.store; opening the
 * store removes those no row names any more.
 *
 *     $container = new ModelContainer(for: [Note::class]);
 *     $context = $container->mainContext;
 */
final class ModelContainer
{
    /** @var list<class-string> the classes it was made for and those they relate to */
    public readonly array $schema;

    /**
     * The context of the app's views, as SwiftData's mainContext: it saves its changes itself
     * (ModelContext::$autosaveEnabled), and registers them in App::undoManager() when the container is
     * $isUndoEnabled, as the window's of SwiftUI's modelContainer(isUndoEnabled: true).
     */
    public ModelContext $mainContext {
        get {
            if ($this->main === null) {
                $this->main = new ModelContext($this, autosaveEnabled: true);
                if ($this->isUndoEnabled) {
                    $this->main->undoManager = App::undoManager();
                }
            }
            return $this->main;
        }
    }

    private ?ModelContext $main = null;
    private DB $db;
    /** The folder of the Blobs kept in files; null for a store in memory, which keeps them in $memory. */
    private ?string $files;
    /** @var array<string, string> */
    private array $memory = [];

    /** @param list<class-string> $for */
    public function __construct(
        array $for,
        public readonly ModelConfiguration $configuration = new ModelConfiguration(),
        /** Whether the main context's changes can be undone, in App::undoManager() (the Edit menu's Undo and Redo). */
        public readonly bool $isUndoEnabled = false,
    ) {
        if ($for === []) {
            throw new InvalidArgumentException('data: a container needs a #[Model] class');
        }
        $this->schema = Schema::closure(array_values($for)); // each a #[Model], its relationships checked, or it throws before a file is made
        $schemas = array_map(Schema::of(...), $this->schema);
        $path = match (true) {
            $configuration->isStoredInMemoryOnly => ':memory:',
            $configuration->url !== '' => $configuration->url,
            default => App::path(PathName::UserData) . '/default.store',
        };
        $this->db = Sqlite::open($path);
        $this->files = $path === ':memory:'
            ? null
            : dirname($path) . '/.' . pathinfo($path, PATHINFO_FILENAME) . '_SUPPORT/_EXTERNAL_DATA';
        $this->db->transaction(function (DB $db) use ($schemas): void {
            foreach ($schemas as $s) {
                $db->execute($s->create());
                $info = $db->query('PRAGMA table_info(' . Schema::quote($s->table) . ')');
                $have = array_column($info->values, (int) array_search('name', $info->columns, true));
                foreach (array_diff(array_keys($s->columns), $have) as $name) {
                    if (in_array($s->originalNames[$name] ?? null, $have, true)) { // renamed: the column keeps its values
                        $db->execute($s->renameColumn($name));
                        Logger::debug("renames the column {$s->originalNames[$name]} of {$s->table} $name", 'data');
                    } else {
                        $db->execute($s->addColumn($name));
                        Logger::debug("adds the column $name to {$s->table}", 'data');
                    }
                }
                foreach ($s->indexDefinitions() as $sql) {
                    $db->execute($sql); // a unique set the rows there break throws: they are the app's to tell apart first
                }
            }
            foreach ($schemas as $s) {
                foreach ($s->joinDefinitions() as $sql) {
                    $db->execute($sql);
                } // a many-to-many's pairs: its two sides make the same table, once
            }
        });
        $this->sweep($schemas);
    }

    /** @internal the bytes of the Blob kept in the file $name */
    public function externalData(string $name): string
    {
        if ($this->files === null) {
            return (
                $this->memory[$name] ?? throw new RuntimeException(
                    "data: the external data $name is gone from the store",
                )
            );
        }
        $bytes = @file_get_contents("{$this->files}/$name");
        return $bytes === false
            ? throw new RuntimeException("data: the external data $name is gone from {$this->files}")
            : $bytes;
    }

    /** @internal writes $bytes, a Blob of the column $column of the table $table, to a new file, whose name it gives: theirs, then a UUID's hex */
    public function writeExternal(string $table, string $column, string $bytes): string
    {
        $name = "$table.$column." . strtoupper(bin2hex(random_bytes(16)));
        if ($this->files === null) {
            $this->memory[$name] = $bytes;
            return $name;
        }
        if (!is_dir($this->files) && !@mkdir($this->files, 0777, true) && !is_dir($this->files)) {
            throw new RuntimeException("data: cannot make {$this->files}");
        }
        if (@file_put_contents("{$this->files}/$name", $bytes) !== strlen($bytes)) {
            throw new RuntimeException("data: cannot write {$this->files}/$name");
        }
        return $name;
    }

    /** @internal removes the file $name, which a row named */
    public function removeExternal(string $name): void
    {
        if ($this->files === null) {
            unset($this->memory[$name]);
        } elseif (is_file("{$this->files}/$name") && !@unlink("{$this->files}/$name")) {
            throw new RuntimeException("data: cannot remove {$this->files}/$name");
        }
    }

    /**
     * Removes the files no row names: those of rows a key's delete rule deleted (cascade), or a save that stopped
     * between its commit and its removals left. Only its classes' columns' files: the store may keep other classes too.
     *
     * @param list<Schema> $schemas
     */
    private function sweep(array $schemas): void
    {
        if ($this->files === null || !is_dir($this->files)) {
            return;
        }
        $named = $prefixes = [];
        foreach ($schemas as $s) {
            foreach ($s->externals() as $col) {
                $prefixes[] = "{$s->table}.$col.";
                foreach ($this->db->query(
                    'SELECT '
                    . Schema::quote($col)
                    . ' FROM '
                    . Schema::quote($s->table)
                    . ' WHERE '
                    . Schema::quote($col)
                    . ' IS NOT NULL',
                )->values as [$name]) {
                    $named[$name] = true;
                }
            }
        }
        $removed = 0;
        foreach (scandir($this->files) ?: throw new RuntimeException("data: cannot read {$this->files}") as $name) {
            if (!isset($named[$name]) && array_any($prefixes, fn(string $p) => str_starts_with($name, $p))) {
                $this->removeExternal($name);
                $removed++;
            }
        }
        if ($removed > 0) {
            Logger::debug("removes $removed external data files no row names", 'data');
        }
    }

    /** Closes the store: the main context stops saving itself, and saving after this throws (Plugins\Sqlite\ErrClosed). */
    public function close(): void
    {
        if ($this->main !== null) {
            $this->main->autosaveEnabled = false;
        }
        $this->db->close();
    }

    /** @internal the connection its contexts fetch and save through */
    public function db(): DB
    {
        return $this->db;
    }
}
