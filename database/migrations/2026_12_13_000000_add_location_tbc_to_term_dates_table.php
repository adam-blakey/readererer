<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_dates', function (Blueprint $table) {
            $table->boolean('location_tbc')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('term_dates', function (Blueprint $table) {
            $table->dropColumn('location_tbc');
        });
    }
};
