<?php

namespace App\Models;

use App\Casts\Encrypted;
use App\Enums\RegisterStatus;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member's actual attendance at a date; unlike the append-only poll, one current row per member per date. */
class RegisterEntry extends Model
{
    use HasFactory;
    use ToleratesCorruption;

    protected $fillable = [
        'user_id',
        'term_date_id',
        'ensemble_id',
        'status',
        'notes',
        'marked_by_user_id',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<TermDate, $this> */
    public function term_date(): BelongsTo
    {
        return $this->belongsTo(TermDate::class);
    }

    /** @return BelongsTo<Ensemble, $this> */
    public function ensemble(): BelongsTo
    {
        return $this->belongsTo(Ensemble::class);
    }

    /** @return BelongsTo<User, $this> */
    public function marked_by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by_user_id');
    }

    public function casts(): array
    {
        return [
            'status' => RegisterStatus::class,
            'notes' => Encrypted::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function getStatusTextAttribute(): string
    {
        return $this->status->label();
    }
}
