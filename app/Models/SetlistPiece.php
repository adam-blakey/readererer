<?php

namespace App\Models;

use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Relations\Pivot;

class SetlistPiece extends Pivot
{
    use ToleratesCorruption;

    public function setlist()
    {
        return $this->belongsTo(Setlist::class);
    }

    public function piece()
    {
        return $this->belongsTo(Piece::class);
    }
}
