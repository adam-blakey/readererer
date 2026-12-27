<?php

namespace App\Settings;

use ReflectionClass;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
use Spatie\LaravelSettings\Support\Crypto;
use Throwable;

/** Reads a corrupted setting as null, so it falls back to its default instead of stopping the whole site. */
class TolerantSettingsRepository extends DatabaseSettingsRepository
{
    /** @var array<int, string> */
    public array $unreadable = [];

    public function getPropertiesInGroup(string $group): array
    {
        $payloads = $this->getBuilder()->where('group', $group)->pluck('payload', 'name');
        $this->unreadable = $payloads->reject($this->isReadable(...))->keys()->all();

        foreach ($this->unreadable as $name) {
            log_unreadable_value('settings.'.$name);
        }

        return $payloads->map(fn (string $payload, string $name) => in_array($name, $this->unreadable, true) ? null : $this->decode($payload, true))->all();
    }

    /** Every save writes all the settings, so an unreadable secret is left alone until it is given a new value: the right APP_KEY may still read it. */
    public function updatePropertiesPayload(string $group, array $properties): void
    {
        $secrets = array_filter(GeneralSettings::encrypted(), fn (string $name) => array_key_exists($name, $properties) && $properties[$name] === null);
        $unreadable = $this->getBuilder()->where('group', $group)->whereIn('name', $secrets)->pluck('payload', 'name')->reject($this->isReadable(...));

        parent::updatePropertiesPayload($group, array_diff_key($properties, $unreadable->all()));
    }

    private function isReadable(string $payload, string $name): bool
    {
        if (! property_exists(GeneralSettings::class, $name)) {
            return true;
        }

        try {
            $value = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

            if (in_array($name, GeneralSettings::encrypted(), true)) {
                $value = Crypto::decrypt($value);
            }

            // Assigning it applies the property's type, as loading the settings will.
            (new ReflectionClass(GeneralSettings::class))->newInstanceWithoutConstructor()->{$name} = $value;

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
