<?php

namespace App\Traits;

use App\Models\Ensemble;
use App\Models\Term;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

trait ShowEnsemble
{
    public function show(Ensemble $ensemble): View
    {
        $upcoming_terms = Term::current()->visibleTo(auth()->user())
            ->with('term_dates.concert_ensembles', 'term_dates.excluded_ensembles')
            ->get()
            ->sortBy('latest_date');

        $next_rehearsal = $upcoming_terms
            ->flatMap(fn ($term) => $term->term_dates)
            ->filter(fn ($term_date) => ! $term_date->is_concert && $term_date->appliesToEnsemble($ensemble))
            ->where('start_datetime', '>', Carbon::now())
            ->sortBy('start_datetime')
            ->first();

        $next_concert = $upcoming_terms
            ->flatMap(fn ($term) => $term->term_dates)
            ->filter(fn ($term_date) => $term_date->concert_ensembles->contains($ensemble))
            ->where('start_datetime', '>', Carbon::now())
            ->sortBy('start_datetime')
            ->first();

        $membership = auth()->user()->ensembles->firstWhere('id', $ensemble->id)?->pivot;

        return view('ensembles.show', [
            'ensemble' => $ensemble->loadMembers(),
            'membership' => $membership,
            'upcomingTerms' => $upcoming_terms,
            'nextRehearsal' => $next_rehearsal,
            'nextConcert' => $next_concert,
            'page_name' => $ensemble->name,
        ]);
    }
}
