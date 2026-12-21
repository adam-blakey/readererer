<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Unarchiving a user looks for memberships that ended the day they were archived, so nothing is lost by not reversing this. */
    public function up(): void
    {
        DB::table('users')->whereNotNull('deleted_at')->orderBy('id')->each(function (object $user) {
            $archived_on = substr($user->deleted_at, 0, 10);

            DB::table('user_ensemble')
                ->where('user_id', $user->id)
                ->whereNull('ends_on')
                ->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $archived_on))
                ->update(['ends_on' => $archived_on]);
        });
    }
};
