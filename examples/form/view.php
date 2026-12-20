<?php

// The window's view of the Profile main.php makes, $this in it (Content::file): saved, it hot reloads. Its text is
// the key of its translation in locales/, said in the language the Profile chose (environment(locale:)).
declare(strict_types=1);

return fn() => GeometryReader(function (GeometryProxy $g) {
    [$width] = $g->size;
    $compact = $width < 480;
    $padding = $compact ? 16 : 24;
    $fieldWidth = $compact ? max(0, $width - (2 * $padding)) : 320;
    $labeled = static function (string $label, View $field) use ($compact): View {
        $title = Text($label)->foregroundStyle(Color::secondary);
        return $compact
            ? VStack(alignment: HorizontalAlignment::leading, spacing: 6)($title, $field)->id($label)
            : HStack(alignment: VerticalAlignment::top, spacing: 12)(
                $title->frame(width: 70, alignment: Alignment::leading),
                $field,
            )->id($label);
    };
    $theme = Picker('Theme', selection: $this->mode)(
        Text('Light')->tag('light'),
        Text('Dark')->tag('dark'),
        Text('System')->tag('system'),
    );
    $language = Picker('Language', selection: $this->lang)(Each([
        'en' => 'English',
        'zh-Hans' => '中文',
        'es' => 'Español',
    ])(fn(string $name, string $tag) => Text(verbatim: $name)->tag($tag)));
    $controls = static fn(View ...$items): View => $compact
        ? VStack(alignment: HorizontalAlignment::leading, spacing: 12)(...$items)
        : HStack(spacing: 16)(...$items)->labelsHidden();
    return ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 14)(
        Text('Profile')->font(Font::title2),
        $labeled(
            'Name',
            TextField('Name', text: $this->name)->onSubmit(fn() => $this->submit())->frame(width: $fieldWidth),
        ),
        $labeled(
            'City',
            TextField('City (try an input method)', text: $this->city)
                ->onSubmit(fn() => $this->submit())
                ->frame(width: $fieldWidth),
        ),
        // An address: the email keyboard, nothing capitalized or corrected; a password: secure entry, which no keyboard reads.
        $labeled(
            'Email',
            TextField('Email', text: $this->email)
                ->keyboardType(KeyboardType::emailAddress)
                ->textContentType(TextContentType::emailAddress)
                ->textInputAutocapitalization(TextInputAutocapitalization::never)
                ->autocorrectionDisabled()
                ->onSubmit(fn() => $this->submit())
                ->frame(width: $fieldWidth),
        ),
        $labeled(
            'Password',
            SecureField('Password', text: $this->password)
                ->textContentType(TextContentType::password)
                ->onSubmit(fn() => $this->submit())
                ->frame(width: $fieldWidth),
        ),
        $labeled('Note', TextEditor(text: $this->note)->frame(width: $fieldWidth, height: 96)), // wraps at the width; Enter breaks a line
        // A message field: a line that grows with what is typed, Return sends it, Shift+Return breaks a line.
        $labeled(
            'Message',
            TextField(
                $compact ? 'Message' : 'Return sends, Shift+Return breaks a line',
                text: $this->draft,
                axis: Axis::vertical,
            )
                ->onKeyPress(KeyEquivalent::return, function (KeyPress $key): KeyPressResult {
                    if (in_array(EventModifiers::shift, $key->modifiers, true)) {
                        return KeyPressResult::ignored;
                    }
                    $this->send();
                    return KeyPressResult::handled;
                })
                ->frame(width: $fieldWidth),
        ),
        $compact ? Button('Send', action: fn() => $this->send())->id('send') : null,
        $labeled('Sent', ScrollView()(
            Text(verbatim: $this->log === '' ? 'Nothing sent yet' : $this->log)
                ->textSelection(TextSelectability::enabled)
                ->frame(maxWidth: INF, alignment: Alignment::topLeading),
        )
            ->frame(width: $fieldWidth, height: 64)),
        // A strip wider than the window: scrolls sideways with the trackpad or its thumb.
        ScrollView(Axis::horizontal)(
            HStack(spacing: 8)(
                Each(range(0, 29))(
                    fn(int $i) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                        Text('Tag {i}', i: $i),
                        Text(verbatim: sprintf('#%06x', ($i * 2654435761) & 0xffffff))
                            ->font(Font::caption)
                            ->foregroundStyle(Color::secondary),
                    )
                        ->padding(6)
                        ->background(Color::background),
                ),
            )
                ->padding(8),
        )
            ->background(Color::gray->opacity(0.12)),
        // Controls, each writing straight into the Profile, two rows of them to fit the window; the theme follows the radio buttons.
        $controls(
            $compact
                ? Toggle('Subscribe', isOn: $this->subscribe)
                : Toggle('Subscribe', isOn: $this->subscribe)->toggleStyle(ToggleStyle::checkbox),
            $compact ? $theme : $theme->pickerStyle(PickerStyle::radioGroup)->horizontalRadioGroupLayout(),
        )->preferredColorScheme(match ($this->mode) {
            'light' => ColorScheme::light,
            'dark' => ColorScheme::dark,
            default => null,
        }),
        $controls(
            HStack(spacing: 16)(
                Slider(value: $this->volume, in: [0, 100])->frame(width: 140),
                Text(verbatim: sprintf('%.0f%%', $this->volume))->foregroundStyle(Color::secondary)->frame(width: 40),
            ),
            $language,
        ),
        // A card: Tab reaches it, Space or a click activates it; its text wraps at the card's width.
        Button(
            action: fn() => $this->activate(),
            label: Text(
                '**A card.** Tab to it and press Space, or click it. This sentence wraps at the width the window gives the card, '
                . 'so make the window narrower and watch it reflow.',
            ),
        )->buttonStyle(ButtonStyle::bordered),
        // A link, a bar following the slider, a spinner; Submit has a tip.
        ($compact ? FlowLayout(spacing: 12) : HStack(spacing: 12))(
            WebLink('myphp on GitHub', destination: 'https://github.com/owner888/myphp'),
            ProgressView(value: $this->volume / 100)->frame(width: 140)->help('follows the slider'),
            ProgressView()->help('indeterminate: animates'),
        ),
        HStack(spacing: 8)(
            Button('Submit', action: fn() => $this->submit())
                ->buttonStyle(ButtonStyle::borderedProminent)
                ->help('Sends the form; Return in a field does too'),
            Button('Clear', action: fn() => $this->clear()),
        ),
        match ($this->greeting) {
            'hello' => Text(
                'Hello, {name} from {city} (#{count})',
                name: $this->name,
                city: $this->city,
                count: $this->submits,
            ),
            'card' => Text('Card activated (#{count})', count: $this->submits),
            default => Text('Submit, or press Return in a field.'),
        },
        Text('name: {bytes, plural, one {# byte} other {# bytes}}', bytes: strlen($this->name))
            ->font(Font::caption)
            ->foregroundStyle(Color::secondary),
    )->padding($padding))
        ->environment(locale: $this->lang);
});
