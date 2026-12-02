<?php

namespace App\Services;

use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Reservation;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * A reservation holds its table: from HOLD_BEFORE minutes before the time until GRACE_AFTER minutes
 * after it (if they have not been seated by then the table is released), nobody else can open the
 * table. Two reservations of the same table cannot be closer than DURATION minutes.
 *
 * A pending / confirmed reservation whose party has not been seated GRACE_AFTER minutes after its
 * time becomes "no_show" (expireNoShows(): run lazily when reservations / tables are listed and by
 * the scheduled command gp:no-shows). A table set "out of service" can be neither reserved nor opened.
 */
class TableAvailability
{
    public const HOLD_BEFORE = 45;

    public const GRACE_AFTER = 30;

    public const DURATION = 90;

    /** Minutes ahead in which a reservation is announced as "upcoming". */
    public const ALERT_AHEAD = 60;

    /**
     * Only businesses with the reservations module have the reservations table (cafeteria and bar have
     * tables but no reservations): without it no reservation can hold, conflict or expire.
     */
    public function enabled(): bool
    {
        return (bool) app(TenantManager::class)->current()?->hasModule('reservations');
    }

    /** Marks as "no_show" the live reservations of the current business whose tolerance has passed. */
    public function expireNoShows(?CarbonInterface $at = null): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $at ??= now();

        return Reservation::whereIn('status', ['pending', 'confirmed'])
            ->where('reserved_at', '<', $at->copy()->subMinutes(self::GRACE_AFTER))
            ->update(['status' => 'no_show']);
    }

    /** A table set out of service by the owner/admin cannot be reserved nor seated. */
    public function assertInService(DiningTable|int|null $table, string $field = 'table_id'): void
    {
        if ($table === null) {
            return;
        }
        $table = $table instanceof DiningTable ? $table : DiningTable::find($table);
        if ($table?->isOutOfService()) {
            throw ValidationException::withMessages([$field => "La mesa {$table->name} está fuera de servicio."]);
        }
    }

    /** The pending / confirmed reservation that is holding the table right now, if any. */
    public function blocking(int $tableId, ?CarbonInterface $at = null): ?Reservation
    {
        if (! $this->enabled()) {
            return null;
        }
        $at ??= now();

        return Reservation::where('table_id', $tableId)->whereIn('status', ['pending', 'confirmed'])
            ->whereBetween('reserved_at', [$at->copy()->subMinutes(self::GRACE_AFTER), $at->copy()->addMinutes(self::HOLD_BEFORE)])
            ->orderBy('reserved_at')->first();
    }

    /** Another live reservation of the table too close to this time. */
    public function conflict(int $tableId, CarbonInterface $start, ?int $exceptId = null): ?Reservation
    {
        if (! $this->enabled()) {
            return null;
        }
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
