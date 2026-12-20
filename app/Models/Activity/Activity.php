<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Models\Concerns\HasUuids;
use App\Models\User;
use Database\Factories\Activity\ActivityFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Window activity (application, window title, URL) of a user on a device. Not audited on purpose: activity data is private.
 *
 * @property string $id
 * @property string $user_id
 * @property string $device_id
 * @property string $external_id
 * @property Carbon $start
 * @property Carbon $end
 * @property string $app_name
 * @property string $window_title
 * @property string|null $url
 * @property string|null $domain
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read ActivityDevice $device
 */
class Activity extends Model
{
    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    use HasUuids;

    protected $casts = [
        'start' => 'datetime',
        'end' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<ActivityDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(ActivityDevice::class, 'device_id');
    }
}
