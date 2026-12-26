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

echo "quarry ui test passed\n";
