<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Models\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Period in which the user was idle (away from the computer) on a device
 *
 * @property string $id
 * @property string $user_id
 * @property string $device_id
 * @property string $external_id
 * @property Carbon $start
 * @property Carbon $end
 * @property-read ActivityDevice $device
 */
class ActivityIdlePeriod extends Model
{
    use HasUuids;

    protected $casts = [
        'start' => 'datetime',
        'end' => 'datetime',
    ];

    /**
     * @return BelongsTo<ActivityDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(ActivityDevice::class, 'device_id');
    }
}
