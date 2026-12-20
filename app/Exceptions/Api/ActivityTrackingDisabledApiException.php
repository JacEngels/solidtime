<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class ActivityTrackingDisabledApiException extends ApiException
{
    public const string KEY = 'activity_tracking_disabled';

    /**
     * Report the exception.
     *
     * @return bool true means the exception handler will not report it again
     */
    public function report(): bool
    {
        return true;
    }
}
