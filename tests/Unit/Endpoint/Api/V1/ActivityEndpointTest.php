<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\ActivityController;
use App\Models\Activity\Activity;
use App\Models\Activity\ActivityDevice;
use App\Models\Activity\ActivityIcon;
use App\Models\Activity\ActivityIdlePeriod;
use App\Models\Activity\ActivitySettings;
use App\Models\User;
use App\Service\Activity\ActivityService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(ActivityController::class)]
#[UsesClass(ActivityService::class)]
class ActivityEndpointTest extends ApiEndpointTestAbstract
{
    private function enable(User $user, array $attributes = []): ActivitySettings
    {
        return ActivitySettings::factory()->forUser($user)->create($attributes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $activities
     * @param  array<int, array<string, mixed>>  $idlePeriods
     * @return array<string, mixed>
     */
    private function batch(array $activities, array $idlePeriods = [], string $deviceKey = 'device-1'): array
    {
        return [
            'device' => ['key' => $deviceKey, 'name' => 'MacBook Pro', 'platform' => 'darwin'],
            'activities' => $activities,
            'idle_periods' => $idlePeriods,
        ];
    }

    public function test_settings_are_disabled_by_default(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.users.activities.settings'));

        // Assert
        $response->assertOk();
        $response->assertExactJson(['data' => [
            'enabled' => false,
            'retention_days' => 90,
            'excluded_apps' => [],
            'excluded_domains' => [],
        ]]);
    }

    public function test_settings_can_be_updated(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.users.activities.update-settings'), [
            'enabled' => true,
            'retention_days' => 30,
            'excluded_apps' => ['1Password', ' 1Password ', ''],
            'excluded_domains' => ['bank.com'],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.enabled', true);
        $response->assertJsonPath('data.retention_days', 30);
        $response->assertJsonPath('data.excluded_apps', ['1Password']);
        $settings = ActivitySettings::query()->findOrFail($data->user->getKey());
        $this->assertTrue($settings->enabled);
        $this->assertSame(['bank.com'], $settings->excluded_domains);
    }

    public function test_upload_fails_if_activity_tracking_is_disabled(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.users.activities.store-batch'), $this->batch([]));

        // Assert
        $response->assertStatus(400);
        $response->assertJsonPath('key', 'activity_tracking_disabled');
        $this->assertSame(0, ActivityDevice::query()->count());
    }

    public function test_upload_stores_activities_and_idle_periods_idempotently(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->enable($data->user);
        Passport::actingAs($data->user);
        $batch = $this->batch([
            ['external_id' => 1, 'start' => '2026-03-02T09:00:00.000Z', 'end' => '2026-03-02T09:10:30.500Z', 'app_name' => 'Google Chrome', 'window_title' => 'Inbox - Gmail', 'url' => 'https://www.mail.google.com/mail/u/0/'],
            ['external_id' => '2', 'start' => '2026-03-02T09:10:30Z', 'end' => '2026-03-02T09:30:00Z', 'app_name' => 'Visual Studio Code', 'window_title' => 'solidtime - ActivityService.php'],
        ], [
            ['external_id' => 7, 'start' => '2026-03-02T09:30:00Z', 'end' => '2026-03-02T09:45:00Z'],
        ]);

        // Act
        $first = $this->postJson(route('api.v1.users.activities.store-batch'), $batch);
        $batch['activities'][1]['end'] = '2026-03-02T09:35:00Z';
        $second = $this->postJson(route('api.v1.users.activities.store-batch'), $batch);

        // Assert
        $first->assertOk();
        $first->assertJsonPath('data.activities', 2);
        $first->assertJsonPath('data.idle_periods', 1);
        $second->assertOk();
        $this->assertSame(1, ActivityDevice::query()->count());
        $device = ActivityDevice::query()->firstOrFail();
        $this->assertSame('MacBook Pro', $device->name);
        $this->assertNotNull($device->last_seen_at);
        $this->assertSame(2, Activity::query()->count());
        $this->assertSame(1, ActivityIdlePeriod::query()->count());
        $chrome = Activity::query()->where('external_id', '1')->firstOrFail();
        $this->assertSame('mail.google.com', $chrome->domain);
        $this->assertSame('2026-03-02 09:00:00', $chrome->start->toDateTimeString());
        $code = Activity::query()->where('external_id', '2')->firstOrFail();
        $this->assertSame('2026-03-02 09:35:00', $code->end->toDateTimeString());
        $this->assertNull($code->url);
        $this->assertSame($data->user->getKey(), $code->user_id);
    }

    public function test_upload_skips_excluded_apps_and_domains(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->enable($data->user, ['excluded_apps' => ['1password'], 'excluded_domains' => ['bank.com']]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.users.activities.store-batch'), $this->batch([
            ['external_id' => '1', 'start' => '2026-03-02T09:00:00Z', 'end' => '2026-03-02T09:01:00Z', 'app_name' => '1Password', 'window_title' => 'Vault'],
            ['external_id' => '2', 'start' => '2026-03-02T09:01:00Z', 'end' => '2026-03-02T09:02:00Z', 'app_name' => 'Safari', 'window_title' => 'Account', 'url' => 'https://online.bank.com/account'],
            ['external_id' => '3', 'start' => '2026-03-02T09:02:00Z', 'end' => '2026-03-02T09:03:00Z', 'app_name' => 'Safari', 'window_title' => 'Not my bank', 'url' => 'https://notbank.com'],
        ]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.activities', 1);
        $response->assertJsonPath('data.excluded', 2);
        $this->assertSame(['3'], Activity::query()->pluck('external_id')->all());
    }

    public function test_upload_validates_the_activities(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->enable($data->user);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.users.activities.store-batch'), $this->batch([
            ['external_id' => '1', 'start' => '2026-03-02T09:10:00Z', 'end' => '2026-03-02T09:00:00Z', 'app_name' => 'Safari'],
            ['external_id' => '2', 'start' => 'yesterday-ish', 'end' => '2026-03-02T09:00:00Z'],
        ]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['activities.0.end', 'activities.1.start', 'activities.1.app_name']);
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_index_returns_only_own_activity_in_the_period(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $owner = $data->organization->owner;
        $device = ActivityDevice::factory()->forUser($data->user)->create();
        $ownerDevice = ActivityDevice::factory()->forUser($owner)->create();
        $inPeriod = Activity::factory()->forDevice($device)->between(Carbon::parse('2026-03-02 08:55:00'), Carbon::parse('2026-03-02 09:05:00'))->create();
        Activity::factory()->forDevice($device)->between(Carbon::parse('2026-03-03 09:00:00'), Carbon::parse('2026-03-03 09:05:00'))->create();
        Activity::factory()->forDevice($ownerDevice)->between(Carbon::parse('2026-03-02 09:00:00'), Carbon::parse('2026-03-02 09:05:00'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.users.activities.index', [
            'start' => '2026-03-02T09:00:00Z',
            'end' => '2026-03-03T00:00:00Z',
        ]));

        // Assert
        $response->assertOk();
        $this->assertSame([$inPeriod->id], array_column($response->json('data.activities'), 'id'));
        $this->assertSame([$device->id], array_column($response->json('data.devices'), 'id'));
    }

    public function test_admin_can_not_see_activity_of_an_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $owner = $data->organization->owner;
        $device = ActivityDevice::factory()->forUser($data->user)->create();
        Activity::factory()->forDevice($device)->between(Carbon::parse('2026-03-02 09:00:00'), Carbon::parse('2026-03-02 09:05:00'))->create();
        Passport::actingAs($owner);

        // Act
        $index = $this->getJson(route('api.v1.users.activities.index', ['start' => '2026-03-01T00:00:00Z', 'end' => '2026-03-31T00:00:00Z']));
        $deleteDevice = $this->deleteJson(route('api.v1.users.activities.destroy-device', ['device' => $device->id]));

        // Assert
        $index->assertOk();
        $this->assertSame([], $index->json('data.activities'));
        $this->assertSame([], $index->json('data.devices'));
        $deleteDevice->assertNotFound();
        $this->assertSame(1, Activity::query()->count());
    }

    public function test_index_period_is_limited(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.users.activities.index', ['start' => '2026-01-01T00:00:00Z', 'end' => '2026-03-01T00:00:00Z']));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['end']);
    }

    public function test_activity_can_be_deleted_in_a_period_or_completely(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $device = ActivityDevice::factory()->forUser($data->user)->create();
        $otherDevice = ActivityDevice::factory()->create();
        Activity::factory()->forDevice($device)->between(Carbon::parse('2026-03-02 09:00:00'), Carbon::parse('2026-03-02 09:05:00'))->create();
        $kept = Activity::factory()->forDevice($device)->between(Carbon::parse('2026-03-03 09:00:00'), Carbon::parse('2026-03-03 09:05:00'))->create();
        $otherUsers = Activity::factory()->forDevice($otherDevice)->between(Carbon::parse('2026-03-02 09:00:00'), Carbon::parse('2026-03-02 09:05:00'))->create();
        Passport::actingAs($data->user);

        // Act
        $period = $this->deleteJson(route('api.v1.users.activities.destroy', ['start' => '2026-03-02T00:00:00Z', 'end' => '2026-03-03T00:00:00Z']));
        $remaining = Activity::query()->pluck('id')->sort()->values()->all();
        $all = $this->deleteJson(route('api.v1.users.activities.destroy'));

        // Assert
        $period->assertOk();
        $period->assertJsonPath('data.deleted', 1);
        $this->assertEqualsCanonicalizing([$kept->id, $otherUsers->id], $remaining);
        $all->assertOk();
        $this->assertSame([$otherUsers->id], Activity::query()->pluck('id')->all());
    }

    public function test_device_can_be_deleted_with_its_activity(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $device = ActivityDevice::factory()->forUser($data->user)->create();
        Activity::factory()->forDevice($device)->create();
        Passport::actingAs($data->user);

        // Act
        $list = $this->getJson(route('api.v1.users.activities.devices'));
        $delete = $this->deleteJson(route('api.v1.users.activities.destroy-device', ['device' => $device->id]));

        // Assert
        $list->assertOk();
        $list->assertJsonPath('data.0.id', $device->id);
        $delete->assertNoContent();
        $this->assertSame(0, ActivityDevice::query()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function test_prune_deletes_activity_older_than_the_retention_of_the_user(): void
    {
        // Arrange
        $withSettings = User::factory()->create();
        $this->enable($withSettings, ['retention_days' => 7]);
        $withoutSettings = User::factory()->create();
        $device = ActivityDevice::factory()->forUser($withSettings)->create();
        $defaultDevice = ActivityDevice::factory()->forUser($withoutSettings)->create();
        $old = Activity::factory()->forDevice($device)->between(Carbon::now()->subDays(10), Carbon::now()->subDays(10)->addMinute())->create();
        $recent = Activity::factory()->forDevice($device)->between(Carbon::now()->subDays(5), Carbon::now()->subDays(5)->addMinute())->create();
        $defaultKept = Activity::factory()->forDevice($defaultDevice)->between(Carbon::now()->subDays(80), Carbon::now()->subDays(80)->addMinute())->create();
        $defaultOld = Activity::factory()->forDevice($defaultDevice)->between(Carbon::now()->subDays(100), Carbon::now()->subDays(100)->addMinute())->create();

        // Act
        $this->artisan('activity:prune')->assertSuccessful();

        // Assert
        $this->assertEqualsCanonicalizing([$recent->id, $defaultKept->id], Activity::query()->pluck('id')->all());
        $this->assertNull(Activity::query()->find($old->id));
        $this->assertNull(Activity::query()->find($defaultOld->id));
    }

    private const string PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public function test_icons_can_be_uploaded_and_replaced(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->enable($data->user, ['enabled' => true]);
        $other = $this->createUserWithRole(Role::Employee);
        ActivityIcon::query()->create(['user_id' => $other->user->getKey(), 'kind' => 'app', 'name' => 'slack', 'icon' => self::PNG]);
        Passport::actingAs($data->user);

        // Act
        $first = $this->putJson(route('api.v1.users.activities.store-icons'), ['icons' => [
            ['kind' => 'app', 'name' => 'Microsoft Excel', 'icon' => self::PNG],
            ['kind' => 'domain', 'name' => 'GitHub.com', 'icon' => self::PNG],
        ]]);
        $second = $this->putJson(route('api.v1.users.activities.store-icons'), ['icons' => [
            ['kind' => 'app', 'name' => 'microsoft excel', 'icon' => 'data:image/svg+xml;base64,PHN2Zy8+'],
        ]]);
        $index = $this->getJson(route('api.v1.users.activities.icons'));

        // Assert
        $first->assertOk();
        $first->assertJsonPath('data.stored', 2);
        $second->assertOk();
        $index->assertOk();
        $index->assertJsonCount(2, 'data');
        $index->assertJsonPath('data.0.kind', 'app');
        $index->assertJsonPath('data.0.name', 'microsoft excel');
        $index->assertJsonPath('data.0.icon', 'data:image/svg+xml;base64,PHN2Zy8+');
        $index->assertJsonPath('data.1.kind', 'domain');
        $index->assertJsonPath('data.1.name', 'github.com');
    }

    public function test_icon_upload_fails_if_activity_tracking_is_disabled(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.users.activities.store-icons'), ['icons' => [
            ['kind' => 'app', 'name' => 'Slack', 'icon' => self::PNG],
        ]]);

        // Assert
        $response->assertStatus(400);
        $this->assertSame(0, ActivityIcon::query()->count());
    }

    public function test_icon_upload_only_accepts_image_data_urls(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->enable($data->user, ['enabled' => true]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.users.activities.store-icons'), ['icons' => [
            ['kind' => 'app', 'name' => 'Slack', 'icon' => 'https://example.com/icon.png'],
            ['kind' => 'file', 'name' => 'Slack', 'icon' => self::PNG],
            ['kind' => 'app', 'name' => 'Slack', 'icon' => 'data:text/html;base64,PGh0bWw+'],
        ]]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['icons.0.icon', 'icons.1.kind', 'icons.2.icon']);
    }

    public function test_deleting_all_activity_also_deletes_the_icons(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->createUserWithRole(Role::Employee);
        ActivityIcon::query()->create(['user_id' => $data->user->getKey(), 'kind' => 'app', 'name' => 'slack', 'icon' => self::PNG]);
        $othersIcon = ActivityIcon::query()->create(['user_id' => $other->user->getKey(), 'kind' => 'app', 'name' => 'slack', 'icon' => self::PNG]);
        Passport::actingAs($data->user);

        // Act
        $period = $this->deleteJson(route('api.v1.users.activities.destroy', ['start' => '2026-03-02T00:00:00Z', 'end' => '2026-03-03T00:00:00Z']));
        $countAfterPeriod = ActivityIcon::query()->count();
        $all = $this->deleteJson(route('api.v1.users.activities.destroy'));

        // Assert
        $period->assertOk();
        $this->assertSame(2, $countAfterPeriod);
        $all->assertOk();
        $this->assertSame([$othersIcon->id], ActivityIcon::query()->pluck('id')->all());
    }
}
