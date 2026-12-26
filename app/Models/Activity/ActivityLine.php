<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Enums\ActivityEntryMode;
use App\Models\Concerns\HasUuids;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Database\Factories\Activity\ActivityLineFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Work of a user on a project on one day, with its description and the time entries that were created for it.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string $project_id
 * @property string|null $task_id
 * @property string $date Day in the timezone of the user (Y-m-d)
 * @property bool $is_default
 * @property string|null $description
 * @property ActivityEntryMode|null $entry_mode
 * @property int|null $logged_seconds
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Organization $organization
 * @property-read Project $project
 * @property-read Collection<int, TimeEntry> $timeEntries
 */
class ActivityLine extends Model
{
    /** @use HasFactory<ActivityLineFactory> */
    use HasFactory;

    use HasUuids;

    protected $casts = [
        'is_default' => 'boolean',
        'entry_mode' => ActivityEntryMode::class,
        'logged_seconds' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsToMany<TimeEntry, $this>
     */
    public function timeEntries(): BelongsToMany
    {
        return $this->belongsToMany(TimeEntry::class, 'activity_line_time_entries', 'activity_line_id', 'time_entry_id');
    }
}
