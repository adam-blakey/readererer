<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Features\RosterOverview;
use App\Features\SeatingChecks;
use App\Models\Attendance;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Traits\ShowEnsemble;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Laravel\Pennant\Feature;

class DashboardController extends Controller
{
    use ShowEnsemble;

    /** Each notice's view is dashboard.notices.<name>. */
    public const array NOTICES = ['install-app', 'calendar'];

    public function index(): View
    {
        $user = Auth::user();

        if ($user->role == UserRole::Ensemble) {
            $ensemble = $user->ensembles()->first();
            abort_if($ensemble === null, 403, __('This login is not linked to an ensemble.'));

            return $this->show($ensemble);
        }

        $page_name = __(':app dashboard', ['app' => config('app.name')]);
        $ensembles = $user->ensembles()->shown()->get();
        $attendanceUpdates = $user->can('viewAny', Attendance::class)
            ? Attendance::latestUpdates()->limit(5)->get()
            : null;
        $instrumentFamilies = InstrumentFamily::whereIn('id', $ensembles->pluck('pivot.instrument_family_id')->filter())->get()->keyBy('id');
        $managementCards = $this->managementCards($user);
        $notifications = $user->can('view.notifications')
            ? EmailLog::with(['recipients', 'termDate'])->newestOrSorted()->limit(5)->get()
            : null;
        $registersDue = TermDate::registersDueFor($user);
        $seatingToCheck = Feature::active(SeatingChecks::class) && $user->can('manage.records')
            ? Ensemble::shown()->where('seating_plan_enabled', true)->with('users')->orderBy('name')->get()->filter(fn (Ensemble $ensemble) => $ensemble->hasSeatProblems())
            : collect();
        $detailsToApprove = $user->role === UserRole::Admin
            ? User::where('details_locked', true)->with('ensembles')->orderBy('first_name')->orderBy('last_name')->get()->filter(fn (User $member) => $user->can('approveDetails', $member))
            : collect();
        $upcomingVanDrivers = config('app.readererer_van_drivers') && $user->role === UserRole::Admin && Feature::active(RosterOverview::class)
            ? TermDate::with(['van_driver', 'setup_group.van_drivers'])
                ->inShownTerm()
                ->where('end_datetime', '>', Carbon::now())
                ->orderBy('start_datetime')
                ->limit(10)
                ->get()
            : null;
        [$dismissedNotices, $notices] = collect(self::NOTICES)
            ->reject(fn (string $notice) => $notice === 'calendar' && $ensembles->isEmpty())
            ->partition(fn (string $notice) => in_array($notice, $user->setting('dismissed_notices', []), true));

        if ($ensembles->isEmpty()) {
            return view('dashboard.index', compact('page_name', 'ensembles', 'instrumentFamilies', 'attendanceUpdates', 'notifications', 'managementCards', 'registersDue', 'seatingToCheck', 'detailsToApprove', 'upcomingVanDrivers', 'notices', 'dismissedNotices'));
        }

        $setupGroups = config('app.readererer_setup_groups') ? $user->setup_groups : collect();
        $vanDriverGroupIds = config('app.readererer_setup_groups') ? $user->van_driver_groups->modelKeys() : [];

        $isMemberFor = fn (TermDate $termDate, Ensemble $ensemble) => $user->isMemberOn($ensemble, $termDate->start_datetime->toDateString());
        $isInvolved = fn (TermDate $termDate) => $ensembles->contains(fn (Ensemble $ensemble) => $termDate->appliesToEnsemble($ensemble) && $isMemberFor($termDate, $ensemble));

        $polls = Term::current()->visibleTo($user)->with('term_dates')->get()->sortBy('latest_date')
            ->flatMap(fn (Term $term) => $ensembles
                ->filter(fn (Ensemble $ensemble) => $term->term_dates->isEmpty() || $term->term_dates->contains(fn (TermDate $termDate) => $isMemberFor($termDate, $ensemble)))
                ->map(fn (Ensemble $ensemble) => ['ensemble' => $ensemble, 'term' => $term]));

        $nextRehearsal = TermDate::with('concert_ensembles', 'excluded_ensembles')
            ->whereDoesntHave('concert_ensembles')
            ->forEnsembles($ensembles->modelKeys())
            ->whereHas('term', fn ($query) => $query->visibleTo($user))
            ->where('end_datetime', '>', Carbon::now())
            ->orderBy('start_datetime')
            ->get()
            ->first($isInvolved);

        $nextConcerts = TermDate::with('concert_ensembles')
            ->whereHas('concert_ensembles', fn ($query) => $query->whereKey($ensembles->pluck('id')))
            ->whereHas('term', fn ($query) => $query->visibleTo($user))
            ->where('start_datetime', '>', Carbon::now())
            ->orderBy('start_datetime')
            ->get()
            ->filter($isInvolved)
            ->take(3)
            ->values();

        $nextSetup = $setupGroups->isNotEmpty()
            ? TermDate::whereIn('setup_group_id', $setupGroups->modelKeys())
                ->whereHas('term', fn ($query) => $query->visibleTo($user))
                ->where('end_datetime', '>', Carbon::now())
                ->orderBy('start_datetime')
                ->first()
            : null;

        $nextVanDrive = TermDate::whereHas('term', fn ($query) => $query->visibleTo($user))
            ->where('end_datetime', '>', Carbon::now())
            ->where(fn ($query) => $query
                ->where('van_driver_id', $user->id)
                ->orWhereIn('setup_group_id', $vanDriverGroupIds))
            ->orderBy('start_datetime')
            ->get()
            ->first(fn (TermDate $termDate) => $termDate->inferred_van_driver?->id === $user->id);

        $drivesTheVan = config('app.readererer_van_drivers')
            && ($nextVanDrive !== null || $vanDriverGroupIds !== []);

        return view('dashboard.index', compact(
            'page_name',
            'ensembles',
            'instrumentFamilies',
            'setupGroups',
            'polls',
            'nextRehearsal',
            'nextConcerts',
            'nextSetup',
            'nextVanDrive',
            'drivesTheVan',
            'attendanceUpdates',
            'notifications',
            'managementCards',
            'registersDue',
            'seatingToCheck',
            'detailsToApprove',
            'upcomingVanDrivers',
            'notices',
            'dismissedNotices',
        ));
    }

    public function dismissNotice(Request $request, string $notice): RedirectResponse
    {
        $dismissed = $request->user()->setting('dismissed_notices', []);
        $request->user()->putSetting('dismissed_notices', array_values(array_unique([...$dismissed, $notice])));

        return redirect()->route('dashboard');
    }

    private function managementCards(User $user): array
    {
        return collect([
            ['title' => __('Ensembles'), 'icon' => 'users-group', 'route' => 'ensembles.index', 'model' => Ensemble::class],
            config('app.readererer_setup_groups') ? ['title' => __('Setup groups'), 'icon' => 'truck', 'route' => 'setupgroups.index', 'model' => SetupGroup::class] : null,
            ['title' => __('Users'), 'icon' => 'user', 'route' => 'users.index', 'model' => User::class],
            ['title' => __('Terms'), 'icon' => 'calendar', 'route' => 'terms.index', 'model' => Term::class],
        ])
            ->filter(fn (?array $card) => $card && $user->can('viewAny', $card['model']))
            ->map(fn (array $card) => $card + ['count' => $card['model']::count()])
            ->when($user->can('view.settings'), fn ($cards) => $cards->push(['title' => __('Settings'), 'icon' => 'settings', 'route' => 'settings.edit', 'count' => null]))
            ->all();
    }
}
