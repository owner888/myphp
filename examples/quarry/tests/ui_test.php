<?php

// Builds the Quarry clone's view headless and drives it: the tree chooses a
// table, the grid's mode toggles, the search filters the tree, the AI field
// takes a question. php -d ffi.enable=1 examples/quarry/tests/ui_test.php
declare(strict_types=1);

$framework = getenv('MYPHP_HOME') ?: dirname(__DIR__, 3); // the checkout this example is in
require "$framework/tests/Headless.php";
require __DIR__ . '/../src/Quarry.php';

use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\{check, same};

$s = new Quarry();
$h = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1280, 820);
$h->frame();

// The tree: the groups and the tables of the shop database, orders chosen.
check($h->byText('Tables (7)') !== null, 'the Tables group: ' . json_encode(array_slice($h->texts(), 0, 12)));
same('orders', $s->table, 'orders is the chosen table');
same(300, count($s->rows('orders')), 'the orders grid holds 300 rows');
check($h->byText('MySQL 8.4.11 : shop (development)') !== null, 'the connection pill');
check($h->byText('1-300 of 3000 rows') !== null, 'the row count in the status bar');
check($h->byText('AI Assistant') !== null, 'the AI panel');

// Choosing another table in the tree switches the grid's tab and its rows.
$h->clickText('customers');
$h->frame();
same('customers', $s->table, 'customers is chosen');
check($h->byText('customers') !== null, 'its tab shows');

// The grid's mode buttons.
$h->clickText('Structure');
$h->frame();
same('structure', $s->gridMode, 'the Structure mode');
check($h->byText('VARCHAR') !== null, 'the structure lists the columns\' types');
$h->clickText('Data');
$h->frame();
same('data', $s->gridMode, 'back to the data');

// The search field filters the tree.
$s->query = 'prod';
$h->frame();
check($h->byText('products') !== null, 'products still shows');
check($h->byText('Tables (1)') !== null, 'the other tables are filtered out');
$s->query = '';
$h->frame();

// The AI field asks: the question joins the conversation as a bubble.
$s->draft = 'Which city spent the most last month?';
$s->ask();
$h->frame();
same(['Which city spent the most last month?'], $s->asked, 'the question was asked');
check($h->byText('Which city spent the most last month?') !== null, 'its bubble shows');

// The panels toggle from the toolbar.
$s->sidebarVisible = false;
$s->aiVisible = false;
$h->frame();
check($h->byText('AI Assistant') === null, 'the AI panel hides');
check($h->byText('Tables (7)') === null, 'the sidebar hides');
$s->sidebarVisible = true;
$s->aiVisible = true;
$h->frame();
check($h->byText('Tables (7)') !== null, 'and come back');

// ── A real SQLite file: the tree, the grid and the queries read it ──────────
$dbPath = sys_get_temp_dir() . '/quarry-ui-test.db';
@unlink($dbPath);
$seed = \MyPHP\Plugins\Sqlite\Sqlite::open($dbPath);
$seed->execute('CREATE TABLE cities (id INTEGER PRIMARY KEY, name TEXT NOT NULL, population INTEGER, founded_at TEXT)');
$seed->execute('INSERT INTO cities (name, population, founded_at) VALUES (?, ?, ?)', 'Lisbon', 545000, '2000-01-01');
$seed->execute('INSERT INTO cities (name, population, founded_at) VALUES (?, ?, ?)', 'Oslo', 700000, null);
$seed->execute('CREATE VIEW big_cities AS SELECT * FROM cities WHERE population > 600000');
$seed->execute('CREATE TABLE events (id INTEGER PRIMARY KEY, kind TEXT, at TEXT)');
for ($i = 1; $i <= 350; $i++) {
    $seed->execute('INSERT INTO events (kind, at) VALUES (?, ?)', $i % 2 ? 'a' : 'b', '2026-01-01');
}
$seed->close();

$s->connect($dbPath);
same(true, $s->connected(), 'the file is connected');
same('SQLite 3.53.4 : quarry-ui-test.db', $s->connectionLabel(), 'the pill names the file');
same(
    ['cities', 'events'],
    array_map(static fn(array $i): string => $i['name'], $s->tree()['Tables']),
    'the file\'s table is in the tree',
);
same(
    ['big_cities'],
    array_map(static fn(array $i): string => $i['name'], $s->tree()['Views']),
    'and its view',
);
same(
    ['id', 'name', 'population', 'founded_at'],
    array_column($s->columns('cities'), 'name'),
    'the columns come from PRAGMA',
);
$s->select('cities');
same(2, $s->rowCount('cities'), 'the row count is the file\'s');
same(null, $s->rows('cities')[1]['founded_at'], 'the NULL reads as null');
same(
    'SELECT * FROM "cities" LIMIT 300',
    end($s->history)['sql'],
    'choosing the table is remembered in the history',
);

// The Queries tab runs SQL: its rows land in the grid, the run in the history.
$s->sql = 'SELECT name, population FROM cities ORDER BY population DESC';
$s->runQuery();
same(true, $s->queryMode, 'the grid shows the query');
same(['name', 'population'], $s->result?->columns, 'the result\'s columns');
same('Oslo', $s->result?->values[0][0], 'the heaviest city first');
same(2, $s->result?->values === null ? -1 : count($s->result->values), 'both rows came back');
same(null, end($s->history)['error'], 'the run is in the history without an error');

// A failing query reports instead of throwing, and lands in the history too.
$s->runQuery('SELECT * FROM nope');
check($s->dbError !== '', 'the error is reported');
same('SELECT * FROM nope', end($s->history)['sql'], 'the failed query is in the history');
$s->runQuery('SELECT name FROM cities'); // a good run again clears it
same('', $s->dbError, 'the next good run clears the error');

// The connected view: the file's pill, its tree, its rows, its query.
$h2 = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1280, 820);
$h2->frame();
check($h2->byText('SQLite 3.53.4 : quarry-ui-test.db') !== null, 'the connected pill');
check($h2->byText('Tables (2)') !== null, 'the file\'s table in the tree');
check($h2->byText('Oslo') !== null, 'the query\'s rows in the grid');
check($h2->byText('Query') !== null, 'the query\'s tab');
check($h2->byText('1-2 of 2 rows') !== null, 'the result\'s row count');
check($h2->byText('quarry-ui-test.db') !== null, 'the footer names the file');

// The Queries and History tabs of the open file: the SQL field, and the runs.
$s->sidebarTab = 'queries';
$h2->frame();
check($h2->byText('Run') !== null, 'the Queries tab\'s Run button');
$s->sidebarTab = 'history';
$h2->frame();
check($h2->byText('SELECT name, population FROM cities ORDER BY population DESC') !== null, 'the History tab lists the run');

// The filter's WHERE condition narrows the file's rows, live; a bad one is
// reported and reads no rows.
$s->filter = 'population > 600000';
same(1, count($s->rows('cities')), 'the filter narrows the rows');
same(1, $s->rowCount('cities'), 'the count follows the filter');
$s->filter = 'nope = 1';
same([], $s->rows('cities'), 'a bad filter reads no rows');
check($s->dbError !== '', 'and is reported');
$s->filter = '';
$s->dbError = '';

// The pager walks the file's rows in pages of 300.
$s->select('events');
same(300, count($s->rows('events')), 'the first page holds 300 rows');
same(350, $s->rowCount('events'), 'the file holds 350');
$s->page = 1;
same(50, count($s->rows('events')), 'the second page the rest');

// The connected view's status bar counts the page.
$s->page = 0;
$h3 = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 1280, 820);
$h3->frame();
check($h3->byText('1-300 of 350 rows') !== null, 'the first page\'s count');
$s->page = 1;
$h3->frame();
check($h3->byText('301-350 of 350 rows') !== null, 'the second page\'s count');
$s->page = 0;

// The export writes the grid's rows: CSV quotes what needs it, JSON keeps nulls.
same(
    "kind,at\na,2026-01-01\n\"x,y\",\"q\"\"z\"\n",
    $s->exportData(
        ['kind', 'at'],
        [['kind' => 'a', 'at' => '2026-01-01'], ['kind' => 'x,y', 'at' => 'q"z']],
        'csv',
    ),
    'the CSV quotes the fields that need it',
);
same(
    [['kind' => 'a'], ['kind' => null]],
    json_decode($s->exportData(['kind'], [['kind' => 'a'], ['kind' => null]], 'json'), true),
    'the JSON keeps the nulls',
);
[$cols, $rows] = $s->gridData();
same(['id', 'kind', 'at'], $cols, 'the grid\'s columns');
same(300, count($rows), 'the grid\'s rows');

// Row editing writes to the file: the cell's editor, the update, NULL back,
// Escape closing without writing.
$s->select('cities');
$s->beginEdit(1, 'name');
same([1, 'name'], $s->editing, 'the cell is being edited');
$s->editText = 'Oslo NOR';
$s->commitEdit();
same(null, $s->editing, 'the editor closed');
same('Oslo NOR', $s->rows('cities')[1]['name'], 'the update is in the rows');
same('Updated cities.name', $s->notice, 'the notice says what happened');
$s->beginEdit(1, 'founded_at');
same('', $s->editText, 'a NULL opens the editor empty');
$s->editText = '';
$s->commitEdit();
same(null, $s->rows('cities')[1]['founded_at'], 'empty writes NULL');
$s->beginEdit(0, 'name');
$s->cancelEdit();
same(null, $s->editing, 'Escape closes the editor');
same('Lisbon', $s->rows('cities')[0]['name'], 'and writes nothing');

// A view's cell does not edit, and + Row inserts a row of defaults.
$s->select('big_cities');
$s->beginEdit(0, 'name');
same(null, $s->editing, 'a view\'s cell does not edit');
$s->select('events');
$s->addRow();
same(351, $s->rowCount('events'), 'the row was inserted');
same('Added a row to events', $s->notice, 'the notice says so');

@unlink($dbPath);

echo "quarry ui test passed\n";
