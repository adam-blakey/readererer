<?php

namespace App\Models;

use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use SDamian\Larasort\AutoSortable;

class Term extends Model
{
    use AutoSortable;
    use HasFactory;
    use Searchable;
    use SoftDeletes;
    use ToleratesCorruption;

    public array $searchable = ['name'];

    protected $visible = [
        'name',
        'slug',
        'number_of_rehearsals',
        'number_of_concerts',
        'earliest_date',
        'latest_date',
        'hidden',
        'created_at',
        'updated_at',
    ];

    public array $column_labels = [
        'number_of_rehearsals' => 'Rehearsals',
        'number_of_concerts' => 'Concerts',
        'earliest_date' => 'First date',
        'latest_date' => 'Last date',
    ];

    public array $sortables = [
        'name',
        'slug',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'name',
        'slug',
        'term_dates',
        'location_id',
        'hidden',
    ];

    public function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'earliest_date' => 'datetime',
            'latest_date' => 'datetime',
            'hidden' => 'boolean',
        ];
    }

    /** Archiving a term archives its dates, and restoring it brings back only the dates archived with it. */
    protected static function booted(): void
    {
        static::deleted(function (Term $term) {
            if (! $term->isForceDeleting()) {
                TermDate::where('term_id', $term->id)->update(['deleted_at' => $term->deleted_at]);
            }
        });

        static::restoring(function (Term $term) {
            TermDate::onlyTrashed()
                ->where('term_id', $term->id)
                ->where('deleted_at', $term->getRawOriginal('deleted_at'))
                ->update(['deleted_at' => null]);
        });
    }

    public function term_dates(): HasMany
    {
        return $this->hasMany(TermDate::class)->orderBy('start_datetime')->chaperone();
    }

    /** The default location for dates that do not set their own. */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }

    #[Scope]
    protected function current(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereDoesntHave('term_dates')
            ->orWhereHas('term_dates', fn (Builder $query) => $query->where('end_datetime', '>=', now())));
    }

    /** Hidden terms are only listed for moderators and above. */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if (! $user?->can('viewAny', Term::class)) {
            $query->where('hidden', false);
        }
    }

    public function getNumberOfRehearsalsAttribute(): int
    {
        return $this->term_dates->reject->is_concert->count();
    }

    public function getNumberOfConcertsAttribute(): int
    {
        return $this->term_dates->filter->is_concert->count();
    }

    public function getNumberOfTermDatesAttribute(): int
    {
        return $this->term_dates->count();
    }

    public function getEarliestDateAttribute(): ?Carbon
    {
        return $this->term_dates->first()?->start_datetime;
    }

    public function getLatestDateAttribute(): ?Carbon
    {
        return $this->term_dates->last()?->start_datetime;
    }

    public function getFormattedTermDateRangeAttribute(): string
    {
        if ($this->term_dates->count() === 0) {
            return '–';
        } else {
            $first = $this->earliestDate;
            $last = $this->latestDate;

            $months = $first->diff($last)->months;

            if ($months == 0) {
                if ($first->diff($last)->day == 0) {
                    return $first->format('Y-m-d');
                }

                return 'less than a month, '.$first->format('Y-m-d').' to '.$last->format('Y-m-d');
            }

            return 'about '.$months.' months, '.$first->format('Y-m-d').' to '.$last->format('Y-m-d');
        }
    }
}
