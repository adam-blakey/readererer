<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unpacks the dates of the term form, which posts them as one JSON field: PHP drops every
 * field after the first 1,000 (max_input_vars) without an error, and a long term has more.
 * Runs before TrimStrings, so the dates are cleaned like any other input.
 */
class UnpackTermDates
{
    public function handle(Request $request, Closure $next): Response
    {
        $dates = $request->request->all()['term_dates'] ?? null;

        if (is_string($dates) && json_validate($dates)) {
            $request->request->set('term_dates', json_decode($dates, true));
        }

        return $next($request);
    }
}
