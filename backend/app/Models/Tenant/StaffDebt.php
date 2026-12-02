<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money a worker owes the business: an order cancelled after marcha, or a cash /
 * stock shortage in their shift. It only leaves the worker's user when it is paid
 * in money or when an owner/admin validates that the product was physically returned.
 */
class StaffDebt extends TenantModel
{
    public const OPEN = ['open', 'recovery_reported'];

    protected $appends = ['balance', 'overdue', 'pending_amount'];

    protected function casts(): array
    {
        return [
            'amount' => 'float', 'paid_amount' => 'float', 'quantity' => 'float', 'details' => 'array',
            'recovery_reported_at' => 'datetime', 'resolved_at' => 'datetime', 'due_at' => 'datetime',
        ];
    }

    public function getBalanceAttribute(): float
    {
        return in_array($this->status, self::OPEN, true) ? round($this->amount - $this->paid_amount, 2) : 0.0;
    }

    /** Past its deadline to be returned / paid. */
    public function getOverdueAttribute(): bool
    {
        return $this->due_at !== null && in_array($this->status, self::OPEN, true) && $this->due_at->isPast();
    }

    /** Card / transfer payments waiting for an owner/admin confirmation (they do not reduce the balance yet). */
    public function getPendingAmountAttribute(): float
    {
        return round((float) $this->payments->where('status', DebtPayment::PENDING)->sum('amount'), 2);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(DebtPayment::class, 'debt_id');
    }
}
