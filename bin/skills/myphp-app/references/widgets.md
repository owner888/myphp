# Choosing Views by Need

Quick lookup from product requirement -> MyPHP SwiftUI view (`src/UI/Declarative/functions.php`).

## 1. Text, Icons, Images & Charts

| Need | View & Modifiers |
|---|---|
| Text / paragraph | `Text('Key {n}', n: $count)` (i18n) or `Text(verbatim: $raw)` + `->font(Font::headline)`, `->foregroundStyle(Color::secondary)`, `->lineLimit(2)` |
| Rich text / Markdown | `Text([Text('Bold')->bold(), Text(' normal')])`, `Markdown($md, streaming: $bool)` wraps to the available width; use `->frame(width: 240, alignment: Alignment::leading)` for a fixed column. Tables contribute their natural width; display math centers in the available line. |
| System icon | `Image(systemName: 'gearshape')`, `Label('Settings', systemImage: 'gearshape')` |
| Local image / multi-color SVG | `Image(file: $path)->resizable()->scaledToFit()`, `Image(SVG::parse($xml))->resizable()->scaledToFit()->frame(width: 44, height: 44)` |
| Repeated bitmap | `Image($tile)->resizable(resizingMode: ImageResizingMode::tile)->frame(width: 300, height: 200)` (cache source, native backing-pixel tiles) |
| Remote HTTP(S) image | `AsyncImage($url, content: fn($img) => $img->resizable()->scaledToFill(), placeholder: fn() => ProgressView())` |
| Avatar (image or initials) | `Avatar($name, $image)` |
| Empty state / no search results | `ContentUnavailableView('No Items', systemImage: 'tray', description: '…')(Button(…))`, `ContentUnavailableView::search($query)` |
| Spinner / progress bar / gauge | `ProgressView()->tint(Color::blue)->controlSize(ControlSize::large)` (frame and padding reserve space, not diameter), `ProgressView('Loading', value: $done, total: $max)`, `Gauge(value: $v, in: [0, 100])` |
| Charts (bar, line, area, pie) | `Chart($rows)(fn($r) => BarMark(x: PlottableValue::value('X', $r['x']), y: PlottableValue::value('Y', $r['y'])))`, `LineMark`, `AreaMark`, `PointMark`, `RuleMark`, `SectorMark` |

## 2. Buttons, Pickers & Inputs

| Need | View & Modifiers |
|---|---|
| Action button | `Button('Save', action: fn() => $this->save(), systemImage: 'checkmark')->buttonStyle(ButtonStyle::borderedProminent)` (`::bordered`, `::plain`, `::borderless`, `role: ButtonRole::destructive`) |
| Switch / checkbox | `Toggle('Wi-Fi', isOn: $this->wifi)` (`->toggleStyle(ToggleStyle::switch | checkbox | button)`) |
| Segmented / menu / radio picker | `Picker('Mode', selection: $this->mode)(Text('A')->tag('a'), …)->pickerStyle(PickerStyle::segmented | menu | radioGroup)` |
| Date / time / graphical calendar | `DatePicker('Due', selection: $this->due, displayedComponents: [DatePickerComponents::date])` (`->datePickerStyle(DatePickerStyle::graphical)`) |
| Number / decimal / slider / stepper | `NumberField('Qty', value: $this->n, in: [1, 100], step: 1)`, `DecimalField('Price', value: $this->p, in: ['0', '999'], step: '0.01')`, `EditableText(text: $this->name)`, `Slider(value: $this->v, in: [0, 100])` (`onEditingChanged:` reports press and release even for a single-frame tap), `RangeSlider(lower: $this->lo, upper: $this->hi, in: [0, 100])`, `Stepper('Qty', value: $this->n, in: [1, 10])`, `Rating('Score', value: $this->stars)` |
| Retained menu | `VStack()(fn() => Menu('Options', label: Text('Open'))(Button('One')))` needs no sibling button. |
| Rounded inset image | Nest `clipShape(Circle())` inside a larger circular frame. Contained arcs keep the inner mask; crossing outlines use the outer mask. |
| Larger field target | `TextField('Bio', $this->bio, axis: Axis::vertical)->padding(12)->frame(maxWidth: INF, minHeight: 88)` accepts taps throughout the frame. No background button needed. |
| Single-line / password / search | `TextField('Name', text: $this->name)->onSubmit(fn() => …)`, `SecureField('Password', text: $this->pwd)`, `->searchable(text: $this->query)` |
| Exact typography / symbol | `->font(Font::system(13, Weight::medium))` on TextField; `Image(systemName: 'magnifyingglass')->font(Font::system(12, Weight::regular))` (native point size, weight and aspect); `->selectAllOnAppear()` on a newly keyed prefilled TextField selects once, then preserves editing selection |
| Multi-line / rich text / code | `TextEditor(text: $this->body)`, `TextField('Bio', text: $this->bio, axis: Axis::vertical)`, `TextEditor(document: $this->richDoc)`, `CodeEditor($state)`, `DiffView($diff)` |
| Photo picker / share / file | `PhotosPicker('Select Photo', selection: $this->photo)`, `ShareLink($url, title: 'Share')`, `->fileImporter(isPresented: $this->open, onCompletion: fn(array $paths) => …)` |

## 3. Lists, Grids & Navigation

| Need | View & Modifiers |
|---|---|
| Chat and pull to refresh | Vertical `ScrollView` with `VStack` or a single `LazyVStack`: `->defaultScrollAnchor(UnitPoint::bottom)` follows until the reader scrolls away. For a single jump use a bound `ScrollPosition` and `scrollTo(edge: Edge::bottom)` on append. On touch screens wait inside the `->refreshable($action)` callback. Reused rows keep their offsets; do not recreate them to reset a pull. |
| Virtualized list (100k+ rows) | `ListView($items, id: 'id', selection: $this->chosen)(fn(array $item, int $i) => …)` + `->swipeActions(Button('Delete', role: ButtonRole::destructive, action: …))`, `->refreshable(fn() => …)` |
| Grouped settings / form | `Form()(Section('Account')(TextField(…), Toggle(…), LabeledContent('Version', '1.0')))` |
| Multi-column sortable table | `Table($rows, id: 'id', selection: $this->sel, sortOrder: $this->sort)(TableColumn('Name', value: 'name'), …)` |
| Responsive grid / 2D grid | `LazyVGrid(columns: [GridItem::adaptive(minimum: 140), GridItem::flexible()])(Each($items, id: 'id')(…))`, `Grid()(GridRow()(…))` |
| Wrapping tags / chips | `FlowLayout(spacing: 8)(Each($tags)(fn(string $t) => …))` |
| Tree / collapsible / accordion | `OutlineGroup($tree, children: 'children', id: 'id')(fn($item) => …)`, `Accordion(selection: $this->openSection)(DisclosureGroup('FAQ 1')(…)->tag('q1'), …)`, `DisclosureGroup('Details', isExpanded: $this->open)(…)` |
| Zoomable / pannable image viewer | `ZoomableView(minScale: 1.0, maxScale: 4.0)(Image($photo)->resizable()->scaledToFit())` fits both axes and handles pinch zoom. For custom zoom use `->gesture(MagnifyGesture()->onChanged(…))` and the local `startLocation`. |
| Top-level app tabs + sidebar | `TabView(selection: $this->tab)(Tab('Home', systemImage: 'house', value: 'home')(…))->tabViewStyle(TabViewStyle::sidebarAdaptable)->tint($accent)->bottomAccessory(fn() => UpdateCapsule(version: $this->newVer, onAction: …))` |
| In-app update pill / sidebar card | `UpdateCapsule(version: $v, status: 'available'\|'downloading'\|'installing'\|'failed', progress: $p, automaticUpdates: $this->auto, onAction: fn() => …)` (Telegram capsule over mobile tab bar; Arc hover-morphing card at bottom of desktop sidebar) |
| Paged carousel / onboarding | `TabView(selection: $this->page)(Tab('1', value: 0)(…))->tabViewStyle(TabViewStyle::page(PageIndexDisplayMode::always))` follows horizontal drags, settles by distance and velocity, and leaves vertical scrolling to the page. A zoomed-in `ZoomableView` takes the pan. |
| Page-specific bars | `->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar)` or `ToolbarPlacement::tabBar` on a destination. The route drives the transition and bottom spacing. |
| Push navigation stack | `NavigationStack(path: $this->path)(…)->navigationDestination(for: '/item/{id}', destination: __DIR__ . '/pages/item.php')`, `NavigationLink('Open', value: '/item/1')` |
| Prompt for a name | `->alert('Rename', isPresented: $this->open, actions: [TextField('Name', text: $this->draft), Button('Cancel', role: ButtonRole::cancel), Button('Save', action: fn() => $this->save())])`. Fields update while typing. `SecureField` masks input. |
| Modals, sheets & alerts | `->sheet(isPresented: $this->open, content: fn() => …)` (`->presentationDetents([PresentationDetent::medium(), PresentationDetent::large()])`, `->interactiveDismissDisabled()`), `->fullScreenCover()`, `->alert()`, `->confirmationDialog()`, `->popover()`, `->toast($this->toast)` |

## 4. 3D, Games & Native OS Interop

- **3D Scene**: `SceneView($this->scene, orbitControls: true, onUpdate:, onPick:, overlay:)` with `MyPHP\Plugins\Scene\{Scene, Entity, Mesh, Material, PointLight, ParticleEmitter3D, Tween3D, Animator3D, Collider3D}` (`Mesh::terrain()`, `addSkyDome()`, `Material::pbr()`, `Animator3D`).
- **2D Games**: `SpriteView($this, overlay:)` with `MyPHP\Plugins\Game\{Game, Camera, VirtualPad, SpriteSheet, SpriteAnimation, GameAudio, ScreenTransition}`.
- **Android typography**: Use `Text('中文')->bold()` or `Markdown('普通 **粗体** 😀')`. Fallback faces, weights and color emoji come from the system. Inline math reserves its measured width; use display math for formulas wider than a line. Repackage after a launcher update; hot reload cannot replace the Java/JNI text bridge.
- **Native C / ObjC / Android Java bindings**: generate typed wrappers instead of hand-writing FFI/JNI glue:
  - `myphp ffigen -class FooFfi -lib foo -out src/Native/FooFfi.php foo.h` uses a bare stem. Desktop: `resources/<os>-<arch>/`. Android: `android/jniLibs/arm64-v8a/libfoo.so` (16 KB ELF). iOS: `ios/lib/{iphoneos,iphonesimulator}/libfoo.a` exporting `myphp_ext_*`. Rebuild after library changes. Do not duplicate those files in the resources list. Go is optional; callbacks into PHP must stay on the calling UI thread, never on background goroutines. See [native interop](https://github.com/owner888/myphp/blob/main/docs/interop.md).
  - `myphp ffigen -objc AVAudioSession -framework AVFAudio -out src/Native/AVAudioSession.php AVAudioSession.h`
  - `myphp jnigen -out src/Native/BatteryManager.php android.os.BatteryManager`