<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomFieldEntityType;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\CustomFieldFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Organization defined extra field for an entity (e.g. a debtor number for clients).
 * The values are stored in the `custom_fields` JSON column of the entity, keyed by `key`.
 *
 * @property string $id
 * @property string $organization_id
 * @property CustomFieldEntityType $entity_type
 * @property string $key
 * @property string $name
 * @property bool $is_unique
 * @property bool $show_in_table
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 *
 * @method static CustomFieldFactory factory()
 */
class CustomField extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<CustomFieldFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'entity_type' => CustomFieldEntityType::class,
        'key' => 'string',
        'name' => 'string',
        'is_unique' => 'bool',
        'show_in_table' => 'bool',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
