<?php

namespace App\Models;

use App\Attributes\Icon;
use App\Enums\UserRole;
use App\Traits\HasImage;
use App\Traits\HasPropertyIcons;
use App\Traits\Searchable;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as SeatingPlanPdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use SDamian\Larasort\AutoSortable;
use Throwable;

#[Icon('abc', for: 'short_name')]
class Ensemble extends Model
{
    use AutoSortable;
    use HasFactory;
    use HasImage;
    use HasPropertyIcons;
    use Searchable;
    use SoftDeletes;

    public array $searchable = ['name', 'short_name'];

    protected $visible = [
        'image',
        'name',
        'short_name',
        'slug',
        'show',
        'admins',
        'number_of_members',
        'created_at',
        'updated_at',
    ];

    public array $column_labels = [
        'number_of_members' => 'Members',
    ];

    public array $sortables = [
        'name',
        'short_name',
        'slug',
        'show',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'name',
        'short_name',
        'admins',
    ];

    protected $attributes = [
        'show' => true,
    ];

    public function casts(): array
    {
        return [
            'show' => 'boolean',
            'seating_plan_enabled' => 'boolean',
            'seat_row_names' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** The name for tight places such as tables: the short name, falling back to the full name. */
    public function getShortLabelAttribute(): string
    {
        return $this->short_name ?? $this->name;
    }

    /** Hidden ensembles are left out of listings; the ensembles list and their own pages still show them. */
    #[Scope]
    protected function shown(Builder $query): void
    {
        $query->where('ensembles.show', true);
    }

    public function getsNoEmails(): bool
    {
        return ! $this->show;
    }

    public function admins(): BelongsToMany
    {

        return $this->belongsToMany(User::class, 'ensemble_admins', 'ensemble_id', 'admin_id')->orderBy('first_name');
    }

    /** Member count, excluding the generic ensemble login; uses a loaded count or relation when there is one. */
    public function getNumberOfMembersAttribute(): int
    {
        if (array_key_exists('users_count', $this->attributes)) {
            return (int) $this->attributes['users_count'];
        }

        if ($this->relationLoaded('users')) {
            return $this->users->count();
        }

        return $this->users()->count();
    }

    /** Current and upcoming members; those whose membership has ended are only in everyMember(). */
    public function users(): BelongsToMany
    {
        return $this->everyMember()->where(UserEnsemble::heldBetween(today()));
    }

    /** Past, current and upcoming members, once for each period of membership. */
    public function everyMember(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_ensemble')
            ->using(UserEnsemble::class)
            ->withPivot('id', 'instrument_family_id', 'seat_column', 'seat_row', 'starts_on', 'ends_on')
            ->where('role', '!=', UserRole::Ensemble)
            ->orderBy('first_name');
    }

    /** The members on any day from one date to another, both included; someone who left and returned in between is listed twice. */
    public function membersBetween(CarbonInterface $from, CarbonInterface $to): BelongsToMany
    {
        return $this->everyMember()->where(UserEnsemble::heldBetween($from, $to));
    }

    public function membersOn(TermDate $termDate): BelongsToMany
    {
        return $this->membersBetween($termDate->start_datetime, $termDate->start_datetime);
    }

    public function sharedLogins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_ensemble')->where('role', UserRole::Ensemble)->orderBy('users.id');
    }

    public function sharedLogin(): User
    {
        return $this->sharedLogins()->first() ?? $this->createSharedLogin();
    }

    public function createSharedLogin(): User
    {
        // Someone else may take the generated username between the check and the insert.
        $login = retry(3, fn () => User::create([
            'first_name' => $this->name,
            'last_name' => __('Ensemble'),
            'username' => User::generateUniqueUsername($this->name, __('Ensemble')),
            'password' => Str::password(64),
            'role' => UserRole::Ensemble,
        ]), when: fn (Throwable $exception) => $exception instanceof UniqueConstraintViolationException);

        $login->ensembles()->attach($this);

        return $login;
    }

    /** Loads the members with their setup groups and every membership's instrument family, for the pages that list them. */
    public function loadMembers(): static
    {
        $this->load(['users.setup_groups', 'users.ensembles']);

        Collection::make($this->users->pluck('pivot')->concat($this->users->flatMap->ensembles->pluck('pivot')))->load('instrumentFamily');

        return $this;
    }

    public function hasSeatingPlan(): bool
    {
        return $this->users()->wherePivotNotNull('seat_row')->exists();
    }

    public function seatRowName(string $row): string
    {
        $name = $this->seat_row_names[$row] ?? null;

        return filled($name) ? $name : __('Row :number', ['number' => $row]);
    }

    public function seatingPlanPdf(?TermDate $termDate = null): SeatingPlanPdf
    {
        $members = ($termDate ? $this->membersOn($termDate) : $this->users())
            ->when($termDate, fn ($query) => $query->with(['attendances' => fn ($query) => $query->where('term_date_id', $termDate->id)]))
            ->get();

        $instrumentFamilies = InstrumentFamily::whereIn('id', $members->pluck('pivot.instrument_family_id'))->orderBy('name')->get()->keyBy('id');

        return Pdf::loadView('mail.seating-plan-pdf', ['ensemble' => $this, 'termDate' => $termDate, 'members' => $members, 'instrumentFamilies' => $instrumentFamilies])
            ->setPaper('a4', 'landscape');
    }
}
