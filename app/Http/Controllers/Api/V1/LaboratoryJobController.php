<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LaboratoryJob;
use App\Services\Commerce\LaboratoryJobs;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

class LaboratoryJobController extends Controller
{
    private function permit(string $permission): void
    {
        abort_unless(app(TenantContext::class)->membership()->can($permission), 403);
    }

    public function index(Request $request)
    {
        $this->permit('laboratory.read');
        $data = $request->validate(['customer_id' => 'nullable|integer|min:1', 'status' => 'nullable|in:ordered,in_progress,quality_control,ready,delivered,cancelled', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        if (! empty($data['customer_id'])) Customer::findOrFail($data['customer_id']);
        return LaboratoryJob::with(['customer:id,first_name,last_name', 'laboratory:id,code,name', 'order:id,number,status'])
            ->when($data['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByRaw('expected_on is null, expected_on')->orderByDesc('id')->paginate($data['per_page'] ?? 30);
    }

    public function show(LaboratoryJobs $jobs, int $id)
    {
        $this->permit('laboratory.read');
        return ['data' => $jobs->details(LaboratoryJob::findOrFail($id))];
    }

    public function update(Request $request, LaboratoryJobs $jobs, int $id)
    {
        $this->permit('laboratory.write');
        $data = $request->validate(['laboratory_supplier_id' => 'nullable|integer|min:1', 'purchase_order_id' => 'nullable|integer|min:1', 'expected_on' => 'nullable|date', 'notes' => 'nullable|string|max:5000', 'reason' => 'nullable|string|max:2000', 'version' => 'required|integer|min:1']);
        return ['data' => $jobs->saveEnvelope($id, $data, $request->user()->id)];
    }

    public function transition(Request $request, LaboratoryJobs $jobs, int $id, string $action)
    {
        $this->permit($action === 'deliver' ? 'laboratory.deliver' : 'laboratory.write');
        if ($action === 'deliver') $this->permit('orders.fulfil');
        $data = $request->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'reason' => $action === 'cancel' ? 'required|string|min:3|max:2000' : 'nullable|string|max:2000']);
        return ['data' => $jobs->transition($id, $action, $data, $request->user()->id)];
    }

    public function history(Request $request, int $id)
    {
        $this->permit('laboratory.read');
        $request->validate(['page' => 'nullable|integer|min:1']);
        return LaboratoryJob::findOrFail($id)->events()->with('actor:id,name')->orderByDesc('id')->paginate(30);
    }

    public function notifyReady(LaboratoryJobs $jobs, Request $request, int $id)
    {
        $this->permit('laboratory.write');
        $this->permit('communications.send');
        $this->permit('customers.read');
        return response()->json(['data' => $jobs->notifyReady($id, $request->user()->id)], 201);
    }
}
