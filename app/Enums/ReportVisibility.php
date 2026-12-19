<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * Who can see a report inside the app (the external share link is controlled separately via is_public)
 */
enum ReportVisibility: string
{
    use LaravelEnumHelper;

    /** Only the member that created the report */
    case Private = 'private';
    /** Everyone in the organization that can view reports */
    case Organization = 'organization';
}
