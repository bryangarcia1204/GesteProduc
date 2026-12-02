<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\StaffDebt;
use Illuminate\Validation\ValidationException;

/** Creates the debts that are assigned to the user of the person responsible for a shortage. */
class StaffDebts
{
    /** The responsible person must belong to the business. */
    public function assertMember(Business $business, int $userId): void
    {
        if (! $business->users()->where('users.id', $userId)->exists()) {
            throw ValidationException::withMessages(['responsible_user_id' => 'El responsable no pertenece a este negocio.']);
        }
    }

    public function open(int $userId, string $kind, string $concept, float $amount, array $extra = []): ?StaffDebt
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        return StaffDebt::create([
            'user_id' => $userId, 'kind' => $kind, 'concept' => mb_substr($concept, 0, 190),
            'amount' => $amount, 'status' => 'open',
        ] + $extra);
    }
}
