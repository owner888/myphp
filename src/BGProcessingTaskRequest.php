<?php

declare(strict_types=1);

namespace MyPHP;

/** Request deferred processing under system policy. */
final class BGProcessingTaskRequest extends BGTaskRequest
{
    public bool $requiresNetworkConnectivity = false;
    public bool $requiresExternalPower = false;
}
