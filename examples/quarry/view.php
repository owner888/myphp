<?php

// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads.
declare(strict_types=1);

// The look, as Quarry draws it: the dark grays, the selection blue, the green connection pill.
$C_TOOLBAR = 0x21252c;
$C_SIDEBAR = 0x1a1e24;
$C_PANEL = 0x1b1f26;
$C_BG = 0x16191e;
$C_LINE = 0x2a2f37;
$C_TEXT = 0xdfe3e8;
$C_MUTED = 0x8a919c;
$C_DIM = 0x5b626d;
$C_BLUE = 0x4a8ff0;
$C_SEL = 0x2e63c9;
$C_CURSOR = 0x2c4d7d;
$C_GRIDHEAD = 0x21252c;
$C_ROW_A = 0x1c1f25;
$C_ROW_B = 0x181b20;
$C_GREEN = 0x21a558;
$C_CHECK = 0x3fb950;
$C_BUBBLE = 0x2a3444;
$C_TOOLROW = 0x22272f;
$C_INPUT = 0x3a414c;
$C_SEND = 0x2f6fd0;
$C_PILL = 0x3d434c;

/** The tree's icon of a kind: a table's cells, an eye, ƒx, ⟨…⟩. */
$symbol = fn(string $kind) => match ($kind) {
    'table' => Image(systemName: 'tablecells')->foregroundStyle(Color::rgb($C_BLUE)),
    'view' => Image(systemName: 'eye')->foregroundStyle(Color::rgb($C_MUTED)),
    default => Text(verbatim: $kind === 'function' ? 'ƒx' : '⟨·⟩')
        ->font(Font::system(size: 10))
        ->monospaced()
        ->foregroundStyle(Color::rgb($C_MUTED)),
};

/** One quiet toolbar icon button, brightening under the pointer as macOS's do. */
$toolIcon = fn(string $name, ?Closure $action = null) => Button(
    label: Image(systemName: $name)
        ->font(Font::system(size: 15))
        ->foregroundStyle(Color::rgb(($this->hover['tool:' . $name] ?? false) ? 0xdfe3e8 : $C_MUTED)),
    action: $action ?? fn() => null,
)
    ->buttonStyle(ButtonStyle::borderless)
    ->onHover(fn(bool $h) => $this->hover['tool:' . $name] = $h);

/** A separator between toolbar icon groups. */
$toolSep = fn() => Rectangle()->fill(Color::rgb($C_LINE))->frame(width: 1, height: 20);

// ── The toolbar, over which the window drags; the connection pill centered ─
// The pill shows the file chosen, or the demo shop; pressing it opens the
// system's file picker.
$toolbar = fn() => ZStack(alignment: \Alignment::center)(
    Button(
        label: Text(verbatim: $this->connectionLabel())
            ->font(Font::system(size: 12))
            ->fontWeight(Weight::semibold)
            ->foregroundStyle(Color::white)
            ->padding(\Edge::horizontal, 14)
            ->padding(\Edge::vertical, 6)
            ->background(Color::rgb(($this->hover['pill'] ?? false) ? 0x27b965 : $C_GREEN))
            ->cornerRadius(6),
        action: fn() => $this->choose(),
    )
        ->buttonStyle(ButtonStyle::borderless)
        ->onHover(fn(bool $h) => $this->hover['pill'] = $h),
    HStack(spacing: 14)(
        $toolIcon('sidebar.left', fn() => $this->sidebarVisible = !$this->sidebarVisible),
        $toolIcon('line.3.horizontal'),
        $toolIcon('line.horizontal.3.decrease'),
        $toolSep(),
        $toolIcon('arrow.uturn.backward'),
        $toolIcon('arrow.uturn.forward'),
        $toolIcon('eye'),
        $toolIcon('checkmark'),
        Spacer(),
        $toolIcon('arrow.clockwise'),
        $toolIcon('square.and.arrow.up'),
        $toolIcon('sparkles', fn() => $this->aiVisible = !$this->aiVisible),
        $toolSep(),
        $toolIcon('sidebar.right'),
        $toolIcon('gearshape'),
    )
        ->padding(\Edge::leading, 84) // the traffic lights' room
        ->padding(\Edge::trailing, 16),
)
    ->frame(height: 48)
    ->background(Color::rgb($C_TOOLBAR))
    ->gesture(WindowDragGesture());

// ── The sidebar: Items / Queries / History, the search, the schema tree ────
$treeRow = fn(array $item) => HStack(spacing: 7)(
    $symbol($item['kind'])->frame(width: 16),
    Text(verbatim: $item['name'])->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_TEXT))->lineLimit(1),
)
    ->padding(\Edge::horizontal, 6)
    ->frame(height: 24, alignment: \Alignment::leading)
    ->frame(maxWidth: INF)
    ->background(
        $this->table === $item['name']
            ? Color::rgb($C_SEL)
            : (($this->hover['row:' . $item['name']] ?? false) ? Color::rgb(0x232830) : Color::clear),
    )
    ->cornerRadius(5)
    ->onTapGesture(fn() => $this->select($item['name']))
    ->onHover(fn(bool $h) => $this->hover['row:' . $item['name']] = $h);

$treeGroup = fn(string $name, array $items) => VStack(spacing: 1)(
    HStack(spacing: 5)(
        Image(systemName: $this->isCollapsed($name) ? 'chevron.right' : 'chevron.down')
            ->font(Font::system(size: 9))
            ->foregroundStyle(Color::rgb($C_DIM)),
        Text(verbatim: "$name (" . count($items) . ')')
            ->font(Font::system(size: 11.5))
            ->foregroundStyle(Color::rgb($C_MUTED)),
    )
        ->frame(height: 22)
        ->onTapGesture(fn() => $this->toggle($name)),
    ...$this->isCollapsed($name) ? [] : array_map($treeRow, $items),
);

$itemsTab = fn() => VStack(spacing: 0)(
    SearchField($this->query, 'Search for item…')
        ->controlSize(ControlSize::small)
        ->padding(\Edge::horizontal, 8)
        ->padding(\Edge::vertical, 8),
    ScrollView(Axis::vertical)(
        VStack(spacing: 1)(
            ...array_map(
                fn(string $name, array $items) => $treeGroup($name, $items),
                array_keys($this->tree()),
                array_values($this->tree()),
            ),
        )
            ->padding(\Edge::horizontal, 8)
            ->padding(\Edge::vertical, 4),
    ),
)
    ->frame(maxWidth: INF, maxHeight: INF);

$plainList = fn(array $rows) => ScrollView(Axis::vertical)(
    VStack(spacing: 1)(
        ...array_map(
            fn(string $row) => HStack(spacing: 6)(
                Image(systemName: 'clock.arrow.circlepath')
                    ->font(Font::system(size: 10))
                    ->foregroundStyle(Color::rgb($C_DIM)),
                Text(verbatim: $row)->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_MUTED))->lineLimit(1),
            )
                ->padding(\Edge::horizontal, 8)
                ->frame(height: 24),
            $rows,
        ),
    )
        ->padding(\Edge::horizontal, 8)
        ->padding(\Edge::vertical, 4),
);

// The Queries tab of an open file: SQL to run, and the Run button beside it.
$queriesTab = fn() => VStack(spacing: 8)(
    TextField('', $this->sql, 'SELECT …')
        ->textFieldStyle(TextFieldStyle::plain)
        ->onSubmit(fn() => $this->runQuery())
        ->padding(\Edge::horizontal, 8)
        ->padding(\Edge::vertical, 6)
        ->border(Color::rgb($C_INPUT), 1)
        ->cornerRadius(6),
    Button(
        label: Text('Run')
            ->font(Font::system(size: 12))
            ->fontWeight(Weight::semibold)
            ->foregroundStyle(Color::white)
            ->padding(\Edge::horizontal, 12)
            ->padding(\Edge::vertical, 4)
            ->background(Color::rgb(0x2f81f7))
            ->cornerRadius(6),
        action: fn() => $this->runQuery(),
    )
        ->buttonStyle(ButtonStyle::borderless),
)
    ->padding(\Edge::horizontal, 10)
    ->padding(\Edge::vertical, 8)
    ->frame(maxWidth: INF, alignment: \Alignment::leading)
    ->frame(maxHeight: INF, alignment: \Alignment::top);

// The History tab of an open file: what ran this session, newest first; a row
// runs its query again.
$historyTab = fn() => $this->history === []
    ? Text(verbatim: 'Nothing ran yet. Choose a table or run a query.')
        ->font(Font::system(size: 11.5))
        ->foregroundStyle(Color::rgb($C_DIM))
        ->padding(\Edge::horizontal, 10)
        ->padding(\Edge::vertical, 8)
        ->frame(maxWidth: INF, alignment: \Alignment::leading)
        ->frame(maxHeight: INF, alignment: \Alignment::top)
    : ScrollView(Axis::vertical)(
        VStack(spacing: 1)(
            ...array_map(
                fn(array $e) => Button(
                    label: Text(verbatim: $e['sql'])
                        ->font(Font::system(size: 11, design: FontDesign::monospaced))
                        ->foregroundStyle(Color::rgb(($e['error'] ?? null) !== null ? 0xf85149 : $C_MUTED))
                        ->lineLimit(1),
                    action: fn() => $this->runQuery($e['sql']),
                )
                    ->buttonStyle(ButtonStyle::borderless)
                    ->padding(\Edge::horizontal, 8)
                    ->frame(height: 24)
                    ->frame(maxWidth: INF, alignment: \Alignment::leading),
                array_reverse($this->history),
            ),
        )
            ->padding(\Edge::horizontal, 4)
            ->padding(\Edge::vertical, 4),
    );

$sidebar = fn() => VStack(spacing: 0)(
    HStack(spacing: 0)(
        ...array_map(
            fn(string $id, string $label) => Button(
                label: Text(verbatim: $label)
                    ->font(Font::system(size: 12))
                    ->foregroundStyle(Color::rgb($this->sidebarTab === $id ? $C_TEXT : $C_MUTED)),
                action: fn() => $this->sidebarTab = $id,
            )
                ->buttonStyle(ButtonStyle::borderless)
                ->padding(\Edge::horizontal, 10)
                ->padding(\Edge::vertical, 5)
                ->background($this->sidebarTab === $id ? Color::rgb($C_PILL) : Color::clear)
                ->cornerRadius(6),
            ['items' => 'Items', 'queries' => 'Queries', 'history' => 'History'],
            ['items', 'queries', 'history'],
        ),
    )
        ->padding(\Edge::horizontal, 8)
        ->padding(\Edge::top, 8)
        ->padding(\Edge::bottom, 2),
    $this->sidebarTab === 'items'
        ? $itemsTab()
        : ($this->sidebarTab === 'queries'
            ? ($this->connected()
                ? $queriesTab()
                : $plainList(['top_customers', 'orders_by_status', 'customer_order_summary']))
            : ($this->connected()
                ? $historyTab()
                : $plainList([
                    'SELECT o.status, COUNT(*) FROM orders o GROUP BY o.status',
                    'SELECT * FROM orders LIMIT 300',
                    'WITH top_customers AS (SELECT customer_id FROM orders) SELECT …',
                    'SHOW TABLES',
                    'DESCRIBE orders',
                ]))),
    Divider()->background(Color::rgb($C_LINE)),
    HStack(spacing: 6)(
        Image(systemName: 'plus')->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_MUTED)),
        Text(verbatim: $this->connected() ? basename($this->dbPath) : 'shop')->font(Font::system(size: 12.5))->foregroundStyle(Color::rgb($C_TEXT)),
    )
        ->padding(\Edge::horizontal, 10)
        ->frame(height: 34)
        ->frame(maxWidth: INF, alignment: \Alignment::leading),
)
    ->frame(width: 200)
    ->background(Color::rgb($C_SIDEBAR));

// ── The grid of the chosen table ────────────────────────────────────────────
// In the demo the widths are the shop's own, the last cut at the pane's edge
// as TablePlus cuts it; a file's columns get room by their names and types,
// the last stretched to fill the pane.
$colW = function (string $col, string $type = ''): float {
    if ($this->connected()) {
        $t = strtoupper($type);
        if (str_contains($t, 'DATE') || str_contains($t, 'TIME') || str_contains($col, '_at')) {
            return 185;
        }
        return max(76, min(240, 34 + 8 * max(mb_strlen($col), mb_strlen($t)) + 16));
    }
    return match ($col) {
    'id' => 92,
    'customer_id', 'product_id', 'order_id' => 135,
    'employee_id', 'quantity', 'rating', 'stock', 'orders' => 128,
    'status', 'avg_rating', 'ratings_count' => 122,
    'ordered_at', 'created_at' => 200,
    'shipped_at', 'lifetime' => 76, // cut at the pane's edge, as the original cuts it
    default => 140,
    };
};

$numCol = static fn(string $name): bool => in_array(
    $name,
    [
        'id',
        'customer_id',
        'employee_id',
        'product_id',
        'order_id',
        'quantity',
        'rating',
        'stock',
        'orders',
        'avg_rating',
        'ratings_count',
    ],
    true,
);

/** The columns' widths by name: fixed, the demo's last cut at the pane's edge as TablePlus cuts it. @return array<string, float> */
$layoutCols = function (?array $cols = null) use ($colW): array {
    $widths = [];
    foreach ($cols ?? $this->columns($this->table) as $col) {
        $widths[$col['name']] = $colW($col['name'], $col['type']);
    }
    if ($this->connected() && $widths !== []) {
        $total = array_sum($widths);
        if ($total > 753) { // the pane's room: scaled down, so no column pushes the window wider
            foreach ($widths as $k => $w) {
                $widths[$k] = max(48.0, $w * 753 / $total);
            }
        } else {
            $last = array_key_last($widths);
            $widths[$last] += 753 - $total;
        }
    }
    return $widths;
};

$gridHeader = fn(?array $cols = null) => HStack(spacing: 0)(
    ...array_map(
        function (array $col) use ($cols, $layoutCols, $C_TEXT, $C_DIM, $C_GRIDHEAD) {
            $widths = $layoutCols($cols);
            return HStack(spacing: 4)(
                Text(verbatim: $col['name'])
                    ->font(Font::system(size: 12))
                    ->fontWeight(Weight::semibold)
                    ->foregroundStyle(Color::rgb($C_TEXT))
                    ->fixedSize(), // the name keeps its width, so a narrow column cuts it mid-word as TablePlus cuts it
                Text(verbatim: $col['type'])->font(Font::system(size: 10))->foregroundStyle(Color::rgb($C_DIM)),
                Spacer(minLength: 0),
                Image(systemName: 'chevron.up.chevron.down')
                    ->font(Font::system(size: 8))
                    ->foregroundStyle(Color::rgb($C_DIM)),
            )
                ->padding(\Edge::horizontal, 8)
                ->frame(width: $widths[$col['name']], height: 28, alignment: \Alignment::leading)
                ->clipped()
                ->background(Color::rgb($C_GRIDHEAD));
        },
        $cols ?? $this->columns($this->table),
    ),
)
    ->frame(height: 28)
    ->background(Color::rgb($C_GRIDHEAD))
    ->overlay(Divider(), \Alignment::bottom);

$gridRow = fn(array $row, int $i, ?array $cols = null) => HStack(spacing: 0)(
    ...array_map(
        function (array $col) use ($row, $i, $cols, $layoutCols, $numCol, $C_CURSOR, $C_BLUE, $C_TEXT) {
            $name = $col['name'];
            $v = $row[$name] ?? '';
            $isNull = $v === null || $v === 'NULL'; // the file's NULLs and the demo's 'NULL' text
            $isCursor = !$this->queryMode && $i === $this->cursorRow && $name === Quarry::FIRST;
            $numeric = $this->connected()
                ? in_array(strtoupper($col['type']), ['INTEGER', 'INT', 'REAL', 'FLOAT', 'DOUBLE', 'NUMERIC', 'DECIMAL'], true)
                : $numCol($name);
            $isEditing = $this->editing === [$i, $name];
            return HStack(spacing: 0)(
                $isEditing
                    ? TextField('', $this->editText, $name)
                        ->textFieldStyle(TextFieldStyle::plain)
                        ->focused($this->editFocused)
                        ->onSubmit(fn() => $this->commitEdit())
                        ->font(Font::system(size: 12))
                    : Text(verbatim: $isNull ? 'NULL' : (string) $v)
                        ->font(Font::system(size: 12))
                        ->italic($isNull)
                        ->foregroundStyle($isNull ? Color::rgb($C_BLUE) : Color::rgb($C_TEXT))
                        ->fixedSize(), // a value wider than its column is cut at the edge, not ellipsized
            )
                ->padding(\Edge::horizontal, 10)
                ->frame(
                    width: $layoutCols($cols)[$name],
                    height: 21,
                    alignment: $numeric && !$isEditing ? \Alignment::trailing : \Alignment::leading,
                )
                ->clipped()
                ->background($isEditing ? Color::rgb(0x1f2c40) : ($isCursor ? Color::rgb($C_CURSOR) : Color::clear))
                ->onKeyPress(KeyEquivalent::escape, fn() => $this->cancelEdit())
                ->onTapGesture(fn() => $this->beginEdit($i, $name), count: 2);
        },
        $cols ?? $this->columns($this->table),
    ),
)
    ->frame(height: 21)
    ->background(
        ($i === $this->cursorRow && !$this->queryMode)
            ? Color::rgb(0x1f2c40)
            : Color::rgb($i % 2 ? $C_ROW_B : $C_ROW_A),
    )
    ->onTapGesture(function () use ($i) {
        if ($this->editing !== null && $this->editing[0] !== $i) {
            $this->commitEdit(); // clicking away writes what was being edited
        }
        $this->cursorRow = $i;
    });

$structureRow = fn(array $col, int $i) => HStack(spacing: 0)(
    Text(verbatim: $col['name'])->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_TEXT)),
    Spacer(),
    Text(verbatim: $col['type'])->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_MUTED)),
)
    ->padding(\Edge::horizontal, 10)
    ->frame(height: 24)
    ->background(Color::rgb($i % 2 ? $C_ROW_B : $C_ROW_A));

// The query's columns for the grid, and the grid itself: the query's result
// when one is showing, else the table's.
$resultCols = fn(): array => array_map(
    static fn(string $c): array => ['name' => $c, 'type' => ''],
    $this->result?->columns ?? [],
);

$grid = fn() => $this->queryMode && $this->result !== null
    ? ($this->gridMode === 'structure'
        ? ScrollView(Axis::vertical)(
            VStack(spacing: 0)(
                ...array_map(
                    $structureRow,
                    $resultCols(),
                    range(0, count($this->result->columns) - 1),
                ),
            ),
        )
        : ScrollView(Axis::vertical)(
            LazyVStack(spacing: 0)(
                ...array_map(
                    fn(array $row, int $i) => $gridRow(array_combine($this->result->columns, $row), $i, $resultCols()),
                    $this->result->values,
                    array_keys($this->result->values),
                ),
            ),
        ))
    : ($this->gridMode === 'structure'
        ? ScrollView(Axis::vertical)(
            VStack(spacing: 0)(
                ...array_map($structureRow, $this->columns($this->table), array_keys($this->columns($this->table))),
            ),
        )
        : ScrollView(Axis::vertical)(
            LazyVStack(spacing: 0)(
                ...array_map(
                    fn(array $row, int $i) => $gridRow($row, $i),
                    $this->rows($this->table),
                    array_keys($this->rows($this->table)),
                ),
            ),
        ));

// The little grid the AI panel shows its answer in.
$aiGrid = fn() => VStack(spacing: 0)(
    HStack(spacing: 0)(
        ...array_map(
            fn(string $h) => Text(verbatim: $h)
                ->font(Font::system(size: 11))
                ->foregroundStyle(Color::rgb($C_MUTED))
                ->padding(\Edge::horizontal, 8)
                ->padding(\Edge::vertical, 7)
                ->frame(maxWidth: INF, alignment: \Alignment::leading)
                ->background(Color::rgb($C_TOOLROW)),
            ['#', 'Customer (id)', 'Orders', 'Total spent', 'Favourite category (spent there)'],
        ),
    ),
    Divider()->background(Color::rgb($C_LINE)),
    ...array_map(
        fn(array $r, int $i) => HStack(spacing: 0)(
            ...array_map(
                fn(string $cell) => Text(verbatim: $cell)
                    ->font(Font::system(size: 12))
                    ->foregroundStyle(Color::rgb($C_TEXT))
                    ->padding(\Edge::horizontal, 8)
                    ->padding(\Edge::vertical, 8)
                    ->frame(maxWidth: INF, alignment: \Alignment::leading),
                $r,
            ),
        )
            ->background(Color::rgb($i % 2 ? $C_ROW_B : $C_ROW_A)),
        [
            ['1', 'Liam Garcia (578)',  '3', '17,980.74', 'Grocery (6,954.75)'],
            ['2', 'Chloe Kim (186)',    '5', '17,371.85', 'Grocery (4,765.16)'],
            ['3', 'Chloe Garcia (938)', '5', '16,802.21', 'Home & Kitchen (5,735.27)'],
            ['4', 'Diego Smith (445)',  '5', '16,385.58', 'Sports (5,480.64)'],
            ['5', 'Priya Nguyen (454)', '4', '16,337.09', 'Grocery (7,064.25)'],
        ],
        array_keys([1, 2, 3, 4, 5]),
    ),
)
    ->border(Color::rgb($C_LINE), 1)
    ->cornerRadius(6)
    ->clipped();

/** One tool call the assistant ran: > name args, done with a green check. */
$toolCall = fn(string $name, string $args) => HStack(spacing: 8)(
    Text(verbatim: '>')->font(Font::system(size: 12))->monospaced()->foregroundStyle(Color::rgb($C_DIM)),
    Text(verbatim: $name)
        ->font(Font::system(size: 12))
        ->monospaced()
        ->fontWeight(Weight::semibold)
        ->foregroundStyle(Color::rgb($C_TEXT)),
    $args === ''
        ? null
        : Text(verbatim: $args)
            ->font(Font::system(size: 11))
            ->monospaced()
            ->foregroundStyle(Color::rgb($C_MUTED))
            ->lineLimit(1),
    Spacer(),
    Image(systemName: 'checkmark.circle')->font(Font::system(size: 15))->foregroundStyle(Color::rgb($C_CHECK)),
)
    ->padding(\Edge::horizontal, 10)
    ->frame(minHeight: 32)
    ->background(Color::rgb($C_TOOLROW))
    ->cornerRadius(6);

$aiPanel = fn() => VStack(spacing: 10)(
    HStack(alignment: VerticalAlignment::top)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            Text('AI Assistant')
                ->font(Font::system(size: 13.5))
                ->fontWeight(Weight::semibold)
                ->foregroundStyle(Color::rgb($C_TEXT)),
            Text('Claude Code')->font(Font::system(size: 11))->foregroundStyle(Color::rgb($C_MUTED)),
        ),
        Spacer(),
        $toolIcon('gearshape'),
        $toolIcon('arrow.up.left.and.arrow.down.right'),
        $toolIcon('xmark', fn() => $this->aiVisible = false),
    ),
    ScrollView(Axis::vertical)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
            Text(
                'Who are our top 5 customers by total spent? Show their order count, total spent and favourite category.',
            )
                ->font(Font::system(size: 13))
                ->foregroundStyle(Color::rgb($C_TEXT))
                ->padding(10)
                ->frame(maxWidth: INF, alignment: \Alignment::leading)
                ->background(Color::rgb($C_BUBBLE))
                ->cornerRadius(8),
            $toolCall('schema_overview', '{"connection":"shop"}'),
            $toolCall('get_ddl', 'customer_order_summary'),
            $toolCall('run_sql', 'SELECT o.status, COUNT(*) n, SUM(o.total) t, SUM((SE…'),
            $toolCall('run_sql', 'WITH top_customers AS (SELECT o.customer_id, COLU…'),
            Text('These are the top 5 customers by total spent. The query returned 5 rows.')
                ->font(Font::system(size: 13))
                ->foregroundStyle(Color::rgb($C_TEXT)),
            $aiGrid(),
            Text("How it's counted:")
                ->font(Font::system(size: 13))
                ->fontWeight(Weight::semibold)
                ->foregroundStyle(Color::rgb($C_TEXT)),
            Text([
                Text(verbatim: '• Cancelled orders are left out. Your '),
                Text(verbatim: 'customer_order_summary')
                    ->font(Font::system(size: 12, design: FontDesign::monospaced))
                    ->background(Color::rgb(0x262c35)),
                Text(verbatim: ' view does the same, so these totals match its lifetime value.'),
            ])
                ->font(Font::system(size: 13))
                ->foregroundStyle(Color::rgb($C_TEXT)),
            ...array_map(
                fn(string $q) => Text(verbatim: $q)
                    ->font(Font::system(size: 13))
                    ->foregroundStyle(Color::rgb($C_TEXT))
                    ->padding(10)
                    ->frame(maxWidth: INF, alignment: \Alignment::leading)
                    ->background(Color::rgb($C_BUBBLE))
                    ->cornerRadius(8),
                $this->asked,
            ),
        ),
    ),
    HStack(spacing: 8)(
        TextField('', $this->draft, 'Ask about your data, or paste a query…')
            ->textFieldStyle(TextFieldStyle::plain)
            ->onSubmit(fn() => $this->ask()),
    )
        ->padding(\Edge::horizontal, 10)
        ->padding(\Edge::vertical, 9)
        ->border(Color::rgb($C_INPUT), 1)
        ->cornerRadius(8),
    HStack(spacing: 8)(
        Text('Enter sends. Shift+Enter adds a line. Changes need your approval.')
            ->font(Font::system(size: 10.5))
            ->foregroundStyle(Color::rgb($C_DIM)),
        Spacer(),
        Button(
            label: Image(systemName: 'arrow.up')
                ->font(Font::system(size: 12))
                ->fontWeight(Weight::bold)
                ->foregroundStyle(Color::white),
            action: fn() => $this->ask(),
        )
            ->buttonStyle(ButtonStyle::borderless)
            ->padding(6)
            ->background(Color::rgb($C_SEND))
            ->clipShape(Circle()),
    ),
)
    ->padding(12)
    ->frame(width: 390)
    ->background(Color::rgb($C_PANEL))
    ->overlay(Rectangle()->fill(Color::rgb($C_LINE))->frame(width: 1), \Alignment::leading);

// ── The middle: the table's tab, its grid, the status bar under it ──────────
$tabBar = fn() => HStack(spacing: 6)(
    HStack(spacing: 6)(
        Image(systemName: $this->queryMode ? 'terminal' : 'tablecells')
            ->font(Font::system(size: 11))
            ->foregroundStyle(Color::rgb($C_BLUE)),
        Text(verbatim: $this->queryMode ? 'Query' : $this->table)
            ->font(Font::system(size: 12.5))
            ->foregroundStyle(Color::rgb($C_TEXT)),
    )
        ->padding(\Edge::horizontal, 12)
        ->padding(\Edge::vertical, 5)
        ->background(Color::rgb(0x262b33))
        ->cornerRadius(6),
)
    ->padding(\Edge::horizontal, 10)
    ->padding(\Edge::vertical, 5)
    ->background(Color::rgb($C_BG));

$footerButton = fn(string $label, bool $active) => Text(verbatim: $label)
    ->font(Font::system(size: 12))
    ->foregroundStyle(Color::rgb($active ? $C_TEXT : $C_MUTED))
    ->padding(\Edge::horizontal, 10)
    ->padding(\Edge::vertical, 4)
    ->background($active ? Color::rgb($C_PILL) : Color::clear)
    ->cornerRadius(5);

// The status bar's row count: the query's rows, the table's page under the
// filter, or the demo's.
$statusText = fn(): string => $this->queryMode && $this->result !== null
    ? '1-' . count($this->result->values) . ' of ' . count($this->result->values) . ' rows'
    : ($this->connected()
        ? (($n = count($this->rows($this->table))) === 0
            ? '0 of ' . $this->rowCount($this->table) . ' rows'
            : (($from = $this->page * Quarry::ROWS + 1) . '-' . ($from + $n - 1) . ' of ' . $this->rowCount($this->table) . ' rows'))
        : '1-300 of 3000 rows');

$statusBar = fn() => HStack(spacing: 8)(
    Button(label: $footerButton('Data', $this->gridMode === 'data'), action: fn() => $this->gridMode = 'data')
        ->buttonStyle(ButtonStyle::borderless),
    Button(
        label: $footerButton('Structure', $this->gridMode === 'structure'),
        action: fn() => $this->gridMode = 'structure',
    )
        ->buttonStyle(ButtonStyle::borderless),
    Button(label: $footerButton('+ Row', false), action: fn() => $this->addRow())
        ->buttonStyle(ButtonStyle::borderless),
    Spacer(),
    Text(verbatim: $statusText())
        ->font(Font::system(size: 12))
        ->foregroundStyle(Color::rgb($C_MUTED)),
    Spacer(),
    Button(
        label: HStack(spacing: 4)(
            Text(verbatim: 'Export')->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_MUTED)),
            Image(systemName: 'chevron.down')->font(Font::system(size: 8))->foregroundStyle(Color::rgb($C_DIM)),
        ),
        action: fn() => $this->export(),
    )->buttonStyle(ButtonStyle::borderless),
    Button(
        label: HStack(spacing: 4)(
            Image(systemName: 'magnifyingglass')->font(Font::system(size: 10))->foregroundStyle(Color::rgb($C_MUTED)),
            Text(verbatim: 'Filters')->font(Font::system(size: 12))->foregroundStyle(Color::rgb($C_MUTED)),
        ),
        action: fn() => $this->filterVisible = !$this->filterVisible,
    )->buttonStyle(ButtonStyle::borderless),
    Button(
        label: Text(verbatim: '‹')
            ->font(Font::system(size: 13))
            ->foregroundStyle(Color::rgb($C_MUTED))
            ->padding(\Edge::horizontal, 5),
        action: fn() => $this->page = max(0, $this->page - 1),
    )->buttonStyle(ButtonStyle::borderless),
    Image(systemName: 'gearshape')
        ->font(Font::system(size: 11))
        ->foregroundStyle(Color::rgb($C_MUTED))
        ->padding(\Edge::horizontal, 3),
    Button(
        label: Text(verbatim: '›')
            ->font(Font::system(size: 13))
            ->foregroundStyle(Color::rgb($C_MUTED))
            ->padding(\Edge::horizontal, 5),
        action: fn() => $this->page++,
    )->buttonStyle(ButtonStyle::borderless),
)
    ->padding(\Edge::horizontal, 10)
    ->frame(height: 36)
    ->background(Color::rgb($C_SIDEBAR))
    ->overlay(Divider(), \Alignment::top);

// The Filters bar: the file's rows under a WHERE condition, live as it is
// typed; a table's rows in the demo cannot be filtered this way.
$filterBar = fn() => $this->filterVisible && $this->connected()
    ? HStack(spacing: 8)(
        Image(systemName: 'line.3.horizontal.decrease.circle')
            ->font(Font::system(size: 12))
            ->foregroundStyle(Color::rgb($C_MUTED)),
        TextField('', $this->filter, "status = 'shipped'")
            ->textFieldStyle(TextFieldStyle::plain)
            ->onSubmit(fn() => $this->page = 0),
        $this->filter !== ''
            ? Button(
                label: Image(systemName: 'xmark.circle.fill')
                    ->font(Font::system(size: 12))
                    ->foregroundStyle(Color::rgb($C_MUTED)),
                action: fn() => $this->filter = '',
            )->buttonStyle(ButtonStyle::borderless)
            : null,
    )
        ->padding(\Edge::horizontal, 12)
        ->padding(\Edge::vertical, 6)
        ->frame(maxWidth: INF, alignment: \Alignment::leading)
        ->background(Color::rgb(0x20252d))
        ->overlay(Divider(), \Alignment::bottom)
    : null;

// The grid's horizontal scrollbar: the columns are wider than the room.
$hScrollbar = fn() => ZStack(alignment: \Alignment::leading)(
    Rectangle()->fill(Color::rgb(0x14171b))->frame(height: 10),
    Rectangle()
        ->fill(Color::rgb(0x3a4048))
        ->frame(height: 6)
        ->padding(\Edge::horizontal, 2),
);

$main = fn() => VStack(spacing: 0)(
    $tabBar(),
    $filterBar(),
    $this->dbError !== ''
        ? Text(verbatim: $this->dbError)
            ->font(Font::system(size: 11))
            ->foregroundStyle(Color::rgb(0xf85149))
            ->padding(\Edge::horizontal, 12)
            ->padding(\Edge::vertical, 5)
            ->frame(maxWidth: INF, alignment: \Alignment::leading)
            ->background(Color::rgb(0x2a1a1c))
        : ($this->notice !== ''
            ? Text(verbatim: $this->notice)
                ->font(Font::system(size: 11))
                ->foregroundStyle(Color::rgb(0x3fb950))
                ->padding(\Edge::horizontal, 12)
                ->padding(\Edge::vertical, 5)
                ->frame(maxWidth: INF, alignment: \Alignment::leading)
                ->background(Color::rgb(0x1a2a1e))
            : null),
    VStack(spacing: 0)(
        $gridHeader($this->queryMode && $this->result !== null ? $resultCols() : null),
        VStack(spacing: 0)(
            $grid()->frame(maxWidth: INF, maxHeight: INF),
            $hScrollbar(),
        ),
    ),
    $statusBar(),
);

return fn() => VStack(spacing: 0)(
    $toolbar(),
    HStack(spacing: 0)(
        $this->sidebarVisible ? $sidebar() : null,
        $this->sidebarVisible ? Divider()->background(Color::rgb($C_LINE)) : null,
        $main()->frame(maxWidth: INF, maxHeight: INF),
        $this->aiVisible ? $aiPanel() : null,
    ),
)
    ->frame(maxWidth: INF, maxHeight: INF)
    ->background(Color::rgb($C_BG))
    ->preferredColorScheme(ColorScheme::dark); // the client's own dark look, as Quarry's
