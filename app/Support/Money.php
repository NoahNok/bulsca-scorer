<?php

namespace App\Support;

/**
 * Pounds only, held as whole pence.
 */
class Money
{
    /** What someone types for a price: up to £99,999.99 */
    public const FORMAT = '/^\d{1,5}(\.\d{1,2})?$/';

    /** "12.5" as 1250. Null for nothing, or for free */
    public static function toPence(?string $pounds): ?int
    {
        if ($pounds === null || !preg_match(self::FORMAT, $pounds)) {
            return null;
        }

        // never through a float
        [$whole, $part] = explode('.', $pounds . '.');

        return ((int) $whole * 100 + (int) str_pad($part, 2, '0')) ?: null;
    }

    /** 1250 as "12.50", for an input */
    public static function toInput(?int $pence): string
    {
        return $pence === null ? '' : sprintf('%d.%02d', intdiv($pence, 100), $pence % 100);
    }

    /** 125000 as "£1,250.00" */
    public static function format(int $pence): string
    {
        return '£' . number_format(intdiv($pence, 100)) . sprintf('.%02d', $pence % 100);
    }
}
