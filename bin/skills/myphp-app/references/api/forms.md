# forms

Generated for MyPHP 2.3.16. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function Form(): D\ListView;` — SwiftUI's Form: sections of controls, an inset grouped list.
- `function Section(string $header = '', string $footer = ''): D\Section;`
- `function LabeledContent(string $title, string $value): D\LabeledContent;` — SwiftUI's LabeledContent: a title and its value, a cell in a list.
- `function Text(string|array $text = '', array $args = [], ?string $verbatim = null, mixed ...$placeholders): D\Text;`
- `function Label(string|D\Text $title, ?string $systemImage = null, SVG|UIImage|null $image = null): D\Label;` — SwiftUI's Label: Label('Inbox', systemImage: 'tray'); a Text for a title that is no key, Label(Text(verbatim: $file->name), systemImage: 'doc').
- `function Button( string $title = '', ?Closure $action = null, ?ButtonRole $role = null, ?D\View $label = null, ?string $systemImage = null, ): D\Button;`
- `function TextField( string $title, string|D\Binding|MyPHP\UI\Reactive\State &$text, ?string $prompt = null, Axis $axis = Axis::horizontal, ): D\TextField;` — A field bound to $text: TextField('Name', text: $this->name).
- `function SearchField(string|D\Binding|MyPHP\UI\Reactive\State &$text, ?string $prompt = null): D\TextField;` — A field for a search, a glass at its left and a button clearing it, as a Mac's: SearchField(text: $this->query). myphp's own, as .searchable is a NavigationStack's.
- `function SecureField( string $title, string|D\Binding|MyPHP\UI\Reactive\State &$text, ?string $prompt = null, ): D\TextField;` — A field that hides what is typed: SecureField('Password', text: $this->password).
- `function TextEditor( ?string &$text = null, ?MyPHP\UI\TextBuffer $buffer = null, ?MyPHP\UI\RichText\Document $document = null, ?MyPHP\UI\RichText\EditorOptions $options = null, ): D\View;`
- `function NumberField( string $title, int|float &$value, array $in = [PHP_INT_MIN, PHP_INT_MAX], float $step = 1, ): D\Control;`
- `function DecimalField(string $title, string &$value, array $in = ['', ''], string $step = '0.01'): D\Control;`
- `function Toggle( string $title, bool|D\Binding|MyPHP\UI\Reactive\State|null &$isOn = null, ?array $sources = null, ): D\Toggle;`
- `function Picker(string $title, mixed &$selection): D\Picker;` — One of the tagged choices of its content, bound to $selection: Picker('Flavor', selection: $this->flavor)( Text('Vanilla')->tag('vanilla'), … ).
- `function Stepper( string $title, int|float|D\Binding|MyPHP\UI\Reactive\State &$value, array $in = [PHP_INT_MIN, PHP_INT_MAX], float $step = 1, ): D\Stepper;` — Buttons stepping $value by $step between the ends of $in: Stepper('Quantity', value: $this->qty, in: [1, 10]).
- `function Slider( float|int|D\Binding|MyPHP\UI\Reactive\State &$value, array $in = [0.0, 1.0], ?float $step = null, string $title = '', ?Closure $onEditingChanged = null, ): D\Slider;` — A slider bound to $value, between the ends of $in: Slider(value: $this->volume, in: [0, 100], step: 5).
- `function RangeSlider( float|int &$lower, float|int &$upper, array $in = [0.0, 1.0], ?float $step = null, string $title = '', ): D\Control;` — A slider of two knobs, $lower and $upper, between the ends of $in, by $step when given: RangeSlider(lower: $this->low, upper: $this->high, in: [0, 100], step: 5).
- `function DatePicker( string $title, DateTimeImmutable &$selection, array $displayedComponents = [DatePickerComponents::date, DatePickerComponents::hourAndMinute], ): D\DatePicker;` — A date, a time or both, bound to $selection: DatePicker('Due', selection: $this->due, displayedComponents: [DatePickerComponents::date]).
- `function ColorPicker( string $title, int &$selection, bool $supportsOpacity = false, ?float &$opacity = null, ): D\ColorPicker;` — A color well bound to $selection, 0xRRGGBB: ColorPicker('Tint', selection: $this->tint); with supportsOpacity, its $opacity too.
- `function ComboBox(string $title, string &$text, array $items, string $prompt = ''): D\Control;` — A field with a menu of $items to choose from, or any text typed, as AppKit's NSComboBox: ComboBox('Fruit', text: $this->fruit, items: FRUITS).
- `function TokenField(string $title, array &$tokens, array $suggestions = [], string $prompt = ''): D\Control;` — Tokens typed into a field, each a chip, completed from $suggestions, as AppKit's NSTokenField: TokenField('Tags', tokens: $this->tags, suggestions: TAGS).
- `function Rating(string $title, int &$value, int $maximum = 5): D\Control;` — Stars from 1 to $maximum, $value of them filled, a click or the arrows choosing: Rating('Rating', value: $this->stars).
- `function ProgressView(string $title = '', ?float $value = null, float $total = 1.0): D\ProgressView;` — A spinner, ProgressView(); a bar, ProgressView('Downloading', value: $done, total: $size).
- `function Gauge(float $value, array $in = [0.0, 1.0], string $title = ''): D\Gauge;` — A level between the ends of $in: Gauge(value: $this->cpu, in: [0, 100], title: 'CPU').
- `function ContentUnavailableView( string $title, ?string $systemImage = null, string $description = '', ): D\ContentUnavailableView;` — An empty-state placeholder view: ContentUnavailableView('No Mail', systemImage: 'tray', description: 'New messages you receive will appear here.').
- `function Menu(string $title, ?string $systemImage = null, ?D\View $label = null): D\Menu;` — A button opening a menu of its content: Menu('Sort')( Button('Name', action: …), Divider(), Toggle('Reverse', isOn: …) ).
- `function DisclosureGroup(string $title, ?bool &$isExpanded = null): D\DisclosureGroup;` — Its content shown while expanded, bound to $isExpanded or kept by itself: DisclosureGroup('Advanced')( … ).

## View modifiers (`src/UI/Declarative/View.php`)
- `public function disabled(bool $disabled = true): static;`
- `public function buttonStyle(\ButtonStyle|Closure $style): static;`
- `public function controlSize(\ControlSize $size): static;` — The size of supported controls inside, without changing the size of ordinary text, as SwiftUI's controlSize.
- `public function labelsHidden(): static;` — The controls inside show no title, which stays their accessibility label, as SwiftUI's labelsHidden.
- `public function pickerStyle(\PickerStyle $style): static;`
- `public function foregroundStyle(\Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $color): static;` — A foreground color or a gradient across the text or filled shape.
- `public function font(\Font|FontSpec $font): static;` — The font of the text inside: a text style (Font::title…) or Font::system(size, weight).

## `MyPHP\UI\Declarative\ListView` (`src/UI/Declarative/ListView.php:22`)
- `public function __invoke(View|array|Closure|null ...$content): static;` — The sections and rows; or, of data, the row of an item: fn($item) => ….
- `public function contextMenu(View|array|Closure|null ...$items): static;` — Of a ListView(selection:): $menu(array $ids) the menu of the rows a right click is on, those chosen when it is on one of them; and $primaryAction(array $ids) what a double click or Return does to those chosen, as SwiftUI's contextMenu(forSelectionType:menu:primaryAction:). Otherwise, the view's menu of $items.
- `public static function flat(array $content): array;`
- `public function onMove(Closure $perform): static;` — Lets the rows of a ListView($items) be dragged to another place (several chosen with Cmd, together), as SwiftUI's onMove of the ForEach of a List's rows: $perform(array $rows, int $to) moves the items at the offsets $rows before the one at $to, as the app keeps them. The choice follows its rows by their ids.

## `MyPHP\UI\Declarative\Section` (`src/UI/Declarative/Section.php:11`)
Section, as SwiftUI's in a List or Form: its rows in a rounded group, its header above in small capitals, its footer below.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\Text` (`src/UI/Declarative/Text.php:10`)
Text, as SwiftUI's Text: in the environment's font and color, wrapping at the room it is given.
- `public static function markdown(string $text): ?array;` — The spans of $text's inline Markdown, as SwiftUI's Text reads it: **bold**, *italic*, `code`, ~~struck~~; null when it has none.

## `MyPHP\UI\Declarative\TextField` (`src/UI/Declarative/TextField.php:17`)
- `public function autocorrectionDisabled(bool $disable = true): static;` — Keeps the keyboard from correcting and suggesting words, as SwiftUI's autocorrectionDisabled.
- `public function keyboardType(\KeyboardType|string $type): static;`
- `public function onKeyPress(\KeyEquivalent|string $key, Closure $action): static;`
- `public function onSubmit(Closure $action): static;` — What Return in the field does, as SwiftUI's .onSubmit.
- `public function selectAllOnAppear(bool $enabled = true): static;` — Select the initial text when a newly keyed editing field appears. Later rebuilds preserve the user's caret.
- `public function submitLabel(\SubmitLabel|string $label): static;` — The Return key's label on a phone's keyboard, as SwiftUI's submitLabel: Done, Go, Send, Search, Next…; it still submits (onSubmit).
- `public function textContentType(\TextContentType|string|null $type): static;`
- `public function textInputAutocapitalization(\TextInputAutocapitalization|string|null $autocapitalization): static;` — How the keyboard capitalizes what is typed, as SwiftUI's textInputAutocapitalization: never for a user name or an email address.
- `public function textInputSuggestions(array $suggestions): static;` — What the field suggests as the user types, those holding what is typed, chosen with the arrows and Return, as SwiftUI's textInputSuggestions. @param list<string> $suggestions

## `MyPHP\UI\Declarative\Toggle` (`src/UI/Declarative/Toggle.php:10`)
Toggle, as SwiftUI's: $isOn, bound, its title beside a switch, a checkbox or a button that stays pressed (toggleStyle); a switch on a phone and a checkbox on a Mac by default.
- `public static function of(string $title, array &$sources): self;` — A Toggle of the bindings $sources: on while all are, mixed while some are; switching it switches them all, as SwiftUI's Toggle(sources:isOn:). @param list<bool> $sources references
- `public function toggleStyle(\ToggleStyle $style): static;`

## `MyPHP\UI\Declarative\Picker` (`src/UI/Declarative/Picker.php:18`)
- `public function __invoke(View|array|null ...$content): static;` — The choices: Text and Label views, each with its tag(), or Each of them.

## `MyPHP\UI\Declarative\ContentUnavailableView` (`src/UI/Declarative/ContentUnavailableView.php:16`)
- `public function __invoke(View|Closure|array|null ...$actions): static;`
- `public static function search(string $text = ''): self;` — SwiftUI's ContentUnavailableView.search(text:).

## `MyPHP\UI\Declarative\Menu` (`src/UI/Declarative/Menu.php:14`)
- `public function __invoke(View|array|null ...$content): static;` — The items.

## `MyPHP\UI\Declarative\DisclosureGroup` (`src/UI/Declarative/DisclosureGroup.php:11`)
DisclosureGroup, as SwiftUI's: $title, and its content shown while expanded: $isExpanded when bound, else kept by the group itself.
- `public function __invoke(View|Closure|array|null ...$content): static;` — The content.

## Referenced enum cases
- `Axis`: horizontal, vertical
- `ButtonRole`: destructive, cancel
- `ButtonStyle`: automatic, bordered, borderedProminent, borderless, plain
- `Color`: primary, secondary, accentColor, background, separator, systemBackground, secondarySystemBackground, systemGroupedBackground, secondarySystemGroupedBackground, tertiarySystemBackground, tertiarySystemGroupedBackground, label, secondaryLabel, link, systemGray, systemGray2, systemGray3, systemGray4, systemGray5, systemGray6, red, orange, yellow, green, mint, teal, cyan, blue, indigo, purple, pink, brown, gray, white, black, clear, labelColor, secondaryLabelColor, tertiaryLabelColor, quaternaryLabelColor, quinaryLabelColor, textColor, placeholderTextColor, selectedTextColor, textBackgroundColor, selectedTextBackgroundColor, keyboardFocusIndicatorColor, unemphasizedSelectedTextColor, unemphasizedSelectedTextBackgroundColor, linkColor, separatorColor, selectedContentBackgroundColor, unemphasizedSelectedContentBackgroundColor, selectedMenuItemTextColor, gridColor, headerTextColor, controlAccentColor, controlColor, controlBackgroundColor, controlTextColor, disabledControlTextColor, selectedControlColor, selectedControlTextColor, alternateSelectedControlTextColor, windowBackgroundColor, windowFrameTextColor, underPageBackgroundColor, findHighlightColor, highlightColor, shadowColor, systemFillColor, secondarySystemFillColor, tertiarySystemFillColor, quaternarySystemFillColor, quinarySystemFillColor
- `ControlSize`: mini, small, regular, large, extraLarge
- `DatePickerComponents`: date, hourAndMinute
- `Font`: largeTitle, title, title2, title3, headline, subheadline, body, callout, footnote, caption, caption2
- `KeyEquivalent`: upArrow, downArrow, leftArrow, rightArrow, return, escape, delete, deleteForward, space, tab, home, end, pageUp, pageDown
- `KeyboardType`: default, asciiCapable, numbersAndPunctuation, URL, numberPad, phonePad, namePhonePad, emailAddress, decimalPad, twitter, webSearch
- `PickerStyle`: automatic, menu, segmented, radioGroup, inline
- `SubmitLabel`: done, go, send, join, route, search, return, next, continue
- `TextContentType`: username, password, newPassword, oneTimeCode, emailAddress, telephoneNumber, name, givenName, familyName, URL, streetAddressLine1, streetAddressLine2, addressCity, addressState, postalCode
- `TextInputAutocapitalization`: never, words, sentences, characters
- `ToggleStyle`: automatic, switch, checkbox, button
