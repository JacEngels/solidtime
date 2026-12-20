<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Models\Concerns\HasUuids;
use App\Models\User;
use Database\Factories\Activity\ActivityDeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Device (computer) that uploads activity of a user
 *
 * @property string $id
 * @property string $user_id
 * @property string $device_key
 * @property string $name
 * @property string|null $platform
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class ActivityDevice extends Model
{
    /** @use HasFactory<ActivityDeviceFactory> */
    use HasFactory;

    use HasUuids;

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'device_id');
    }
}
