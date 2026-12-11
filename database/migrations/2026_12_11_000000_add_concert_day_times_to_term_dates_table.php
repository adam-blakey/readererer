<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('term_dates', function (Blueprint $table) {
            $table->string('arrival_time', 5)->nullable();
            $table->string('rehearsal_start_time', 5)->nullable();
            $table->string('rehearsal_end_time', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('term_dates', function (Blueprint $table) {
            $table->dropColumn(['arrival_time', 'rehearsal_start_time', 'rehearsal_end_time']);
        });
    }
};
