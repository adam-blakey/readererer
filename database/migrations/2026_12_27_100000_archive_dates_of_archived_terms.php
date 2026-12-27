<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The Pollererer import archived hidden terms but not their dates, whose pages then failed. */
    public function up(): void
    {
        foreach (DB::table('terms')->whereNotNull('deleted_at')->pluck('deleted_at', 'id') as $id => $deleted_at) {
            DB::table('term_dates')->where('term_id', $id)->whereNull('deleted_at')->update(['deleted_at' => $deleted_at]);
        }
    }
};
