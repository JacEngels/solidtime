<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Enums\ActivityAssignmentType;
use App\Models\Concerns\HasUuids;
use App\Models\User;
use Database\Factories\Activity\ActivityAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Assignment of an activity, or a part of it, to a project in an organization. Overrules the activity rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string $organization_id
 * @property string $activity_id
 * @property Carbon|null $start
 * @property Carbon|null $end
 * @property ActivityAssignmentType $type
 * @property string|null $project_id
 * @property string|null $activity_line_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Activity $activity
 */
class ActivityAssignment extends Model
{
    /** @use HasFactory<ActivityAssignmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $casts = [
        'start' => 'datetime',
        'end' => 'datetime',
        'type' => ActivityAssignmentType::class,
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Activity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }
}
