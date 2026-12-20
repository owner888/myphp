<?php

// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads.
declare(strict_types=1);

$size = function (string $f): string {
    $b = @filesize($f);
    return (
        $b === false
            ? '—'
            : (
                $b < 1024
                    ? "$b B"
                    : ($b >= (1 << 20) ? sprintf('%.1f MB', $b / (1 << 20)) : sprintf('%d KB', intdiv($b, 1024)))
            )
    );
};

/** The folder's photos in a grid: only the rows that show are built, so only their thumbnails are wanted. Return, a double click or Space shows one. */
$grid = function () {
    $chosen = new Binding(
        get: fn() => $this->files[$this->selected] ?? null,
        set: fn(?string $f) => $this->select((int) array_search($f, $this->files, true)),
    );
    return LazyVGrid(columns: [GridItem::adaptive(minimum: Photos::THUMB)], selection: $chosen)(
        Each($this->files)(function (string $f) {
            $cell = (($img = $this->thumbnail($f)) !== null
                ? Image($img)->resizable()->scaledToFit()
                : Rectangle()->fill(Color::clear))
                ->frame(maxWidth: INF, height: Photos::THUMB - 4)
                ->padding(2)
                ->background(Color::gray->opacity(0.12))
                ->cornerRadius(6)
                ->help(basename($f));
            return (
                $this->mobile
                    ? $cell->onTapGesture(function () use ($f) {
                        $this->select((int) array_search($f, $this->files, true));
                        $this->viewing = true;
                    }) : $cell
            );
        }),
    )
        ->contextMenu(primaryAction: fn() => $this->viewing = true)
        ->onKeyPress(KeyEquivalent::space, fn() => $this->viewing = true);
};

/** One photo, as large as the window lets it, no larger than its pixels: the arrows go to its neighbors, Escape, Return, Space or a double click back to the grid. */
$viewer = function () use ($size) {
    $f = $this->files[$this->selected];
    $img = $this->shown();
    $back = function () {
        $this->viewing = false;
    };
    return VStack(spacing: 8)(
        $img === null
            ? (
                isset($this->failed[$f])
                    ? Text('Unable to display this photo')->foregroundStyle(Color::white)
                    : ProgressView()
            )
            : Image($img)
                ->resizable()
                ->scaledToFit()
                ->frame(
                    maxWidth: $this->mobile
                        ? INF
                        : ($img->w / $this->scale)
                        * ($this->full[$f] ?? null ? 1 : Photos::FULL / max($img->w, $img->h)),
                    maxHeight: INF,
                )
                ->onTapGesture($back, count: 2),
        HStack(spacing: 12)(
            $this->mobile
                ? Button('‹', action: fn() => $this->select($this->selected - 1))->disabled($this->selected === 0)->id(
                    'previous',
                )
                : null,
            Text(verbatim: basename($f))->lineLimit(1)->foregroundStyle(Color::white)->id('name'),
            Text(verbatim: sprintf('%d / %d · %s', $this->selected + 1, count($this->files), $size($f)))
                ->font(Font::caption)
                ->foregroundStyle(Color::gray)
                ->id('position'),
            $this->mobile
                ? Button('›', action: fn() => $this->select($this->selected + 1))->disabled(
                    $this->selected >= (count($this->files) - 1),
                )->id('next')
                : null,
        ),
    )
        ->padding(Edge::bottom, 12)
        ->frame(maxWidth: INF, maxHeight: INF)
        ->background(Color::black)
        ->onKeyPress(KeyEquivalent::leftArrow, fn() => $this->select($this->selected - 1))
        ->onKeyPress(KeyEquivalent::rightArrow, fn() => $this->select($this->selected + 1))
        ->onKeyPress(KeyEquivalent::escape, $back)
        ->onKeyPress(KeyEquivalent::return, $back)
        ->onKeyPress(KeyEquivalent::space, $back);
};

return function () use ($grid, $viewer) {
    $this->wanted = []; // the grid's rows as they show want their thumbnails
    $body = $this->files === []
        ? VStack(spacing: 8)(
            Text('No photos')->font(Font::title3)->bold(),
            Text(
                verbatim: $this->mobile
                    ? 'Choose photos from your library.'
                    : (
                        $this->dir === ''
                            ? 'Open a folder (Cmd+O) or drop one on the window.'
                            : "No images in {$this->dir}."
                    ),
            )
                ->foregroundStyle(Color::secondary),
            Button(
                $this->mobile ? 'Choose Photos' : 'Open Folder',
                action: $this->choose(...),
            )->disabled($this->picking),
        )->frame(maxWidth: INF, maxHeight: INF)
        : ($this->viewing ? $viewer() : $grid());
    if (!$this->mobile) {
        return $body;
    }
    return VStack(spacing: 0)(
        HStack(spacing: 12)(
            $this->viewing
                ? Button('‹ Photos', action: fn() => $this->viewing = false)->id('back')
                : Text('Photos')->font(Font::title2)->bold()->id('title'),
            Spacer(),
            Button('Choose', action: $this->choose(...))->disabled($this->picking)->id('choose'),
        )->padding(12),
        $this->error !== ''
            ? Text(verbatim: $this->error)->foregroundStyle(Color::secondary)->padding(8)->id('error')
            : null,
        $body->id('photos-content'),
    )->frame(maxWidth: INF, maxHeight: INF);
};
