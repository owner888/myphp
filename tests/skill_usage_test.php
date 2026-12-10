<?php
// Run the usage reference's actual view.php snippets, not copies of their implementation.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Key, Node};

$usage = (string) file_get_contents(dirname(__DIR__) . '/bin/skills/myphp-app/references/usage.md');
$dir = sys_get_temp_dir() . '/myphp-skill-usage-' . getmypid();
mkdir($dir, 0700);
try {
    $view = static function (string $name, object $state) use ($usage, $dir): Headless {
        if (preg_match('/<!-- usage: ' . preg_quote($name, '/') . ' -->\R```php\R(.*?)\R```/s', $usage, $m) !== 1) {
            throw new \RuntimeException("Missing usage example $name");
        }
        $file = "$dir/$name.php";
        file_put_contents($file, $m[1] . "\n");
        $h = new Headless(Content::file($file, $state)->view, 600, 460);
        $h->frame(3);
        return $h;
    };

    $state = new class { public string $units = 'metric'; public array $changes = []; };
    $h = $view('observation', $state);
    same([], $state->changes, 'onChange does not fire initially');
    $h->clickText('Imperial'); $h->frame(3);
    same('imperial', $state->units, 'Picker writes actual property');
    same([['metric', 'imperial']], $state->changes, 'old/new change');
    $h->clickText('Imperial'); $h->frame(3);
    same(1, count($state->changes), 'same selection has no change event');
    $state->units = 'metric'; $h->frame(3);
    same([['metric', 'imperial'], ['imperial', 'metric']], $state->changes, 'external state observed');

    $state = new class { public bool $available = false, $locked = false; public int $exports = 0; };
    $h = $view('disabled-form', $state);
    $row = static function (Headless $h): ?Node {
        // Find the native button row, not its child text.
        $walk = function (Node $n) use (&$walk, $h): ?Node {
            if ($n->role === \MyPHP\UI\Role::BUTTON && $h->byText('Export', $n) !== null) { return $n; }
            foreach ($n->kids as $k) { if (($r = $walk($k)) !== null) { return $r; } }
            return null;
        };
        $r = $walk($h->root); $walk = null;
        return $r;
    };
    check($row($h)?->isDisabled() === true, 'disabled direct Form Button row is disabled to accessibility/hit testing');
    $h->clickText('Export'); $h->frame(3);
    same(0, $state->exports, 'disabled direct Form Button action never runs');
    $state->available = true; $h->frame(3);
    check($row($h)?->isDisabled() === false, 'enabled native row');
    $h->clickText('Export'); $h->frame(3);
    same(1, $state->exports, 'enabled Form Button runs');
    $state->locked = true; $h->frame(3);
    check($row($h)?->isDisabled() === true, 'inherited disabled state');
    $h->clickText('Export'); $h->frame(3);
    same(1, $state->exports, 'inherited disabled prevents action');
    $state->locked = false; $state->available = false; $h->frame(3);
    $h->clickText('Export'); $h->frame(3);
    same(1, $state->exports, 'disabled again');

    $state = new class { public bool $show = false; public string $draft = '', $saved = ''; };
    $h = $view('finite-sheet', $state);
    $h->clickText('Edit message'); $h->frame(3); usleep(700000); $h->frame(3);
    check($state->show && $h->byLabel('Text') !== null, 'finite Form sheet presents text field');
    $h->clickLabel('Text'); $h->type(' Hello '); $h->frame(3);
    $h->click(10, 10); $h->frame(3);
    check($state->show, 'outside click cannot dismiss content with interactiveDismissDisabled');
    $h->clickText('Done'); $h->frame(3); usleep(700000); $h->frame(3);
    same('Hello', $state->saved, 'reachable sheet action commits typed draft');
    check(!$state->show && $h->byText('Message: Hello') !== null, 'closed and root observes change');

    $state = new class { public \NavigationPath $path; public function __construct() { $this->path = new \NavigationPath(); } };
    $h = $view('navigation', $state);
    check($h->byText('Help library') !== null, 'root page title');
    $h->clickText('Setup'); $h->frame(3);
    same('/manual/setup', $state->path->path(), 'native route');
    check($h->byText('Manual: setup') !== null, 'typed destination param');
    $h->clickLabel('Back'); $h->frame(3);
    check($state->path->isEmpty() && $h->byText('Help library') !== null, 'native back and root title');
    $state->path->append('/manual/maintenance'); $h->frame(3);
    check($h->byText('Manual: maintenance') !== null, 'programmatic route');

    $state = new class { public array $rows = ['Mon' => 18, 'Tue' => 23]; public ?string $day = null; };
    $h = $view('chart', $state);
    $mark = $h->byLabel('Day: Tue, High: 23');
    check($mark !== null, 'accessible native chart mark');
    [$x, $y] = $h->middle($mark); $h->hover($x, $y); $h->frame(3);
    same('Tue', $state->day, 'chart selection binding');
    check($h->byText('Selected: Tue 23') !== null, 'derived selection details');
    $state->rows = []; $h->frame(3);
    check($h->byText('No weather') !== null && $h->byText('Selected: none') !== null, 'empty data never shows stale selected date');
    $state->rows = ['Fri' => 31]; $h->frame(3);
    check($h->byLabel('Day: Fri, High: 31') !== null, 'single-point native chart');
} finally {
    foreach (glob("$dir/*.php") ?: [] as $file) { unlink($file); }
    rmdir($dir);
}
