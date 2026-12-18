<?php

use Illuminate\Support\Facades\DB;

function run_concert_reminders_migration(?int $minutes): mixed
{
    $migration = require database_path('settings/2026_12_18_000000_add_concert_reminders_to_general_settings.php');
    $migration->down();
    DB::table('settings')->where(['group' => 'general', 'name' => 'concert_reminder_minutes'])->update(['payload' => json_encode($minutes)]);
    $migration->up();

    return json_decode(DB::table('settings')->where(['group' => 'general', 'name' => 'concert_reminders'])->value('payload'));
}

test('the concert reminders migration turns a stored time into a custom mode', function (?int $minutes, ?string $mode) {
    expect(run_concert_reminders_migration($minutes))->toBe($mode);
})->with([
    'a stored time' => [90, 'custom'],
    'zero followed the rehearsals' => [0, 'same'],
    'nothing stored leaves the .env default' => [null, null],
]);
