<?php

// A little game on the game plugin: walk a meadow with WASD, the arrows or
// a gamepad's left stick, the camera following; Space or the gamepad's
// South button jumps. The world is tiles of a pixel-art sheet made here,
// drawn through the camera, only those in view, into a canvas of 320×180
// pixels, which shows pixel-perfect at the largest whole scale the view
// takes (Game::integerFit); the wheel zooms.
// Run: myphp run -d macos examples/game
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Plugins\Game\Camera;
use MyPHP\Plugins\Game\Game;
use MyPHP\Plugins\Game\Gamepad\Button;
use MyPHP\Plugins\Game\Gamepad\Gamepad;
use MyPHP\Plugins\Game\Gamepad\State;
use MyPHP\Plugins\Game\Input;
use MyPHP\UI\Canvas;
use MyPHP\UI\Content;
use MyPHP\UI\Context;
use MyPHP\UI\Image;
use MyPHP\UI\Key;
use MyPHP\UI\Node;
use MyPHP\UI\Painter;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

/** A sheet of 16×16 tiles: grass, flowers, water, and the walker. */
function sheet(): Image
{
    $tile = function (int $i, int $x, int $y): ?array {
        $n = crc32("$i:$x:$y") % 100;
        return match ($i) {
            0 => $n < 12 ? [0x4c, 0x9a, 0x3a] : [0x5c, 0xb0, 0x45],
            1 => (($x - 8) ** 2 + ($y - 8) ** 2) < 6
                ? [0xf2, 0xd1, 0x4b]
                : ((($x - 8) ** 2 + ($y - 8) ** 2) < 14 ? [0xe8, 0x6f, 0x9a] : [0x5c, 0xb0, 0x45]),
            2 => $n < 10 ? [0x8f, 0xc7, 0xf0] : [0x3a, 0x86, 0xc8],
            default => $x > 3 && $x < 12 && $y > 1 && $y < 15
                ? ($y < 6 ? [0xf5, 0xc8, 0x9a] : [0xc0, 0x39, 0x2b])
                : null,
        };
    };
    $px = '';
    for ($y = 0; $y < 16; $y++) {
        for ($i = 0; $i < 4; $i++) {
            for ($x = 0; $x < 16; $x++) {
                $c = $tile($i, $x, $y);
                $px .= $c === null ? "\0\0\0\0" : chr($c[0]) . chr($c[1]) . chr($c[2]) . "\xff";
            }
        }
    }
    return Image::fromPixels(64, 16, $px)->pixelated();
}

final class Meadow extends Game
{
    public float $x = 0, $y = 0, $px = 0, $py = 0, $z = 0, $vz = 0, $zoom = 1;
    private State $last;
    /** The world, in its own pixels, drawn anew each frame. */
    private Canvas $world;

    public function __construct(
        private readonly Image $sheet,
    ) {
        $this->last = new State();
        $this->world = new Canvas(320, 180);
        $this->world->bitmap()->pixelated();
    }

    private static function tile(int $tx, int $ty): int
    {
        $n = crc32("$tx,$ty") % 100;
        return $n < 6 ? 2 : ($n < 16 ? 1 : 0);
    }

    public function update(Input $in): void
    {
        $this->px = $this->x;
        $this->py = $this->y;
        if (!$in->focused()) {
            return; // the player is elsewhere
        }
        $dx =
            ($in->down(Key::D) || $in->down(Key::RIGHT) ? 1 : 0) - ($in->down(Key::A) || $in->down(Key::LEFT) ? 1 : 0);
        $dy = ($in->down(Key::S) || $in->down(Key::DOWN) ? 1 : 0) - ($in->down(Key::W) || $in->down(Key::UP) ? 1 : 0);
        $jump = $in->pressed(Key::SPACE);
        foreach (array_slice(Gamepad::pads(), 0, 1) as $pad) {
            $s = $pad->state();
            [$sx, $sy] = $s->leftStick();
            $dx += $sx;
            $dy += $sy;
            $jump = $jump || $s->justPressed($this->last, Button::South);
            $this->last = $s;
        }
        $this->x += 1.5 * max(-1, min(1, $dx));
        $this->y += 1.5 * max(-1, min(1, $dy));
        if ($jump && $this->z === 0.0) {
            $this->vz = 3;
        }
        $this->z = max(0.0, $this->z + $this->vz);
        $this->vz = $this->z > 0 ? $this->vz - 0.25 : 0;
        [, $wy] = $in->wheel();
        $this->zoom = max(1, min(4, $this->zoom - ($wy / 40)));
    }

    public function draw(Painter $p, array $r, float $alpha): void
    {
        // Between the last two steps, as far as the frame is into the next.
        $x = $this->px + (($this->x - $this->px) * $alpha);
        $y = $this->py + (($this->y - $this->py) * $alpha);
        $cam = new Camera($x, $y, zoom: round($this->zoom));
        $this->world->draw($p, function (Painter $wp) use ($cam, $x, $y): void {
            $view = [0.0, 0.0, 320.0, 180.0];
            $wp->fill($view, 0x2d6a8f);
            $cam->draw($wp, $view, function () use ($wp, $cam, $view, $x, $y): void {
                [$vx, $vy, $vw, $vh] = $cam->visible($view);
                for ($ty = (int) floor($vy / 16); ($ty * 16) < ($vy + $vh); $ty++) {
                    for ($tx = (int) floor($vx / 16); ($tx * 16) < ($vx + $vw); $tx++) {
                        $wp->imageRegion(
                            $this->sheet,
                            [self::tile($tx, $ty) * 16, 0, 16, 16],
                            [$tx * 16.0, $ty * 16.0, 16.0, 16.0],
                        );
                    }
                }
                $wp->fill([$x - 5, $y + 5, 10, 3], 0x000000, 1.5, 0.25);
                $wp->imageRegion($this->sheet, [48, 0, 16, 16], [$x - 8, $y - 8 - $this->z, 16, 16]);
            });
        });
        $p->fill($r, 0x101418);
        [$dst] = Game::integerFit($p, 320, 180, $r);
        $p->image($this->world->bitmap(), $dst, Node::FILL_BOX);
        $p->text(
            $r[0] + 12,
            $r[1] + 10,
            sprintf('%.0f, %.0f   zoom %d   %d gamepads', $x, $y, round($this->zoom), count(Gamepad::pads())),
            12,
            0xffffff,
        );
    }
}

App::whenReady(function () {
    $meadow = new Meadow(sheet());
    new Window(new WindowOptions(
        title: 'Meadow',
        width: 720,
        height: 480,
        content: Content::file(__DIR__ . '/view.php', $meadow),
    ));
});
App::run();
