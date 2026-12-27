# Text input

A `TextField` accepts taps throughout its padding and frame, including extra room from `minHeight`. The editing line still sets caret geometry. A button behind the field cannot prevent focus; a button over it remains tappable.

`TextField(title, text:)`, `SecureField(title, text:)`, `SearchField(text:)`, and `TextEditor(text:)` bind directly to a `string` property, a `Binding`, or a reactive `State<string>`, as SwiftUI's, with full native IME composition, selection, undo/redo, clipboard shortcuts, and accessibility.

```php
$app = new class {
    public string $name = '';
    public string $password = '';
    public string $notes = '';
    public int $sent = 0;
};
$view = fn() => Form()(
    TextField('Name', text: $app->name, prompt: 'Jane Doe')
        ->onSubmit(fn() => $app->sent++),
    SecureField('Password', text: $app->password),
    TextEditor(text: $app->notes)->frame(height: 80),
);
```

## Styles, multi-line fields and modifiers

`TextFieldStyle::plain` removes the fill, border and built-in padding from vertical fields and plain-text `TextEditor` views (string or `TextBuffer`). Add your own padding if needed. Vertical fields still wrap and respect `lineLimit`.

- **`axis: Axis::vertical`** on `TextField` makes it grow vertically with its lines up to `->lineLimit($maxLines, reservesSpace: $bool)`, as a chat composer's input field (see [`examples/markdown-chat`](../../examples/markdown-chat)).
- **`->textFieldStyle(TextFieldStyle::roundedBorder)`** (the default) or **`TextFieldStyle::plain`** (borderless, for custom pill or toolbar search fields). `->font(Font::system(13, Weight::medium))` uses the actual medium face, with the same size/weight for measured text, caret and paint.
- **`->textInputSuggestions($items)`** shows an autocomplete popup filtered as the user types ([suggestions](autocomplete.md)).
- **`->selectAllOnAppear()`** selects the initial text when a newly keyed field appears (a prefilled address editor, for example); subsequent rebuilds preserve its editing selection. Combine with `->focused()` and the editable item's stable identity.
- **`->onSubmit(fn() => …)`** runs when the user presses Return in a `TextField` or `SearchField`.
- **`->defaultFocus()`** focuses the field when it first appears; **`->focused($boolProp)`** reads and writes whether it has focus (`false` resigns it). On macOS an explicit native focus request makes the native content view first responder, including after an embedded WebView is hidden. A field keyed by its editable item's ID receives a fresh focus request when the item changes and its binding is true.
- **`TextEditor(buffer: $textBuffer)`** edits a million-line indexed `TextBuffer` in $O(\log N)$ time without copying the document string ([text-input-client](text-input-client.md)); **`TextEditor(document: $richDoc)`** edits formatted rich text ([rich-text-editor](rich-text-editor.md)).
