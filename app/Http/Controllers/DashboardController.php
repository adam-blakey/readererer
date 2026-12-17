<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Features\CalendarFeeds;
use App\Features\DashboardNotices;
use App\Features\DashboardPolls;
use App\Features\RegisterPrompt;
use App\Models\Attendance;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Traits\ShowEnsemble;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

class DashboardController extends Controller
{
    use ShowEnsemble;

    /** Each notice's view is dashboard.notices.<name>. */
    public const NOTICES = ['install-app', 'calendar'];

    public function index()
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
        $registersDue = $this->registersDue($user);
        [$dismissedNotices, $notices] = collect(Feature::active(DashboardNotices::class) ? self::NOTICES : [])
            ->reject(fn (string $notice) => $notice === 'calendar' && ($ensembles->isEmpty() || ! Feature::active(CalendarFeeds::class)))
            ->partition(fn (string $notice) => in_array($notice, $user->setting('dismissed_notices', []), true));

        if ($ensembles->isEmpty()) {
            return view('dashboard.index', compact('page_name', 'ensembles', 'instrumentFamilies', 'attendanceUpdates', 'notifications', 'managementCards', 'registersDue', 'notices', 'dismissedNotices'));
        }

        $setupGroups = config('app.readererer_setup_groups') ? $user->setup_groups : collect();
        $vanDriverGroupIds = config('app.readererer_setup_groups') ? $user->van_driver_groups->modelKeys() : [];

        $polls = Feature::active(DashboardPolls::class)
            ? Term::current()->visibleTo($user)->with('term_dates')->get()->sortBy('latest_date')
                ->flatMap(fn (Term $term) => $ensembles->map(fn (Ensemble $ensemble) => ['ensemble' => $ensemble, 'term' => $term]))
            : collect();

        $nextRehearsal = TermDate::whereDoesntHave('concert_ensembles')
            ->forEnsembles($ensembles->modelKeys())
            ->whereHas('term', fn ($query) => $query->visibleTo($user))
            ->where('start_datetime', '>', Carbon::now())
            ->orderBy('start_datetime')
            ->first();

        $nextConcerts = TermDate::with('concert_ensembles')
            ->whereHas('concert_ensembles', fn ($query) => $query->whereKey($ensembles->pluck('id')))
            ->whereHas('term', fn ($query) => $query->visibleTo($user))
            ->where('start_datetime', '>', Carbon::now())
            ->orderBy('start_datetime')
            ->limit(3)
            ->get();

        $nextSetup = $setupGroups->isNotEmpty()
            ? TermDate::whereIn('setup_group_id', $setupGroups->modelKeys())
                ->where('start_datetime', '>', Carbon::now())
                ->orderBy('start_datetime')
                ->first()
            : null;

        $nextVanDrive = TermDate::where('start_datetime', '>', Carbon::now())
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
            'notices',
            'dismissedNotices',
        ));
    }

    public function dismissNotice(Request $request, string $notice)
    {
        $dismissed = $request->user()->setting('dismissed_notices', []);
        $request->user()->putSetting('dismissed_notices', array_values(array_unique([...$dismissed, $notice])));

        return redirect()->route('dashboard');
    }

    /** Each date under way, with the ensembles whose register the user can take for it. */
    private function registersDue(User $user): Collection
    {
        if (! $user->can('create', RegisterEntry::class) || ! Feature::active(RegisterPrompt::class)) {
            return collect();
        }

        $leadMinutes = max((int) config('app.readererer_reminder_minutes'), (int) config('app.readererer_concert_reminder_minutes'), (int) config('app.readererer_register_prompt_before_minutes'));
        $ensembles = Ensemble::shown()->orderBy('name')->get()->filter(fn (Ensemble $ensemble) => Gate::allows('view', $ensemble));

        return TermDate::with('concert_ensembles', 'excluded_ensembles')
            ->where('start_datetime', '<=', now()->addMinutes($leadMinutes))
            ->where('end_datetime', '>=', now()->subDay())
            ->orderBy('start_datetime')
            ->get()
            ->filter->isRegisterDue()
            ->map(fn (TermDate $termDate) => [
                'term_date' => $termDate,
                'ensembles' => $ensembles->filter(fn (Ensemble $ensemble) => $termDate->appliesToEnsemble($ensemble))->values(),
            ])
            ->filter(fn (array $due) => $due['ensembles']->isNotEmpty())
            ->values();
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
