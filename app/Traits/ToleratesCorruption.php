<?php

namespace App\Traits;

use App\Casts\Encrypted;
use App\Support\UnreadableDate;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Str;
use TypeError;
use ValueError;

/** Makes a corrupted column unreadable by itself, rather than an exception that takes down every page reading the record. */
trait ToleratesCorruption
{
    protected function transformModelValue($key, $value)
    {
        try {
            return parent::transformModelValue($key, $value);
        } catch (DecryptException|InvalidFormatException|TypeError|ValueError $exception) {
            if ($this->hasAnyGetMutator($key) || $value === null) {
                throw $exception;
            }

            log_unreadable_value($this->getTable().'.'.$key, $this->getKey());

            return $this->unreadableValue($key, (string) $value);
        }
    }

    private function unreadableValue(string $key, string $stored): mixed
    {
        $cast = $this->getCasts()[$key] ?? 'datetime';

        return match (true) {
            // Each enum's first case is its blank or least privileged one.
            enum_exists($cast) => $cast::cases()[0],
            $cast === Encrypted::class => __('[unreadable]'),
            Str::startsWith($cast, 'encrypted') => null,
            default => UnreadableDate::standingFor($stored),
        };
    }

    public function originalIsEquivalent($key): bool
    {
        try {
            return parent::originalIsEquivalent($key);
        } catch (DecryptException|InvalidFormatException) {
            return false;
        }
    }

    public function fromDateTime($value): ?string
    {
        return $value instanceof UnreadableDate ? $value->stored : parent::fromDateTime($value);
    }
}
