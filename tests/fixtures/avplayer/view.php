<?php

declare(strict_types=1);

$player = $this->player;
return fn() => VStack(spacing: 10)(
    ($this->custom
        ? VideoPlayer(player: $player, videoOverlay: fn() => Text('MyPHP')->foregroundStyle(Color::white))
            ->playbackControls(fn(AVPlayer $p) => HStack()(
                Button($p->rate > 0 ? 'Pause' : 'Play', fn() => $p->rate > 0 ? $p->pause() : $p->play()),
                Spacer(),
                Button($p->isFullScreen ? 'Shrink' : 'Expand', fn() => $p->isFullScreen = !$p->isFullScreen),
            )->padding(8)->background(Color::black->opacity(0.6)))
        : VideoPlayer(player: $player))
        ->frame(height: 220)
        ->onReceive(NotificationCenter::default()->publisher(
            for: AVPlayerItem::didPlayToEndTimeNotification, object: $player->currentItem,
        ), perform: function (Notification $note): void {
            if ($note->object === $this->player->currentItem) {
                ++$this->ends;
            }
        }),
    Text(verbatim: $player->error ?? $player->timeControlStatus->name),
    TextField('HTTPS media URL or local path', text: $this->url),
    TextField('Optional alternate for this video', text: $this->alternate),
    HStack()(
        Button('Open', $this->load(...)),
        Button('Rewind', fn() => $player->seek(to: CMTime::zero())),
        Button('Clear', $this->clear(...)),
    ),
    HStack()(
        Button('Audio', fn() => $this->track(AVMediaCharacteristic::audible)),
        Button('Subtitles', fn() => $this->track(AVMediaCharacteristic::legible)),
        Button('Decoders', $this->codecs(...)),
    ),
    Toggle('Custom controls', isOn: $this->custom),
    HStack()(
        Button($this->looper ? 'End loop' : 'Loop', $this->loop(...)),
        Button('PiP', $this->picture(...)),
        Button('Check HDR', function (): void {
            $modes = AVPlayer::availableHDRModes();
            $this->display = $modes ? implode(', ', $modes)
                : (AVPlayer::eligibleForHDRPlayback() ? 'HDR available' : 'No HDR reported');
        }),
    ),
    Text(verbatim: '1s crossings: ' . $this->crossings . ' · Ended: ' . $this->ends),
    Text(verbatim: $this->display),
)->padding();
