<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $minutes = null;
        $this->migrator->update('general.concert_reminder_minutes', function (?int $stored) use (&$minutes) {
            $minutes = $stored;

            return $stored;
        });

        $this->migrator->add('general.concert_reminders', match (true) {
            $minutes === null => null,
            $minutes > 0 => 'custom',
            default => 'same',
        });
    }

    public function down(): void
    {
        $mode = null;
        $this->migrator->update('general.concert_reminders', function (?string $stored) use (&$mode) {
            $mode = $stored;

            return $stored;
        });

        $this->migrator->update('general.concert_reminder_minutes', fn (?int $minutes) => $mode === 'custom' ? $minutes : null);
        $this->migrator->delete('general.concert_reminders');
    }
};
