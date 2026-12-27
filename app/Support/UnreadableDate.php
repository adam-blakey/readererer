<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Stands in for a stored date that cannot be read: it is long past, shows as unreadable, and saves as the value it was read from. */
class UnreadableDate extends Carbon
{
    public string $stored = '';

    public static function standingFor(string $stored): self
    {
        $date = new self('1970-01-01');
        $date->stored = $stored;

        return $date;
    }

    public function format(string $format): string
    {
        return __('[unreadable]');
    }

    public function diffForHumans($other = null, $syntax = null, $short = false, $parts = 1, $options = null): string
    {
        return __('[unreadable]');
    }

    public function __toString(): string
    {
        return __('[unreadable]');
    }
}
