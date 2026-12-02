<?php
declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;
use MyPHP\{App, Logger, PathName};
use MyPHP\Plugins\Sqlite\{DB, Sqlite, Statement};

/**
 * The store of an app's models, as SwiftData's ModelContainer: a SQLite
 * database (Plugins\Sqlite) with a table for each #[Model] class it is made
 * for. It makes the tables, and adds the columns a class has gained since
 * (SwiftData's lightweight migration); the columns a class lost stay.
 *
 *     $container = new ModelContainer(for: [Note::class]);
 *     $context = $container->mainContext;
 */
final class ModelContainer
{
    /** @var list<class-string> */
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
        $this->schema = array_values($for);
        $schemas = array_map(Schema::of(...), $this->schema); // each a #[Model], or it throws before a file is made
        $this->db = Sqlite::open(match (true) {
            $configuration->isStoredInMemoryOnly => ':memory:',
            $configuration->url !== '' => $configuration->url,
            default => App::path(PathName::UserData) . '/default.store',
        });
        $added = [];
        foreach ($schemas as $s) {
            $this->db->execute($s->create());
            $info = $this->db->query('PRAGMA table_info(' . Schema::quote($s->table) . ')');
            $have = array_column($info->values, (int)array_search('name', $info->columns, true));
            foreach (array_diff(array_keys($s->columns), $have) as $name) {
                $added[] = new Statement($s->addColumn($name));
                Logger::debug("adds the column $name to {$s->table}", 'data');
            }
        }
        $this->db->transaction($added);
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
