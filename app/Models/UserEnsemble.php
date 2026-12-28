<?php

namespace App\Models;

use App\Traits\ToleratesCorruption;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** One period a user spends in an ensemble; leaving ends it and coming back starts another. */
class UserEnsemble extends Pivot
{
    use ToleratesCorruption;

    public $incrementing = true;

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** A where() callback for the memberships held on any day from one date to another, both included; null leaves that side open. */
    public static function heldBetween(?CarbonInterface $from, ?CarbonInterface $to = null): Closure
    {
        return fn ($query) => $query
            ->when($from, fn ($query) => $query->where(fn ($query) => $query->whereNull('user_ensemble.ends_on')->orWhereDate('user_ensemble.ends_on', '>=', $from)))
            ->when($to, fn ($query) => $query->where(fn ($query) => $query->whereNull('user_ensemble.starts_on')->orWhereDate('user_ensemble.starts_on', '<=', $to)));
    }

    /** Whether it was held on a "Y-m-d" day. Compares the stored strings, as a poll asks for every member and date. */
    public function covers(string $day): bool
    {
        $date = fn (string $key) => substr($this->attributes[$key] ?? '', 0, 10);

        return $date('starts_on') <= $day && ($date('ends_on') ?: $day) >= $day;
    }

    /** The same user's other periods in the same ensemble. */
    public function others(): Builder
    {
        return self::query()->where('user_id', $this->user_id)->where('ensemble_id', $this->ensemble_id)->whereKeyNot($this->id ?? 0);
    }

    /** Whether it overlaps another period. One that has not ended counts as open-ended, so nobody has two current or upcoming memberships of an ensemble. */
    public function clashes(): bool
    {
        return $this->others()
            ->where(self::heldBetween($this->starts_on?->min(today()), $this->ends_on?->isBefore(today()) ? $this->ends_on : null))
            ->exists();
    }

    public static function clashMessage(): string
    {
        return __('These dates overlap another membership of the same ensemble, or one that has not ended yet.');
    }

    public function isUpcoming(): bool
    {
        return $this->starts_on?->isFuture() ?? false;
    }

    public function getDatesLabelAttribute(): string
    {
        $start = $this->starts_on?->format('j F Y') ?? __('Start not recorded');

        return match (true) {
            $this->ends_on !== null => __(':start – :end', ['start' => $start, 'end' => $this->ends_on->format('j F Y')]),
            $this->isUpcoming() => __('From :start', ['start' => $start]),
            default => __(':start – present', ['start' => $start]),
        };
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<Ensemble, $this> */
    public function ensemble(): BelongsTo
    {
        return $this->belongsTo(Ensemble::class)->withTrashed();
    }

    /** @return BelongsTo<InstrumentFamily, $this> */
    public function instrumentFamily(): BelongsTo
    {
        return $this->belongsTo(InstrumentFamily::class);
    }

    public function getSeatAttribute(): string
    {
        return $this->seat_row.$this->seat_column;
    }
}
