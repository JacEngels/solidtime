<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CustomFieldEntityType;
use App\Exceptions\Api\EntityStillInUseApiException;
use App\Http\Requests\V1\Client\ClientIndexRequest;
use App\Http\Requests\V1\Client\ClientStoreRequest;
use App\Http\Requests\V1\Client\ClientUpdateMultipleRequest;
use App\Http\Requests\V1\Client\ClientUpdateRequest;
use App\Http\Resources\V1\Client\ClientCollection;
use App\Http\Resources\V1\Client\ClientResource;
use App\Models\Client;
use App\Models\Organization;
use App\Service\CustomFieldService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ClientController extends Controller
{
    protected function checkPermission(Organization $organization, string $permission, ?Client $client = null): void
    {
        parent::checkPermission($organization, $permission);
        if ($client !== null && $client->organization_id !== $organization->getKey()) {
            throw new AuthorizationException('Tag does not belong to organization');
        }
    }

    /**
     * Get clients
     *
     * @throws AuthorizationException
     *
     * @operationId getClients
     */
    public function index(Organization $organization, ClientIndexRequest $request): ClientCollection
    {
        $this->checkPermission($organization, 'clients:view');
        $canViewAllClients = $this->hasPermission($organization, 'clients:view:all');
        $user = $this->user();

        $clientsQuery = Client::query()
            ->whereBelongsTo($organization, 'organization')
            ->orderBy('created_at', 'desc')
            ->orderBy('id');

        if (! $canViewAllClients) {
            $clientsQuery->visibleByEmployee($user);
        }

        $filterArchived = $request->getFilterArchived();
        if ($filterArchived === 'true') {
            $clientsQuery->whereNotNull('archived_at');
        } elseif ($filterArchived === 'false') {
            $clientsQuery->whereNull('archived_at');
        }

        foreach ($request->getFilterCustomFields() as $key => $value) {
            // Note: The keys are validated in the request (only lowercase letters, numbers and underscores)
            $clientsQuery->getQuery()->where('custom_fields->'.$key, $value);
        }

        $clients = $clientsQuery->paginate(config('app.pagination_per_page_default'));

        return new ClientCollection($clients);
    }

    /**
     * Create client
     *
     * @throws AuthorizationException
     *
     * @operationId createClient
     */
    public function store(Organization $organization, ClientStoreRequest $request, CustomFieldService $customFieldService): ClientResource
    {
        $this->checkPermission($organization, 'clients:create');

        $client = new Client;
        $client->name = $request->input('name');
        $client->custom_fields = $customFieldService->mergeValues(null, $request->getCustomFields());
        $client->organization()->associate($organization);
        $client->save();

        return new ClientResource($client);
    }

    /**
     * Update client
     *
     * @throws AuthorizationException
     *
     * @operationId updateClient
     */
    public function update(Organization $organization, Client $client, ClientUpdateRequest $request, CustomFieldService $customFieldService): ClientResource
    {
        $this->checkPermission($organization, 'clients:update', $client);

        $client->name = $request->input('name');
        if ($request->has('custom_fields')) {
            $client->custom_fields = $customFieldService->mergeValues($client->custom_fields, $request->getCustomFields());
        }
        if ($request->has('is_archived')) {
            $client->archived_at = $request->getIsArchived() ? Carbon::now() : null;
        }
        $client->save();

        return new ClientResource($client);
    }

    /**
     * Update custom fields of multiple clients
     *
     * Intended for bulk updates, e.g. setting the debtor numbers of all clients. The clients are identified by id or (exact) name.
     * Only the given custom field keys are changed, null or an empty string removes a value.
     * Clients that can not be found or whose unique values are already used by another client are reported in `error`.
     *
     * @throws AuthorizationException
     *
     * @operationId updateMultipleClients
     */
    public function updateMultiple(Organization $organization, ClientUpdateMultipleRequest $request, CustomFieldService $customFieldService): JsonResponse
    {
        $this->checkPermission($organization, 'clients:update');

        $items = $request->getClients();
        $definitions = $customFieldService->definitions($organization, CustomFieldEntityType::Client);

        $success = [];
        $error = [];

        DB::transaction(function () use ($items, $organization, $definitions, $customFieldService, &$success, &$error): void {
            foreach ($items as $index => $item) {
                $id = $item['id'] ?? null;
                $name = $item['name'] ?? null;
                $query = Client::query()->whereBelongsTo($organization, 'organization');
                if ($id !== null) {
                    $query->whereKey($id);
                } else {
                    $query->where('name', $name);
                }
                /** @var Client|null $client */
                $client = $query->first();
                if ($client === null) {
                    $error[] = ['index' => $index, 'id' => $id, 'name' => $name, 'message' => 'Client not found.'];

                    continue;
                }

                $conflict = null;
                foreach ($item['custom_fields'] as $key => $value) {
                    $definition = $definitions->get((string) $key);
                    $value = is_string($value) ? trim($value) : null;
                    if ($definition !== null && $definition->is_unique && $value !== null && $value !== ''
                        && $customFieldService->clientValueExists($organization, (string) $key, $value, $client->getKey())) {
                        $conflict = __('validation.custom_field_value_already_exists', ['name' => $definition->name]);
                        break;
                    }
                }
                if ($conflict !== null) {
                    $error[] = ['index' => $index, 'id' => $client->getKey(), 'name' => $client->name, 'message' => $conflict];

                    continue;
                }

                $client->custom_fields = $customFieldService->mergeValues($client->custom_fields, $item['custom_fields']);
                $client->save();
                $success[] = $client->getKey();
            }
        });

        return response()->json([
            'success' => $success,
            'error' => $error,
        ]);
    }

    /**
     * Delete client
     *
     * @throws AuthorizationException|EntityStillInUseApiException
     *
     * @operationId deleteClient
     */
    public function destroy(Organization $organization, Client $client): JsonResponse
    {
        $this->checkPermission($organization, 'clients:delete', $client);

        if ($client->projects()->exists()) {
            throw new EntityStillInUseApiException('client', 'project');
        }

        $client->delete();

        return response()->json(null, 204);
    }
}
