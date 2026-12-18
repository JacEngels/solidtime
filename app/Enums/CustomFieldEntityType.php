<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Entities that can have organization defined custom fields
 */
enum CustomFieldEntityType: string
{
    use LaravelEnumHelper;

    case Client = 'client';
}
