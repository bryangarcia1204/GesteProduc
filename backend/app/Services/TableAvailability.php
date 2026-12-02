<?php

namespace App\Services;

use App\Models\Tenant\Reservation;
use Carbon\CarbonInterface;

/**
 * A reservation holds its table: from HOLD_BEFORE minutes before the time until GRACE_AFTER minutes
 * after it (if they have not been seated by then the table is released), nobody else can open the
 * table. Two reservations of the same table cannot be closer than DURATION minutes.
 */
class TableAvailability
{
    public const HOLD_BEFORE = 45;

    public const GRACE_AFTER = 30;

    public const DURATION = 90;

    /** The pending / confirmed reservation that is holding the table right now, if any. */
    public function blocking(int $tableId, ?CarbonInterface $at = null): ?Reservation
    {
        $at ??= now();

        return Reservation::where('table_id', $tableId)->whereIn('status', ['pending', 'confirmed'])
            ->whereBetween('reserved_at', [$at->copy()->subMinutes(self::GRACE_AFTER), $at->copy()->addMinutes(self::HOLD_BEFORE)])
            ->orderBy('reserved_at')->first();
    }

    /** Another live reservation of the table too close to this time. */
    public function conflict(int $tableId, CarbonInterface $start, ?int $exceptId = null): ?Reservation
    {
        $q = Reservation::where('table_id', $tableId)->whereIn('status', ['pending', 'confirmed', 'seated'])
            ->whereBetween('reserved_at', [$start->copy()->subMinutes(self::DURATION - 1), $start->copy()->addMinutes(self::DURATION - 1)]);
        if ($exceptId) {
            $q->where('id', '!=', $exceptId);
        }

        return $q->orderBy('reserved_at')->first();
    }

    public function describe(Reservation $r): string
    {
        return $r->customer_name.' a las '.$r->reserved_at->format('H:i');
    }
}
