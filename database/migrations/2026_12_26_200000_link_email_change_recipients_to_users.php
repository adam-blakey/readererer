<?php

use App\Casts\Encrypted;
use App\Notifications\EmailChange;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Erasing a member clears their recipient rows by user_id, which these rows were saved without.
    public function up(): void
    {
        $userIds = DB::table('users')->whereNotNull('email')->pluck('id', 'email')
            ->mapWithKeys(fn (int $id, string $email) => [mb_strtolower($email) => $id]);

        DB::table('email_recipients')
            ->whereNull('user_id')
            ->whereNotNull('email')
            ->whereIn('email_log_id', DB::table('email_logs')->where('mailable_class', EmailChange::class)->select('id'))
            ->lazyById()
            ->each(function (object $recipient) use ($userIds) {
                $email = rescue(fn () => Encrypted::decrypt($recipient->email), report: false);

                if ($email === null) {
                    return;
                }

                $userId = $userIds[mb_strtolower($email)] ?? null;

                DB::table('email_recipients')->where('id', $recipient->id)
                    ->update($userId ? ['user_id' => $userId] : ['name' => null, 'email' => null]);
            });
    }
};
