<?php

declare(strict_types=1);

namespace App\Models\Activity;

use App\Models\Concerns\HasUuids;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Icon of an app or favicon of a website, shown in the activity timeline of the user
 *
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string $name
 * @property string $icon
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class ActivityIcon extends Model
{
    use HasUuids;

    public const string KIND_APP = 'app';

    public const string KIND_DOMAIN = 'domain';

    /**
     * Name an icon is stored under: app names are case-insensitive, domains are lower case
     */
    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
