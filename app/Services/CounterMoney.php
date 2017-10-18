<?php

namespace App\Services;

final class CounterMoney
{
    public static function minor(string $decimal): int
    {
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');

        return ($negative ? -1 : 1) * ((int) $whole * 100 + (int) str_pad($fraction, 2, '0'));
    }

    public static function decimal(int $minor): string
    {
        $absolute = abs($minor);

        return sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv($absolute, 100), $absolute % 100);
    }
}
