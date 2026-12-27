<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ensembles', function (Blueprint $table) {
            $table->string('membermojo_name')->nullable()->unique()->after('short_name');
        });
    }

    public function down(): void
    {
        Schema::table('ensembles', function (Blueprint $table) {
            $table->dropUnique(['membermojo_name']);
            $table->dropColumn('membermojo_name');
        });
    }
};
