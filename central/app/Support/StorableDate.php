<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * A date from an agent or a registry, kept only if a MySQL TIMESTAMP column can hold it (1970-01-01 to
 * 2038-01-19 UTC): one out-of-range value would otherwise make the whole insert fail, and with it an inventory.
 */
final class StorableDate
{
    public static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '' || strlen($value) > 64) {
            return null;
        }
        try {
            $date = Carbon::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }

        return $date->getTimestamp() >= 1 && $date->getTimestamp() <= 2147483647 ? $date : null;
    }
}
