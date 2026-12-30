<?php

namespace App\Support;

use App\Models\Product;

/**
 * EAN-13 codes invented by the store for products that come without one.
 * Prefix 20 is the GS1 range reserved for in-store use, so it never clashes with a manufacturer's code.
 */
class Ean13
{
    public const INTERNAL_PREFIX = '20';

    /**
     * The next free internal code: 20 + a 10-digit sequence + check digit.
     */
    public static function nextInternal(): string
    {
        $last = Product::query()
            ->where('barcode', 'like', self::INTERNAL_PREFIX.'%')
            ->whereRaw('length(barcode) = 13')
            ->orderByDesc('barcode')
            ->value('barcode');

        $sequence = $last !== null && ctype_digit($last) ? (int) substr($last, 2, 10) + 1 : 1;

        do {
            $body = self::INTERNAL_PREFIX.str_pad((string) $sequence++, 10, '0', STR_PAD_LEFT);
            $code = $body.self::checkDigit($body);
        } while (Product::query()->where('barcode', $code)->exists());

        return $code;
    }

    public static function checkDigit(string $twelveDigits): int
    {
        $sum = 0;

        foreach (str_split($twelveDigits) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    public static function isValid(?string $code): bool
    {
        return $code !== null
            && strlen($code) === 13
            && ctype_digit($code)
            && self::checkDigit(substr($code, 0, 12)) === (int) $code[12];
    }
}
