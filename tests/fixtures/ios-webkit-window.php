<?php

declare(strict_types=1);

// Only the enclosing scene/Metal window is absent in the simulator CLI host.
use MyPHP\{App, Window};

if (!App::isIOS()) {
    throw new RuntimeException('Requires the iOS simulator WebKit test host.');
}
$window = new ReflectionClass(Window::class)->newInstanceWithoutConstructor();
foreach ([
    'id' => 1,
    'native' => new ReflectionClass(MyPHP\Platform\iOS\Window::class)->newInstanceWithoutConstructor(),
    'runtime' => new ReflectionClass(MyPHP\UI\Runtime::class)->newInstanceWithoutConstructor(),
] as $field => $value) {
    new ReflectionProperty($window, $field)->setValue($window, $value);
}
return $window;
