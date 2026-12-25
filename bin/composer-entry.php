<?php

declare(strict_types=1);

// Installed at vendor/owner888/myphp/src/UI/Declarative/functions.php in
// built apps. Composer loads this file before the app's boot.php can load
// the bundled framework. Register its autoloader as well as the functions.
(static function (): void {
    $app = dirname(__DIR__, 6);
    require_once is_file("$app/myphp/src/autoload.php") ? "$app/myphp/src/autoload.php" : "$app/src/autoload.php";
})();
