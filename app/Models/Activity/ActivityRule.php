<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Enums\ActivityRuleMatch;
use App\Models\Concerns\HasUuids;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Database\Factories\Activity\ActivityRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rule of a user that turns matching activity into suggested time entries. All patterns that are set must match.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string|null $project_id
 * @property string|null $task_id
 * @property string|null $description
 * @property bool|null $billable
 * @property string|null $app_pattern
 * @property ActivityRuleMatch $app_match
 * @property string|null $title_pattern
 * @property ActivityRuleMatch $title_match
 * @property string|null $url_pattern
 * @property ActivityRuleMatch $url_match
 * @property int $priority
 * @property int $merge_gap_minutes
 * @property int $min_duration_minutes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Organization $organization
 * @property-read Project|null $project
 * @property-read Task|null $task
 */
class ActivityRule extends Model
{
    /** @use HasFactory<ActivityRuleFactory> */
    use HasFactory;

    use HasUuids;

    protected $attributes = [
        'app_match' => 'equals',
        'title_match' => 'contains',
        'url_match' => 'contains',
        'priority' => 0,
        'merge_gap_minutes' => 5,
        'min_duration_minutes' => 5,
    ];

    protected $casts = [
        'billable' => 'boolean',
        'app_match' => ActivityRuleMatch::class,
        'title_match' => ActivityRuleMatch::class,
        'url_match' => ActivityRuleMatch::class,
        'priority' => 'integer',
        'merge_gap_minutes' => 'integer',
        'min_duration_minutes' => 'integer',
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
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }
}
