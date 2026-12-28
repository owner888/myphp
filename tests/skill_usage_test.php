<?php

// Run the usage reference's actual view.php snippets, not copies of their implementation.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{AccessNode, Content, Role};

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

    $state = new class {
        public string $units = 'metric';
        public array $changes = [];
    };
    $h = $view('observation', $state);
    same([], $state->changes, 'onChange does not fire initially');
    $h->clickText('Imperial');
    $h->frame(3);
    same('imperial', $state->units, 'Picker writes actual property');
    same([['metric', 'imperial']], $state->changes, 'old/new change');
    $h->clickText('Imperial');
    $h->frame(3);
    same(1, count($state->changes), 'same selection has no change event');
    $state->units = 'metric';
    $h->frame(3);
    same(
        [
            ['metric',   'imperial'],
            ['imperial', 'metric'],
        ],
        $state->changes,
        'external state observed',
    );

    $notes = new class {
        public array $notes = [7 => ['id' => 7, 'title' => 'Ideas', 'body' => 'Plant herbs']];
        public ?int $selected = null;
        public \NavigationSplitViewVisibility $visibility = \NavigationSplitViewVisibility::automatic;
    };
    $split = $view('adaptive-split', $notes);
    check($split->byLabel('Hide Sidebar') !== null, 'desktop: one split');
    $split->clickLabel('Ideas');
    $split->frame(3);
    same(7, $notes->selected, 'data ID, not list offset');
    $split->rt->touch = true;
    foreach ([[1032, 1376, true], [1376, 1032, true], [390, 844, false], [844, 390, false]] as [
        $split->w,
        $split->h,
        $tablet,
    ]) {
        $split->frame(3);
        same($tablet, $split->byLabel('Hide Sidebar') !== null, "split at {$split->w}×{$split->h}");
        check($split->byText('Plant herbs') !== null, 'resize keeps the selected note');
    }
    $split->clickLabel('Back');
    $split->frame(3);
    same(null, $notes->selected, 'compact Back clears selection');
    [$split->w, $split->h] = [1032, 1376];
    $split->frame(3);
    check($split->byText('Choose a note') !== null, 'widening after Back keeps the empty detail');

    // Desktop push buttons infer their role; touch cells set it explicitly. Check the role
    // and disabled state exposed to accessibility, and exercise hit testing in both layouts.
    $disabled = static function (Headless $h): ?bool {
        foreach ($h->rt->accessTree->nodes as $n) {
            if ($n->role === Role::BUTTON && $n->label === 'Export') {
                return ($n->states & AccessNode::DISABLED) !== 0;
            }
        }
        return null;
    };
    foreach (['desktop' => false, 'touch' => true] as $layout => $touch) {
        $state = new class {
            public bool $available = false, $locked = false;
            public int $exports = 0;
        };
        $h = $view('disabled-form', $state);
        $h->rt->touch = $touch;
        $h->input->push(['accessOn']);
        $h->frame(3);
        same(true, $disabled($h), "$layout: disabled direct Form Button is disabled to accessibility");
        $h->clickText('Export');
        $h->frame(3);
        same(0, $state->exports, "$layout: disabled direct Form Button action never runs");
        $state->available = true;
        $h->frame(3);
        same(false, $disabled($h), "$layout: enabled Form Button");
        $h->clickText('Export');
        $h->frame(3);
        same(1, $state->exports, "$layout: enabled Form Button runs");
        $state->locked = true;
        $h->frame(3);
        same(true, $disabled($h), "$layout: inherited disabled state");
        $h->clickText('Export');
        $h->frame(3);
        same(1, $state->exports, "$layout: inherited disabled prevents action");
        $state->locked = false;
        $state->available = false;
        $h->frame(3);
        $h->clickText('Export');
        $h->frame(3);
        same(1, $state->exports, "$layout: disabled again");
    }

    $state = new class {
        public bool $show = false;
        public string $draft = '', $saved = '';
    };
    $h = $view('finite-sheet', $state);
    $h->clickText('Edit message');
    $h->frame(3);
    usleep(700000);
    $h->frame(3);
    check($state->show && $h->byLabel('Text') !== null, 'finite Form sheet presents text field');
    $h->clickLabel('Text');
    $h->type(' Hello ');
    $h->frame(3);
    $h->click(10, 10);
    $h->frame(3);
    check($state->show, 'outside click cannot dismiss content with interactiveDismissDisabled');
    $h->clickText('Done');
    $h->frame(3);
    usleep(700000);
    $h->frame(3);
    same('Hello', $state->saved, 'reachable sheet action commits typed draft');
    check(!$state->show && $h->byText('Message: Hello') !== null, 'closed and root observes change');

    $state = new class {
        public \NavigationPath $path;

        public function __construct()
        {
            $this->path = new \NavigationPath();
        }
    };
    $h = $view('navigation', $state);
    // Toolbar controls now slide with the destination. Frame count is
    // not elapsed time, particularly on a fast headless runner.
    $now = $h->rt->now;
    $h->rt->clock = static function () use (&$now): int {
        return $now;
    };
    check($h->byText('Help library') !== null, 'root page title');
    $h->clickText('Setup');
    $now += 1_000_000_000;
    $h->frame(3);
    same('/manual/setup', $state->path->path(), 'native route');
    check($h->byText('Manual: setup') !== null, 'typed destination param');
    [$x, , $width] = $h->rect($h->byLabel('Back'));
    check($x >= 0 && $x + $width <= $h->w, 'the destination Back button is on screen');
    $h->clickLabel('Back');
    $now += 1_000_000_000;
    $h->frame(3);
    check($state->path->isEmpty() && $h->byText('Help library') !== null, 'native back and root title');
    $state->path->append('/manual/maintenance');
    $h->frame(1);
    $now += 1_000_000_000;
    $h->frame(3);
    check($h->byText('Manual: maintenance') !== null, 'programmatic route');

    $state = new class {
        public array $rows = ['Mon' => 18, 'Tue' => 23];
        public ?string $day = null;
    };
    $h = $view('chart', $state);
    $mark = $h->byLabel('Day: Tue, High: 23');
    check($mark !== null, 'accessible native chart mark');
    [$x, $y] = $h->middle($mark);
    $h->hover($x, $y);
    $h->frame(3);
    same('Tue', $state->day, 'chart selection binding');
    check($h->byText('Selected: Tue 23') !== null, 'derived selection details');
    $state->rows = [];
    $h->frame(3);
    check(
        $h->byText('No weather') !== null && $h->byText('Selected: none') !== null,
        'empty data never shows stale selected date',
    );
    $state->rows = ['Fri' => 31];
    $h->frame(3);
    check($h->byLabel('Day: Fri, High: 31') !== null, 'single-point native chart');
} finally {
    foreach (glob("$dir/*.php") ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}
