<?php

declare(strict_types=1);

use MyPHP\{App, Camera, PathName, Window, WindowOptions};
use MyPHP\Audio\{Capture, CapturePermission, Recording};
use MyPHP\UI\Content;

// A stock-phone smoke test. No permission prompt, capture or network request before a tap.
class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

final class Lesson
{
    public AVPlayer $player;
    public string $tab = 'lesson', $url = '', $result = 'Ready';
    public string $modes = '';
    public ?string $picked = null;
    public ?Recording $recording = null;
    public ?Capture $input = null;
    private bool $working = false;

    public function __construct()
    {
        $this->player = new AVPlayer();
    }

    public function open(): void
    {
        $this->player->replaceCurrentItem(with: new AVPlayerItem(url: trim($this->url)));
        $this->player->play();
    }

    public function perform(Closure $fn): void
    {
        if ($this->working) {
            return;
        }
        $this->working = true;
        try {
            $fn();
        } catch (Throwable $e) {
            $this->result = $e->getMessage();
        } finally {
            $this->working = false;
        }
    }

    public function photo(): void
    {
        $this->perform(function (): void {
            $path = Camera::capture(maxDimension: 1024, quality: 0.8);
            $this->result = $path === null ? 'Cancelled' : basename($path) . ' · ' . filesize($path) . ' bytes';
        });
    }

    public function record(bool $raw): void
    {
        if ($this->input !== null) {
            $this->input->close();
            $this->input = null;
            $this->result = 'PCM closed';
        } elseif ($this->recording !== null) {
            $rec = $this->recording;
            $this->recording = null;
            $rec->stop();
            $this->url = $rec->path;
            $this->result = 'Saved ' . filesize($this->url) . ' bytes. Tap Open to listen.';
        } elseif (($permission = Capture::authorize()) !== CapturePermission::Authorized) {
            $this->result = $permission->name;
        } else {
            if ($raw) {
                $this->input = Capture::open(16000);
            } else {
                $this->recording = Capture::record(App::path(PathName::Cache) . '/' . bin2hex(random_bytes(8)) . '.m4a');
            }
            $this->meter();
        }
    }

    private function meter(): void
    {
        $current = $this->input ?? $this->recording;
        if ($current === null) {
            return;
        }
        $this->input?->read();
        $this->result = sprintf('Peak %.2f', $current->level());
        App::after(0.1, function () use ($current): void {
            if ($current === ($this->input ?? $this->recording)) {
                try {
                    $this->meter();
                } catch (Throwable $e) {
                    $this->result = $e->getMessage();
                }
            }
        });
    }
}

$app = new Lesson();
App::whenReady(static function () use ($app): void {
    new Window(new WindowOptions(title: 'Phone media', content: Content::file(__DIR__ . '/view.php', $app)));
});
App::run();
