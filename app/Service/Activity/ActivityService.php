<?php

declare(strict_types=1);

namespace App\Service\Activity;

use App\Models\Activity\Activity;
use App\Models\Activity\ActivityDevice;
use App\Models\Activity\ActivityIdlePeriod;
use App\Models\Activity\ActivityLine;
use App\Models\Activity\ActivitySettings;
use App\Models\User;
use Illuminate\Support\Carbon;
use Ramsey\Uuid\Uuid;

class ActivityService
{
    /**
     * Domain (host without "www.") of a URL
     */
    public function domainFromUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = mb_strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Whether the activity is excluded by the settings of the user. Apps are compared case-insensitively,
     * domains match the domain itself and its subdomains.
     */
    public function isExcluded(ActivitySettings $settings, string $appName, ?string $domain): bool
    {
        $appName = mb_strtolower(trim($appName));
        foreach ($settings->excluded_apps as $excludedApp) {
            if (mb_strtolower(trim($excludedApp)) === $appName) {
                return true;
            }
        }
        if ($domain !== null) {
            foreach ($settings->excluded_domains as $excludedDomain) {
                $excludedDomain = $this->domainFromUrl($excludedDomain) ?? mb_strtolower(trim($excludedDomain));
                if ($domain === $excludedDomain || str_ends_with($domain, '.'.$excludedDomain)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stores a batch of activity uploaded by a device. Activities and idle periods are identified by their external ID
     * per device, so uploading the same batch again updates the existing rows instead of creating duplicates.
     *
     * @param  array{key: string, name: string, platform?: string|null}  $device
     * @param  array<int, array{external_id: string, start: string, end: string, app_name: string, window_title?: string|null, url?: string|null}>  $activities
     * @param  array<int, array{external_id: string, start: string, end: string}>  $idlePeriods
     * @return array{device_id: string, activities: int, excluded: int, idle_periods: int}
     */
    public function storeBatch(User $user, ActivitySettings $settings, array $device, array $activities, array $idlePeriods): array
    {
        $activityDevice = ActivityDevice::query()->firstOrNew([
            'user_id' => $user->getKey(),
            'device_key' => $device['key'],
        ]);
        $activityDevice->name = $device['name'];
        $activityDevice->platform = $device['platform'] ?? $activityDevice->platform;
        $activityDevice->last_seen_at = Carbon::now();
        $activityDevice->save();

        $now = Carbon::now();
        $rows = [];
        $excluded = 0;
        foreach ($activities as $activity) {
            $url = isset($activity['url']) && $activity['url'] !== '' ? $activity['url'] : null;
            $domain = $this->domainFromUrl($url);
            if ($this->isExcluded($settings, $activity['app_name'], $domain)) {
                $excluded++;

                continue;
            }
            $rows[(string) $activity['external_id']] = [
                'id' => (string) Uuid::uuid4(),
                'user_id' => $user->getKey(),
                'device_id' => $activityDevice->getKey(),
                'external_id' => (string) $activity['external_id'],
                'start' => Carbon::parse($activity['start'])->utc()->format('Y-m-d H:i:s'),
                'end' => Carbon::parse($activity['end'])->utc()->format('Y-m-d H:i:s'),
                'app_name' => $activity['app_name'],
                'window_title' => $activity['window_title'] ?? '',
                'url' => $url,
                'domain' => $domain,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            Activity::query()->upsert($chunk, ['device_id', 'external_id'], ['start', 'end', 'app_name', 'window_title', 'url', 'domain', 'updated_at']);
        }

        $idleRows = [];
        foreach ($idlePeriods as $idlePeriod) {
            $idleRows[(string) $idlePeriod['external_id']] = [
                'id' => (string) Uuid::uuid4(),
                'user_id' => $user->getKey(),
                'device_id' => $activityDevice->getKey(),
                'external_id' => (string) $idlePeriod['external_id'],
                'start' => Carbon::parse($idlePeriod['start'])->utc()->format('Y-m-d H:i:s'),
                'end' => Carbon::parse($idlePeriod['end'])->utc()->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk(array_values($idleRows), 500) as $chunk) {
            ActivityIdlePeriod::query()->upsert($chunk, ['device_id', 'external_id'], ['start', 'end', 'updated_at']);
        }

        return [
            'device_id' => $activityDevice->getKey(),
            'activities' => count($rows),
            'excluded' => $excluded,
            'idle_periods' => count($idleRows),
        ];
    }

    /**
     * Deletes activities, idle periods and lines that are older than the retention period of their user
     *
     * @return int Number of deleted activities
     */
    public function prune(): int
    {
        $retention = 'make_interval(days => coalesce((select retention_days from activity_settings where activity_settings.user_id = %s.user_id), '.ActivitySettings::DEFAULT_RETENTION_DAYS.'))';

        $deleted = Activity::query()
            ->whereRaw('"end" < (now() at time zone \'UTC\') - '.sprintf($retention, 'activities'))
            ->delete();
        ActivityLine::query()
            ->whereRaw('"date" < (now() at time zone \'UTC\') - '.sprintf($retention, 'activity_lines'))
            ->delete();
        ActivityIdlePeriod::query()
            ->whereRaw('"end" < (now() at time zone \'UTC\') - '.sprintf($retention, 'activity_idle_periods'))
            ->delete();

        return $deleted;
    }
}
