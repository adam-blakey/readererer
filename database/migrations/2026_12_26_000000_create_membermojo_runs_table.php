<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membermojo_runs', function (Blueprint $table) {
            $table->id();
            $table->string('source');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('error')->nullable();
            $table->json('report')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membermojo_runs');
    }
};
