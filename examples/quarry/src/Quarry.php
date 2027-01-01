<?php

// The state of examples/quarry: what is chosen, the schema tree and the rows
// of its tables — generated demo data, or a real SQLite file once one is
// opened. The view reads it and calls its actions.
declare(strict_types=1);

use MyPHP\Plugins\Sqlite\{Blob, DB, Rows, Sqlite};


/** The client's state: what is chosen, what the tree and grids show, the AI conversation. */
final class Quarry
{
    public const ROWS = 300; // the rows every grid holds

    public string $sidebarTab = 'items'; // items | queries | history
    public string $query = ''; // the tree's search field
    /** @var array<string, bool> the tree's collapsed groups */
    public array $collapsed = [];
    public string $table = 'orders'; // the table whose grid shows, and its tab
    public string $gridMode = 'data'; // data | structure
    public int $cursorRow = 5; // the row under the cursor, its cell in ordered_at
    public bool $sidebarVisible = true;
    public bool $aiVisible = true;
    public string $draft = ''; // what is typed into the AI field
    /** @var list<string> questions asked in this session, shown under the conversation */
    public array $asked = [];
    public ?\MyPHP\Window $window = null;

    // A real SQLite file, once chosen: null and '' is the generated demo shop.
    public ?DB $db = null;
    public string $dbPath = '';
    public string $dbError = ''; // the last error: opening, or running a query
    public string $sql = ''; // what the Queries tab's field holds
    public ?Rows $result = null; // the last query's rows, shown in the grid
    public bool $queryMode = false; // the grid shows the query's result, not a table
    public bool $filterVisible = false; // the Filters button's bar, over the grid
    public string $filter = ''; // the file's rows' WHERE condition, without the keyword
    public int $page = 0; // the grid's page of 300 rows
    public string $notice = ''; // a short message (an export done), shown where an error shows
    /** @var null|array{0: int, 1: string} the cell being edited: its row and its column */
    public ?array $editing = null;
    public string $editText = ''; // what the editor holds
    public bool $editFocused = false; // the editor takes the keyboard as it opens
    /** @var list<array{sql: string, rows: ?int, ms: float, error: ?string}> what ran this session, newest last */
    public array $history = [];
    /** @var array<string, bool> the hover flags of the toolbar's buttons and the tree's rows */
    public array $hover = [];

    /** @var array<string, list<array{name: string, type: string}>> the columns of the file's tables and views */
    private array $realSchema = [];
    /** @var array<string, string> the file's names by kind: table or view */
    private array $realKind = [];
    /** @var array<string, list<array<string, int|float|string|bool|null|\MyPHP\Plugins\Sqlite\Blob>>> the file's rows, read once per filter and page */
    private array $realData = [];
    /** @var array<string, int> the file's row counts */
    private array $realCount = [];
    /** @var array<string, list<int>> the rowids of the rows read, by the same key as realData */
    private array $realRowIds = [];

    /** @var array<string, list<array<string, string>>> the rows of a table, made once */
    private array $data = [];
    /** @var array<string, list<array{name: string, type: string}>> the columns of a table */
    private array $schema = [];

    public const FIRST = 'ordered_at'; // the grid's cursor cell column

    public function __construct()
    {
        $this->schema = [
            'categories' => [['name' => 'id', 'type' => 'INT'], ['name' => 'name', 'type' => 'VARCHAR']],
            'customers' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'name', 'type' => 'VARCHAR'],
                ['name' => 'email', 'type' => 'VARCHAR'],
                ['name' => 'city', 'type' => 'VARCHAR'],
                ['name' => 'country', 'type' => 'VARCHAR'],
            ],
            'employees' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'first_name', 'type' => 'VARCHAR'],
                ['name' => 'last_name', 'type' => 'VARCHAR'],
                ['name' => 'title', 'type' => 'VARCHAR'],
            ],
            'order_items' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'order_id', 'type' => 'INT'],
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'quantity', 'type' => 'INT'],
                ['name' => 'unit_price', 'type' => 'DECIMAL'],
            ],
            'orders' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'customer_id', 'type' => 'INT'],
                ['name' => 'employee_id', 'type' => 'INT'],
                ['name' => 'status', 'type' => 'VARCHAR'],
                ['name' => 'ordered_at', 'type' => 'DATETIME'],
                ['name' => 'shipped_at', 'type' => 'DATETIME'],
            ],
            'products' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'name', 'type' => 'VARCHAR'],
                ['name' => 'price', 'type' => 'DECIMAL'],
                ['name' => 'stock', 'type' => 'INT'],
            ],
            'reviews' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'rating', 'type' => 'INT'],
                ['name' => 'comment', 'type' => 'VARCHAR'],
                ['name' => 'created_at', 'type' => 'DATETIME'],
            ],
            'customer_order_summary' => [
                ['name' => 'customer_id', 'type' => 'INT'],
                ['name' => 'orders', 'type' => 'INT'],
                ['name' => 'lifetime', 'type' => 'DECIMAL'],
            ],
            'product_ratings' => [
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'avg_rating', 'type' => 'DECIMAL'],
                ['name' => 'ratings_count', 'type' => 'INT'],
            ],
            'order_count' => [['name' => 'definition', 'type' => 'SQL']],
            'top_customers' => [['name' => 'definition', 'type' => 'SQL']],
        ];
    }

    /** The table's rows: the file's, read once per filter and page, or generated the same every run in the demo. */
    public function rows(string $table): array
    {
        if ($this->db !== null) {
            $key = $table . "\0" . $this->filter . "\0" . $this->page;
            return $this->realData[$key] ??= $this->read($table, $this->where(), $this->page * self::ROWS);
        }
        return $this->data[$table] ??= $this->generate($table);
    }

    /** @return list<array{name: string, type: string}> */
    public function columns(string $table): array
    {
        return $this->db !== null ? ($this->realSchema[$table] ?? []) : $this->schema[$table];
    }

    /** The table's row count: the file's COUNT(*) under the filter, or the demo's. */
    public function rowCount(string $table): int
    {
        if ($this->db === null) {
            return 3000;
        }
        $key = $table . "\0" . $this->filter;
        return $this->realCount[$key] ??= $this->count($table);
    }

    private function count(string $table): int
    {
        try {
            return (int) $this->db
                ->query('SELECT COUNT(*) FROM ' . self::quote($table) . $this->where())
                ->values[0][0];
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::warn('count failed: ' . $e->getMessage(), 'quarry');
            return 0;
        }
    }

    public function select(string $table): void
    {
        $this->table = $table;
        $this->gridMode = 'data';
        $this->cursorRow = 0;
        $this->queryMode = false; // a table's tab, not a query's
        $this->page = 0;
        $this->notice = '';
        if ($this->db !== null) {
            $this->remember('SELECT * FROM ' . self::quote($table) . $this->where() . ' LIMIT ' . self::ROWS);
        }
    }

    public function toggle(string $group): void
    {
        $this->collapsed[$group] = !($this->collapsed[$group] ?? false);
    }

    public function isCollapsed(string $group): bool
    {
        return $this->collapsed[$group] ?? false;
    }

    /** The tree's groups, filtered by the search field: the file's tables and views once one is open, the demo's shop otherwise. @return array<string, list<array{name: string, kind: string}>> */
    public function tree(): array
    {
        if ($this->db !== null) {
            $groups = ['Tables' => [], 'Views' => []];
            foreach ($this->realKind as $name => $kind) {
                $groups[$kind === 'view' ? 'Views' : 'Tables'][] = ['name' => $name, 'kind' => $kind];
            }
        } else {
            $groups = [
                'Tables' => [
                    ['name' => 'categories', 'kind' => 'table'],
                    ['name' => 'customers', 'kind' => 'table'],
                    ['name' => 'employees', 'kind' => 'table'],
                    ['name' => 'order_items', 'kind' => 'table'],
                    ['name' => 'orders', 'kind' => 'table'],
                    ['name' => 'products', 'kind' => 'table'],
                    ['name' => 'reviews', 'kind' => 'table'],
                ],
                'Views' => [
                    ['name' => 'customer_order_summary', 'kind' => 'view'],
                    ['name' => 'product_ratings', 'kind' => 'view'],
                ],
                'Functions' => [['name' => 'order_count', 'kind' => 'function']],
                'Procedures' => [['name' => 'top_customers', 'kind' => 'procedure']],
            ];
        }
        $q = trim($this->query);
        if ($q !== '') {
            foreach ($groups as $g => $items) {
                $groups[$g] = array_values(array_filter($items, static fn(array $i): bool => str_contains(
                    $i['name'],
                    $q,
                )));
            }
            $groups = array_filter($groups, static fn(array $items): bool => $items !== []);
        }
        return $groups;
    }

    // ── A real SQLite file ─────────────────────────────────────────────────────

    public function connected(): bool
    {
        return $this->db !== null;
    }

    /** The connection pill's label: the file's, or the demo shop's. */
    public function connectionLabel(): string
    {
        return $this->db === null
            ? 'MySQL 8.4.11 : shop (development)'
            : 'SQLite ' . Sqlite::version() . ' : ' . basename($this->dbPath);
    }

    /** The pill's press: the system's file picker, then the file chosen opened. */
    public function choose(): void
    {
        $files = \MyPHP\Dialog::open(new \MyPHP\OpenDialogOptions(
            parent: $this->window,
            title: 'Open Database',
            buttonLabel: 'Open',
            filters: [
                new \MyPHP\FileFilter('Databases', ['db', 'sqlite', 'sqlite3']),
                new \MyPHP\FileFilter('All Files', ['*']),
            ],
        ));
        if ($files !== []) {
            $this->connect($files[0]);
        }
    }

    /** Opens the file: the client reads it and writes what the developer edits in it, nothing else on its own. */
    public function connect(string $path): void
    {
        try {
            $db = Sqlite::open($path);
            $names = $db->query(
                "SELECT name, type FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%' ORDER BY name",
            );
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::error('cannot open ' . $path . ': ' . $e->getMessage(), 'quarry');
            return;
        }
        $this->db = $db;
        $this->dbPath = $path;
        $this->dbError = '';
        $this->realSchema = [];
        $this->realKind = [];
        $this->realData = [];
        $this->realCount = [];
        $this->realRowIds = [];
        $this->editing = null;
        $this->editFocused = false;
        $this->result = null;
        $this->queryMode = false;
        $this->page = 0;
        $this->filter = '';
        $this->filterVisible = false;
        $this->notice = '';
        $this->collapsed = [];
        $this->query = '';
        foreach ($names->values as $row) {
            $name = (string) $row[0];
            $kind = $row[1] === 'view' ? 'view' : 'table';
            $this->realKind[$name] = $kind;
            $cols = [];
            foreach ($db->query('PRAGMA table_info(' . self::quote($name) . ')')->values as $c) {
                $cols[] = ['name' => (string) $c[1], 'type' => (string) $c[2]];
            }
            $this->realSchema[$name] = $cols;
        }
        $first = null; // the tree's first table, not a view
        foreach ($this->realKind as $name => $kind) {
            if ($kind === 'table') {
                $first = $name;
                break;
            }
        }
        $this->table = $first ?? array_key_first($this->realKind) ?? '';
        $this->gridMode = 'data';
        $this->cursorRow = 0;
        \MyPHP\Logger::info(
            'opened ' . $path . ': ' . count($this->realKind) . ' tables and views',
            'quarry',
        );
    }

    /** Runs the Queries tab's SQL (or $sql): its rows into the grid, the run into the history. */
    public function runQuery(?string $sql = null): void
    {
        $sql = trim($sql ?? $this->sql);
        if ($this->db === null || $sql === '') {
            return;
        }
        $this->notice = '';
        $t0 = microtime(true);
        try {
            $rows = $this->db->query($sql);
        } catch (\Throwable $e) {
            $this->result = null;
            $this->dbError = $e->getMessage();
            $this->history[] = ['sql' => $sql, 'rows' => null, 'ms' => 0.0, 'error' => $e->getMessage()];
            \MyPHP\Logger::warn('query failed: ' . $e->getMessage(), 'quarry');
            return;
        }
        $this->result = $rows;
        $this->queryMode = true;
        $this->dbError = '';
        $this->history[] = [
            'sql' => $sql,
            'rows' => count($rows->values),
            'ms' => round((microtime(true) - $t0) * 1000, 1),
            'error' => null,
        ];
        if (count($this->history) > 100) {
            array_shift($this->history);
        }
    }

    /** The file's rows of one table under the filter and page, as the grid shows them: NULLs as null, blobs named. A table's rows carry their rowids for editing, a view's do not. @return list<array<string, int|float|string|bool|null|\MyPHP\Plugins\Sqlite\Blob>> */
    private function read(string $table, string $where, int $offset): array
    {
        $isView = ($this->realKind[$table] ?? 'table') === 'view';
        try {
            $r = $this->db->query(
                'SELECT ' . ($isView ? '' : 'rowid, ') . '* FROM ' . self::quote($table) . $where
                . ' LIMIT ' . self::ROWS . ' OFFSET ' . $offset,
            );
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::warn('read failed: ' . $e->getMessage(), 'quarry');
            return [];
        }
        $cols = $r->columns;
        if (!$isView) {
            array_shift($cols); // the rowid comes first, kept apart for editing
        }
        $ids = [];
        $out = [];
        foreach ($r->values as $values) {
            if (!$isView) {
                $ids[] = (int) array_shift($values);
            }
            $row = [];
            foreach ($cols as $i => $col) {
                $v = $values[$i] ?? null;
                $row[$col] = match (true) {
                    $v instanceof Blob => '<blob>',
                    is_bool($v) => (int) $v,
                    default => $v,
                };
            }
            $out[] = $row;
        }
        $this->realRowIds[$table . "\0" . $this->filter . "\0" . $this->page] = $ids;
        return $out;
    }

    /** The rowid of the row at $index of the current page, or null when the table is a view or has none. */
    public function rowId(int $index): ?int
    {
        return $this->realRowIds[$this->table . "\0" . $this->filter . "\0" . $this->page][$index] ?? null;
    }

    /** A cell's double-click opens its editor: a table's cell with a rowid, not a view's, not a query's. */
    public function beginEdit(int $row, string $col): void
    {
        if (!$this->connected() || $this->queryMode || $this->gridMode !== 'data') {
            return;
        }
        if ($this->editing !== null && $this->editing !== [$row, $col]) {
            $this->commitEdit(); // what was being edited is written first
        }
        $rows = $this->rows($this->table); // read once, and the rowids with it
        if (!isset($rows[$row]) || $this->rowId($row) === null) {
            return;
        }
        $v = $rows[$row][$col] ?? null;
        $this->editing = [$row, $col];
        $this->editText = $v === null ? '' : (string) $v;
        $this->editFocused = true;
        \MyPHP\Logger::debug('editing ' . $this->table . '.' . $col, 'quarry');
    }

    /** Writes the editor's text to the cell being edited — empty is NULL — and reads the table again. */
    public function commitEdit(): void
    {
        if ($this->editing === null) {
            return;
        }
        [$row, $col] = $this->editing;
        $id = $this->rowId($row);
        $this->editing = null;
        $this->editFocused = false;
        if ($id === null) {
            return;
        }
        $value = $this->editText === '' ? null : $this->editText;
        try {
            $this->db->execute(
                'UPDATE ' . self::quote($this->table) . ' SET ' . self::quote($col) . ' = ? WHERE rowid = ?',
                $value,
                $id,
            );
            $this->notice = 'Updated ' . $this->table . '.' . $col;
            \MyPHP\Logger::info('updated ' . $this->table . '.' . $col . ' (rowid ' . $id . ')', 'quarry');
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::error('update failed: ' . $e->getMessage(), 'quarry');
        }
        $this->invalidate();
    }

    /** Escape closes the editor without writing. */
    public function cancelEdit(): void
    {
        $this->editing = null;
        $this->editFocused = false;
    }

    /** The status bar's + Row: inserts a row of defaults into the table and puts the cursor on it. */
    public function addRow(): void
    {
        if (!$this->connected() || ($this->realKind[$this->table] ?? 'table') === 'view') {
            return;
        }
        try {
            $this->db->execute('INSERT INTO ' . self::quote($this->table) . ' DEFAULT VALUES');
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::error('insert failed: ' . $e->getMessage(), 'quarry');
            return;
        }
        $this->invalidate();
        $this->notice = 'Added a row to ' . $this->table;
        $count = $this->rowCount($this->table);
        $this->page = max(0, (int) ceil($count / self::ROWS) - 1); // the new row's page
        $this->cursorRow = max(0, $count - 1 - $this->page * self::ROWS);
        \MyPHP\Logger::info('added a row to ' . $this->table, 'quarry');
    }

    /** Drops what was read of the file, so the next read sees what was written. */
    private function invalidate(): void
    {
        $this->realData = [];
        $this->realCount = [];
        $this->realRowIds = [];
    }

    /** The filter's WHERE clause, or '' when none. */
    private function where(): string
    {
        $f = trim($this->filter);
        return $f === '' ? '' : ' WHERE (' . $f . ')';
    }

    /** Adds a run to the history without running it: what choosing a table reads. */
    private function remember(string $sql): void
    {
        $this->history[] = ['sql' => $sql, 'rows' => count($this->rows($this->table)), 'ms' => 0.0, 'error' => null];
        if (count($this->history) > 100) {
            array_shift($this->history);
        }
    }

    /** A name as an SQL identifier. */
    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** The grid's columns and rows, as shown: the query's result, or the table's under the filter and page. @return array{0: list<string>, 1: list<array<string, mixed>>} */
    public function gridData(): array
    {
        if ($this->queryMode && $this->result !== null) {
            $rows = [];
            foreach ($this->result->values as $values) {
                $rows[] = array_combine($this->result->columns, $values);
            }
            return [$this->result->columns, $rows];
        }
        $cols = array_column($this->columns($this->table), 'name');
        return [$cols, $this->rows($this->table)];
    }

    /** The status bar's Export: the grid's rows to a CSV or JSON file the developer chooses. */
    public function export(): void
    {
        $path = \MyPHP\Dialog::save(new \MyPHP\SaveDialogOptions(
            parent: $this->window,
            title: 'Export',
            buttonLabel: 'Export',
            nameFieldLabel: 'Export as',
            filters: [
                new \MyPHP\FileFilter('CSV', ['csv']),
                new \MyPHP\FileFilter('JSON', ['json']),
            ],
        ));
        if ($path === '') {
            return; // canceled
        }
        [$cols, $rows] = $this->gridData();
        try {
            $content = $this->exportData($cols, $rows, strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json' ? 'json' : 'csv');
            file_put_contents($path, $content) === false || throw new \RuntimeException('cannot write ' . $path);
        } catch (\Throwable $e) {
            $this->dbError = $e->getMessage();
            \MyPHP\Logger::error('export failed: ' . $e->getMessage(), 'quarry');
            return;
        }
        $this->notice = 'Exported ' . count($rows) . ' rows to ' . basename($path);
        \MyPHP\Logger::info('exported ' . count($rows) . ' rows to ' . $path, 'quarry');
    }

    /** @param list<array<string, mixed>> $rows */
    public function exportData(array $cols, array $rows, string $format): string
    {
        $rows = array_map(
            static fn(array $r): array => array_map(
                static fn(mixed $v): mixed => $v instanceof Blob ? '<blob>' : (is_bool($v) ? (int) $v : $v),
                $r,
            ),
            $rows,
        );
        if ($format === 'json') {
            return json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        $out = implode(',', array_map(self::csvField(...), $cols)) . "\n";
        foreach ($rows as $r) {
            $line = [];
            foreach ($cols as $c) {
                $v = $r[$c] ?? null;
                $line[] = self::csvField($v === null ? '' : (string) $v);
            }
            $out .= implode(',', $line) . "\n";
        }
        return $out;
    }

    private static function csvField(string $v): string
    {
        return str_contains($v, ',') || str_contains($v, "\"") || str_contains($v, "\n")
            ? '"' . str_replace('"', '""', $v) . '"'
            : $v;
    }

    /** The generated rows of one table. @return list<array<string, string>> */
    private function generate(string $table): array
    {
        if ($table === 'order_count' || $table === 'top_customers') {
            $sql = $table === 'order_count'
                ? "CREATE FUNCTION order_count(cid INT)\nRETURNS INT\nREADS SQL DATA\nBEGIN\n  RETURN (SELECT COUNT(*) FROM orders WHERE customer_id = cid);\nEND"
                : "CREATE PROCEDURE top_customers()\nBEGIN\n  SELECT customer_id, SUM(total) AS spent\n  FROM orders\n  WHERE status <> 'cancelled'\n  GROUP BY customer_id\n  ORDER BY spent DESC\n  LIMIT 5;\nEND";
            return [['definition' => $sql]];
        }
        mt_srand(crc32('quarry:' . $table));
        $n = $table === 'orders' ? self::ROWS : min(self::ROWS, 20 + mt_rand(0, 40));
        $rows = [];
        $statuses = ['pending', 'delivered', 'shipped', 'cancelled'];
        for ($i = 1; $i <= $n; $i++) {
            $row = ['id' => (string) $i];
            switch ($table) {
                case 'categories':
                    $row['name'] = [
                        'Grocery',
                        'Home & Kitchen',
                        'Sports',
                        'Books',
                        'Toys',
                        'Electronics',
                        'Garden',
                        'Beauty',
                    ][($i - 1) % 8];
                    break;
                case 'customers':
                    $first = ['Liam', 'Chloe', 'Diego', 'Priya', 'Emma', 'Noah', 'Sofia', 'Mateo'][mt_rand(0, 7)];
                    $last = ['Garcia', 'Kim', 'Smith', 'Nguyen', 'Brown', 'Müller', 'Rossi', 'Silva'][mt_rand(0, 7)];
                    $row['name'] = "$first $last";
                    $row['email'] = strtolower("$first.$i@example.org");
                    $row['city'] = ['Berlin', 'Lisbon', 'Osaka', 'Austin', 'Turin', 'Perth'][mt_rand(0, 5)];
                    $row['country'] = ['DE', 'PT', 'JP', 'US', 'IT', 'AU'][mt_rand(0, 5)];
                    break;
                case 'employees':
                    $row['first_name'] = ['Ana', 'Ben', 'Carla', 'Dev', 'Elin'][mt_rand(0, 4)];
                    $row['last_name'] = ['Novak', 'Ortiz', 'Haddad', 'Lane', 'Fischer'][mt_rand(0, 4)];
                    $row['title'] = ['Support', 'Sales', 'Warehouse', 'Billing'][mt_rand(0, 3)];
                    break;
                case 'order_items':
                    $row['order_id'] = (string) mt_rand(1, self::ROWS);
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['quantity'] = (string) mt_rand(1, 6);
                    $row['unit_price'] = number_format(mt_rand(300, 9000) / 100, 2);
                    break;
                case 'orders':
                    $row['customer_id'] = ($i % 20) === 0 ? 'NULL' : (string) mt_rand(150, 660);
                    $row['employee_id'] = (string) [7, 18][mt_rand(0, 1)];
                    $row['status'] = $statuses[mt_rand(0, 3)];
                    $day = mt_rand(0, 615); // 2024-11-11 + up to two years
                    $ts = gmmktime(0, 0, 0, 11, 11, 2024) + ($day * 86400) + mt_rand(0, 86399);
                    $row['ordered_at'] = gmdate('Y-m-d H:i:s', $ts);
                    $row['shipped_at'] =
                        $ts < gmmktime(0, 0, 0, 7, 1, 2025) && mt_rand(0, 9) < 6
                            ? gmdate('Y-m-d H:i:s', $ts + mt_rand(7200, 864000))
                            : 'NULL';
                    break;
                case 'products':
                    $row['name'] =
                        ['Espresso Machine', 'Desk Lamp', 'Trail Shoes', 'Cookware Set', 'Yoga Mat', 'Headphones'][(
                            $i - 1
                        ) % 6]
                        . ' '
                        . intdiv($i, 6 + 1);
                    $row['price'] = number_format(mt_rand(900, 25000) / 100, 2);
                    $row['stock'] = (string) mt_rand(0, 400);
                    break;
                case 'reviews':
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['rating'] = (string) mt_rand(1, 5);
                    $row['comment'] = [
                        'Great value.',
                        'Arrived fast.',
                        'Works as described.',
                        'Would buy again.',
                    ][mt_rand(0, 3)];
                    $row['created_at'] = gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, 1, 1, 2025) + mt_rand(0, 40000000));
                    break;
                case 'customer_order_summary':
                    $row['customer_id'] = (string) mt_rand(150, 660);
                    $row['orders'] = (string) mt_rand(1, 9);
                    $row['lifetime'] = number_format(mt_rand(10000, 90000) / 100, 2);
                    break;
                case 'product_ratings':
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['avg_rating'] = number_format(mt_rand(300, 500) / 100, 2);
                    $row['ratings_count'] = (string) mt_rand(3, 900);
                    break;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** The AI field's send: the question joins the conversation. */
    public function ask(): void
    {
        $q = trim($this->draft);
        if ($q === '') {
            return;
        }
        $this->asked[] = $q;
        $this->draft = '';
    }
}
