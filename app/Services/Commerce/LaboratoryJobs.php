<?php

namespace App\Services\Commerce;

use App\Models\Customer;
use App\Models\CustomerMessage;
use App\Models\LaboratoryJob;
use App\Models\LaboratoryJobEvent;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Audit;
use App\Services\CustomerRegistry;
use App\Services\Communications\Messages;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class LaboratoryJobs
{
    public function details(LaboratoryJob $job): LaboratoryJob
    {
        $membership = app(TenantContext::class)->current();
        $restrictedOperator = str_starts_with($membership?->role?->name ?? '', 'operator_');

        return $job->load([
            $restrictedOperator && ! $membership->can('customers.read')
                ? 'customer:id,first_name,last_name'
                : 'customer:id,first_name,last_name,email,phone,status',
            $restrictedOperator && ! $membership->can('orders.read')
                ? 'order:id,number,status'
                : 'order:id,number,status,currency,price_decimals,total_minor',
            'laboratory:id,code,name,email,phone',
            'purchaseOrder:id,number,status,supplier_id,expected_on',
        ]);
    }

    /** Called when a confirmed optical cart requires lab processing. */
    public function createForOrder(Order $order, int $actor, $shop): ?LaboratoryJob
    {
        $order->loadMissing('items');
        $requiresLab = ! empty($order->intended_uses)
            || $order->items->contains(fn ($line) => in_array($line->slot, ['frame', 'lens_od', 'lens_os', 'laboratory'], true));
        if (! $requiresLab) {
            return null;
        }
        if ($existing = LaboratoryJob::where('order_id', $order->id)->first()) {
            return $existing;
        }

        $shop->laboratory_sequence = (int) $shop->laboratory_sequence + 1;
        $shop->save();
        $job = LaboratoryJob::create([
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'prescription_id' => $order->prescription_id,
            'number' => 'LAB-'.str_pad((string) $shop->laboratory_sequence, 6, '0', STR_PAD_LEFT),
            'status' => 'ordered',
            'version' => 1,
            'order_snapshot' => [
                'order_number' => $order->number,
                'intended_uses' => $order->intended_uses ?? [],
                'items' => $order->items->map(fn ($line) => [
                    'slot' => $line->slot,
                    'line_type' => $line->line_type,
                    'name' => $line->name,
                    'sku' => $line->sku,
                    'brand' => $line->brand,
                    'model' => $line->model,
                    'color' => $line->color,
                    'quantity' => $line->quantity,
                    'service_code' => $line->service_code,
                ])->values()->all(),
            ],
            'created_by' => $actor,
        ]);
        $this->event($job, 'generated', null, $actor);
        Audit::record('laboratory_job.generated', $job->shop_id, $actor, 'laboratory_job', $job->id);
        app(CustomerRegistry::class)->event(Customer::findOrFail($job->customer_id), 'laboratory_job.generated', $actor, [], null, 'laboratory_job', $job->id);
        app(Notices::class)->emit('orders', 'laboratory.read', 'laboratory-job:'.$job->id.':generated', 'laboratory_job.generated', $job->number.' created', '/laboratory/'.$job->id);

        return $job;
    }

    public function saveEnvelope(int $id, array $data, int $actor): LaboratoryJob
    {
        return DB::transaction(function () use ($id, $data, $actor) {
            ShopLock::acquire();
            $job = LaboratoryJob::lockForUpdate()->findOrFail($id);
            abort_unless($job->version === (int) $data['version'], 409, 'Laboratory job changed. Refresh before saving.');
            abort_if(in_array($job->status, ['delivered', 'cancelled'], true), 409, 'A completed or cancelled laboratory job cannot be edited.');
            $supplier = empty($data['laboratory_supplier_id']) ? null : Supplier::where('kind', 'laboratory')->where('active', true)->findOrFail($data['laboratory_supplier_id']);
            $po = empty($data['purchase_order_id']) ? null : PurchaseOrder::findOrFail($data['purchase_order_id']);
            if ($po && $supplier) {
                abort_unless($po->supplier_id === $supplier->id, 422, 'The purchase order must belong to the chosen laboratory.');
            }
            if ($po && ! $supplier) {
                $supplier = Supplier::where('kind', 'laboratory')->findOrFail($po->supplier_id);
            }
            $job->fill([
                'laboratory_supplier_id' => $supplier?->id,
                'purchase_order_id' => $po?->id,
                'expected_on' => $data['expected_on'] ?? null,
                'notes' => $data['notes'] ?? null,
                'version' => $job->version + 1,
            ])->save();
            $this->event($job, 'envelope_updated', $job->status, $actor, $data['reason'] ?? null);
            Audit::record('laboratory_job.updated', $job->shop_id, $actor, 'laboratory_job', $job->id);

            return $this->details($job->refresh());
        }, 3);
    }

    public function transition(int $id, string $action, array $data, int $actor): LaboratoryJob
    {
        return DB::transaction(function () use ($id, $action, $data, $actor) {
            ShopLock::acquire();
            $job = LaboratoryJob::lockForUpdate()->findOrFail($id);
            $hash = hash('sha256', json_encode([$id, $action, (int) $data['version'], $data['reason'] ?? null], JSON_THROW_ON_ERROR));
            if ($event = LaboratoryJobEvent::where('request_key', $data['creation_key'])->first()) {
                abort_unless(hash_equals($event->request_hash, $hash), 409, 'This laboratory action key was used with different details.');
                return $this->details($job);
            }
            abort_unless($job->version === (int) $data['version'], 409, 'Laboratory job changed. Refresh before continuing.');
            $from = $job->status;
            $timestamps = [];
            $next = match ($action) {
                'start' => $from === 'ordered' ? 'in_progress' : null,
                'quality_check' => $from === 'in_progress' ? 'quality_control' : null,
                'mark_ready' => $from === 'quality_control' ? 'ready' : null,
                'deliver' => $from === 'ready' ? 'delivered' : null,
                'cancel' => in_array($from, ['ordered', 'in_progress', 'quality_control', 'ready'], true) ? 'cancelled' : null,
                default => null,
            };
            abort_unless($next, 409, 'This laboratory job cannot perform that action from its current status.');
            if ($action === 'start') $timestamps['started_at'] = now();
            if ($action === 'quality_check') $timestamps['quality_checked_at'] = now();
            if ($action === 'mark_ready') $timestamps['ready_at'] = now();
            if ($action === 'deliver') $timestamps['delivered_at'] = now();
            // The laboratory handover is the physical delivery of the optical
            // order.  Complete the existing reserved-stock sale in the same
            // transaction, never by creating a second sales workflow.
            if ($action === 'deliver') {
                $order = Order::lockForUpdate()->findOrFail($job->order_id);
                if ($order->status === 'confirmed') {
                    app(Orders::class)->transition($order->id, 'fulfil', [
                        'version' => $order->version,
                        'creation_key' => $data['creation_key'],
                    ], $actor);
                }
                abort_unless($order->fresh()->status === 'fulfilled', 409, 'The linked order must be confirmed or fulfilled before delivery.');
            }
            $job->fill([...$timestamps, 'status' => $next, 'version' => $job->version + 1])->save();
            $this->event($job, $action, $from, $actor, $data['reason'] ?? null, $data['creation_key'], $hash);
            Audit::record('laboratory_job.'.$action, $job->shop_id, $actor, 'laboratory_job', $job->id);
            app(CustomerRegistry::class)->event(Customer::findOrFail($job->customer_id), 'laboratory_job.'.$action, $actor, [], $data['reason'] ?? null, 'laboratory_job', $job->id);
            app(Notices::class)->emit('orders', 'laboratory.read', 'laboratory-job:'.$job->id.':'.$action, 'laboratory_job.'.$action, $job->number.' '.$next, '/laboratory/'.$job->id);

            return $this->details($job->refresh());
        }, 3);
    }

    /** Queue one consent-aware service email when the job is ready for collection. */
    public function notifyReady(int $id, int $actor): CustomerMessage
    {
        $job = LaboratoryJob::findOrFail($id);
        abort_unless($job->status === 'ready', 409, 'Only a ready laboratory job can notify the customer.');
        $order = Order::findOrFail($job->order_id);

        return app(Messages::class)->queue([
            'customer_id' => $job->customer_id,
            'channel' => 'email',
            'purpose' => 'service',
            'subject' => 'Your optical order is ready for collection',
            'body' => 'Hello {{first_name}}, your order '.$order->number.' is ready for collection. Please contact {{shop_name}} if you need to arrange a handover.',
            'creation_key' => (string) \Illuminate\Support\Str::uuid(),
        ], $actor, null, 'laboratory-job:'.$job->id.':ready-notification');
    }

    private function event(LaboratoryJob $job, string $action, ?string $from, int $actor, ?string $reason = null, ?string $key = null, ?string $hash = null): void
    {
        LaboratoryJobEvent::create([
            'laboratory_job_id' => $job->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $job->status,
            'version' => $job->version,
            'reason' => $reason,
            'request_key' => $key,
            'request_hash' => $hash,
            'actor_id' => $actor,
        ]);
    }
}
