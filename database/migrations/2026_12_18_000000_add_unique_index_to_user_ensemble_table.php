<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('user_ensemble')
            ->select('user_id', 'ensemble_id')
            ->groupBy('user_id', 'ensemble_id')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $rows = DB::table('user_ensemble')
                ->where('user_id', $duplicate->user_id)
                ->where('ensemble_id', $duplicate->ensemble_id)
                ->orderBy('id')
                ->get();

            $hasSeat = fn ($row) => filled($row->seat_row) && filled($row->seat_column);
            $hasInstrument = fn ($row) => filled($row->instrument_family_id);
            $keep = $rows->sortByDesc(fn ($row) => $hasSeat($row) + $hasInstrument($row))->first();
            $others = $rows->reject(fn ($row) => $row->id === $keep->id);

            $fill = [];
            if (! $hasSeat($keep) && $seated = $others->first($hasSeat)) {
                $fill += ['seat_row' => $seated->seat_row, 'seat_column' => $seated->seat_column];
            }
            if (! $hasInstrument($keep) && $withInstrument = $others->first($hasInstrument)) {
                $fill += ['instrument_family_id' => $withInstrument->instrument_family_id];
            }
            if ($fill) {
                DB::table('user_ensemble')->where('id', $keep->id)->update($fill);
            }

            DB::table('user_ensemble')->whereIn('id', $others->pluck('id'))->delete();
        }

        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->unique(['user_id', 'ensemble_id']);
        });
    }

    public function down(): void
    {
        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'ensemble_id']);
        });
    }
};
