<?php

// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads.
declare(strict_types=1);

return fn() => TerminalView($this)->defaultFocus();
