<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Features\RosterReminderTime;
use App\Observers\TermDateObserver;
use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

#[ObservedBy(TermDateObserver::class)]
class TermDate extends Model
{
    use HasFactory;
    use Searchable;
    use SoftDeletes;
    use ToleratesCorruption;

    public array $searchable = ['name', 'term.name'];

    /** The "H:i" times of the day before the date itself, such as a rehearsal before a concert. */
    public const array DAY_TIMES = ['arrival_time', 'rehearsal_start_time', 'rehearsal_end_time'];

    protected $fillable = [
        'name',
        'start_datetime',
        'end_datetime',
        'setup_group_id',
        'van_driver_id',
        'time_tbc',
        'location_id',
        'location_tbc',
        'description',
        'concert_order',
        'dress_code_id',
        'arrival_time',
        'rehearsal_start_time',
        'rehearsal_end_time',
    ];

    /** A date whose time is to be confirmed starts and ends at midnight, so its reminders go out relative to the start of the day. */
    protected static function booted(): void
    {
        static::saving(function (TermDate $termDate) {
            if ($termDate->time_tbc) {
                $termDate->start_datetime = $termDate->start_datetime->copy()->startOfDay();
                $termDate->end_datetime = $termDate->end_datetime->copy()->startOfDay();
            }

            if ($termDate->location_tbc) {
                $termDate->location_id = null;
            }
        });
    }

    /** @return BelongsTo<Term, $this> */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /** @return BelongsTo<SetupGroup, $this> */
    public function setup_group(): BelongsTo
    {
        return $this->belongsTo(SetupGroup::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    /** @return BelongsTo<DressCode, $this> */
    public function dress_code(): BelongsTo
    {
        return $this->belongsTo(DressCode::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function van_driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'van_driver_id', 'id');
    }

    public function getInferredVanDriverAttribute()
    {
        if ($this->van_driver != null) {
            return $this->van_driver;
        }

        if ($this->setup_group == null || ! config('app.readererer_setup_groups')) {
            return null;
        }

        $drivers = $this->setup_group->van_drivers->values();

        if ($drivers->isEmpty()) {
            return null;
        }

        $drives = [];
        $lastDrove = [];
        // A driver added to the group (or added back) joins level with the least-used driver, rather than catching up on dates from before they joined.
        $join = function (Carbon $at) use ($drivers, &$drives): void {
            foreach ($drivers as $driver) {
                if (! isset($drives[$driver->id]) && ($driver->pivot->created_at === null || $driver->pivot->created_at->lte($at))) {
                    $drives[$driver->id] = $drives === [] ? 0 : min($drives);
                }
            }
        };
        $next = function () use ($drivers, &$drives, &$lastDrove): ?int {
            return $drivers->filter(fn (User $driver) => isset($drives[$driver->id]))
                ->sortBy(fn (User $driver, int $sort) => [$drives[$driver->id], $lastDrove[$driver->id] ?? -1, $sort])
                ->first()?->id;
        };

        $earlier = TermDate::query()->where('setup_group_id', $this->setup_group_id)
            ->where(fn ($query) => $query->where('start_datetime', '<', $this->start_datetime)
                ->orWhere(fn ($query) => $query->where('start_datetime', $this->start_datetime)->where('id', '<', $this->id ?? 0)))
            ->oldest('start_datetime')
            ->orderBy('id')
            ->get(['start_datetime', 'van_driver_id']);

        foreach ($earlier as $index => $date) {
            $join($date->start_datetime);
            $driverId = $date->van_driver_id ?? $next();
            if ($driverId !== null && isset($drives[$driverId])) {
                $drives[$driverId]++;
                $lastDrove[$driverId] = $index;
            }
        }
        $join($this->start_datetime);

        return $drivers->firstWhere('id', $next());
    }

    /** @return BelongsToMany<Ensemble, $this> */
    public function concert_ensembles(): BelongsToMany
    {
        return $this->belongsToMany(Ensemble::class, 'concert_ensemble')->orderBy('name');
    }

    /**
     * The ensembles left out of a rehearsal.
     *
     * @return BelongsToMany<Ensemble, $this>
     */
    public function excluded_ensembles(): BelongsToMany
    {
        return $this->belongsToMany(Ensemble::class, 'excluded_ensemble')->orderBy('name');
    }

    public function getIsConcertAttribute(): bool
    {
        return $this->concert_ensembles->isNotEmpty();
    }

    /** The names of the concert's shown ensembles. */
    public function getConcertEnsembleNamesAttribute(): string
    {
        return $this->concert_ensembles->where('show', true)->pluck('name')->join(', ');
    }

    public function getConcertEnsembleShortNamesAttribute(): string
    {
        return $this->concert_ensembles->where('show', true)->pluck('short_label')->join(', ');
    }

    /** A site with a single ensemble need not say who plays the concert. */
    public function getConcertLabelAttribute(): string
    {
        $names = config('app.readererer_single_ensemble') ? '' : $this->concert_ensemble_short_names;

        return $names === '' ? __('Concert') : __('Concert (:ensembles)', ['ensembles' => $names]);
    }

    /** "Rehearsal", naming the shown ensembles left out of it. */
    public function getRehearsalTypeLabelAttribute(): string
    {
        $names = $this->excluded_ensembles->where('show', true)->pluck('short_label')->join(', ');

        return $names === '' ? __('Rehearsal') : __('Rehearsal (without :ensembles)', ['ensembles' => $names]);
    }

    /** @return HasMany<EmailLog, $this> */
    public function email_logs(): HasMany
    {
        return $this->hasMany(EmailLog::class)->latest();
    }

    public function timesSent(string $mailableClass): int
    {
        return $this->email_logs
            ->where('mailable_class', $mailableClass)
            ->filter->wasDelivered()
            ->countBy(fn (EmailLog $log) => $log->mailable_args['ensemble_id'] ?? null)
            ->max() ?? 0;
    }

    /** @return HasMany<RegisterEntry, $this> */
    public function register_entries(): HasMany
    {
        return $this->hasMany(RegisterEntry::class);
    }

    /** Rehearsals apply to every ensemble not left out of them; a concert only to the ensembles playing it. */
    public function appliesToEnsemble(Ensemble $ensemble): bool
    {
        return $this->is_concert
            ? $this->concert_ensembles->contains($ensemble)
            : ! $this->excluded_ensembles->contains($ensemble);
    }

    /** Hidden and archived terms' dates are left out of automatic emails. */
    #[Scope]
    protected function inShownTerm(Builder $query): void
    {
        $query->whereHas('term', fn (Builder $query) => $query->where('hidden', false));
    }

    /** The dates that apply to at least one of the ensembles, as appliesToEnsemble() decides. */
    #[Scope]
    protected function forEnsembles(Builder $query, array $ensembleIds): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('concert_ensembles')
                ->whereHas('excluded_ensembles', fn (Builder $query) => $query->whereKey($ensembleIds), '<', count($ensembleIds)))
            ->orWhereHas('concert_ensembles', fn (Builder $query) => $query->whereKey($ensembleIds)));
    }

    /** How long before a date its reminders go out, in minutes, with 0 for off. Concerts can share the rehearsals' time, have their own or be off. */
    public static function reminderMinutes(bool $concert): int
    {
        $rehearsals = (int) config('app.readererer_reminder_minutes');

        return $concert
            ? match (config('app.readererer_concert_reminders')) {
                'off' => 0,
                'custom' => (int) config('app.readererer_concert_reminder_minutes'),
                default => $rehearsals,
            }
        : $rehearsals;
    }

    /** When the automatic reminders go out, or null when they are turned off. */
    public function remindersDueAt(): ?Carbon
    {
        $minutes = self::reminderMinutes($this->is_concert);

        return $minutes > 0 ? $this->start_datetime->copy()->subMinutes($minutes) : null;
    }

    /** When the setup and van driver reminders go out: with RosterReminderTime on, at the set time the day before; otherwise with the attendance list. */
    public function rosterRemindersDueAt(): ?Carbon
    {
        $dueAt = $this->remindersDueAt();

        return $dueAt && Feature::active(RosterReminderTime::class)
            ? $this->start_datetime->copy()->subDay()->setTimeFromTimeString(config('app.readererer_roster_reminder_time'))
            : $dueAt;
    }

    public function isPastReminderTime(): bool
    {
        return $this->remindersDueAt()?->isPast() ?? false;
    }

    /** From when the reminders go out (or the start, with reminders off) until midnight at the end of its day. */
    public function isRegisterDue(): bool
    {
        return now()->between($this->remindersDueAt() ?? $this->start_datetime, $this->end_datetime->copy()->endOfDay());
    }

    /** Each date under way, with the ensembles whose register the user can take for it. */
    public static function registersDueFor(User $user): Collection
    {
        if (! $user->can('create', RegisterEntry::class)) {
            return collect();
        }

        $leadMinutes = max(static::reminderMinutes(false), static::reminderMinutes(true));
        $ensembles = Ensemble::shown()->orderBy('name')->get()->filter(fn (Ensemble $ensemble) => Gate::allows('view', $ensemble));

        return static::with('concert_ensembles', 'excluded_ensembles')
            ->has('term')
            ->where('start_datetime', '<=', now()->addMinutes($leadMinutes))
            ->where('end_datetime', '>=', now()->subDay())
            ->oldest('start_datetime')
            ->get()
            ->filter->isRegisterDue()
            ->map(fn (TermDate $termDate) => [
                'term_date' => $termDate,
                'ensembles' => $ensembles->filter(fn (Ensemble $ensemble) => $termDate->appliesToEnsemble($ensemble))->values(),
            ])
            ->filter(fn (array $due) => $due['ensembles']->isNotEmpty())
            ->values();
    }

    /** Polls lock for everyone once the date has started, and for everyone below moderator once reminders are due when the site is set to lock them. */
    public function isLockedFor(User $user): bool
    {
        return $this->start_datetime->isPast()
            || ($user->role->value < UserRole::Moderator->value && $this->isLockedByReminders());
    }

    public function isLockedByReminders(): bool
    {
        return config('app.readererer_after_reminders') === 'lock' && $this->isPastReminderTime();
    }

    /** The concert's ensembles, or the rehearsal's, less any that get no emails. */
    public function notifiedEnsembles(): Collection
    {
        return $this->applicableEnsembles()->reject->getsNoEmails()->values();
    }

    /** True when every ensemble the date is for gets no emails, so nothing is sent for it. */
    public function sendsNoEmails(): bool
    {
        $ensembles = $this->applicableEnsembles();

        return $ensembles->isNotEmpty() && $ensembles->every->getsNoEmails();
    }

    private function applicableEnsembles(): Collection
    {
        return $this->is_concert ? $this->concert_ensembles : Ensemble::all()->filter(fn (Ensemble $ensemble) => $this->appliesToEnsemble($ensemble))->values();
    }

    /** The ensemble's admins with an email address, who get its own attendance list. */
    public function attendanceListRecipients(Ensemble $ensemble): Collection
    {
        return $ensemble->admins->filter(fn (User $admin) => filled($admin->email))->values();
    }

    /** The members and van drivers of the date's setup group, and its mailing list. */
    public function setupReminderRecipients(): Collection
    {
        if ($this->setup_group === null) {
            return collect();
        }

        return $this->setup_group->members
            ->merge($this->setup_group->van_drivers)
            ->push($this->setup_group->mailingListRecipient())
            ->filter(fn (?User $member) => filled($member?->email))
            ->unique(fn (User $member) => strtolower($member->email))
            ->values();
    }

    protected function casts(): array
    {
        return [
            'start_datetime' => 'datetime',
            'end_datetime' => 'datetime',
            'time_tbc' => 'boolean',
            'location_tbc' => 'boolean',
        ];
    }

    /** The date's own name, such as "Christmas concert". */
    public function getCustomNameAttribute(): ?string
    {
        return filled($this->name) ? $this->name : null;
    }

    /** The custom name, else the date and time. For headings and links that show the date and time nearby or need no date. */
    public function getDisplayNameAttribute(): string
    {
        return $this->custom_name ?? $this->schedule_label;
    }

    /** The custom name with the date and time, e.g. "Christmas concert (Sat, 12 Dec 2026, 19:30–21:30)", else just the date and time. */
    public function getFullNameAttribute(): string
    {
        return $this->custom_name === null ? $this->schedule_label : $this->custom_name.' ('.$this->schedule_label.')';
    }

    /** The date for its own table column; multi-day dates show the span. */
    public function getDateLabelAttribute(): string
    {
        if ($this->start_datetime->isSameDay($this->end_datetime)) {
            return $this->start_datetime->format('D, j M Y');
        }

        return $this->start_datetime->format('D, j M Y').' – '.$this->end_datetime->format('D, j M Y');
    }

    /** The time for its own table column. */
    public function getTimeLabelAttribute(): string
    {
        if ($this->time_tbc) {
            return __('TBC');
        }

        return $this->start_datetime->format(time_format()).'–'.$this->end_datetime->format(time_format());
    }

    /** Date and time on one line, e.g. "Wed, 12 Aug 2026, 19:30–21:30"; multi-day dates spell out both ends. */
    public function getScheduleLabelAttribute(): string
    {
        if ($this->time_tbc || $this->start_datetime->isSameDay($this->end_datetime)) {
            return $this->date_label.', '.$this->time_label;
        }

        return $this->start_datetime->format('D, j M Y, '.time_format()).' – '.$this->end_datetime->format('D, j M Y, '.time_format());
    }

    /** The rehearsal before the date, e.g. "14:00–16:30", or just its start when it has no end. */
    public function getRehearsalLabelAttribute(): ?string
    {
        if ($this->rehearsal_start_time === null) {
            return null;
        }

        return display_time($this->rehearsal_start_time).($this->rehearsal_end_time ? '–'.display_time($this->rehearsal_end_time) : '');
    }

    /** The date's own location, else the term's default, unless the location is to be confirmed. */
    public function getInferredLocationAttribute(): ?Location
    {
        if ($this->location_tbc) {
            return null;
        }

        return $this->location ?? $this->term?->location;
    }

    public function getLocationLabelAttribute(): string
    {
        return $this->inferred_location?->name ?? __('TBC');
    }

    /** How far off the date is, in words: "Today", "In 3 days", "2 months ago". */
    public function getRelativeLabelAttribute(): string
    {
        // Rounded, so a day an hour short across a DST change still counts as a whole day.
        $days = (int) round(now()->startOfDay()->diffInDays($this->start_datetime->copy()->startOfDay(), false));

        return match (true) {
            $days === 0 => __('Today'),
            $days === 1 => __('Tomorrow'),
            $days === -1 => __('Yesterday'),
            $days > 1 && $days < 14 => trans_choice('In :count day|In :count days', $days),
            $days < -1 && $days > -14 => trans_choice(':count day ago|:count days ago', abs($days)),
            default => ucfirst($this->start_datetime->diffForHumans(['parts' => 1])),
        };
    }
}
