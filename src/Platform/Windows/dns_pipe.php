<?php

declare(strict_types=1);

namespace MyPHP\Net\Async;

/**
 * @internal Windows only. The shared resolver calls unqualified proc_open in this namespace.
 * An anonymous pipe cannot notify Winsock. PHP's socket descriptor gives the child the same
 * stdout contract but makes the parent end selectable (a loopback socket pair on Windows).
 */
function proc_open(array|string $command, array $descriptor_spec, &$pipes, ?string $cwd = null,
    ?array $env_vars = null, ?array $options = null): mixed
{
    if (($descriptor_spec[1] ?? null) === ['pipe', 'w']) {
        $descriptor_spec[1] = ['socket'];
    }
    return \proc_open($command, $descriptor_spec, $pipes, $cwd, $env_vars, $options);
}
