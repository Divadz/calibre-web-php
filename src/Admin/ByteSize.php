<?php

declare(strict_types=1);

namespace App\Admin;

/** Formatage lisible de tailles en octets (page de diagnostics, §5.8). */
final class ByteSize
{
    private const array UNITS = ['o', 'Ko', 'Mo', 'Go', 'To', 'Po'];

    public static function humanize(int|float $bytes): string
    {
        $bytes = max(0.0, (float) $bytes);
        $unit = 0;
        while ($bytes >= 1024 && $unit < count(self::UNITS) - 1) {
            $bytes /= 1024;
            $unit++;
        }

        $decimals = ($unit === 0 || $bytes >= 100) ? 0 : 1;

        return number_format($bytes, $decimals, ',', ' ') . ' ' . self::UNITS[$unit];
    }
}
