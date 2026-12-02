<?php
declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;
use MyPHP\{App, Logger, PathName};
use MyPHP\Plugins\Sqlite\{DB, Sqlite};

/**
 * The store of an app's models, as SwiftData's ModelContainer: a SQLite
 * database (Plugins\Sqlite) with a table for each #[Model] class it is made
 * for and each class they relate to. It makes the tables and their indexes,
 * adds the columns a class has gained since and renames those of a property
 * renamed (#[Attribute(originalName:)]), as SwiftData's lightweight
 * migration does; the columns a class lost stay.
 *
 *     $container = new ModelContainer(for: [Note::class]);
 *     $context = $container->mainContext;
 */
final class ModelContainer
{
    /** @var list<class-string> the classes it was made for and those they relate to */
    public readonly array $schema;

    /** The context of the app's views, as SwiftData's mainContext: it saves its changes itself (ModelContext::$autosaveEnabled). */
    public ModelContext $mainContext {
        get => $this->main ??= new ModelContext($this, autosaveEnabled: true);
    }

    private ?ModelContext $main = null;
    private DB $db;

    /** @param list<class-string> $for */
    public function __construct(array $for, public readonly ModelConfiguration $configuration = new ModelConfiguration)
    {
        if ($for === []) {
            throw new InvalidArgumentException('data: a container needs a #[Model] class');
        }
        $this->schema = Schema::closure(array_values($for)); // each a #[Model], its relationships checked, or it throws before a file is made
        $schemas = array_map(Schema::of(...), $this->schema);
        $this->db = Sqlite::open(match (true) {
            $configuration->isStoredInMemoryOnly => ':memory:',
            $configuration->url !== '' => $configuration->url,
            default => App::path(PathName::UserData) . '/default.store',
        });
        $this->db->transaction(function (DB $db) use ($schemas): void {
            foreach ($schemas as $s) {
                $db->execute($s->create());
                $info = $db->query('PRAGMA table_info(' . Schema::quote($s->table) . ')');
                $have = array_column($info->values, (int)array_search('name', $info->columns, true));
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
                foreach ($s->joinDefinitions() as $sql) { $db->execute($sql); } // a many-to-many's pairs: its two sides make the same table, once
            }
        });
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
