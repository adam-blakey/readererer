<?php

namespace App\Models;

use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Part extends Model
{
    use HasFactory;
    use SoftDeletes;
    use ToleratesCorruption;

    public function piece(): HasOne
    {
        return $this->hasOne(Piece::class);
    }
}
