<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\V1\CustomField\CustomFieldIndexRequest;
use App\Http\Requests\V1\CustomField\CustomFieldStoreRequest;
use App\Http\Requests\V1\CustomField\CustomFieldUpdateRequest;
use App\Http\Resources\V1\CustomField\CustomFieldCollection;
use App\Http\Resources\V1\CustomField\CustomFieldResource;
use App\Models\CustomField;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class CustomFieldController extends Controller
{
    protected function checkPermission(Organization $organization, string $permission, ?CustomField $customField = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($customField !== null && $customField->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Custom field does not belong to organization');
        }
    }

    /**
     * Get custom fields
     *
     * Returns the custom field definitions of the organization (not paginated).
     *
     * @throws AuthorizationException
     *
     * @operationId getCustomFields
     */
    public function index(Organization $organization, CustomFieldIndexRequest $request): CustomFieldCollection
    {
        $this->checkPermission($organization, 'custom-fields:view');

        $entityType = $request->getFilterEntityType();
        $customFields = CustomField::query()
            ->whereBelongsTo($organization, 'organization')
            ->when($entityType !== null, fn ($builder) => $builder->where('entity_type', $entityType?->value))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return new CustomFieldCollection($customFields);
    }

    /**
     * Create custom field
     *
     * @throws AuthorizationException
     *
     * @operationId createCustomField
     */
    public function store(Organization $organization, CustomFieldStoreRequest $request): CustomFieldResource
    {
        $this->checkPermission($organization, 'custom-fields:create');

        $customField = new CustomField;
        $customField->entity_type = $request->getEntityType();
        $customField->key = (string) $request->input('key');
        $customField->name = (string) $request->input('name');
        $customField->is_unique = $request->boolean('is_unique');
        $customField->show_in_table = $request->boolean('show_in_table');
        $customField->organization()->associate($organization);
        $customField->save();

        return new CustomFieldResource($customField);
    }

    /**
     * Update custom field
     *
     * The key and entity type can not be changed.
     *
     * @throws AuthorizationException
     *
     * @operationId updateCustomField
     */
    public function update(Organization $organization, CustomField $customField, CustomFieldUpdateRequest $request): CustomFieldResource
    {
        $this->checkPermission($organization, 'custom-fields:update', $customField);

        $customField->name = (string) $request->input('name');
        if ($request->has('is_unique')) {
            $customField->is_unique = $request->boolean('is_unique');
        }
        if ($request->has('show_in_table')) {
            $customField->show_in_table = $request->boolean('show_in_table');
        }
        $customField->save();

        return new CustomFieldResource($customField);
    }

    /**
     * Delete custom field
     *
     * Also removes the values of this custom field from all entities.
     *
     * @throws AuthorizationException
     *
     * @operationId deleteCustomField
     */
    public function destroy(Organization $organization, CustomField $customField, CustomFieldService $customFieldService): JsonResponse
    {
        $this->checkPermission($organization, 'custom-fields:delete', $customField);

        DB::transaction(function () use ($customField, $customFieldService): void {
            $customFieldService->removeValues($customField);
            $customField->delete();
        });

        return response()->json(null, 204);
    }
}
