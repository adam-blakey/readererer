<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Filters by the model's $searchable columns ("relation.column" for a related model's column):
 * every word of the search must appear in at least one of them.
 */
trait Searchable
{
    #[Scope]
    protected function search(Builder $query, ?string $search, ?array $columns = null): void
    {
        foreach (preg_split('/\s+/', trim((string) $search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(function (Builder $query) use ($word, $columns) {
                foreach ($columns ?? $this->searchable as $column) {
                    str_contains($column, '.')
                        ? $query->orWhereRelation(Str::beforeLast($column, '.'), fn (Builder $query) => $query->whereLike(Str::afterLast($column, '.'), "%{$word}%"))
                        : $query->orWhereLike($query->qualifyColumn($column), "%{$word}%");
                }
            });
        }
    }
}
