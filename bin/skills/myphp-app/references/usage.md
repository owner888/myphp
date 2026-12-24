# Verified native UI usage patterns

These small `view.php` examples are exercised by `tests/skill_usage_test.php` against the bundled SDK. Use the relevant rule, not all the examples at once. They are headless interaction checks, not substitutes for target-platform UI verification. See [API index](api/index.md) for exact signatures and `references/pitfalls.md` for other debugging advice.

## One adaptive list and detail

Keep notes keyed by stable ID (not row number), e.g. `public array $notes = [7 => ['id' => 7, 'title' => 'Ideas', 'body' => 'Plant herbs']]`. State also holds `public ?int $selected = null` and `public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::automatic`. On deletion clear selection or select a surviving ID. The same view runs on desktop, both tablet orientations and a phone. Back in a compact stack clears selection, not the note.

<!-- usage: adaptive-split -->
```php
<?php
return fn() => NavigationSplitView(
    sidebar: ListView($this->notes, id: 'id', selection: $this->selected)(
        fn(array $note) => Label(Text(verbatim: $note['title']), systemImage: 'doc'),
    )->navigationTitle('Notes'),
    detail: $this->selected === null
        ? Text('Choose a note')
        : Text(verbatim: $this->notes[$this->selected]['body'])->navigationTitle('Note'),
    columnVisibility: $this->visibility,
);
```

## Reference binding and change observation

Bind actual state properties, not values copied from a filtered list or a loop. For filtered data, retain stable IDs and resolve the corresponding source property by ID. `onChange` receives old and new values; it does not fire at initial rendering. For ordinary state use automatic observation; do not add manual refresh or mutate state while building a view.

Given `public string $units = 'metric'` and `public array $changes = []` in AppState:

<!-- usage: observation -->
```php
<?php
return fn() => Form()(Section(header: 'Measurements')(
    Picker('Units', selection: $this->units)(
        Text('Metric')->tag('metric'), Text('Imperial')->tag('imperial'),
    )->pickerStyle(PickerStyle::segmented),
    Text(verbatim: 'Units: ' . $this->units),
))->onChange(of: $this->units, action: function ($old, $new) {
    $this->changes[] = [$old, $new];
});
```

## Native Form buttons and domain guards

Use direct native Form controls. A disabled button must not invoke its action; keep a domain guard as well when direct method calls must reject invalid operations. Test disabled and enabled states, including an inherited disabled modifier. An explicit `label: Text(...)` is supported when you need a custom label, but is not required for disabled Form buttons in 1.214.0 and later.

Given `public bool $available = false`, `public bool $locked = false`, and `public int $exports = 0`:

<!-- usage: disabled-form -->
```php
<?php
return fn() => Form()(Section(header: 'Export options')(
    Button('Export', action: fn() => $this->exports++)->disabled(!$this->available),
    Text(verbatim: 'Exports: ' . $this->exports),
))->disabled($this->locked);
```

## Compact desktop sheets

`Form()` is a scrolling ListView. For a small desktop sheet returning a Form, constrain **both width and height**; a width-only frame can leave its action rows outside the usable modal area. Choose dimensions that fit the actual content and target window. A naturally sized `VStack` is another option for small content. For adaptive phone/tablet presentation, use platform metrics and test real layouts instead of hard-coding desktop dimensions everywhere.

Apply `interactiveDismissDisabled(true)` to the **content returned by the sheet closure**, not the presenter or a nested Section. Bind the actual presentation property and draft properties. After presentation animations settle, test typing, reachable actions, dismissal, and root refresh.

Given `public bool $show = false`, `public string $draft = ''`, `public string $saved = ''`:

<!-- usage: finite-sheet -->
```php
<?php
return fn() => VStack(spacing: 12)(
    Text('Message settings'),
    Text(verbatim: 'Message: ' . $this->saved),
    Button('Edit message', action: function () {
        $this->draft = $this->saved;
        $this->show = true;
    }),
)->sheet(isPresented: $this->show, content: fn() => Form()(Section(header: 'Message')(
    TextField('Text', text: $this->draft),
    Button('Done', action: function () {
        $this->saved = trim($this->draft);
        $this->show = false;
    }),
))->frame(width: 340, height: 220)->interactiveDismissDisabled(true));
```

## Navigation titles and typed destinations

Keep the `NavigationPath` object in app state. Put `navigationTitle` on the root page and each destination, not only on the surrounding NavigationStack. Destination parameters match route pattern names and types; a separate `pages/*.php` file returning a closure is also supported. Test actual links, Back and programmatic navigation, including new data and tab switches when relevant.

Given `public NavigationPath $path`, initialized once with `new NavigationPath()`:

<!-- usage: navigation -->
```php
<?php
return fn() => NavigationStack(path: $this->path)(
    ListView()(Section(header: 'Manuals')(
        NavigationLink('Setup', value: '/manual/setup'),
        NavigationLink('Maintenance', value: '/manual/maintenance'),
    ))->navigationTitle('Help library'),
)->navigationDestination(for: '/manual/{topic}', destination: fn(string $topic) =>
    Text(verbatim: 'Manual: ' . $topic)->navigationTitle('Manual'),
);
```

## Dynamic data and derived selection state

A selection key may outlive the row it referred to, for example after filtering, deleting or replacing data. Calculate summaries and visible selection from the **current** data; do not display stale details or mutate state during view construction. In a chart, test selection, data replacement, single points and empty states. Use proper `PlottableValue` labels so marks expose meaningful accessibility information.

Given `public array $rows = ['Mon' => 18, 'Tue' => 23]` and `public ?string $day = null`:

<!-- usage: chart -->
```php
<?php
return fn() => VStack(spacing: 12)(
    Text('Daily highs'),
    Text(verbatim: isset($this->rows[$this->day ?? ''])
        ? 'Selected: ' . $this->day . ' ' . $this->rows[$this->day]
        : 'Selected: none'),
    $this->rows === [] ? ContentUnavailableView('No weather', systemImage: 'sun.max')
        : Chart($this->rows)(fn($high, $day) => BarMark(
            x: PlottableValue::value('Day', $day), y: PlottableValue::value('High', $high),
        ))->chartXSelection(value: $this->day)->frame(height: 220),
)->padding(16);
```

## Verification discipline

Inspect relevant files and exact APIs once, then implement the requested behavior. Verify analyze, real headless interactions and native screenshot after edits. Test normal and invalid actions, public API contracts, state changes outside the UI, empty/dynamic data and selection, not just the initial screenshot. Fix a specific observed failure and repeat affected checks. Once the acceptance criteria and all required checks pass, report actual evidence rather than adding speculative changes. A successful compile, model claim or headless test alone is not device verification.
