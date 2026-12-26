<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class TimeEntryIncompleteApiException extends ApiException
{
    public const string KEY = 'time_entry_incomplete';
}
