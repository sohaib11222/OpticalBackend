<?php

namespace App\Integrations\Vista;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Warehouse-specific recovery codes without altering the existing Vista publication/API exception contract. */
class InternalWarehouseFailure extends VistaFailure
{
    public function render(Request $request): JsonResponse
    {
        $allowed = [
            'warehouse_permission_required', 'warehouse_connection_required',
            'internal_warehouse_subscription_required', 'vista360_subscription_required',
            'warehouse_reconnect_required', 'warehouse_quote_changed', 'warehouse_address_required',
            'warehouse_insufficient_funds', 'warehouse_stock_unavailable', 'warehouse_invalid_cart',
            'warehouse_checkout_pending', 'warehouse_checkout_key_conflict', 'warehouse_checkout_failed',
            'warehouse_operation_busy', 'warehouse_not_found', 'warehouse_invalid_response',
            'warehouse_provider_unavailable',
        ];
        return response()->json([
            'message' => $this->getMessage(),
            'code' => in_array($this->reason, $allowed, true) ? $this->reason : 'warehouse_provider_unavailable',
            'errors' => (object) [],
            'request_id' => $request->attributes->get('request_id'),
        ], in_array($this->status, [401, 403, 404, 409, 422, 429], true) ? $this->status : 503)
            ->header('Cache-Control', 'private, no-store');
    }
}
