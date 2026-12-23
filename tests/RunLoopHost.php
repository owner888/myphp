<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, AppHandler, RunLoop};
use MyPHP\Platform\{Android, PhoneHost};

/** Use a passive timer driver and restore other tests' pre-launch timers without cancelling their real OS wake. */
function withRunLoop(\Closure $test): void
{
    $saved = [];
    foreach ([RunLoop::class, PhoneHost::class] as $class) {
        foreach (new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $saved[] = [$property, $property->getValue()];
            $property->setValue(null, $property->getDefaultValue());
        }
    }
    foreach (['backend' => new Android\Backend(new AppHandler()), 'initialized' => true] as $name => $value) {
        $property = new \ReflectionProperty(App::class, $name);
        $saved[] = [$property, $property->getValue()];
        $property->setValue(null, $value);
    }
    try {
        $test();
    } finally {
        foreach (array_reverse($saved) as [$property, $value]) {
            $property->setValue(null, $value);
        }
    }
}
