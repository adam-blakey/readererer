<?php

namespace App\Http\Controllers;

use App\Features\TestReminders;
use App\Models\Attendance;
use App\Models\DressCode;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\Location;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Pennant\Feature;

class SearchController extends Controller
{
    private const RESULTS_PER_TYPE = 10;

    public function __invoke(Request $request): View
    {
        $search = trim($request->string('q'));
        $user = $request->user();

        return view('search.index', [
            'page_name' => __('Search'),
            'search' => $search,
            'pages' => $search === '' ? [] : array_values(array_filter(
                $this->pages($user),
                fn (array $page) => $page[3] && $this->matches($page[0], $search),
            )),
            'groups' => $search === '' ? [] : array_filter(array_map(
                fn (array $type) => [...$type, $this->records($user, $type[0], $search)],
                $this->types(),
            ), fn (array $group) => $group[4]->isNotEmpty()),
        ]);
    }

    /** Each searchable model: its class, the route that shows one, its icon and its heading. */
    private function types(): array
    {
        return array_filter([
            [Ensemble::class, 'ensembles.show', 'music', __('Ensembles')],
            [User::class, 'users.show', 'user', __('Users')],
            [Term::class, 'terms.show', 'calendar-month', __('Terms')],
            [TermDate::class, 'term-dates.show', 'calendar-event', __('Dates')],
            config('app.readererer_setup_groups') ? [SetupGroup::class, 'setupgroups.show', 'users', __('Setup groups')] : null,
            [Location::class, 'locations.show', 'map-pin', __('Locations')],
            [DressCode::class, 'dresscodes.show', 'shirt', __('Dress codes')],
            [InstrumentFamily::class, 'instrumentfamilys.show', 'guitar-pick', __('Instrument families')],
        ]);
    }

    /** @param  class-string<Model>  $class */
    private function records(User $user, string $class, string $search)
    {
        // shortcut: checks `view` on the first 50 matches only, so a member may miss a match past them; scope the query by access if that bites.
        return $class::search($search)
            ->when($class === User::class, fn ($query) => $query->withoutSharedLogins())
            ->when($class === TermDate::class, fn ($query) => $query->with('term')->orderBy('start_datetime'))
            ->limit(50)
            ->get()
            ->filter(fn (Model $model) => $user->can('view', $model))
            ->take(self::RESULTS_PER_TYPE);
    }

    /** Each page or setting: its label, URL, icon and whether the user may open it. */
    private function pages(User $user): array
    {
        $settings = route('settings.edit');
        $can_view_settings = $user->can('view.settings');
        $can_edit_settings = $user->can('edit.settings');

        $pages = [
            [__('Dashboard'), route('dashboard'), 'home', true],
            [__('My profile'), route('users.show', $user), 'user', $user->can('view', $user)],
            [__('Change password'), route('password.edit'), 'lock', $user->can('changePassword', User::class)],
            [__('Two-factor authentication'), route('two-factor.edit'), 'shield-lock', $user->can('useTwoFactor', User::class)],
            [__('Upcoming rehearsals'), route('attendance.register.index'), 'list-check', $user->can('viewAny', RegisterEntry::class)],
            [__('Attendance updates'), route('attendance.index'), 'checklist', $user->can('viewAny', Attendance::class)],
            [__('Notifications'), route('notifications.index'), 'bell', $user->can('view.notifications')],
            ...collect($this->types())
                ->filter(fn (array $type) => Route::has(Str::replaceLast('.show', '.index', $type[1])))
                ->map(fn (array $type) => [$type[3], route(Str::replaceLast('.show', '.index', $type[1])), $type[2], $user->can('viewAny', $type[0])]),
            [__('Settings'), $settings, 'settings', $can_view_settings],
            [__('Feature flags'), route('feature-flags.edit'), 'flag', $can_edit_settings],
            [__('Monitoring'), route('settings.monitoring'), 'activity', $can_edit_settings],
            [__('Application log'), route('settings.monitoring.logs'), 'file-text', $can_edit_settings],
            [__('Import from Pollererer'), route('settings.import'), 'file-import', $can_edit_settings],
            [__('Import from Membermojo'), route('settings.membermojo'), 'file-import', $can_edit_settings],
            [__('Test reminder'), route('settings.test-reminder.create'), 'mail', $can_edit_settings && Feature::active(TestReminders::class)],
            [__('Site name'), $settings.'#name', 'settings', $can_view_settings],
            [__('Logo'), $settings.'#logo', 'settings', $can_view_settings],
            [__('Favicon'), $settings.'#favicon', 'settings', $can_view_settings],
            [__('Featured colour'), $settings.'#primary_color_label', 'settings', $can_view_settings],
            [__('Largest image upload (KB)'), $settings.'#image_max_kilobytes', 'settings', $can_view_settings],
            [__('Time before a date to send reminders'), $settings.'#reminder_hours', 'settings', $can_view_settings],
            [__('Time before a concert to send reminders'), $settings.'#concert_reminder_hours', 'settings', $can_view_settings],
            [__('After reminders are sent'), $settings.'#after_reminders', 'settings', $can_view_settings],
            [__('Register prompt before a date (minutes)'), $settings.'#register_prompt_before_minutes', 'settings', $can_view_settings],
            [__('Register prompt after a date (minutes)'), $settings.'#register_prompt_after_minutes', 'settings', $can_view_settings],
            [__('Member details'), $settings.'#member-details', 'settings', $can_view_settings],
            [__('Wording'), $settings.'#wording', 'settings', $can_view_settings],
            [__('Social links'), $settings.'#social-links', 'settings', $can_view_settings],
            [__('Two-factor authentication'), $settings.'#two_factor', 'settings', $can_view_settings],
            [__('Login with Google'), $settings.'#google-login', 'settings', $can_view_settings],
            [__('Backups'), $settings.'#backups', 'settings', $can_view_settings],
        ];

        foreach (SettingController::switchGroups() as $switches) {
            foreach ($switches as $key => [$label]) {
                $pages[] = [$label, $settings.'#'.$key, 'settings', $can_view_settings];
            }
        }

        return $pages;
    }

    private function matches(string $label, string $search): bool
    {
        return collect(preg_split('/\s+/', $search))->every(fn (string $word) => Str::contains($label, $word, ignoreCase: true));
    }
}
