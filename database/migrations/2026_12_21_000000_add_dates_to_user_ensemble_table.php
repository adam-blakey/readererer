<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // Null once the membership ends, and unique indexes ignore nulls: MariaDB has no partial indexes.
            $table->unsignedBigInteger('open_ensemble_id')->nullable()->virtualAs('case when ends_on is null then ensemble_id end');
        });
        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->unique(['user_id', 'open_ensemble_id']);
            $table->dropUnique(['user_id', 'ensemble_id']);
        });
    }

    /** Fails rather than losing history if anyone has more than one membership of an ensemble. */
    public function down(): void
    {
        Schema::table('user_ensemble', function (Blueprint $table) {
            $table->unique(['user_id', 'ensemble_id']);
            $table->dropUnique(['user_id', 'open_ensemble_id']);
        });
        Schema::table('user_ensemble', fn (Blueprint $table) => $table->dropColumn('open_ensemble_id'));
        Schema::table('user_ensemble', fn (Blueprint $table) => $table->dropColumn(['starts_on', 'ends_on']));
    }
};
