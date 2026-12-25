<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Integrations\Vista\InternalWarehouseBridge;
use App\Services\Commerce\InternalWarehouseReceiving;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class InternalWarehouseReceivingController extends Controller
{
    public function review(int $orderId, InternalWarehouseBridge $bridge, InternalWarehouseReceiving $service)
    {
        $connection = $bridge->receivingConnection();
        return ['data'=>$service->review($connection,$bridge->orderForReceipt($orderId),$orderId)];
    }

    public function confirm(int $orderId, Request $request, InternalWarehouseBridge $bridge, InternalWarehouseReceiving $service)
    {
        $connection = $bridge->receivingConnection();
        $today=now(app(TenantContext::class)->membership()->shop->timezone ?: 'UTC')->toDateString();
        $data=$request->validate([
            'creation_key'=>'required|uuid',
            'supplier_id'=>'required|integer|min:1',
            'location_id'=>'required|integer|min:1',
            'received_on'=>'required|date_format:Y-m-d|before_or_equal:'.$today,
            'document_number'=>'nullable|required_with:document_date|string|max:100',
            'document_date'=>'nullable|required_with:document_number|date_format:Y-m-d|before_or_equal:received_on',
            'declared_quantity'=>'nullable|integer|min:1|max:100000000',
            'physical_confirmed'=>'required|accepted',
            'evidence_reference'=>'required|string|min:3|max:500',
            'notes'=>'nullable|string|max:2000',
            'lines'=>'required|array|min:1|max:100',
            'lines.*'=>'required|array:order_item_id,product_id,quantity,identity_confirmed,identity_reference,unit_cost,vat_basis_points,lot_number,expires_on,discrepancy_note',
            'lines.*.order_item_id'=>'required|integer|min:1|distinct',
            'lines.*.product_id'=>'required|integer|min:1|distinct',
            'lines.*.quantity'=>'required|integer|min:1|max:1000000',
            'lines.*.identity_confirmed'=>'required|accepted',
            'lines.*.identity_reference'=>'nullable|string|min:3|max:500',
            'lines.*.unit_cost'=>'required|string|max:24',
            'lines.*.vat_basis_points'=>'nullable|integer|min:0|max:10000',
            'lines.*.lot_number'=>'nullable|string|max:100',
            'lines.*.expires_on'=>'nullable|date_format:Y-m-d|after_or_equal:received_on',
            'lines.*.discrepancy_note'=>'nullable|string|min:3|max:1000',
        ]);
        // A lost HTTP response must return the already committed local receipt.
        // Check same payload under the connected seller before reaching the provider.
        if ($saved=$service->replay($connection,$orderId,$data)) return ['data'=>$saved];
        $order=$bridge->orderForReceipt($orderId);
        return response()->json(['data'=>$service->confirm($connection,$order,$orderId,$data,$request->user()->id)],201);
    }

    public function recordIssue(int $orderId, Request $request, InternalWarehouseBridge $bridge, InternalWarehouseReceiving $service)
    {
        $connection=$bridge->receivingConnection();
        $data=$request->validate(['creation_key'=>'required|uuid','order_item_id'=>'required|integer|min:1','kind'=>'required|in:short,damaged,excess,other','quantity'=>'required|integer|min:1|max:1000000','note'=>'required|string|min:3|max:2000']);
        return response()->json(['data'=>$service->recordIssue($connection,$bridge->orderForReceipt($orderId),$orderId,$data,$request->user()->id)],201);
    }

    public function index(Request $request, InternalWarehouseBridge $bridge, InternalWarehouseReceiving $service)
    {
        $connection=$bridge->receivingConnection();
        $filters=$request->validate(['search'=>'nullable|string|max:120','location_id'=>'nullable|integer|min:1','date_from'=>'nullable|date_format:Y-m-d','date_to'=>'nullable|date_format:Y-m-d','page'=>'nullable|integer|min:1']);
        abort_if(isset($filters['date_from'],$filters['date_to']) && $filters['date_to']<$filters['date_from'],422,'End date must not precede start date.');
        return $service->history($connection,$filters);
    }

    public function show(int $id, InternalWarehouseBridge $bridge, InternalWarehouseReceiving $service)
    {
        return ['data'=>$service->detail($bridge->receivingConnection(),$id)];
    }
}
