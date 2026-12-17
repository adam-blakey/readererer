<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('general.register_prompt_before_minutes');
        $this->migrator->add('general.register_prompt_after_minutes');
    }
};
