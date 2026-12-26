<?php

use App\Features\MembermojoStaffLinks;
use App\Features\MembershipDates;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceRegisterController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\ClaimAccountController;
use App\Http\Controllers\ComposerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DressCodeController;
use App\Http\Controllers\EmailSnapshotController;
use App\Http\Controllers\EnsembleController;
use App\Http\Controllers\FeatureFlagController;
use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\InstrumentFamilyController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MembermojoController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PieceController;
use App\Http\Controllers\PollererImportController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SeatingPlanController;
use App\Http\Controllers\SetlistController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SetupGroupController;
use App\Http\Controllers\TermController;
use App\Http\Controllers\TermDateController;
use App\Http\Controllers\TermDateNotificationController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureTwoFactorIsSetUp;
use App\Http\Middleware\EnsureTwoFactorIsVerified;
use App\Http\Middleware\PreventRequestForgery;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\Term;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

Route::get('/health', HealthCheckController::class)
    ->name('health');

Route::get('/emails/{emailRecipient:view_uuid}', EmailSnapshotController::class)
    ->whereUuid('emailRecipient')
    ->middleware('throttle:60,1,emails.show')
    ->name('emails.show');

// The browser fetches it from the pages these middlewares hold users on, which would otherwise make it the page they return to.
Route::get('/manifest.webmanifest', ManifestController::class)
    ->name('manifest')
    ->withoutMiddleware([EnsureTwoFactorIsVerified::class, EnsurePasswordIsChanged::class, EnsureTwoFactorIsSetUp::class]);

// Calendar apps never send the cookie back, so a session would only add a row per poll. The last three read the session.
Route::get('/calendar/{token}.ics', CalendarFeedController::class)
    ->name('calendar.feed')
    ->whereUuid('token')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, EnsureTwoFactorIsVerified::class, EnsurePasswordIsChanged::class, EnsureTwoFactorIsSetUp::class]);

Route::get('/', [DashboardController::class, 'index'])
    ->name('home')
    ->can('view.dashboard');
Route::get('/dashboard', [DashboardController::class, 'index'])
    ->name('dashboard')
    ->can('view.dashboard');
Route::put('/dashboard/notices/{notice}/dismiss', [DashboardController::class, 'dismissNotice'])
    ->name('dashboard.notices.dismiss')
    ->whereIn('notice', DashboardController::NOTICES)
    ->middleware('auth');

Route::get('/claim-account', [ClaimAccountController::class, 'index'])
    ->name('claim-account.index')
    ->can('claim.accounts');
Route::post('/claim-account/{user}', [ClaimAccountController::class, 'store'])
    ->name('claim-account.store')
    ->middleware('throttle:10,1,claim-account.store')
    ->can('claim', 'user');

Route::get('/attendance', [AttendanceController::class, 'index'])
    ->name('attendance.index')
    ->can('viewAny', Attendance::class);
Route::get('/attendance/poll/{ensemble:slug}/{term:slug}', [AttendanceController::class, 'poll'])
    ->withoutScopedBindings()
    ->name('attendance.poll.show')
    ->can('viewPoll', 'ensemble');
Route::post('/attendance/poll/{ensemble:slug}/{term:slug}', [AttendanceController::class, 'poll_store'])
    ->withoutScopedBindings()
    ->name('attendance.poll.store')
    ->middleware('throttle:30,1,attendance.poll.store')
    ->can('create', [Attendance::class, 'ensemble']);
Route::put('/attendance/poll/view', [AttendanceController::class, 'poll_view'])
    ->name('attendance.poll.view')
    ->middleware('auth');
Route::get('/attendance/poll/{ensemble:slug}/{term:slug}/history/{user}', [AttendanceController::class, 'history'])
    ->withoutScopedBindings()
    ->name('attendance.poll.history')
    ->can('view', 'ensemble');

Route::get('/attendance/register', [AttendanceRegisterController::class, 'index'])
    ->name('attendance.register.index')
    ->can('viewAny', RegisterEntry::class);
Route::get('/attendance/register/{ensemble:slug}/{termDate}', [AttendanceRegisterController::class, 'show'])
    ->withoutScopedBindings()
    ->name('attendance.register.show')
    ->can('viewAny', RegisterEntry::class)
    ->can('view', 'ensemble');
Route::post('/attendance/register/{ensemble:slug}/{termDate}', [AttendanceRegisterController::class, 'store'])
    ->withoutScopedBindings()
    ->name('attendance.register.store')
    ->can('create', RegisterEntry::class)
    ->can('view', 'ensemble');

Route::get('/settings/ensembles/{ensemble}/seating-plan/{termDate}/download', [SeatingPlanController::class, 'download'])
    ->name('ensembles.seating-plan.download')
    ->withoutScopedBindings()
    ->can('view', 'ensemble')
    ->can('view', 'termDate');

Route::get('/settings/ensembles/{ensemble}/seating-plan/download', [SeatingPlanController::class, 'download'])
    ->name('ensembles.seating-plan.download-generic')
    ->can('view', 'ensemble');

Route::middleware('auth')->group(function () {
    Route::get('/search', SearchController::class)
        ->name('search')
        ->can('view.dashboard');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index')
        ->can('view.notifications');
    Route::post('/notifications/{emailLog}/resend', [NotificationController::class, 'resend'])
        ->name('notifications.resend')
        ->middleware('throttle:10,1,send-emails')
        ->can('send.notifications');

    Route::get('/settings', [SettingController::class, 'edit'])->name('settings.edit')->can('view.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update')->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::delete('/settings/{key}', [SettingController::class, 'reset'])->name('settings.reset')->whereIn('key', SettingController::RESETTABLE)->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::get('/settings/test-reminder', [SettingController::class, 'testReminder'])->name('settings.test-reminder.create')->can('edit.settings');
    Route::post('/settings/test-reminder', [SettingController::class, 'scheduleTestReminder'])->name('settings.test-reminder')->can('edit.settings');
    Route::get('/settings/monitoring', [MonitoringController::class, 'index'])->name('settings.monitoring')->can('edit.settings');
    Route::get('/settings/monitoring/logs', [MonitoringController::class, 'logs'])->name('settings.monitoring.logs')->can('edit.settings');
    Route::get('/settings/import', [PollererImportController::class, 'create'])->name('settings.import')->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::post('/settings/import/preview', [PollererImportController::class, 'preview'])->name('settings.import.preview')->can('edit.settings');
    Route::post('/settings/import', [PollererImportController::class, 'store'])->name('settings.import.store')->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::middleware(ConfirmPasswordForSensitiveChanges::class)->group(function () {
        Route::get('/settings/membermojo', [MembermojoController::class, 'create'])->name('settings.membermojo')->can('edit.settings');
        Route::post('/settings/membermojo/preview', [MembermojoController::class, 'preview'])->name('settings.membermojo.preview')->can('edit.settings');
        Route::post('/settings/membermojo', [MembermojoController::class, 'store'])->name('settings.membermojo.store')->can('edit.settings');
        Route::put('/settings/membermojo/download', [MembermojoController::class, 'update'])->name('settings.membermojo.update')->can('edit.settings');
        Route::post('/settings/membermojo/download', [MembermojoController::class, 'sync'])->name('settings.membermojo.sync')->can('edit.settings');
        Route::post('/settings/membermojo/verify', [MembermojoController::class, 'verify'])->name('settings.membermojo.verify')->can('edit.settings');
        Route::post('/settings/membermojo/link', [MembermojoController::class, 'link'])->name('settings.membermojo.link')->can('edit.settings')->middleware(EnsureFeaturesAreActive::using(MembermojoStaffLinks::class));
    });

    Route::get('/feature-flags', [FeatureFlagController::class, 'edit'])->name('feature-flags.edit')->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::put('/feature-flags', [FeatureFlagController::class, 'update'])->name('feature-flags.update')->can('edit.settings')->middleware(ConfirmPasswordForSensitiveChanges::class);

    Route::patch('/composers/{composer}/restore', [ComposerController::class, 'restore'])->name('composers.restore')->withTrashed()->can('restore', 'composer');
    Route::resource('composers', ComposerController::class)->only(['index', 'destroy']);

    Route::patch('/pieces/{piece}/restore', [PieceController::class, 'restore'])->name('pieces.restore')->withTrashed()->can('restore', 'piece');
    Route::resource('pieces', PieceController::class)->only(['index', 'show', 'destroy']);

    Route::patch('/setlists/{setlist}/restore', [SetlistController::class, 'restore'])->name('setlists.restore')->withTrashed()->can('restore', 'setlist');
    Route::resource('setlists', SetlistController::class)->only(['index', 'destroy']);

    Route::prefix('settings')->group(function () {
        Route::patch('/ensembles/{ensemble}/restore', [EnsembleController::class, 'restore'])->name('ensembles.restore')->withTrashed()->can('restore', 'ensemble');
        Route::resource('ensembles', EnsembleController::class);
        Route::get('/ensembles/{ensemble}/members', [EnsembleController::class, 'members'])->name('ensembles.members.index')->can('view', 'ensemble');
        Route::post('/ensembles/{ensemble}/members', [EnsembleController::class, 'addMember'])->name('ensembles.members.store')->can('update', 'ensemble');
        Route::delete('/ensembles/{ensemble}/members/{user}', [EnsembleController::class, 'removeMember'])->name('ensembles.members.destroy')->can('update', 'ensemble');
        Route::get('/ensembles/{ensemble}/seating-plan', [SeatingPlanController::class, 'show'])->name('ensembles.seating-plan.show')->can('update', 'ensemble');
        Route::put('/ensembles/{ensemble}/seating-plan', [SeatingPlanController::class, 'update'])->name('ensembles.seating-plan.update')->can('update', 'ensemble');
        Route::put('/ensembles/{ensemble}/login', [EnsembleController::class, 'updateLogin'])->name('ensembles.login.update')->can('update', 'ensemble')->middleware(ConfirmPasswordForSensitiveChanges::class);

        Route::patch('/dress-codes/{dressCode}/restore', [DressCodeController::class, 'restore'])->name('dresscodes.restore')->withTrashed()->can('restore', 'dressCode');
        Route::resource('dress-codes', DressCodeController::class)
            ->names('dresscodes')
            ->parameter('dress-codes', 'dressCode');

        Route::patch('/instrument-families/{instrumentFamily}/restore', [InstrumentFamilyController::class, 'restore'])->name('instrumentfamilys.restore')->withTrashed()->can('restore', 'instrumentFamily');
        Route::resource('instrument-families', InstrumentFamilyController::class)
            ->names('instrumentfamilys')
            ->parameter('instrument-families', 'instrumentFamily');

        Route::patch('/locations/{location}/restore', [LocationController::class, 'restore'])->name('locations.restore')->withTrashed()->can('restore', 'location');
        Route::resource('locations', LocationController::class);

        Route::patch('/setup-groups/{setupGroup}/restore', [SetupGroupController::class, 'restore'])->name('setupgroups.restore')->withTrashed()->can('restore', 'setupGroup');
        Route::resource('setup-groups', SetupGroupController::class)
            ->names('setupgroups')
            ->parameter('setup-groups', 'setupGroup');

        Route::patch('/terms/{term}/restore', [TermController::class, 'restore'])->name('terms.restore')->withTrashed()->can('restore', 'term');
        Route::resource('terms', TermController::class);
    });

    Route::get('/term-dates/{termDate}', [TermDateController::class, 'show'])->name('term-dates.show')->can('view', 'termDate');
    Route::get('/term-dates/{termDate}/email-preview/{mailable}', [TermDateNotificationController::class, 'preview'])->name('term-dates.email-preview')->whereIn('mailable', array_keys(TermDateNotificationController::PREVIEWS))->can('sendNotifications', 'termDate');
    Route::post('/term-dates/{termDate}/send-attendance-list', [TermDateNotificationController::class, 'sendAttendanceList'])->name('term-dates.send-attendance-list')->middleware('throttle:10,1,send-emails')->can('sendNotifications', 'termDate');
    Route::post('/term-dates/{termDate}/send-setup-reminder', [TermDateNotificationController::class, 'sendSetupReminder'])->name('term-dates.send-setup-reminder')->middleware('throttle:10,1,send-emails')->can('sendNotifications', 'termDate');
    Route::post('/term-dates/{termDate}/send-van-driver-reminder', [TermDateNotificationController::class, 'sendVanDriverReminder'])->name('term-dates.send-van-driver-reminder')->middleware('throttle:10,1,send-emails')->can('sendNotifications', 'termDate');

    Route::patch('/users/{user}/restore', [UserController::class, 'restore'])->name('users.restore')->withTrashed()->can('restore', 'user');
    Route::resource('users', UserController::class)->withTrashed(['show'])
        ->middlewareFor(['edit', 'update'], ConfirmPasswordForSensitiveChanges::class.':manage')
        ->middlewareFor('store', ConfirmPasswordForSensitiveChanges::class)
        ->middlewareFor('destroy', ConfirmPasswordForSensitiveChanges::class.':delete');
    Route::delete('/users/{user}/erase', [UserController::class, 'erase'])->name('users.erase')->withTrashed()->can('erase', 'user')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::get('/users/{user}/email', [UserController::class, 'confirmEmail'])->name('users.email.confirm')->middleware('signed')->can('update', 'user');
    Route::post('/users/{user}/password-reset-link', [UserController::class, 'sendPasswordResetLink'])->name('users.password-reset-link')->middleware('throttle:10,1,send-emails')->can('resetPassword', 'user');
    Route::get('/users/{user}/password', [UserController::class, 'editPassword'])->name('users.password.edit')->can('resetPassword', 'user')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::put('/users/{user}/password', [UserController::class, 'setPassword'])->name('users.password')->can('resetPassword', 'user')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::delete('/users/{user}/two-factor', [UserController::class, 'disableTwoFactor'])->name('users.two-factor.destroy')->can('resetPassword', 'user')->middleware(ConfirmPasswordForSensitiveChanges::class);
    Route::post('/users/{user}/ensembles', [UserController::class, 'attachEnsemble'])->name('users.ensembles.store')->can('manage', 'user');
    Route::delete('/users/{user}/ensembles/{ensemble}', [UserController::class, 'detachEnsemble'])->name('users.ensembles.destroy')->can('manage', 'user');

    Route::middleware(EnsureFeaturesAreActive::using(MembershipDates::class))->group(function () {
        Route::get('/memberships/{membership}/edit', [MembershipController::class, 'edit'])->name('memberships.edit')->can('update', 'membership');
        Route::patch('/memberships/{membership}', [MembershipController::class, 'update'])->name('memberships.update')->can('update', 'membership');
        Route::delete('/memberships/{membership}', [MembershipController::class, 'destroy'])->name('memberships.destroy')->can('delete', 'membership');
    });
});

require __DIR__.'/auth.php';

Route::get('/{section}/{path?}', fn () => redirect(url('settings/'.request()->path()).(request()->getQueryString() ? '?'.request()->getQueryString() : ''), 301))
    ->whereIn('section', ['ensembles', 'dress-codes', 'instrument-families', 'locations', 'setup-groups', 'terms'])
    ->where('path', '.*')
    ->name('settings.legacy');

Route::get('/{ensemble:slug}/{term:slug}', fn (Ensemble $ensemble, Term $term) => redirect()->route('attendance.poll.show', [$ensemble, $term], 301))
    ->withoutScopedBindings()
    ->name('attendance.poll.legacy')
    ->can('view', 'ensemble');
