<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money received for a worker's debt. Card / transfer payments registered by someone who is not
 * owner/admin stay "pending" (they do not reduce the debt) until an owner/admin confirms them.
 */
class DebtPayment extends TenantModel
{
    public const CONFIRMED = 'confirmed';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    /** The proof lives on a private disk: only its existence is exposed, it is downloaded through the API. */
    protected $hidden = ['proof_path'];

    protected $appends = ['has_proof'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'reviewed_at' => 'datetime'];
    }

    public function getHasProofAttribute(): bool
    {
        return ! empty($this->proof_path);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(StaffDebt::class, 'debt_id');
    }
}
