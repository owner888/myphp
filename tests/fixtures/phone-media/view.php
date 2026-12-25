<?php

declare(strict_types=1);

use MyPHP\Audio\Capture;

$player = $this->player;
return fn() => TabView($this->tab)(
    Tab('Lesson', value: 'lesson', systemImage: 'play.fill')(
        NavigationStack()(
            ScrollView()(
                VideoPlayer(player: $player)->frame(height: 180),
                TextField('HTTPS media URL', text: $this->url),
                HStack()(
                    Button('Open', fn() => $this->perform($this->open(...))),
                    Button('Play', fn() => $this->perform($player->play(...))),
                    Button('Pause', fn() => $this->perform($player->pause(...))),
                ),
                HStack()(
                    Button('Seek 2s', fn() => $this->perform(fn() => $player->seek(to: new CMTime(seconds: 2)))),
                ),
                Text(verbatim: $player->error ?? $player->timeControlStatus->name),
                Button('Check HDR display', fn() => $this->perform(function (): void {
                    $modes = AVPlayer::availableHDRModes();
                    $this->modes = $modes ? 'Advertised: ' . implode(', ', $modes) : 'No HDR modes reported';
                })),
                Text(verbatim: $this->modes),
                HStack()(
                    Button('M4A / Stop', fn() => $this->perform(fn() => $this->record(false))),
                    Button('PCM / Stop', fn() => $this->perform(fn() => $this->record(true))),
                ),
                Text(verbatim: $this->result),
            )->padding(12)->navigationTitle('Lesson'),
        )->toolbarBackground(LinearGradient(colors: [Color::blue, Color::purple])),
    ),
    TabAction('Photo', $this->photo(...), systemImage: 'camera.fill'),
    Tab('Access', value: 'access', systemImage: 'mic.fill')(
        VStack()(
            PhotosPicker('Pick photo', selection: $this->picked, maxDimension: 1024, quality: 0.8),
            Text(verbatim: $this->picked === null ? 'No photo' : basename($this->picked) . ' · ' . filesize($this->picked) . ' bytes'),
            Button('Check microphone', fn() => $this->perform(function (): void {
                $this->result = Capture::permission()->name;
            })),
            Text(verbatim: $this->result),
        ),
    ),
);
