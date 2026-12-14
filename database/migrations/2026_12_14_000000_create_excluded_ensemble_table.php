<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excluded_ensemble', function (Blueprint $table) {
            $table->id();
            $table->foreignId('term_date_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ensemble_id')->constrained()->cascadeOnDelete();
            $table->unique(['term_date_id', 'ensemble_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excluded_ensemble');
    }
};
