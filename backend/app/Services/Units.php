<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Units of measure of the inputs and the conversion between units of the same family
 * (mass, volume, count). A recipe line can be written in any unit of its ingredient's
 * family (200 g of an ingredient counted in kg); it is converted to the ingredient's unit
 * when the recipe is consumed and when its cost is computed.
 */
class Units
{
    /**
     * Each unit's family and its factor to the family's base unit (g, ml, u).
     *
     * @var array<string, array{0: string, 1: float}>
     */
    public const TABLE = [
        'u' => ['count', 1.0],
        'g' => ['mass', 1.0],
        'kg' => ['mass', 1000.0],
        'lb' => ['mass', 453.59237],
        'oz' => ['mass', 28.349523125],
        'ml' => ['volume', 1.0],
        'l' => ['volume', 1000.0],
        'cda' => ['volume', 15.0],
        'cdta' => ['volume', 5.0],
        'taza' => ['volume', 240.0],
    ];

    public static function family(?string $unit): ?string
    {
        return self::TABLE[$unit ?? 'u'][0] ?? null;
    }

    public static function compatible(?string $from, ?string $to): bool
    {
        $family = self::family($from);

        return $family !== null && $family === self::family($to);
    }

    /** Units the given one can be converted to (its family). */
    public static function sameFamily(?string $unit): array
    {
        $family = self::family($unit);

        return array_keys(array_filter(self::TABLE, fn ($row) => $row[0] === $family));
    }

    /** How many `$to` units one `$from` unit is (kg → g = 1000). */
    public static function factor(?string $from, ?string $to): float
    {
        $from ??= 'u';
        $to ??= 'u';
        if ($from === $to) {
            return 1.0;
        }
        if (! self::compatible($from, $to)) {
            throw new InvalidArgumentException("No se puede convertir de {$from} a {$to}.");
        }

        return self::TABLE[$from][1] / self::TABLE[$to][1];
    }

    public static function convert(float $quantity, ?string $from, ?string $to): float
    {
        return $quantity * self::factor($from, $to);
    }

    /**
     * Whether a quantity survives the 3 decimals the inventory keeps (stock, recipe lines,
     * consumptions) without becoming 0 or moving more than 5 %: 0.0004 kg would be stored as 0,
     * 0.0015 kg as 0.002.
     */
    public static function fitsPrecision(float $quantity): bool
    {
        return $quantity > 0 && abs(round($quantity, 3) - $quantity) <= 0.05 * $quantity;
    }
}
