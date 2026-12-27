<?php

namespace App\Models;

use App\Casts\Encrypted;
use App\Enums\AttendanceStatus;
use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SDamian\Larasort\AutoSortable;

class Attendance extends Model
{
    use AutoSortable, HasFactory;
    use Searchable;
    use ToleratesCorruption;

    public array $searchable = ['user.first_name', 'user.last_name', 'ensemble.name', 'term_date.term.name'];

    public array $sortables = ['updated_at'];

    protected $fillable = [
        'user_id',
        'term_date_id',
        'ensemble_id',
        'status',
        'dep_name',
        'edit_user_id',
        'edit_ip',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function edit_user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function term_date(): BelongsTo
    {
        return $this->belongsTo(TermDate::class);
    }

    public function ensemble(): BelongsTo
    {
        return $this->belongsTo(Ensemble::class);
    }

    #[Scope]
    protected function latestUpdates(Builder $query): void
    {
        $query->with(['user', 'edit_user' => fn ($query) => $query->withTrashed(), 'term_date.term', 'ensemble'])
            ->whereRelation('user', 'deleted_at', null)
            ->whereRelation('term_date', 'deleted_at', null)
            ->whereRelation('term_date.term', 'deleted_at', null)
            ->whereRelation('ensemble', 'deleted_at', null)
            ->when(
                in_array(request()->orderby, $this->sortables),
                fn (Builder $query) => $query->autosort(),
                fn (Builder $query) => $query->orderBy('created_at', 'DESC'),
            );
    }

    public function casts(): array
    {
        return [
            'status' => AttendanceStatus::class,
            'dep_name' => Encrypted::class,
        ];
    }

    public function getNameAttribute(): string
    {
        return $this->ensemble?->name.': '.$this->term_date?->term?->name;
    }

    public function getStatusTextAttribute(): string
    {
        $display_status = $this->status->effective();

        return $display_status === AttendanceStatus::Depping && $this->dep_name
            ? __('Sending a dep: :name', ['name' => $this->dep_name])
            : $display_status->label();
    }
}
