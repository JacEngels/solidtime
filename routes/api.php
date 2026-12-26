<?php

declare(strict_types=1);

use App\Http\Controllers\Api\FallbackController;
use App\Http\Controllers\Api\V1\ActivityAssignmentController;
use App\Http\Controllers\Api\V1\ActivityController;
use App\Http\Controllers\Api\V1\ActivityLineController;
use App\Http\Controllers\Api\V1\ActivityRuleController;
use App\Http\Controllers\Api\V1\ApiTokenController;
use App\Http\Controllers\Api\V1\ChartController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\CurrencyController;
use App\Http\Controllers\Api\V1\CustomFieldController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\GoalController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\MaintenanceTimerController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Http\Controllers\Api\V1\Public\ReportController as PublicReportController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TimeEntryController;
use App\Http\Controllers\Api\V1\TimeZoneController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserMembershipController;
use App\Http\Controllers\Api\V1\UserTimeEntryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::prefix('v1')->name('v1.')->group(static function (): void {
    Route::middleware([
        'auth:api',
        'verified',
        'check-organization-member',
    ])->group(static function (): void {
        // Organization routes
        Route::name('organizations.')->group(static function (): void {
            Route::post('/organizations', [OrganizationController::class, 'store'])->name('store');
            Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('show');
            Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('update');
            Route::delete('/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('destroy');
        });

        // Member routes
        Route::name('members.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/members', [MemberController::class, 'index'])->name('index');
            Route::put('/members/{member}', [MemberController::class, 'update'])->name('update');
            Route::delete('/members/{member}', [MemberController::class, 'destroy'])->name('destroy');
            Route::post('/members/{member}/invite-placeholder', [MemberController::class, 'invitePlaceholder'])->name('invite-placeholder');
            Route::post('/members/{member}/make-placeholder', [MemberController::class, 'makePlaceholder'])->name('make-placeholder');
            Route::post('member/{member}/merge-into', [MemberController::class, 'mergeInto'])->name('merge-into');
        });

        // User routes
        Route::name('users.')->group(static function (): void {
            Route::get('/users/me', [UserController::class, 'me'])->name('me');
            Route::put('/users/me/current-organization', [UserController::class, 'updateMyCurrentOrganization'])->name('update-current-organization');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('update');
            Route::post('/users/{user}/resend-email-verification', [UserController::class, 'resendEmailVerification'])->name('resend-email-verification');
            Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('destroy');
            Route::post('/users/{user}/reset-pending-email', [UserController::class, 'resetPendingEmail'])->name('reset-pending-email');
        });

        // Api token routes
        Route::name('api-tokens.')->group(static function (): void {
            Route::get('/users/me/api-tokens', [ApiTokenController::class, 'index'])->name('index');
            Route::post('/users/me/api-tokens', [ApiTokenController::class, 'store'])->name('store');
            Route::post('/users/me/api-tokens/{apiToken}/revoke', [ApiTokenController::class, 'revoke'])->name('revoke');
            Route::delete('/users/me/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])->name('destroy');
        });

        // User Member routes
        Route::name('users.memberships.')->group(static function (): void {
            Route::get('/users/me/memberships', [UserMembershipController::class, 'myMemberships'])->name('my-memberships');
        });

        // Activity tracking of the authenticated user (only visible to the user themself)
        Route::name('users.activities.')->group(static function (): void {
            Route::get('/users/me/activity-settings', [ActivityController::class, 'settings'])->name('settings');
            Route::put('/users/me/activity-settings', [ActivityController::class, 'updateSettings'])->name('update-settings');
            Route::get('/users/me/activities', [ActivityController::class, 'index'])->name('index');
            Route::post('/users/me/activities/batch', [ActivityController::class, 'storeBatch'])->name('store-batch');
            Route::delete('/users/me/activities', [ActivityController::class, 'destroy'])->name('destroy');
            Route::get('/users/me/activity-devices', [ActivityController::class, 'devices'])->name('devices');
            Route::get('/users/me/activity-icons', [ActivityController::class, 'icons'])->name('icons');
            Route::put('/users/me/activity-icons', [ActivityController::class, 'storeIcons'])->name('store-icons');
            Route::post('/users/me/activity-icons/favicons', [ActivityController::class, 'fetchFavicons'])->name('fetch-favicons')->middleware('throttle:30,1');
            Route::delete('/users/me/activity-devices/{device}', [ActivityController::class, 'destroyDevice'])->name('destroy-device')->whereUuid('device');
        });

        // Invitation routes
        Route::name('invitations.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/invitations', [InvitationController::class, 'index'])->name('index');
            Route::post('/invitations', [InvitationController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::post('/invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('resend')->middleware('check-organization-blocked');
            Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('destroy')->middleware('check-organization-blocked');
        });

        // Project routes
        Route::name('projects.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/projects', [ProjectController::class, 'index'])->name('index');
            Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('show');
            Route::post('/projects', [ProjectController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('destroy');
        });

        // Project member routes
        Route::name('project-members.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/projects/{project}/project-members', [ProjectMemberController::class, 'index'])->name('index');
            Route::post('/projects/{project}/project-members', [ProjectMemberController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/project-members/{projectMember}', [ProjectMemberController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/project-members/{projectMember}', [ProjectMemberController::class, 'destroy'])->name('destroy');
        });

        // Time entry routes
        Route::name('time-entries.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/time-entries', [TimeEntryController::class, 'index'])->name('index');
            Route::get('/time-entries/export', [TimeEntryController::class, 'indexExport'])->name('index-export');
            Route::get('/time-entries/aggregate', [TimeEntryController::class, 'aggregate'])->name('aggregate');
            Route::get('/time-entries/aggregate/export', [TimeEntryController::class, 'aggregateExport'])->name('aggregate-export');
            Route::get('/time-entries/aggregate/export-client', [TimeEntryController::class, 'clientExport'])->name('client-export');
            Route::post('/time-entries', [TimeEntryController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/time-entries/{timeEntry}', [TimeEntryController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::patch('/time-entries', [TimeEntryController::class, 'updateMultiple'])->name('update-multiple')->middleware('check-organization-blocked');
            Route::delete('/time-entries/{timeEntry}', [TimeEntryController::class, 'destroy'])->name('destroy');
            Route::delete('/time-entries', [TimeEntryController::class, 'destroyMultiple'])->name('destroy-multiple');
        });

        Route::name('users.time-entries.')->group(static function (): void {
            Route::get('/users/me/time-entries/active', [UserTimeEntryController::class, 'myActive'])->name('my-active');
        });

        // Report routes
        Route::name('reports.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/reports', [ReportController::class, 'index'])->name('index');
            Route::get('/reports/{report}', [ReportController::class, 'show'])->name('show');
            Route::post('/reports', [ReportController::class, 'store'])->name('store');
            Route::put('/reports/{report}', [ReportController::class, 'update'])->name('update');
            Route::delete('/reports/{report}', [ReportController::class, 'destroy'])->name('destroy');
        });

        // Goal routes
        Route::name('goals.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/goals', [GoalController::class, 'index'])->name('index');
            Route::get('/goals/{goal}', [GoalController::class, 'show'])->name('show');
            Route::post('/goals', [GoalController::class, 'store'])->name('store');
            Route::put('/goals/{goal}', [GoalController::class, 'update'])->name('update');
            Route::delete('/goals/{goal}', [GoalController::class, 'destroy'])->name('destroy');
        });

        // Chart routes
        Route::name('charts.')->prefix('/organizations/{organization}/charts')->group(static function (): void {
            Route::get('/weekly-project-overview', [ChartController::class, 'weeklyProjectOverview'])->name('weekly-project-overview');
            Route::get('/latest-tasks', [ChartController::class, 'latestTasks'])->name('latest-tasks');
            Route::get('/last-seven-days', [ChartController::class, 'lastSevenDays'])->name('last-seven-days');
            Route::get('/latest-team-activity', [ChartController::class, 'latestTeamActivity'])->name('latest-team-activity');
            Route::get('/daily-tracked-hours', [ChartController::class, 'dailyTrackedHours'])->name('daily-tracked-hours');
            Route::get('/total-weekly-time', [ChartController::class, 'totalWeeklyTime'])->name('total-weekly-time');
            Route::get('/total-weekly-billable-time', [ChartController::class, 'totalWeeklyBillableTime'])->name('total-weekly-billable-time');
            Route::get('/total-weekly-billable-amount', [ChartController::class, 'totalWeeklyBillableAmount'])->name('total-weekly-billable-amount');
            Route::get('/weekly-history', [ChartController::class, 'weeklyHistory'])->name('weekly-history');
        });

        // Tag routes
        // Dashboards (week, project and month)
        Route::name('dashboard.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/dashboard-entries', [DashboardController::class, 'entries'])->name('entries');
        });

        // Maintenance timer (browser extension in the WordPress admin bar)
        Route::name('maintenance-timer.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/maintenance-timer', [MaintenanceTimerController::class, 'show'])->name('show');
            Route::post('/maintenance-timer', [MaintenanceTimerController::class, 'start'])->name('start')->middleware('check-organization-blocked');
            Route::post('/maintenance-timer/stop', [MaintenanceTimerController::class, 'stop'])->name('stop');
        });

        // Activity assigned to projects (personal: only the activity of the authenticated user)
        Route::name('activity-assignments.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/activity-assignments', [ActivityAssignmentController::class, 'index'])->name('index');
            Route::put('/activity-assignments', [ActivityAssignmentController::class, 'replace'])->name('replace');
        });
        Route::name('activity-lines.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/activity-lines', [ActivityLineController::class, 'index'])->name('index');
            Route::post('/activity-lines', [ActivityLineController::class, 'store'])->name('store');
            Route::put('/activity-lines/{activityLine}', [ActivityLineController::class, 'update'])->name('update')->whereUuid('activityLine');
            Route::delete('/activity-lines/{activityLine}', [ActivityLineController::class, 'destroy'])->name('destroy')->whereUuid('activityLine');
        });

        // Activity rules (personal: only the rules of the authenticated user)
        Route::name('activity-rules.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/activity-rules', [ActivityRuleController::class, 'index'])->name('index');
            Route::post('/activity-rules', [ActivityRuleController::class, 'store'])->name('store');
            Route::put('/activity-rules/{activityRule}', [ActivityRuleController::class, 'update'])->name('update')->whereUuid('activityRule');
            Route::delete('/activity-rules/{activityRule}', [ActivityRuleController::class, 'destroy'])->name('destroy')->whereUuid('activityRule');
        });

        Route::name('tags.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/tags', [TagController::class, 'index'])->name('index');
            Route::post('/tags', [TagController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/tags/{tag}', [TagController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('destroy');
        });

        // Client routes
        Route::name('clients.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/clients', [ClientController::class, 'index'])->name('index');
            Route::post('/clients', [ClientController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::patch('/clients', [ClientController::class, 'updateMultiple'])->name('update-multiple')->middleware('check-organization-blocked');
            Route::put('/clients/{client}', [ClientController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->name('destroy');
        });

        // Custom field routes
        Route::name('custom-fields.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/custom-fields', [CustomFieldController::class, 'index'])->name('index');
            Route::post('/custom-fields', [CustomFieldController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/custom-fields/{customField}', [CustomFieldController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/custom-fields/{customField}', [CustomFieldController::class, 'destroy'])->name('destroy');
        });

        // Task routes
        Route::name('tasks.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/tasks', [TaskController::class, 'index'])->name('index');
            Route::post('/tasks', [TaskController::class, 'store'])->name('store')->middleware('check-organization-blocked');
            Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('update')->middleware('check-organization-blocked');
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('destroy');
        });

        // Import routes
        Route::name('import.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::get('/importers', [ImportController::class, 'importers'])->name('importers');
            Route::post('/import', [ImportController::class, 'import'])->name('import')->middleware('check-organization-blocked');
            Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
            Route::get('/imports/{import}', [ImportController::class, 'show'])->name('imports.show');
        });

        // Export routes
        Route::name('export.')->prefix('/organizations/{organization}')->group(static function (): void {
            Route::post('/export', [ExportController::class, 'export'])->name('export');
            Route::get('/exports', [ExportController::class, 'index'])->name('exports.index');
            Route::get('/exports/{export}', [ExportController::class, 'show'])->name('exports.show');
            Route::get('/exports/{export}/download', [ExportController::class, 'download'])->name('exports.download');
        });

    });

    // Currency routes
    Route::get('/currencies', [CurrencyController::class, 'index'])->name('currencies.index');

    // Timezone routes
    Route::get('/time-zones', [TimeZoneController::class, 'index'])->name('time-zones.index');

    // Public routes
    Route::name('public.')->prefix('/public')->group(static function (): void {
        Route::get('/reports', [PublicReportController::class, 'show'])->name('reports.show');
    });
});

/**
 * Fallback routes, to prevent a rendered HTML page in /api/* routes
 * The / route is also included since the fallback is not triggered on the root route
 */
Route::get('/', FallbackController::class);
Route::fallback(FallbackController::class);
