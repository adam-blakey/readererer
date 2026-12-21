<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->dropUnique(['user_id', 'ensemble_id']);
        });

        // The schema builder cannot make a partial index, and drops the condition if it ever rebuilds this table for a change().
        DB::statement('create unique index user_ensemble_open_unique on user_ensemble (user_id, ensemble_id) where ends_on is null');
    }

    /** Fails rather than losing history if anyone has more than one membership of an ensemble. */
    public function down(): void
    {
        Schema::table('user_ensemble', fn (Blueprint $table) => $table->unique(['user_id', 'ensemble_id']));
        DB::statement('drop index user_ensemble_open_unique');
        Schema::table('user_ensemble', fn (Blueprint $table) => $table->dropColumn(['starts_on', 'ends_on']));
    }
};
