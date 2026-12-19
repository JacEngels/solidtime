<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * How a pattern of an activity rule is compared with the activity (always case-insensitive)
 */
enum ActivityRuleMatch: string
{
    use LaravelEnumHelper;

    case Equals = 'equals';
    case Contains = 'contains';
    case StartsWith = 'starts_with';
}
