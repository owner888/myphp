# Markdown

## Built-in math

`Markdown('已知$x^2+y^2=1$，求$\frac{1}{\sqrt{2}}$。')` typesets formulas even when the delimiters touch Chinese text. Use `\(...\)` inline, or `$$` and `\[…\]` for display math. Put `$$` on separate lines for a scrollable block. Escape currency with `\$`; a price such as `$5` stays text. If specifying parser flags explicitly, include `Extensions::MATH | Extensions::DOLLAR_MATH` for single dollars.

Inline formulas reserve their full width during line breaking, including on Android. A formula wider than the line stays in one piece; use display math for horizontal scrolling.

The native renderer handles a TeX subset: grouped expressions, superscripts, subscripts, fractions, roots, Greek letters, relations, common functions, sums, products and integrals. It does not run LaTeX, load packages or expand macros. Unsupported commands remain visible as source. `inlineMath` and `math` are optional **closures** that replace the inline and block renderers.

`Markdown($text, $options, streaming: $isStreaming)` renders CommonMark and GitHub Flavored Markdown (tables, task lists, strikethrough, autolinks, footnotes, syntax-highlighted code blocks with a Copy button, and inline/block LaTeX math) directly in native GPU UI:

```php
$view = fn() => ScrollView()(
    Markdown("# Notes\n\nSome **bold** text and a list:\n\n- one\n- two")->padding()
);
```

`Markdown($text)->font(Font::system(18, Weight::medium))` sets body size and weight for both complete and streaming text. `fontWeight()` overrides the base weight. Headings and strong spans keep their own theme weights.

## Paragraph width

In a content-sized stack, short replies keep their natural width. Longer
paragraphs wrap to the room the parent offers after padding, including
during streaming and on resize. Use a regular `frame(width:)` to constrain
a message, or omit the frame to use the stack's available width.

```php
$message = (object) ['text' => 'Hello', 'streaming' => true];
$view = fn() => VStack(alignment: HorizontalAlignment::leading)(
    Markdown($message->text, streaming: $message->streaming)
        ->frame(width: 240, alignment: Alignment::leading),
);
```

Tables and horizontally scrolling code blocks contribute their natural
width in a content-sized stack. They scroll sideways only when wider than
the space available. A built-in display formula takes a full line and is
centered when it fits. Wider formulas scroll from the leading edge.

## Streaming LLM replies

`Markdown` is built for language model replies that stream in token by token: pass `streaming: true` while tokens are arriving, and `streaming: false` once complete. Only the outermost open block is re-parsed on each token ($O(1)$ per token regardless of document length), half-written syntax (`**bol`, unclosed code fences, partial links) renders as what it will become without flashing raw markers, and the user can select and copy text across blocks while the stream is still running.

```php
use MyPHP\UI\Markdown\{Options, Reveal, RevealUnit};

$app = new class {
    public Options $md;
    public string $reply = "**Thinking about** your ques";
    public bool $done = false;
    public function __construct() {
        $this->md = new Options(reveal: new Reveal(RevealUnit::ByWord));
    }
};
$view = fn() => Markdown($app->reply, $app->md, streaming: !$app->done)->padding();
```

## Options and reveal pacing

Pass a `MyPHP\UI\Markdown\Options` instance (kept in your state object) to customize rendering:

- **`reveal: new Reveal(RevealUnit::ByWord)`** (or `ByCharacter`, `BySentence`, `ByLine`, `ByParagraph`, `AtOnce`) smoothly paces and fades in incoming tokens so bursty network chunks read at a steady cadence (see [`examples/markdown-chat`](../../examples/markdown-chat)).
- **`wrapCode: true`** soft-wraps long lines inside fenced code blocks instead of scrolling horizontally.
