<?php

declare(strict_types=1);

return fn() => NavigationSplitView(
    sidebar: ListView()(Label('Chromium', systemImage: 'globe'))->navigationSplitViewColumnWidth(220),
    detail: ($this->web === null ? ProgressView() : WebView($this->web))
        ->navigationTitle($this->title)
        ->toolbar(
            Button(action: fn() => $this->web?->page()->goBack(), label: Label('Back', systemImage: 'chevron.left'))
                ->disabled(!$this->web?->page()->canGoBack()),
            Button(
                action: fn() => $this->web?->page()->goForward(),
                label: Label('Forward', systemImage: 'chevron.right'),
            )
                ->disabled(!$this->web?->page()->canGoForward()),
            Button(
                action: fn() => $this->web?->page()->reload(),
                label: Label('Reload', systemImage: 'arrow.clockwise'),
            )
                ->disabled($this->web === null),
        ),
);
