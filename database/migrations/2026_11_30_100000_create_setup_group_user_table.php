<?php

use App\Models\SetupGroup;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setup_group_user', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(SetupGroup::class);
            $table->foreignIdFor(User::class)->index();
            $table->nullableTimestamps();
            $table->unique(['setup_group_id', 'user_id']);
        });

        DB::table('setup_group_user')->insertUsing(
            ['setup_group_id', 'user_id'],
            DB::table('users')->whereNotNull('setup_group_id')->select('setup_group_id', 'id'),
        );

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('setup_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignIdFor(SetupGroup::class)->nullable();
        });

        DB::table('users')->update([
            'setup_group_id' => DB::table('setup_group_user')->select('setup_group_id')->whereColumn('setup_group_user.user_id', 'users.id')->orderBy('id')->limit(1),
        ]);

        Schema::drop('setup_group_user');
    }
};
