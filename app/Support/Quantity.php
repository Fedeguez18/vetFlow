<?php

namespace App\Support;

/**
 * Quantities of products sold by weight are stored as integer grams; everything else, as units.
 */
class Quantity
{
    public const GRAMS_PER_KG = 1000;

    /**
     * "3" for units; "350 g" or "2,5 kg" for weight.
     */
    public static function format(int $quantity, bool $byWeight): string
    {
        if (! $byWeight) {
            return number_format($quantity, 0, ',', '.');
        }

        if (abs($quantity) < self::GRAMS_PER_KG) {
            return $quantity.' g';
        }

        return self::kilos($quantity).' kg';
    }

    /**
     * Grams as kilos without trailing zeros: 2500 → "2,5", 12000 → "12".
     */
    public static function kilos(int $grams): string
    {
        return rtrim(rtrim(number_format($grams / self::GRAMS_PER_KG, 3, ',', '.'), '0'), ',');
    }

    /**
     * Kilos typed by the user ("2,5", "0.25", "12") as grams, or null when it is not a number.
     */
    public static function gramsFromKilos(mixed $kilos): ?int
    {
        $value = Pricing::parse($kilos);

        return $value === null ? null : (int) round($value * self::GRAMS_PER_KG);
    }

    /**
     * Weight read off the scale and typed at the mostrador: "1,250", "1.250" and "1.25" are all 1250 g. A lone
     * dot is a decimal point here (nobody weighs 1250 kg of loose food); "1.250,5" still reads as thousands.
     */
    public static function gramsFromWeighedKilos(mixed $kilos): ?int
    {
        $value = str_ireplace([' ', 'kg'], '', trim((string) $kilos));

        if (! str_contains($value, ',') && substr_count($value, '.') === 1) {
            return is_numeric($value) ? (int) round((float) $value * self::GRAMS_PER_KG) : null;
        }

        return self::gramsFromKilos($value);
    }

    /**
     * Grams as the kilos shown in the scale field, always with three decimals: 1250 → "1,250".
     */
    public static function kilosForInput(int $grams): string
    {
        return number_format($grams / self::GRAMS_PER_KG, 3, ',', '.');
    }

    /**
     * Grams that a typed amount buys at the price per kg: $1000 at $8000/kg → 125 g.
     */
    public static function gramsForAmount(float $amount, float $pricePerKg): int
    {
        return $pricePerKg > 0 ? (int) round($amount / $pricePerKg * self::GRAMS_PER_KG) : 0;
    }

    /**
     * A typed amount matches the grams when it is within one gram's worth of the computed total, since the
     * grams are rounded from it.
     */
    public static function amountMatchesGrams(float $amount, float $pricePerKg, int $grams): bool
    {
        return abs($amount - self::lineTotal($pricePerKg, $grams, true)) <= $pricePerKg / self::GRAMS_PER_KG + 0.01;
    }

    /**
     * Amount of a line: the price is per unit, or per kg when the quantity is in grams.
     */
    public static function lineTotal(float $price, int $quantity, bool $byWeight): float
    {
        return round($price * $quantity / ($byWeight ? self::GRAMS_PER_KG : 1), 2);
    }
}
