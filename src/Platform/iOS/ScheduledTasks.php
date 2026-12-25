<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\{BGAppRefreshTaskRequest, BGProcessingTaskRequest, BGTaskRequest, BGTaskScheduler};
use MyPHP\Native\iOS;

/** @internal Main-queue bridge to BackgroundTasks.framework. */
final class ScheduledTasks
{
    public static function register(string $id): bool
    {
        return $id !== '' && !str_contains($id, "\0") && preg_match('//u', $id)
            && iOS::ffi()->myphp_ios_register_job($id);
    }

    public static function submit(BGTaskRequest $request): void
    {
        $processing = $request instanceof BGProcessingTaskRequest;
        if (!$processing && !$request instanceof BGAppRefreshTaskRequest) {
            throw new \InvalidArgumentException('Expected an app refresh or processing request');
        }
        $date = $request->earliestBeginDate;
        $error = iOS::ffi()->myphp_ios_submit_job(
            $request->identifier,
            (int) $processing,
            (int) ($processing && $request->requiresNetworkConnectivity),
            (int) ($processing && $request->requiresExternalPower),
            $date === null ? NAN : $date->getTimestamp() + (int) $date->format('u') / 1e6,
        );
        if ($error !== 0) {
            throw new \RuntimeException("BGTaskScheduler rejected {$request->identifier} (code $error)", $error);
        }
    }

    public static function cancel(?string $id): void
    {
        if ($id !== null && ($id === '' || str_contains($id, "\0") || !preg_match('//u', $id))) {
            throw new \InvalidArgumentException('Invalid background task identifier');
        }
        iOS::ffi()->myphp_ios_cancel_job($id);
    }

    public static function launch(int $token): void
    {
        $ffi = iOS::ffi();
        $processing = $ffi->new('int');
        $id = $ffi->myphp_ios_job_identifier($token, \FFI::addr($processing));
        if ($id !== null) {
            BGTaskScheduler::shared()->launch(
                $token, $id, (bool) $processing->cdata,
                static fn(bool $success) => $ffi->myphp_ios_finish_job($token, (int) $success),
            );
        }
    }
}
