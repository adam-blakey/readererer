<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** One period a user spends in an ensemble; leaving ends it and coming back starts another. */
class UserEnsemble extends Pivot
{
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ensemble()
    {
        return $this->belongsTo(Ensemble::class);
    }

    public function instrumentFamily()
    {
        return $this->belongsTo(InstrumentFamily::class);
    }

    public function getSeatAttribute()
    {
        return $this->seat_row.$this->seat_column;
    }
}
