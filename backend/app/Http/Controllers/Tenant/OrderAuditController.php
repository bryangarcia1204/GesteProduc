<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Order;
use App\Services\OrderAudit;
use Illuminate\Http\Request;

/** Audit trail of orders for the owner/admin: history of an order and suspicious cancellations. */
class OrderAuditController extends TenantController
{
    public function __construct(private OrderAudit $audit) {}

    /** Everything that happened to an order (edits after marchar, kitchen, variations, cancellation, payment). */
    public function events($business, int $id)
    {
        $order = Order::findOrFail($id);

        return [
            'order' => $order->only(['id', 'code', 'status', 'fired_at', 'updated_by']),
            'events' => $this->audit->history($order)->values(),
        ];
    }

    /** Lines moved to preparing/ready and then cancelled by the same user or shortly after (last N days). */
    public function suspicious(Request $request)
    {
        $days = max(1, min(90, $request->integer('days', 30)));

        return $this->audit->suspicious($days);
    }
}
