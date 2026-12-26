<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\Api\ActivityTrackingDisabledApiException;
use App\Http\Requests\V1\Activity\ActivityBatchStoreRequest;
use App\Http\Requests\V1\Activity\ActivityDestroyRequest;
use App\Http\Requests\V1\Activity\ActivityFaviconsFetchRequest;
use App\Http\Requests\V1\Activity\ActivityIconsStoreRequest;
use App\Http\Requests\V1\Activity\ActivityIndexRequest;
use App\Http\Requests\V1\Activity\ActivitySettingsUpdateRequest;
use App\Http\Resources\V1\Activity\ActivityDeviceResource;
use App\Http\Resources\V1\Activity\ActivityIconResource;
use App\Http\Resources\V1\Activity\ActivityIdlePeriodResource;
use App\Http\Resources\V1\Activity\ActivityResource;
use App\Http\Resources\V1\Activity\ActivitySettingsResource;
use App\Models\Activity\Activity;
use App\Models\Activity\ActivityDevice;
use App\Models\Activity\ActivityIcon;
use App\Models\Activity\ActivityIdlePeriod;
use App\Models\Activity\ActivityLine;
use App\Models\Activity\ActivitySettings;
use App\Service\Activity\ActivityService;
use App\Service\Activity\FaviconService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Activity tracking of the authenticated user. Activity belongs to the user and is never visible to other users,
 * also not to the owners or admins of an organization.
 */
class ActivityController extends Controller
{
    private const int FAVICON_TIME_BUDGET_SECONDS = 8;

    /**
     * Get the activity tracking settings of the authenticated user
     *
     * @operationId getMyActivitySettings
     */
    public function settings(): ActivitySettingsResource
    {
        return new ActivitySettingsResource(ActivitySettings::forUser($this->user()));
    }

    /**
     * Update the activity tracking settings of the authenticated user
     *
     * @operationId updateMyActivitySettings
     */
    public function updateSettings(ActivitySettingsUpdateRequest $request): ActivitySettingsResource
    {
        $settings = ActivitySettings::forUser($this->user());
        if ($request->has('enabled')) {
            $settings->enabled = $request->boolean('enabled');
        }
        if ($request->has('retention_days')) {
            $settings->retention_days = (int) $request->validated('retention_days');
        }
        foreach (['excluded_apps', 'excluded_domains'] as $field) {
            if ($request->has($field)) {
                /** @var array<int, string|null> $values */
                $values = $request->validated($field);
                $values = array_map(trim(...), array_filter($values, is_string(...)));
                $settings->{$field} = array_values(array_unique(array_filter($values, fn (string $value): bool => $value !== '')));
            }
        }
        $settings->save();
        // The settings always exist from the point of view of the API, so the response is never "201 Created"
        $settings->wasRecentlyCreated = false;

        return new ActivitySettingsResource($settings);
    }

    /**
     * Upload a batch of activity from a device
     *
     * Activities and idle periods are identified by their external ID per device: uploading them again updates them.
     * Activity of excluded applications and domains is not stored.
     *
     * @operationId storeMyActivities
     *
     * @return array{data: array{device_id: string, activities: int, excluded: int, idle_periods: int}}
     *
     * @throws ActivityTrackingDisabledApiException
     */
    public function storeBatch(ActivityBatchStoreRequest $request, ActivityService $activityService): array
    {
        $user = $this->user();
        $settings = ActivitySettings::forUser($user);
        if (! $settings->enabled) {
            throw new ActivityTrackingDisabledApiException;
        }

        return [
            'data' => $activityService->storeBatch($user, $settings, $request->getDevice(), $request->getActivities(), $request->getIdlePeriods()),
        ];
    }

    /**
     * Get the activity of the authenticated user in a period (at most 31 days)
     *
     * @operationId getMyActivities
     *
     * @return array{data: array{activities: AnonymousResourceCollection, idle_periods: AnonymousResourceCollection, devices: AnonymousResourceCollection}}
     */
    public function index(ActivityIndexRequest $request): array
    {
        $user = $this->user();
        $start = $request->getStart();
        $end = $request->getEnd();
        $deviceIds = $request->getDeviceIds();

        $activities = Activity::query()
            ->whereBelongsTo($user, 'user')
            ->where('start', '<', $end)
            ->where('end', '>', $start)
            ->when($deviceIds !== null, fn ($query) => $query->whereIn('device_id', $deviceIds))
            ->orderBy('start')
            ->get();
        $idlePeriods = ActivityIdlePeriod::query()
            ->where('user_id', $user->getKey())
            ->where('start', '<', $end)
            ->where('end', '>', $start)
            ->when($deviceIds !== null, fn ($query) => $query->whereIn('device_id', $deviceIds))
            ->orderBy('start')
            ->get();
        $devices = ActivityDevice::query()
            ->whereBelongsTo($user, 'user')
            ->orderBy('name')
            ->get();

        return [
            'data' => [
                'activities' => ActivityResource::collection($activities),
                'idle_periods' => ActivityIdlePeriodResource::collection($idlePeriods),
                'devices' => ActivityDeviceResource::collection($devices),
            ],
        ];
    }

    /**
     * Delete activity of the authenticated user, in a period or all of it
     *
     * @operationId deleteMyActivities
     *
     * @return array{data: array{deleted: int}}
     */
    public function destroy(ActivityDestroyRequest $request): array
    {
        $user = $this->user();
        $start = $request->getStart();
        $end = $request->getEnd();

        $deleted = Activity::query()
            ->whereBelongsTo($user, 'user')
            ->when($start !== null && $end !== null, fn ($query) => $query->where('start', '>=', $start)->where('start', '<', $end))
            ->delete();
        ActivityIdlePeriod::query()
            ->where('user_id', $user->getKey())
            ->when($start !== null && $end !== null, fn ($query) => $query->where('start', '>=', $start)->where('start', '<', $end))
            ->delete();
        if ($start === null) {
            ActivityIcon::query()->whereBelongsTo($user, 'user')->delete();
            ActivityLine::query()->whereBelongsTo($user, 'user')->delete();
        }

        return [
            'data' => [
                'deleted' => $deleted,
            ],
        ];
    }

    /**
     * Get the devices that uploaded activity of the authenticated user
     *
     * @operationId getMyActivityDevices
     */
    public function devices(): AnonymousResourceCollection
    {
        $devices = ActivityDevice::query()
            ->whereBelongsTo($this->user(), 'user')
            ->orderBy('name')
            ->get();

        return ActivityDeviceResource::collection($devices);
    }

    /**
     * Delete a device including all its activity
     *
     * @operationId deleteMyActivityDevice
     */
    public function destroyDevice(string $device): JsonResponse
    {
        $activityDevice = ActivityDevice::query()
            ->whereBelongsTo($this->user(), 'user')
            ->whereKey($device)
            ->first();
        if ($activityDevice === null) {
            throw new ModelNotFoundException;
        }
        $activityDevice->delete();

        return response()->json(null, 204);
    }

    /**
     * Get the icons of apps and favicons of websites of the authenticated user
     *
     * @operationId getMyActivityIcons
     */
    public function icons(): AnonymousResourceCollection
    {
        $icons = ActivityIcon::query()
            ->whereBelongsTo($this->user(), 'user')
            ->orderBy('kind')
            ->orderBy('name')
            ->get();

        return ActivityIconResource::collection($icons);
    }

    /**
     * Upload icons of apps and favicons of websites
     *
     * Existing icons with the same kind and name are replaced.
     *
     * @operationId storeMyActivityIcons
     *
     * @return array{data: array{stored: int}}
     *
     * @throws ActivityTrackingDisabledApiException
     */
    public function storeIcons(ActivityIconsStoreRequest $request): array
    {
        $user = $this->user();
        if (! ActivitySettings::forUser($user)->enabled) {
            throw new ActivityTrackingDisabledApiException;
        }

        $now = now();
        $rows = [];
        foreach ($request->getIcons() as $icon) {
            $name = ActivityIcon::normalizeName($icon['name']);
            if ($name === '') {
                continue;
            }
            // Keyed so a name sent twice in one request is stored once (the last one wins)
            $rows[$icon['kind']."\0".$name] = [
                'id' => (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'kind' => $icon['kind'],
                'name' => $name,
                'icon' => $icon['icon'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows !== []) {
            ActivityIcon::query()->upsert(array_values($rows), ['user_id', 'kind', 'name'], ['icon', 'updated_at']);
        }

        return [
            'data' => [
                'stored' => count($rows),
            ],
        ];
    }

    /**
     * Fetch the favicons of websites in the activity of the authenticated user
     *
     * The server downloads the favicon of each domain that appears in the activity of the user and has no icon yet,
     * stores it and returns all stored favicons of the requested domains. Domains without a favicon are tried again
     * after a day. The request spends at most a few seconds on fetching; remaining domains can be requested again.
     *
     * @operationId fetchMyActivityFavicons
     */
    public function fetchFavicons(ActivityFaviconsFetchRequest $request, FaviconService $faviconService): AnonymousResourceCollection
    {
        $user = $this->user();
        $domains = $request->getDomains();

        // Only domains of the user's own activity are fetched, so the endpoint can not be used to contact arbitrary hosts
        $ownDomains = Activity::query()
            ->whereBelongsTo($user, 'user')
            ->whereIn('domain', $domains)
            ->distinct()
            ->pluck('domain')
            ->all();
        $existing = ActivityIcon::query()
            ->whereBelongsTo($user, 'user')
            ->where('kind', ActivityIcon::KIND_DOMAIN)
            ->whereIn('name', $ownDomains)
            ->pluck('name')
            ->all();

        $now = now();
        // Slow websites must not block the request for long; the rest is fetched on a later request
        $deadline = microtime(true) + self::FAVICON_TIME_BUDGET_SECONDS;
        foreach (array_diff($ownDomains, $existing) as $domain) {
            if (! is_string($domain) || ! $faviconService->isValidDomain($domain)) {
                continue;
            }
            if (microtime(true) > $deadline) {
                break;
            }
            // Favicons are the same for every user, so they are cached across users
            $icon = Cache::get('activity_favicon:'.$domain);
            if ($icon === null) {
                if (Cache::has('activity_favicon_miss:'.$domain)) {
                    continue;
                }
                $icon = $faviconService->fetch($domain);
                if ($icon === null) {
                    Cache::put('activity_favicon_miss:'.$domain, true, now()->addDay());

                    continue;
                }
                Cache::put('activity_favicon:'.$domain, $icon, now()->addWeek());
            }
            ActivityIcon::query()->insertOrIgnore([[
                'id' => (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'kind' => ActivityIcon::KIND_DOMAIN,
                'name' => $domain,
                'icon' => $icon,
                'created_at' => $now,
                'updated_at' => $now,
            ]]);
        }

        $icons = ActivityIcon::query()
            ->whereBelongsTo($user, 'user')
            ->where('kind', ActivityIcon::KIND_DOMAIN)
            ->whereIn('name', $domains)
            ->orderBy('name')
            ->get();

        return ActivityIconResource::collection($icons);
    }
}
