<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\Media\{AVPlayer, AVPlayerStatus};
use MyPHP\UI\{Context, Node};

/** The surface, the app's videoOverlay, then the transport controls. Owns no player lifetime. */
final class VideoPlayer extends View
{
    private bool $controls = true;
    private bool $enter = false, $exit = false;
    private View|Closure|null $bar = null;

    public function __construct(
        private readonly ?AVPlayer $player,
        private View|Closure|null $videoOverlay = null,
    ) {}

    /** SwiftUI trailing content: VideoPlayer(player: $player)(fn() => Text('Preview')). */
    public function __invoke(View|Closure $videoOverlay): static
    {
        $this->videoOverlay = $videoOverlay;
        return $this;
    }

    /** AVKit-style visibility for the shared transport bar, inline and full screen. */
    public function showsPlaybackControls(bool $showsPlaybackControls): static
    {
        $this->controls = $showsPlaybackControls;
        return $this;
    }

    /** MyPHP extension: replace the transport bar with a view or builder receiving the player. */
    public function playbackControls(View|Closure $content): static
    {
        $this->bar = $content;
        return $this;
    }

    public function entersFullScreenWhenPlaybackBegins(bool $entersFullScreenWhenPlaybackBegins): static
    {
        $this->enter = $entersFullScreenWhenPlaybackBegins;
        return $this;
    }

    public function exitsFullScreenWhenPlaybackEnds(bool $exitsFullScreenWhenPlaybackEnds): static
    {
        $this->exit = $exitsFullScreenWhenPlaybackEnds;
        return $this;
    }

    protected function build(Context $c, Env $env): Node
    {
        $player = $this->player;
        // Keep the same inline anchor and lifecycle while the one live surface changes parents.
        $anchor = $c->column(0, 0, 1, 0x000000)->alignSelf(Node::STRETCH);
        $life = Lifecycle::of($c, $anchor);
        $full = false;
        if ($life && !$c->isInert()) {
            if ($player === null) {
                $life->video = null;
            } else {
                $host = $life->video ??= new VideoPresentation();
                $full = $host->update($player, $c->runtime, $this->controls && !$this->bar && !$this->videoOverlay,
                    $this->enter, $this->exit);
            }
        }
        if (!$full) {
            $this->picture($c, $env->inBox(), false);
        }
        $c->end();
        if ($full) {
            $c->overlay(function () use ($c, $env, $player): void {
                $back = $c->key('video.full.' . spl_object_id($player))->column(0, 0, 0, 0x000000)
                    ->at(0, 0)->size($c->width, $c->height)->block();
                $this->picture($c, $env->inBox(), true);
                $c->end();
                if ($c->overlayShortcut($back, \MyPHP\UI\Key::ESCAPE)) {
                    $player->isFullScreen = false;
                }
            });
        }
        return $anchor;
    }

    private function picture(Context $c, Env $env, bool $full): void
    {
        $player = $this->player;
        $engine = $player?->presentation();
        $surface = $engine === null
            ? \Color(\Color::black)
            : new Representable(static fn(Context $c) => $c->videoSurface($engine), true);
        $overlay = $this->videoOverlay;
        $controls = $player && $this->controls && $player->currentItem
            ? ($this->bar instanceof Closure ? ($this->bar)($player) : ($this->bar ?? self::controls($player)))
            : null;
        $caption = $player?->currentItem?->caption ?? '';
        if (!$controls && !$overlay && !$full && $caption === '') {
            $surface->render($c, $env);
            return;
        }
        $content = new Representable(static function (Context $c, Env $env) use ($overlay, $controls, $full, $player, $caption): Node {
            $stack = \ZStack()(\Color(\Color::clear), $overlay);
            $needsExit = $full && !$controls;
            if ($caption !== '') {
                $controls = \VStack(spacing: 0)(
                    \Text(verbatim: $caption)->multilineTextAlignment(\TextAlignment::center)
                        ->foregroundStyle(\Color::white)->padding(5)->background(\Color::black->opacity(0.75))
                        ->allowsHitTesting(false),
                    $controls,
                );
            }
            if ($controls) {
                $stack->overlay($controls, alignment: \Alignment::bottom);
            }
            if ($full) {
                if ($needsExit) {
                    $stack->overlay(self::control('xmark', 'Exit full screen', static fn() => $player->isFullScreen = false),
                        alignment: \Alignment::topTrailing);
                }
                [$top, $right, $bottom, $left] = $c->windowSafeArea;
                $stack->padding(\Edge::top, $top)->padding(\Edge::trailing, $right)
                    ->padding(\Edge::bottom, $bottom)->padding(\Edge::leading, $left);
            }
            $node = $stack->clipped()->render($c, $env);
            $node->videoOverlay = true;
            return $node;
        }, fills: true, withEnvironment: true);
        $surface->overlay($content)->render($c, $env);
    }

    private static function controls(AVPlayer $player): View
    {
        $active = $player->rate > 0;
        $ready = $player->status === AVPlayerStatus::readyToPlay;
        $muted = $player->isMuted;
        $duration = $player->currentItem->duration->seconds;
        $play = self::control($active ? 'pause.fill' : 'play.fill', $active ? 'Pause' : 'Play',
            static fn() => $active ? $player->pause() : $player->play());
        $mute = self::control($muted ? 'speaker.slash.fill' : 'speaker.wave.2.fill', $muted ? 'Unmute' : 'Mute',
            static fn() => $player->isMuted = !$muted);
        $full = $player->isFullScreen;
        $expand = self::control($full ? 'arrow.down.right.and.arrow.up.left' : 'arrow.up.left.and.arrow.down.right',
            $full ? 'Exit full screen' : 'Full screen', static fn() => $player->isFullScreen = !$full);
        $progress = $duration > 0 ? new Representable(static function (Context $c, Env $env) use ($player, $duration): Node {
            $bar = $c->row(grow: 1)->alignItems(Node::CENTER);
            $clock = $c->runtime?->local($bar->id, static fn() => new VideoProgress(), VideoProgress::class) ?? new VideoProgress();
            $binding = new Binding(
                get: static fn() => $clock->seconds,
                set: static function (float $seconds) use ($player, $clock): void {
                    $clock->seconds = $seconds;
                    $player->seek(to: $seconds);
                },
            );
            \Slider(value: $binding, in: [0.0, $duration])
                ->onAppear(static fn() => $clock->start($player))
                ->onDisappear($clock->stop(...))
                ->render($c, $env->along(Node::ROW));
            $c->end();
            return $bar;
        }, withEnvironment: true) : \Spacer();
        return \HStack(spacing: 0)($play, $progress->id(spl_object_id($player->currentItem)), $mute, $expand)
            ->disabled(!$ready)->foregroundStyle(\Color::white)->background(\Color::black->opacity(0.65));
    }

    private static function control(string $icon, string $title, Closure $action): View
    {
        $side = \MyPHP\App::isAndroid() || \MyPHP\App::isIOS() ? 44 : 28;
        return \Button(action: $action, label: \Image(systemName: $icon)->frame(width: $side, height: $side))
            ->buttonStyle(\ButtonStyle::plain)->accessibilityLabel($title);
    }
}