# Automation

The automation plugin (`src/Plugins/Automation`) lets another process
drive a running app: an
end-to-end test runner or an agent lists its windows, reads what their
native UI shows as elements, acts on them, sends pointer, wheel, key and
text input, chooses items of the application menu, evaluates scripts in
pages, captures windows as PNG images, and waits for them to settle. It
speaks newline-delimited JSON over a Unix domain socket.

Elements are the ones myphp gives assistive technology, so a client sees
what VoiceOver sees and acts as it does, with the runtime's IDs and the
keys the app gave nodes with `Context::key`. The headless harness of
`tests/` remains the way to test a view inside the test suite; this
plugin is for the running app, from outside.

## Desktop scenarios

[myphp replay](cli.md#myphp-replay) starts a development app using the local
Automation connection. A scenario is data, not PHP or an arbitrary sequence
of protocol methods. For `examples/counter-native`:

```json
{
  "v": 1,
  "steps": [
    {"expect": {"role": "text", "label": "0"}},
    {"repeat": 3, "steps": [
      {"press": {"key": "increment"}},
      {"expect": {"role": "text", "label": "1"}, "capture": true},
      {"press": {"key": "reset"}},
      {"expect": {"key": "reset", "disabled": true}},
      {"expect": {"role": "text", "label": "0"}}
    ]}
  ]
}
```

- `expect` waits for exactly one matching accessibility node. Prefer an
  exposed `key` (string or integer), otherwise use `role` and exact `label`.
  Optional filters: `value`, `checked`, `disabled`, `selected`, `focused`.
  Inspect a `myphp screenshot -tree nodes.json` tree first. A matching node
  need not be fully visible. Ambiguity fails rather than choosing a match.
- `press` uses the same selector and the node's enabled press action.
  `{"scroll":{"x":180,"y":160,"dy":-1400}}` sends a precise wheel event
  in content points; negative `dy` moves down the list. Supply integer
  `x`, `y` and a nonzero `dx` or `dy` (absolute values at most 10000).
  Verify the result with an `expect`; end with one or with `endProfile`
  immediately after one.
- `capture: true` on an `expect` saves a PNG and checks the same target
  again after capture. It is not a full tree comparison. `throughSeq` is
  the process-wide draw sequence observed after the step, not a causal
  attribution: input may first be painted at the next checkpoint.
- One level of `repeat` (1–20), 200 expanded steps, 32 saved captures,
  64 KiB JSON. Optional top-level `timeoutMs` (100–10000, default 3000)
  controls waiting per step. `budgetMs` (0.000001–60000) sets the profile
  budget. The CLI bounds the whole Automation session to 60 seconds and
  each reply to 16 MiB. Reaching the 600-draw limit fails the run.
- Only use trusted plans. There is no scenario command for scripts, menus,
  text entry, arbitrary output paths or shell commands, but buttons can
  still have real side effects. Use only synthetic, non-sensitive data.

Scenario `repeat` loops inside a process. For independent runs, use
[repeated diagnostics](cli.md#repeated-diagnostics): `--rounds 3` runs
each pass three times in fresh processes. These counts multiply.

With [isolated diagnostics](cli.md#isolated-diagnostics), all passes recheck
the same selectors. Add `"memory":"mounted"` or `"memory":"closed"` to
an `expect` to collect a post-GC snapshot in the memory pass only:

```json
{"v":1,"steps":[{"repeat":3,"steps":[
  {"press":{"key":"increment"}},
  {"expect":{"role":"text","label":"1"},"memory":"mounted","capture":true},
  {"press":{"key":"reset"}},
  {"expect":{"role":"text","label":"0"},"memory":"closed"}
]}]}
```

Without a profile region or markers, memory samples the final `expect`, once per
iteration if it ends a trailing `repeat`. These samples use `checkpoint`,
not an inferred page state. Explicit markers replace this default. Use
at most 119 expanded markers and compare only equivalent states. Ordinary
frame replay ignores memory markers. An idle window is not a network
barrier: end on a state that proves the expected response was consumed.

### Profile one operation

Place one matching pair of `beginProfile` and `endProfile` around the
steps to measure. This example for `examples/counter-native` checks the
initial state and the reset, but only profiles the increment:

```json
{"v":1,"steps":[
  {"expect":{"role":"text","label":"0"}},
  {"beginProfile":"increment"},
  {"press":{"key":"increment"}},
  {"expect":{"role":"text","label":"1"},"capture":true},
  {"endProfile":"increment"},
  {"press":{"key":"reset"}},
  {"expect":{"role":"text","label":"0"}}
]}
```

- Both markers must follow an `expect`. They count toward the 200-step
  limit and must be outside `repeat`. A region may contain a `repeat`,
  but it must include at least one `press` or `scroll`. No nested or
  second pair. Use a non-sensitive identifier (ASCII letter followed by
  up to 47 letters, digits or underscores); reports include its name.
- Setup and cleanup still run. Assertions and requested PNG comparisons
  anywhere can fail the run. Only steps from the opening through closing
  marker get frame `throughSeq` values, starting at zero.
- In the memory pass, the default is a post-GC `checkpoint` at each
  boundary. Explicit `memory` markers replace both and must be inside
  the region. For retention checks return to the same UI state before
  closing the region, or compare repeated `closed` checkpoints.
- Without a pair the existing full replay is unchanged. See
  [CLI examples](cli.md#profile-one-operation) and
  [what is measured](ui/performance.md#checking-a-performance-change).

## Turning it on

An app adds the plugin, in the runs it is driven in only:

```php
use MyPHP\Plugins\Automation\Automation;

if (getenv('MYPHP_AUTOMATION') !== false) {
    App::use(Automation::plugin());
}
```

```sh
MYPHP_AUTOMATION=/tmp/app.sock php app.php
```

It listens only when `MYPHP_AUTOMATION` names the path of the socket, and
does nothing otherwise. An app run from its project's files in
development (not from a bundle `myphp build` or `myphp dev` made, nor with
`MYPHP_ENV=production`) listens when the variable is set without adding
the plugin: `myphp screenshot` ([the CLI](cli.md#myphp-screenshot)) runs
any app so, to save a PNG of its window and its elements. A socket left at the path by an app that ended
without removing it is replaced; one another app listens on is not, nor a
file that is no socket (the app says so on its standard error and runs
without automation). The app removes its socket when it quits.

## The protocol

A client connects to the socket and writes requests, one JSON object per
line. The app answers each on a line of its own, in order, each once the
one before it is answered. A connection waiting for `idle` holds its own
requests, not other connections': clients that want requests to run side
by side, as `idle` with one window while another acts, open more
connections.

```json
{"id": 1, "method": "tree", "params": {"window": 1}}
```

`id` is any JSON value, which the answer repeats. An answer has a
`result`, or an `error` with a `code` to test and a `message` to read:

```json
{"id": 1, "result": {"window": 1, "nodes": [...]}}
{"id": 2, "error": {"code": "no_window", "message": "no window 7"}}
```

| Code | Meaning |
| --- | --- |
| `parse_error` | The line is not a JSON object (its `id` is then `null`), or it is longer than 16 MiB. |
| `invalid_request` | No method, params the method does not take, or values it cannot use. |
| `unknown_method` | No such method. |
| `no_window` | No window has the ID, or the app has none. |
| `no_element` | No element of the window's last frame has the ID or the key. |
| `unsupported` | The window cannot do it, as reading the elements of a page. |
| `timeout` | `idle` gave up after its `timeout`. |
| `failed` | The app could not do it, as a script that threw. |

Every method but `windows`, `memory`, `beginTrace`, `finishTrace` and `frameTrace` takes a `window`, the ID `windows` lists; left
out, it is the focused window, else the first. Coordinates and sizes are
in points, relative to the window's content, as the elements' bounds are.

| Method | Params | Result |
| --- | --- | --- |
| `windows` | | `{windows: [{id, title, kind, url?, bounds, contentBounds, focused, visible}]}` |
| `tree` | `window` | `{window, focus?, nodes: [...], announcements?}` |
| `act` | `window`, `id` or `key`, `action`, `text?`, `from?`, `to?` | `{}` |
| `input` | `window`, `events` | `{}` |
| `menu` | `window`, `path` | `{}` |
| `resize` | `window`, `width`, `height` | `{}` |
| `capture` | `window` | `{png, width, height}` |
| `eval` | `window`, `script` | `{value}` |
| `idle` | `window`, `timeout?` | `{}` |
| `refresh` | `window` | `{}` |
| `beginTrace` | `kind` | `{session, seq, limit}` |
| `finishTrace` | `kind` | `{session, seq, limit}` |
| `memory` | `phase` | `{seq}` |
| `frameTrace` | `finish?` | `{session, seq, limit, closed}` |

### windows

Lists the open windows. `kind` is `content` for a window of native UI and
`page` for one showing a web page, whose `url` it gives; `bounds` is the
window's frame on screen and `contentBounds` its content's, each `{x, y,
width, height}`.

### tree

The elements of the window's last frame, in tree order, a parent before
its children:

```json
{"id": 2, "method": "tree", "params": {"window": 1}}
{"id": 2, "result": {"window": 1, "focus": "5878896818624359798", "nodes": [
  {"id": "15956256791619451359", "role": "text", "label": "Count: 0", "bounds": {"x": 20, "y": 20, "width": 360, "height": 18}},
  {"id": "5424175759328386547", "role": "button", "key": "add", "label": "Add", "bounds": {"x": 20, "y": 48, "width": 360, "height": 32}, "states": ["focusable"], "actions": ["press", "focus"]}
]}}
```

A node has its `id`, the `parent`'s ID unless it is at the top, its
`role`, and those of `key`, `label`, `value`, `placeholder`,
`description`, `bounds`, `states`, `actions`, `min`, `max`, `now` and
`step` (of sliders, progress bars, meters and steppers), `selection` (of
text fields and comboboxes, in characters), `level`, `posInSet` and
`setSize` that it has. IDs are strings of digits: they are 64-bit, which
JavaScript's numbers would round.

`key` is the key the app gave the view with `->id()`, a string or
an integer. Unlike an ID, which a frame may change as the view changes,
it is the app's own name for the element, made to last; give the
elements tests look for keys of their own:

```php
Button('Add', action: fn() => $app->count++)->id('add');
TextField('Name', text: $app->name)->id('name');
```

Only the elements assistive technology reads are in the tree: a row or a
column that lays others out has no node, keyed or not. Roles are those of
`UI\Role` in lowerCamel (`group`, `text`, `button`, … `heading`), states
those of `AccessNode` (`focusable`, `disabled`, `checked`, … `vertical`).
A window showing a web page has no tree: `tree` answers `unsupported`,
and clients read the page with `eval`.

### act

Performs an action on an element, as assistive technology does: the
element is found by its `id`, or by its `key` when exactly one element
has it.

```json
{"id": 3, "method": "act", "params": {"window": 1, "key": "add", "action": "press"}}
{"id": 4, "method": "act", "params": {"window": 1, "key": "name", "action": "setValue", "text": "Grace"}}
```

| Action | Does |
| --- | --- |
| `press` | Clicks a button, checks a check box, opens a menu button. |
| `focus` | Gives the element the keyboard focus. |
| `increment`, `decrement` | Steps a slider or a stepper. |
| `setValue` | Replaces a text field's text with `text`. |
| `insertText` | Types `text` at a text field's caret. |
| `selectText` | Selects characters `from` to `to` of a text field. |
| `scrollIntoView` | Scrolls the containers around the element to show it. |
| `expand`, `collapse` | Opens or closes an item of a tree. |

### input

Sends events to the window's content through the path the system's take,
in order:

```json
{"id": 5, "method": "input", "params": {"window": 1, "events": [
  {"type": "click", "x": 200, "y": 99},
  {"type": "text", "text": "Grace"},
  {"type": "key", "key": "CmdOrCtrl+A"}
]}}
```

| Type | Fields |
| --- | --- |
| `pointerMove` | `x`, `y`, `mods?`: a drag while a button is down |
| `pointerDown`, `pointerUp` | `x`, `y`, `button?`, `clicks?`, `mods?` |
| `click` | `x`, `y`, `button?`, `clicks?`, `mods?`: a move, then a press and a release for each click |
| `wheel` | `x`, `y`, `dx`, `dy`, `precise?`, `mods?`: scrolls by `dx`, `dy` points as a touchpad when `precise`, else by as many lines as a mouse wheel's |
| `keyDown`, `keyUp`, `key` | `key`: a key and its modifiers as menu accelerators write them, as `Enter`, `Shift+Tab` or `CmdOrCtrl+Z`; `key` presses and releases it |
| `text` | `text`: text typed, or committed by an input method |

`button` is `left` (the default), `right` or `middle`; `clicks` counts
the presses of a double or triple click; `mods` lists `shift`, `ctrl`,
`alt`, `cmd` and `cmdOrCtrl` (Command on macOS, Control elsewhere). A key event types no text: send
the text with a `text` event. Keys go through the text system as the
keyboard's do, so Backspace, the arrows, Enter and the bindings with
Control or Command edit the focused field.

The content takes the events of a request one after the other, before it
draws its next frame, as it would events that came together. When an
event depends on what an earlier one showed, as typing into a field a
click focused, wait with `idle` in between. Input goes to windows of
native UI; pages answer `unsupported`, and clients drive them with
`eval`.

### menu

Chooses an item of the application menu by the titles along its path, as
the menu bar does (on Linux, the window's menu bar, which shows the
application menu), and answers once its action returned:

```json
{"id": 6, "method": "menu", "params": {"path": ["File", "New Window"]}}
```

The menus of the Dock and of tray icons, and open context menus, are
left out: the system shows a context menu in a loop of its own, so don't
open one with a right click through `input`.

### resize

Resizes the window so that its content is `width` × `height` points, as
`Window::setContentSize` does, and answers at once: the window takes the
size as the system gives it, which `windows` then reports; wait with
`idle` for the frame at that size.

### capture

The window as a PNG image, in base64, `width` × `height` pixels: native
UI as its last frame drew it, or a page's snapshot.

### eval

Evaluates JavaScript in the page of a window showing one, as
`Page::eval` does: an expression's value, with promises awaited, or what
statements `return`.

```json
{"id": 7, "method": "eval", "params": {"window": 2, "script": "document.title"}}
{"id": 7, "result": {"value": "Todo"}}
```

### idle

Answers once the window settled, so that clients wait for the UI rather
than sleep: for native UI, once the content asks for no frame it has not
drawn; for a page, once it has loaded and answered a script. It waits for
nothing `Context::after` asked for later. Content that never settles, as
an indicator that keeps moving, never answers: give `timeout`, in
milliseconds, to have it fail with `timeout` instead.

```json
{"id": 8, "method": "idle", "params": {"window": 1, "timeout": 5000}}
```

### refresh and trace boundaries

`beginTrace` opens only a preconfigured, deferred development trace of
the matching kind (`frame`, `memory`, `http`, `cpu`), once. It cannot
enable an unrequested probe. Require sequence zero and the same session
at close. Use `frameTrace` with `finish: true` to close a frame region.

In native macOS development windows `refresh` updates the current tree
without requesting pixels. `finishTrace` closes the enabled `memory`,
`http` or `cpu` probe before terminating the development child. It does
not wait for outstanding requests. Match the returned session, count and
limit against the log footer, including for an empty HTTP trace.

### frameTrace

Reads the current process-wide draw boundary of an explicitly enabled
development frame trace; it cannot start one. With `finish: true`, flush
and close that trace before returning, without waiting for GPU completion.
The trace cannot be restarted in the same run. A missing trace returns
`failed`. The client checks the footer against this boundary.

### memory

With `MYPHP_MEMORY_TRACE` enabled separately in a desktop development run,
send a checkpoint after verifying the UI state. Use `mounted` for a loaded
page and `closed` after navigating away and draining its tasks. Use
`checkpoint` for a neutral replay boundary. This collects PHP cycles synchronously
and writes a process-wide INFO record to the app log. The reply contains
only the sequence number; disabled or exhausted capture returns `failed`.
Do not use this during timing runs.

```json
{"id":9,"method":"memory","params":{"phase":"closed"}}
```

Repeat the same navigation, quit normally, then [analyze the log](cli.md#memory-snapshots).

## A client

Any language that opens Unix domain sockets can be a client. In PHP:

```php
$conn = stream_socket_client('unix:///tmp/app.sock');
$call = function (string $method, array $params = []) use ($conn): mixed {
    fwrite($conn, json_encode(['id' => 1, 'method' => $method, 'params' => (object)$params]) . "\n");
    $answer = json_decode(fgets($conn), true);
    if (isset($answer['error'])) {
        throw new RuntimeException("$method: {$answer['error']['message']}");
    }
    return $answer['result'];
};
$call('act', ['key' => 'add', 'action' => 'press']);
$call('idle');
$tree = $call('tree');
```

and in a shell, with `socat`:

```sh
echo '{"id": 1, "method": "windows"}' | socat - UNIX-CONNECT:/tmp/app.sock
```

## Security

Whoever opens the socket drives the app as its user would, and runs
scripts in its pages: keep the plugin out of the builds you ship. It is
opt-in twice: the app adds it with `App::use`, or runs from its project's
files in development, and it listens only when `MYPHP_AUTOMATION` is set;
a bundle `myphp build` made listens only if the app added the plugin. The socket is the user's alone, made with mode
`0600`; put it in a directory only the user can write to, not one shared
with others.
