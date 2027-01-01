# dialogs

Generated for MyPHP 2.4.2. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function Button( string $title = '', ?Closure $action = null, ?ButtonRole $role = null, ?D\View $label = null, ?string $systemImage = null, ): D\Button;`
- `function Menu(string $title, ?string $systemImage = null, ?D\View $label = null): D\Menu;` — A button opening a menu of its content: Menu('Sort')( Button('Name', action: …), Divider(), Toggle('Reverse', isOn: …) ).
- `function DisclosureGroup(string $title, ?bool &$isExpanded = null): D\DisclosureGroup;` — Its content shown while expanded, bound to $isExpanded or kept by itself: DisclosureGroup('Advanced')( … ).
- `function SecureField( string $title, string|D\Binding|MyPHP\UI\Reactive\State &$text, ?string $prompt = null, ): D\TextField;` — A field that hides what is typed: SecureField('Password', text: $this->password).
- `function TextField( string $title, string|D\Binding|MyPHP\UI\Reactive\State &$text, ?string $prompt = null, Axis $axis = Axis::horizontal, ): D\TextField;` — A field bound to $text: TextField('Name', text: $this->name).

## View modifiers (`src/UI/Declarative/View.php`)
- `public function sheet(bool &$isPresented, Closure $content): static;` — Presents the view $content returns while $isPresented. The host chooses the sheet and dismissal behavior.
- `public function alert(string $title, bool &$isPresented, array $actions = [], string $message = ''): static;` — An alert while $isPresented, as SwiftUI's .alert(_:isPresented:actions:message:). TextField and SecureField entries appear above the buttons.
- `public function confirmationDialog(string $title, bool &$isPresented, array $actions, string $message = ''): static;` — A confirmation with a dismiss action. The host chooses its presentation.
- `public function popover(bool &$isPresented, Closure $content, ?\Edge $arrowEdge = null): static;` — Presents content anchored to this view. A compact mobile host can adapt it to a sheet. The host chooses placement unless $arrowEdge requests an edge. Provide a dismissal button.
- `public function interactiveDismissDisabled(bool $isDisabled = true): static;` — Prevents a sheet from being dismissed by tapping outside, dragging down or pressing Escape, as SwiftUI's interactiveDismissDisabled.
- `public function contextMenu(View|array|Closure|null ...$items): static;` — The menu a secondary click on the view opens: Buttons, Toggles, Dividers, Sections and Menus, as SwiftUI's contextMenu.

## `MyPHP\UI\Declarative\Menu` (`src/UI/Declarative/Menu.php:14`)
- `public function __invoke(View|array|null ...$content): static;` — The items.

## `MyPHP\UI\Declarative\DisclosureGroup` (`src/UI/Declarative/DisclosureGroup.php:11`)
DisclosureGroup, as SwiftUI's: $title, and its content shown while expanded: $isExpanded when bound, else kept by the group itself.
- `public function __invoke(View|Closure|array|null ...$content): static;` — The content.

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

## `MyPHP\Dialog` (`src/Dialog.php:12`)
- `public static function error(string $title, string $content): void;`
- `public static function login( ?Window $window, string $prompt, string $detail, string $user, string $password, ): ?array;`
- `public static function message(MessageOptions $o): MessageResult;`
- `public static function open(OpenDialogOptions $o = new OpenDialogOptions()): array;`
- `public static function save(SaveDialogOptions $o = new SaveDialogOptions()): string;`

## `MyPHP\OpenDialogOptions` (`src/OpenDialogOptions.php:7`)
- `public function __construct( public ?Window $parent = null, public string $title = '', public string $defaultPath = '', public string $buttonLabel = '', public string $message = '', public array $filters = [], public bool $directory = false, public bool $multiple = false, public bool $showHiddenFiles = false, public bool $createDirectories = true,   public ?bool $files = null, public ?bool $directories = null,  public ?int $maxDimension = null, public ?float $quality = null, );`
- `public function choosesDirectories(): bool;` — Whether directories can be chosen: $directories, else $directory.
- `public function choosesFiles(): bool;` — Whether files can be chosen: $files, else not when $directory.

## `MyPHP\SaveDialogOptions` (`src/SaveDialogOptions.php:7`)
- `public function __construct( public ?Window $parent = null, public string $title = '', public string $defaultPath = '', public string $buttonLabel = '', public string $message = '', public string $nameFieldLabel = '', public array $filters = [], public bool $showHiddenFiles = false, public bool $createDirectories = true, );`

## `MyPHP\FileFilter` (`src/FileFilter.php:7`)
- `public function __construct( public string $name, public array $extensions, );`

## Referenced enum cases
- `Axis`: horizontal, vertical
- `ButtonRole`: destructive, cancel
- `Edge`: all, horizontal, vertical, top, bottom, leading, trailing
- `KeyEquivalent`: upArrow, downArrow, leftArrow, rightArrow, return, escape, delete, deleteForward, space, tab, home, end, pageUp, pageDown
- `KeyboardType`: default, asciiCapable, numbersAndPunctuation, URL, numberPad, phonePad, namePhonePad, emailAddress, decimalPad, twitter, webSearch
- `SubmitLabel`: done, go, send, join, route, search, return, next, continue
- `TextContentType`: username, password, newPassword, oneTimeCode, emailAddress, telephoneNumber, name, givenName, familyName, URL, streetAddressLine1, streetAddressLine2, addressCity, addressState, postalCode
- `TextInputAutocapitalization`: never, words, sentences, characters
