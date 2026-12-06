<?php

use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sharedLogins = DB::table('users')->where('role', UserRole::Ensemble->value)->select('id');

        DB::table('ensemble_admins')->whereIn('admin_id', $sharedLogins)->delete();
        DB::table('setup_group_van_driver')->whereIn('user_id', $sharedLogins)->delete();
        DB::table('term_dates')->whereIn('van_driver_id', $sharedLogins)->update(['van_driver_id' => null]);

        // Setup group membership later moves from users.setup_group_id to setup_group_user.
        if (Schema::hasColumn('users', 'setup_group_id')) {
            DB::table('users')->where('role', UserRole::Ensemble->value)->whereNotNull('setup_group_id')->update(['setup_group_id' => null]);
        } else {
            DB::table('setup_group_user')->whereIn('user_id', $sharedLogins)->delete();
        }
    }
};
