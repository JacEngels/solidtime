<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Models\User;
use Database\Factories\Activity\ActivitySettingsFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Activity tracking settings of a user. Not audited on purpose: activity data is private.
 *
 * @property string $user_id
 * @property bool $enabled
 * @property int $retention_days
 * @property array<int, string> $excluded_apps
 * @property array<int, string> $excluded_domains
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class ActivitySettings extends Model
{
    /** @use HasFactory<ActivitySettingsFactory> */
    use HasFactory;

    public const int DEFAULT_RETENTION_DAYS = 90;

    protected $table = 'activity_settings';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $attributes = [
        'enabled' => false,
        'retention_days' => self::DEFAULT_RETENTION_DAYS,
        'excluded_apps' => '[]',
        'excluded_domains' => '[]',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'retention_days' => 'integer',
        'excluded_apps' => 'array',
        'excluded_domains' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Settings of the user, or the (not saved) default settings
     */
    public static function forUser(User $user): self
    {
        /** @var self|null $settings */
        $settings = self::query()->find($user->getKey());
        if ($settings !== null) {
            return $settings;
        }
        $settings = new self;
        $settings->user_id = $user->getKey();

        return $settings;
    }
}
