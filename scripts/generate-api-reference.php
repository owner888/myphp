<?php

// Generate the bundled agent's read-on-demand API reference from this SDK.
// php scripts/generate-api-reference.php [--check]
declare(strict_types=1);

$check = ($argv[1] ?? null) === '--check';
if ($argc !== ($check ? 2 : 1)) {
    fwrite(STDERR, "usage: php scripts/generate-api-reference.php [--check]\n");
    exit(2);
}
$root = str_replace('\\', '/', realpath(dirname(__DIR__)));
$dir = "$root/bin/skills/myphp-app/references/api";
require "$root/src/autoload.php";
$bin = (string) file_get_contents("$root/bin/myphp");
if (preg_match("/^const VERSION = '([^']+)';$/m", str_replace("\r\n", "\n", $bin), $v) !== 1) {
    throw new RuntimeException('Cannot identify SDK version');
}
$version = $v[1];

/** Source-relative path, independent of checkout location and operating system. */
function apiSource(Reflector $r, string $root): string
{
    $file = str_replace('\\', '/', (string) $r->getFileName());
    if (!str_starts_with($file, "$root/")) {
        throw new RuntimeException('Declaration outside the SDK: ' . $r->getName());
    }
    return substr($file, strlen($root) + 1);
}

/** Reflect the actual symbol, then extract its source declaration (not its implementation).
 * This retains named arguments, references, aliases, default expressions and promoted properties. */
function apiSignature(ReflectionFunctionAbstract $r): string
{
    static $lines = [];
    $file = $r->getFileName();
    $lines[$file] ??= file($file);
    $tokens = token_get_all(
        "<?php\n"
            . implode('', array_slice(
                $lines[$file],
                $r->getStartLine() - 1,
                $r->getEndLine() - $r->getStartLine() + 1,
            )),
    );
    $started = false;
    $depth = 0;
    $text = '';
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $t = $tokens[$i];
        if (!$started) {
            if (!is_array($t) || $t[0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while (
                $j < $n
                && (
                    $tokens[$j] === '&'
                    || is_array($tokens[$j])
                    && ($tokens[$j][0] === T_WHITESPACE || str_starts_with(token_name($tokens[$j][0]), 'T_AMPERSAND'))
                )
            ) {
                $j++;
            }
            // PHP permits keyword method names (App::use()).
            if (!is_array($tokens[$j] ?? null) || strcasecmp($tokens[$j][1], $r->getName()) !== 0) {
                continue;
            }
            $started = true;
        }
        if (is_array($t)) {
            if ($t[0] === T_WHITESPACE) {
                $text .= ' ';
            } elseif (!in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                if ($t[0] === T_ATTRIBUTE) {
                    $depth++;
                }
                $text .= $t[1];
            }
            continue;
        }
        if ($depth === 0 && ($t === '{' || $t === ';')) {
            return (
                ($r instanceof ReflectionMethod ? ($r->isStatic() ? 'public static ' : 'public ') : '')
                . trim($text)
                . ';'
            );
        }
        if ($t === '(' || $t === '[') {
            $depth++;
        } elseif ($t === ')' || $t === ']') {
            $depth--;
        }
        $text .= $t;
    }
    throw new RuntimeException('Could not extract declaration: ' . $r->getName());
}

function apiPublic(Reflector $r): bool
{
    return $r->getFileName() !== false && !str_contains((string) $r->getDocComment(), '@internal');
}

/** Keep a complete short paragraph, never truncate a behavior rule mid-sentence. */
function apiDoc(Reflector $r, int $limit = 440): string
{
    $doc = preg_replace('/^\s*\/\*\*|\*\/\s*$/', '', (string) $r->getDocComment());
    $doc = preg_replace('/^\s*\* ?/m', '', $doc);
    $lines = [];
    foreach (preg_split('/\R/', trim($doc)) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '@')) {
            if ($lines !== []) {
                break;
            }
            continue;
        }
        $lines[] = $line;
    }
    $s = implode(' ', $lines);
    return strlen($s) <= $limit ? $s : '';
}

/** @return array{signature:string,doc:string,source:string,line:int} */
function apiEntry(ReflectionFunctionAbstract $r, string $root): array
{
    $behavior = in_array(
        $r->getName(),
        [
            'contextMenu',
            'navigationDestination',
            'chartXSelection',
            'chartAngleSelection',
            'onMove',
            '__invoke',
            'onChange',
            'sheet',
            'alert',
            'interactiveDismissDisabled',
            'onSubmit',
        ],
        true,
    );
    return [
        'signature' => apiSignature($r),
        'doc' => apiDoc($r, $behavior ? 480 : 180),
        'source' => apiSource($r, $root),
        'line' => $r->getStartLine(),
    ];
}

$decl = 'src/UI/Declarative/declarations.php';
$functions = $enums = $modifiers = $classes = $returns = [];
$view = MyPHP\UI\Declarative\View::class;
foreach (get_defined_functions()['user'] as $name) {
    $r = new ReflectionFunction($name);
    if (str_replace('\\', '/', (string) $r->getFileName()) !== "$root/$decl" || !apiPublic($r)) {
        continue;
    }
    $functions[$r->getName()] = apiEntry($r, $root);
    $type = $r->getReturnType();
    if (
        $type instanceof ReflectionNamedType
        && !$type->isBuiltin()
        && str_starts_with($type->getName(), 'MyPHP\\UI\\Declarative\\')
        && $type->getName() !== $view
    ) {
        $returns[$r->getName()] = $type->getName();
    }
}
foreach (get_declared_classes() as $name) {
    $r = new ReflectionClass($name);
    if (!$r->isEnum() || str_replace('\\', '/', (string) $r->getFileName()) !== "$root/$decl" || !apiPublic($r)) {
        continue;
    }
    $e = new ReflectionEnum($name);
    $methods = [];
    foreach ($e->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if ($m->getDeclaringClass()->getName() === $e->getName() && apiPublic($m)) {
            $methods[$m->getName()] = apiEntry($m, $root);
        }
    }
    ksort($methods, SORT_STRING);
    $enums[$e->getName()] = [
        'cases' => array_map(static fn($c) => $c->getName(), $e->getCases()),
        'source' => $decl,
        'line' => $e->getStartLine(),
        'methods' => $methods,
    ];
}
foreach (new ReflectionClass($view)->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
    if ($m->getDeclaringClass()->getName() === $view && apiPublic($m) && !str_starts_with($m->getName(), '__')) {
        $modifiers[$m->getName()] = apiEntry($m, $root);
    }
}

// Explicitly select related public helpers. Reflection resolves the actual global aliases;
// a missing API is never manufactured. The fallback pages capture new global views/modifiers.
$aliases = [];
foreach ([
    'NavigationPath', 'UIApplication', 'UIBackgroundTaskIdentifier',
    'BGTaskScheduler', 'BGTask', 'BGAppRefreshTask', 'BGProcessingTask', 'BGTaskRequest', 'BGAppRefreshTaskRequest', 'BGProcessingTaskRequest',
    'AVAsset', 'AVURLAsset', 'AVQueuePlayer', 'AVPlayerLooper', 'AVPlayerLooperStatus', 'AVPlayerLayer', 'AVPictureInPictureController', 'AVAudioSession', 'AVAudioSessionMode', 'AVAudioSessionCategory', 'AVMediaCharacteristic', 'AVMediaSelectionGroup', 'AVMediaSelection', 'AVMediaSelectionOption', 'NotificationCenter', 'Notification',
    'AVPlayer', 'AVPlayerItem', 'AVPlayerStatus', 'AVPlayerItemStatus', 'AVPlayerTimeControlStatus', 'CMTime',
    'Binding',
    'Observer',
    'SortOrder',
    'GridItem',
    'PlottableValue',
    'MarkDimension',
    'AxisMarks',
    'ScrollViewProxy',
    'ScrollPosition',
    'GeometryProxy',
    'Animation',
    'AnyTransition',
    'AsyncImagePhase', 'GraphicsContext', 'StrokeStyle',
] as $alias) {
    if (class_exists($alias) || enum_exists($alias)) {
        $aliases[$alias] = new ReflectionClass($alias)->getName();
    }
}
$types = array_unique([
    ...array_values($returns),
    ...array_values($aliases),
    ...[
        'MyPHP\\App',
        'MyPHP\\Window',
        'MyPHP\\WindowOptions',
        'MyPHP\\UI\\Content',
        'MyPHP\\UI\\Reactive\\State',
        'MyPHP\\Dialog',
        'MyPHP\\OpenDialogOptions',
        'MyPHP\\SaveDialogOptions',
        'MyPHP\\FileFilter',
        'MyPHP\\Page',
        'MyPHP\\PageOptions',
        'MyPHP\\WebView',
        'MyPHP\\WebEngine',
        'MyPHP\\UI\\Declarative\\VideoPlayer',
    ],
]);
foreach ($types as $name) {
    if (!class_exists($name) && !enum_exists($name)) {
        continue;
    }
    $r = new ReflectionClass($name);
    if (!apiPublic($r)) {
        continue;
    }
    $methods = [];
    foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if (
            $m->getDeclaringClass()->getName() !== $name
            || !apiPublic($m)
            || str_starts_with($m->getName(), '__') && !in_array($m->getName(), ['__construct', '__invoke'], true)
        ) {
            continue;
        }
        if (in_array($name, $returns, true) && $m->getName() === '__construct') {
            continue;
        }
        $methods[$m->getName()] = apiEntry($m, $root);
    }
    ksort($methods, SORT_STRING);
    $classes[$name] = [
        'doc' => apiDoc($r, 200),
        'source' => apiSource($r, $root),
        'line' => $r->getStartLine(),
        'methods' => $methods,
    ];
    if ($r->isEnum()) {
        $classes[$name]['cases'] = array_map(static fn($c) => $c->getName(), new ReflectionEnum($name)->getCases());
    }
}
foreach (['functions', 'modifiers', 'enums', 'classes', 'aliases'] as $key) {
    ksort($$key, SORT_STRING);
}

// The grouping is curated; all displayed declarations and cases come from reflection/source.
$groups = [
    'forms' => [
        'Form Section LabeledContent Text Label Button TextField SearchField SecureField TextEditor NumberField DecimalField Toggle Picker Stepper Slider RangeSlider DatePicker ColorPicker ComboBox TokenField Rating ProgressView Gauge ContentUnavailableView Menu DisclosureGroup',
        'disabled buttonStyle controlSize labelsHidden pickerStyle toggleStyle onSubmit keyboardType foregroundStyle font',
        '',
    ],
    'lists' => [
        'ListView Each Table TableColumn ScrollView LazyVGrid LazyHGrid Grid GridRow DisclosureGroup Menu ContentUnavailableView',
        'listStyle listRowInsets listRowBackground listRowSeparator onDelete onMove tag searchable refreshable swipeActions contextMenu badge',
        'GridItem SortOrder ScrollViewProxy ScrollPosition',
    ],
    'navigation' => [
        'NavigationStack NavigationLink NavigationSplitView TabView Tab TabSection ToolbarItem Breadcrumbs HistoryButtons',
        'navigationTitle toolbar toolbarVisibility tabViewStyle badge searchable tag safeAreaInset',
        'NavigationPath',
    ],
    'observation' => [
        'State Computed',
        'onChange onAppear onDisappear task focused id onSubmit disabled',
        'Binding Observer MyPHP\\UI\\Reactive\\State MyPHP\\UI\\Content',
    ],
    'layout' => [
        'VStack HStack ZStack Spacer Divider Group GroupBox GeometryReader ScrollView LazyVGrid LazyHGrid Grid GridRow HSplitView VSplitView Text Image AsyncImage Label Canvas UnevenRoundedRectangle',
        'frame padding background foregroundStyle font fontWeight lineLimit lineSpacing kerning minimumScaleFactor truncationMode fixedSize resizable scaledToFit scaledToFill aspectRatio opacity alignmentGuide',
        'GridItem GeometryProxy Animation AnyTransition AsyncImagePhase GraphicsContext',
    ],
    'dialogs' => [
        'Button Menu DisclosureGroup SecureField TextField',
        'sheet alert confirmationDialog popover interactiveDismissDisabled contextMenu',
        'MyPHP\\Dialog MyPHP\\OpenDialogOptions MyPHP\\SaveDialogOptions MyPHP\\FileFilter',
    ],
    'charts' => [
        'Chart BarMark LineMark AreaMark PointMark RuleMark SectorMark',
        'foregroundStyle',
        'PlottableValue AxisMarks MarkDimension StrokeStyle',
    ],
    'video' => [
        'VideoPlayer VTIsHardwareDecodeSupported',
        'onReceive',
        'AVAsset AVURLAsset AVQueuePlayer AVPlayerLooper AVPlayerLooperStatus AVPlayerLayer AVPictureInPictureController AVAudioSession AVAudioSessionMode AVAudioSessionCategory AVMediaCharacteristic AVMediaSelectionGroup AVMediaSelection AVMediaSelectionOption NotificationCenter Notification AVPlayer AVPlayerItem AVPlayerStatus AVPlayerItemStatus AVPlayerTimeControlStatus CMTime MyPHP\\UI\\Declarative\\VideoPlayer',
    ],
    'webview' => [
        'WebView WebLink',
        '',
        'MyPHP\\Window MyPHP\\WindowOptions MyPHP\\Page MyPHP\\PageOptions MyPHP\\WebView MyPHP\\WebEngine',
    ],
    'app-runtime' => ['', '', 'UIApplication UIBackgroundTaskIdentifier BGTaskScheduler BGTask BGAppRefreshTask BGProcessingTask BGTaskRequest BGAppRefreshTaskRequest BGProcessingTaskRequest MyPHP\\App MyPHP\\Window MyPHP\\WindowOptions MyPHP\\UI\\Content'],
];
$words = static fn(string $s): array => preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY);
$usedF = $usedM = $usedC = $pages = [];
foreach ($groups as $name => [$fs, $ms, $cs]) {
    $f = $m = $c = [];
    foreach ($words($fs) as $symbol) {
        if (!isset($functions[$symbol])) {
            continue;
        }
        $f[$symbol] = $functions[$symbol];
        $usedF[$symbol] = true;
        if (isset($returns[$symbol], $classes[$returns[$symbol]])) {
            $key = $returns[$symbol];
            $c[$key] = $classes[$key];
            $usedC[$key] = true;
        }
    }
    foreach ($words($ms) as $symbol) {
        if (isset($modifiers[$symbol])) {
            $m[$symbol] = $modifiers[$symbol];
            $usedM[$symbol] = true;
        }
    }
    foreach ($words($cs) as $symbol) {
        $key = $aliases[$symbol] ?? $symbol;
        if (isset($classes[$key])) {
            $c[$key] = $classes[$key];
            $usedC[$key] = true;
        }
    }
    $pages[$name] = [$f, $m, $c];
}
$pages['other-views'] = [array_diff_key($functions, $usedF), [], array_diff_key($classes, $usedC)];
$pages['other-modifiers'] = [[], array_diff_key($modifiers, $usedM), []];

function apiLine(array $e): string
{
    return '- `' . $e['signature'] . '`' . ($e['doc'] === '' ? '' : ' — ' . $e['doc']);
}

$files = [];
$header = "Generated for MyPHP $version. Do not edit generated declarations. `D\\` = `MyPHP\\UI\\Declarative\\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.";
foreach ($pages as $name => [$f, $m, $c]) {
    $lines = ['# ' . $name, '', $header, ''];
    $sig = '';
    $global = array_filter($aliases, static fn($type) => isset($c[$type]));
    if ($global !== []) {
        $lines[] =
            'Global aliases: '
            . implode(', ', array_map(static fn($a, $t) => "`$a` = `$t`", array_keys($global), $global))
            . '.';
        $lines[] = '';
    }
    if ($f !== []) {
        $lines[] = "## Global functions (`$decl`)";
        foreach ($f as $e) {
            $lines[] = apiLine($e);
            $sig .= $e['signature'] . ' ';
        }
        $lines[] = '';
    }
    if ($m !== []) {
        $lines[] = '## View modifiers (`src/UI/Declarative/View.php`)';
        foreach ($m as $e) {
            $lines[] = apiLine($e);
            $sig .= $e['signature'] . ' ';
        }
        $lines[] = '';
    }
    foreach ($c as $type => $e) {
        if ($e['methods'] === [] && !isset($e['cases'])) {
            continue;
        }
        $lines[] = "## `$type` (`{$e['source']}:{$e['line']}`)";
        if ($e['doc'] !== '') {
            $lines[] = $e['doc'];
        }
        if (isset($e['cases'])) {
            $lines[] = 'Cases: ' . implode(', ', $e['cases']);
        }
        foreach ($e['methods'] as $one) {
            $lines[] = apiLine($one);
            $sig .= $one['signature'] . ' ';
        }
        $lines[] = '';
    }
    $enumLines = [];
    foreach ($enums as $enum => $e) {
        if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($enum, '/') . '(?![A-Za-z0-9_])/', $sig) === 1) {
            $enumLines[] = "- `$enum`: " . implode(', ', $e['cases']);
        }
    }
    if ($enumLines !== []) {
        $lines[] = '## Referenced enum cases';
        array_push($lines, ...$enumLines);
    }
    $files["$name.md"] = rtrim(implode("\n", $lines)) . "\n";
}
$lines = ['# Global enums', '', $header, ''];
foreach ($enums as $enum => $e) {
    $lines[] = "- `$enum`: " . implode(', ', $e['cases']);
    foreach ($e['methods'] as $one) {
        $lines[] = apiLine($one);
    }
}
$files['enums.md'] = implode("\n", $lines) . "\n";
$files['index.md'] =
    "# MyPHP $version API lookup\n\nRead only the relevant pages. This is a generated declaration reference, not an exhaustive SDK manual or proof of platform behavior. The SDK version and indexed source hashes are in `manifest.json`. If a signature or rule is unclear, consult the existing skill or exact installed SDK.\n\n"
    . "- [Forms](forms.md): Form/Section, Button, bindings, picker, text/numeric controls, Menu, DisclosureGroup\n"
    . "- [Lists](lists.md): ListView, Each, Table, selection, sort, context menu, grids\n"
    . "- [Navigation](navigation.md): NavigationStack, routes, tabs, titles, toolbar\n"
    . "- [Observation](observation.md): State, Binding, Observer, lifecycle, onChange\n"
    . "- [Dialogs](dialogs.md): sheet, alert, popover, dismissal, file dialogs\n"
    . "- [Charts](charts.md): marks, scales, PlottableValue, selection\n"
    . "- [Layout](layout.md): stacks, frames, geometry, text, images\n"
    . "- [Video](video.md): VideoPlayer, AVPlayer, notifications, assets, queues, media selection, audio session and PiP\n"
    . "- [WebView](webview.md) / [App runtime](app-runtime.md): declarations only; check platform guidance and actual platform behavior\n"
    . "- [Enums](enums.md), [Other views](other-views.md), [Other modifiers](other-modifiers.md)\n\n"
    . "Read [verified usage notes](../usage.md) for reference binding, native Form buttons, modal size/dismissal, navigation titles and state transitions. Avoid bulk reads and do not invent absent APIs.\n";
$source = [];
foreach ([
    ...array_values($functions),
    ...array_values($modifiers),
    ...array_values($classes),
    ...array_values($enums),
] as $e) {
    $source[$e['source']] = true;
    foreach ($e['methods'] ?? [] as $m) {
        $source[$m['source']] = true;
    }
}
$source['src/autoload.php'] = $source['src/UI/Declarative/functions.php'] = true;
ksort($source, SORT_STRING);
foreach ($source as $path => &$h) {
    $h = hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents("$root/$path")));
}
unset($h);
$manifest = [
    'version' => $version,
    'functions' => count($functions),
    'view_modifiers' => count($modifiers),
    'global_enums' => count($enums),
    'classes' => count($classes),
    'aliases' => $aliases,
    'source_sha256' => $source,
    'pages_sha256' => array_map(static fn(string $s) => hash('sha256', $s), $files),
];
$files['manifest.json'] =
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (!$check && !is_dir($dir) && !mkdir($dir, 0755, true)) {
    throw new RuntimeException('Cannot create API reference directory');
}
$stale = [];
foreach ($files as $name => $text) {
    if ($check) {
        if (!is_file("$dir/$name") || str_replace("\r\n", "\n", (string) file_get_contents("$dir/$name")) !== $text) {
            $stale[] = $name;
        }
    } elseif (file_put_contents("$dir/$name", $text) === false) {
        throw new RuntimeException("Cannot write $name");
    }
}
foreach (glob("$dir/*") ?: [] as $path) {
    if (is_file($path) && !isset($files[basename($path)])) {
        $stale[] = basename($path);
    }
}
if ($stale !== []) {
    fwrite(
        STDERR,
        'Stale API reference pages: '
        . implode(', ', $stale)
        . ". Run php scripts/generate-api-reference.php (remove obsolete generated files).\n",
    );
    exit(1);
}
printf(
    "MyPHP %s API reference: %d functions, %d modifiers, %d enums, %d classes (%s)\n",
    $version,
    count($functions),
    count($modifiers),
    count($enums),
    count($classes),
    $check ? 'current' : 'generated',
);
