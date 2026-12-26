<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

enum ActivityAssignmentType: string
{
    use LaravelEnumHelper;

    /** The activity counts for a project */
    case Project = 'project';

    /** Private use, left out of the day */
    case NotWork = 'not_work';

    /** Explicitly not assigned, so a rule doesn't assign it either */
    case Unassigned = 'unassigned';
}
