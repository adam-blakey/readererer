<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ensembles', function (Blueprint $table) {
            $table->json('seat_row_names')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ensembles', function (Blueprint $table) {
            $table->dropColumn('seat_row_names');
        });
    }
};
