<?php
declare(strict_types=1);

use Examples\AirPodsTranslate\TranslationSession;
use MyPHP\App;

$langChoices = fn() => array_map(
    fn(string $code) => Text(verbatim: $this->langLabel($code))->tag($code),
    array_keys(TranslationSession::TARGETS),
);
$choices = static fn(array $values) => array_map(
    static fn(string $code, string $label) => Text(verbatim: $label)->tag($code),
    array_keys($values),
    array_values($values),
);

$bubble = function (array $m) {
    $isPartner = $m['speaker'] === 'partner';
    $fg = $isPartner ? Color::white : Color::primary;
    $subFg = $isPartner ? Color::white : Color::primary;
    $iconFg = $isPartner ? Color::white : Color::secondary;
    $bg = $isPartner ? Color::accentColor : Color::secondarySystemGroupedBackground;

    $card = HStack(alignment: VerticalAlignment::bottom, spacing: 8)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
            $m['source'] !== '' ? Text(verbatim: $m['source'])->font($m['translation'] !== '' ? Font::subheadline : Font::body)->foregroundStyle($subFg) : null,
            $m['translation'] !== '' ? Text(verbatim: $m['translation'])->font(Font::headline)->foregroundStyle($fg) : null,
        )->frame(maxWidth: 290, alignment: Alignment::leading),
        Button(action: fn() => $this->replay($m['id']), label: Image(systemName: 'speaker.wave.3')->foregroundStyle($iconFg))
            ->buttonStyle(ButtonStyle::plain),
    )
        ->padding(14)
        ->background($bg)
        ->cornerRadius(16)
        ->contextMenu(
            Button($this->t('Copy Translation'), action: static fn() => \MyPHP\Clipboard::writeText($m['translation'] !== '' ? $m['translation'] : $m['source'])),
            Button($this->t('Delete'), role: ButtonRole::destructive, action: fn() => $this->deleteMessage($m['id'])),
        );

    return HStack()(
        $isPartner ? Spacer() : null,
        $card,
        $isPartner ? null : Spacer(),
    )->padding(Edge::horizontal, 14)->padding(Edge::vertical, 6);
};

$micButton = function (string $dir) {
    $active = $this->speaker === $dir;
    $disabled = $this->busy;
    $bg = $active ? Color::accentColor : Color::secondarySystemGroupedBackground;
    $fg = $active ? Color::white : Color::primary;
    return Button(
        action: fn() => $this->speak($dir),
        label: Image(systemName: 'music.mic')->font(Font::title2)->foregroundStyle($fg)
            ->frame(width: 56, height: 56)
            ->background($bg)
            ->cornerRadius(28),
    )->buttonStyle(ButtonStyle::plain)->disabled($disabled);
};

return fn() => NavigationStack()(
    VStack(spacing: 0)(
        $this->warning !== '' ? Text(verbatim: $this->warning)->foregroundStyle(Color::red)->font(Font::caption)->padding(10)->id('warning') : null,
        $this->messages === []
            ? ContentUnavailableView($this->t('Live Translation'), systemImage: 'music.mic', description: $this->t('Tap either mic button below to start translating.'))
                ->frame(maxWidth: INF, maxHeight: INF)
            : ScrollView()(
                VStack(spacing: 4)(
                    Each($this->messages, id: 'id')($bubble),
                )->padding(Edge::vertical, 8),
            )->frame(maxWidth: INF, maxHeight: INF),
        Divider(),
        HStack(alignment: VerticalAlignment::center, spacing: 14)(
            $micButton('me'),
            Spacer(),
            HStack(alignment: VerticalAlignment::center, spacing: 8)(
                Text(verbatim: $this->langLabel($this->myLanguage))->font(Font::headline),
                Button(
                    action: $this->swapLanguages(...),
                    label: Image(systemName: 'arrow.right.and.line.vertical.and.arrow.left')->foregroundStyle(Color::secondary),
                )->buttonStyle(ButtonStyle::bordered)->disabled($this->speaker !== ''),
                Text(verbatim: $this->langLabel($this->partnerLanguage))->font(Font::headline),
            ),
            Spacer(),
            $micButton('partner'),
        )->padding(Edge::horizontal, 20)->padding(Edge::vertical, 14)->id('controls'),
    )
    ->toolbar(
        $this->messages !== [] ? Button('', systemImage: 'trash', action: $this->clearHistory(...)) : null,
        Button('', systemImage: 'gearshape', action: fn() => $this->showSettings = true)->disabled($this->speaker !== ''),
    )
    ->sheet(isPresented: $this->showSettings, content: function () use ($choices, $langChoices) {
        $keyLen = strlen(trim($this->apiKeyInput));
        $apiFooter = $keyLen > 0
            ? $this->t('Entered {count} characters (standard Gemini keys are 39).', ['count' => $keyLen])
            : $this->t('No API key configured.');
        $sheet = NavigationStack()(
            Form()(
                Section(header: $this->t('Gemini API'), footer: $apiFooter)(
                    SecureField($this->t('API Key'), text: $this->apiKeyInput, prompt: $this->t('Paste Gemini API Key'))
                        ->onChange(of: $this->apiKeyInput, action: $this->persistKey(...)),
                    Button($this->t('Paste API Key from Clipboard'), systemImage: 'doc.on.doc', action: $this->pasteKey(...)),
                ),
                Section(header: $this->t('Languages & Audio'))(
                    Picker($this->t('App Language'), selection: $this->appLocale)($choices(TranslationSession::APP_LANGUAGES))
                        ->pickerStyle(PickerStyle::menu)
                        ->onChange(of: $this->appLocale, action: $this->applyLocale(...)),
                    Picker($this->t('Left Language (Me)'), selection: $this->myLanguage)($langChoices())->pickerStyle(PickerStyle::menu),
                    Picker($this->t('Right Language (Partner)'), selection: $this->partnerLanguage)($langChoices())->pickerStyle(PickerStyle::menu),
                    Toggle($this->t('Auto-Speak Translation'), isOn: $this->autoSpeak)->toggleStyle(ToggleStyle::switch),
                    App::isMacOS() ? Picker($this->t('My Output (Headphones)'), selection: $this->myOutput)($choices(['' => $this->t('Default Output')] + $this->devices))->pickerStyle(PickerStyle::menu) : null,
                    App::isMacOS() ? Picker($this->t('Partner Output (Speaker)'), selection: $this->partnerOutput)($choices(['' => $this->t('Default Output')] + $this->devices))->pickerStyle(PickerStyle::menu) : null,
                ),
            )
            ->toolbar(
                Button('', systemImage: 'checkmark', action: $this->saveSettings(...)),
            ),
        );
        return \MyPHP\Device::isDesktop()
            ? $sheet->frame(width: 400, height: 460)
            : $sheet->presentationDetents([\PresentationDetent::medium(), \PresentationDetent::large()]);
    }),
);