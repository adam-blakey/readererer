<?php

namespace App\Models;

use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use SDamian\Larasort\AutoSortable;

class Setlist extends Model
{
    use AutoSortable, HasFactory, SoftDeletes;
    use Searchable;
    use ToleratesCorruption;

    public array $searchable = ['name'];

    protected $visible = [
        'name',
        'created_at',
        'updated_at',
    ];

    public array $sortables = [
        'name',
        'created_at',
        'updated_at',
    ];

    public function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function pieces()
    {
        return $this->belongsToMany(Piece::class, 'setlist_piece')
            ->withPivot('order');
    }

    public function concerts()
    {
        return $this->belongsToOne(TermDate::class);
    }
}
