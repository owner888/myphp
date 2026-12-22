# observation

Generated for MyPHP 1.217.2. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `Binding` = `MyPHP\UI\Declarative\Binding`, `Observer` = `MyPHP\UI\Reactive\Observer`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function State(mixed $initial = null): MyPHP\UI\Reactive\State;`
- `function Computed(Closure $body, string|int|null $key = null): D\Computed;`

## View modifiers (`src/UI/Declarative/View.php`)
- `public function onChange(mixed $of, Closure $action): static;` — Runs $action(old, new) when $value differs from the frame before, as SwiftUI's onChange(of:).
- `public function onAppear(Closure $action): static;` — Runs $action the first frame the view shows, and again after it was gone.
- `public function onDisappear(Closure $action): static;`
- `public function task(Closure $action, mixed $id = null): static;` — Runs $action in a fiber (App::go) as the view appears, and again when $id changes, as SwiftUI's task(id:): what waits in it (URLSession, an image) lets the app run.
- `public function focused(bool &$isFocused): static;` — The keyboard focus, bound to $isFocused, as SwiftUI's focused($isFocused) of a FocusState: true focuses the view, and a click elsewhere makes it false.
- `public function id(string|int $id): static;` — The view's identity across frames, as SwiftUI's .id(): it keeps its state, focus and animations by it.
- `public function disabled(bool $disabled = true): static;`

## `MyPHP\UI\Declarative\Binding` (`src/UI/Declarative/Binding.php:15`)
- `public function __construct( public readonly Closure $get, public readonly Closure $set, );`
- `public function get(): mixed;`
- `public static function of(object $target, string $property): self;` — A two-way binding to a property (including PHP 8.4 hooked properties) of $target.
- `public function set(mixed $value): void;`

## `MyPHP\UI\Reactive\Observer` (`src/UI/Reactive/Observer.php:26`)
Fine-grained reactive dependency tracker for MyPHP.
- `public static function batch(Closure $fn): mixed;` — Batches multiple state mutations inside $fn and invalidates affected scopes once at the end.
- `public static function current(): ?Scope;` — The currently active reactive scope, or null outside a reactive build.
- `public static function get(object $target, string|int $property, mixed $value): mixed;` — PHP 8.4 Property Hook helper for `get`: `public int $count = 0 { get => Observer::get($this, 'count', $this->count); }`
- `public static function isTracking(): bool;` — Whether a reactive scope is currently active.
- `public static function run(Scope $scope, Closure $fn, ?Closure $userClosure = null): mixed;` — Runs $fn within reactive $scope, recording both hooked and plain property dependencies.
- `public static function set(object $target, string|int $property, mixed $old, mixed $value): mixed;` — PHP 8.4 Property Hook helper for `set`: `public int $count = 0 { set => Observer::set($this, 'count', $this->count, $value); }`
- `public static function sync(): void;` — Diffs watched plain properties after async timers, Fibers, process or menu callbacks and triggers only the specific properties that mutated.
- `public static function track(object $target, string|int $property): void;` — Records that the currently building Scope depends on $target::$property.
- `public static function trigger(object $target, string|int $property): void;` — Notifies all scopes subscribed to $target::$property that its value changed.
- `public static function untrack(Closure $fn): mixed;` — Runs $fn without recording any reactive dependencies.

## `MyPHP\UI\Reactive\State` (`src/UI/Reactive/State.php:19`)
- `public function __construct( private mixed $raw = null, );`
- `public function binding(): Binding;` — A two-way Binding for declarative controls.
- `public function peek(): mixed;` — Reads the current value without recording a reactive dependency. @return T
- `public function update(Closure $fn): void;` — Updates the value by applying $fn to the current value. @param Closure(T): T $fn
