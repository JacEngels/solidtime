<?php

declare(strict_types=1);

namespace App\Enums;

use Datomatic\LaravelEnumHelper\LaravelEnumHelper;

/**
 * How the activity of a line becomes time entries
 */
enum ActivityEntryMode: string
{
    use LaravelEnumHelper;

    /** One time entry with the total of the day */
    case Total = 'total';

    /** One time entry for every block of work */
    case Blocks = 'blocks';
}
