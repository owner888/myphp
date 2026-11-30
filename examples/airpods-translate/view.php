<?php
declare(strict_types=1);

use Examples\AirPodsTranslate\TranslationSession;

$choices = static fn(array $values) => array_map(
    static fn(string $code, string $label) => Text(verbatim: $label)->tag($code),
    array_keys($values),
    array_values($values),
);

return fn() => NavigationStack()(
    VStack(spacing: 0)(
        $this->warning !== '' ? Text(verbatim: $this->warning)->foregroundStyle(Color::red)->padding(10)->id('warning') : null,
        $this->messages === []
            ? ContentUnavailableView('实时翻译', systemImage: 'waveform', description: '点击右上角「开始」，再选择讲话方。')
                ->frame(maxWidth: INF, maxHeight: INF)
            : ListView($this->messages, id: 'id')(static fn(array $m) => VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                Text(verbatim: ($m['speaker'] === 'me' ? '我' : '对方')
                    . ($m['sourceLanguage'] !== null ? ' · ' . $m['sourceLanguage'] : ''))
                    ->font(Font::caption)->foregroundStyle(Color::secondary),
                $m['source'] !== '' ? Text(verbatim: $m['source'])->foregroundStyle(Color::secondary) : null,
                $m['translation'] !== '' ? Text(verbatim: $m['translation'])->font(Font::headline) : null,
            )->contextMenu(
                Button('复制译文', action: static fn() => \MyPHP\Clipboard::writeText($m['translation'] !== '' ? $m['translation'] : $m['source']))
            ))->listStyle(ListStyle::plain)->frame(maxWidth: INF, maxHeight: INF),
        Divider(),
        HStack(spacing: 12)(
            Button(
                $this->speaker === 'me' ? '结束 · 我讲话' : '我讲话（' . TranslationSession::TARGETS[$this->myLanguage] . '）',
                action: fn() => $this->speak('me'),
            )->buttonStyle($this->speaker === 'me' ? ButtonStyle::borderedProminent : ButtonStyle::bordered)
                ->disabled(!$this->ready || $this->speaker === 'partner'),
            Button(
                $this->speaker === 'partner' ? '结束 · 对方讲话' : '对方讲话（' . TranslationSession::TARGETS[$this->partnerLanguage] . '）',
                action: fn() => $this->speak('partner'),
            )->buttonStyle($this->speaker === 'partner' ? ButtonStyle::borderedProminent : ButtonStyle::bordered)
                ->disabled(!$this->ready || $this->speaker === 'me'),
        )->padding(12)->id('turns'),
    )
    ->navigationTitle('实时翻译')
    ->toolbar(
        Text(verbatim: $this->status)->font(Font::caption)->foregroundStyle(Color::secondary),
        Button($this->active ? '停止' : '开始', action: $this->toggle(...))
            ->buttonStyle($this->active ? ButtonStyle::bordered : ButtonStyle::borderedProminent),
        Button('清空', action: $this->clearHistory(...))->disabled($this->messages === []),
        Button('设置', action: fn() => $this->showSettings = true)->disabled($this->active),
    )
    ->sheet(isPresented: $this->showSettings, content: fn() => Form()(
        Section(header: '语言与设备')(
            Picker('我的语言', selection: $this->myLanguage)($choices(TranslationSession::TARGETS))->pickerStyle(PickerStyle::menu),
            Picker('对方语言', selection: $this->partnerLanguage)($choices(TranslationSession::TARGETS))->pickerStyle(PickerStyle::menu),
            Picker('我听（耳机）', selection: $this->myOutput)($choices(['' => '仅看字幕'] + $this->devices))->pickerStyle(PickerStyle::menu),
            Picker('对方听（扬声器）', selection: $this->partnerOutput)($choices(['' => '仅看字幕'] + $this->devices))->pickerStyle(PickerStyle::menu),
            LabeledContent('麦克风', $this->input),
        ),
        Section()(
            Button('完成', action: fn() => $this->showSettings = false)->buttonStyle(ButtonStyle::borderedProminent),
        ),
    )->frame(width: 440, height: 340)),
);