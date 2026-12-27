<?php

namespace App\Console\Commands;

use App\Settings\GeneralSettings;
use Illuminate\Foundation\Console\ConfigCacheCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Replaces Laravel's config:cache, which would write the saved settings, decrypted, into bootstrap/cache/config.php.
 */
#[AsCommand(name: 'config:cache')]
class CacheConfig extends ConfigCacheCommand
{
    protected function getFreshConfiguration()
    {
        return GeneralSettings::withoutApplying(fn () => parent::getFreshConfiguration());
    }
}
