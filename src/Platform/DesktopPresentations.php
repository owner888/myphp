<?php

declare(strict_types=1);

namespace MyPHP\Platform;

/** GTK and Win32: one active document task per native window. @internal */
trait DesktopPresentations
{
    private ?DesktopSheet $viewSheet = null, $hostedSheet = null;

    /** After the GPU frame, never during an intermediate build or a native paint callback. */
    private function syncPresentations(): void
    {
        if ($this->alerts === null) {
            return;
        }
        $this->hostedSheet?->didDraw();
        $rt = $this->w->runtime;
        if ($this->viewSheet !== null) {
            if ($this->viewSheet->update($rt->sheet)) {
                return;
            }
            $this->viewSheet->dismiss();
            $this->viewSheet = null;
        }
        if (($rt->dialog !== null || $this->alerts->presented() || $rt->sheet?->shown) && $this->showing()) {
            $this->alerts->sync();
            if (!$this->alerts->presented() && $rt->sheet?->shown) {
                $this->viewSheet = new DesktopSheet($this->w, $rt->sheet);
            }
        }
    }

    private function closePresentations(): void
    {
        $this->w->runtime?->dismissPopover();
        $this->alerts?->close();
        if (($request = $this->w->runtime?->sheet) !== null) {
            $request->shown = false;
            $this->w->runtime->sheet = null;
        }
        $this->viewSheet?->dismiss();
        $this->viewSheet = null;
    }
}
