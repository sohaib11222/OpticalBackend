<?php

namespace App\Services\Operations;

use App\Models\CashMovement;
use App\Models\ComplianceRegister;
use App\Models\FiscalDocument;
use App\Models\Payable;
use App\Models\PayablePaymentEntry;
use App\Services\Audit;
use App\Services\Commerce\Money;
use App\Services\Commerce\ShopLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinancialAdministration
{
    public function payableSummary(Payable $payable): array
    {
        $paid = (int) $payable->entries()->selectRaw("COALESCE(SUM(CASE WHEN kind = 'payment' THEN amount_minor ELSE -amount_minor END), 0) AS paid")->value('paid');
        $balance = $payable->status === 'void' ? 0 : max(0, $payable->amount_minor - $paid);

        return ['paid_minor' => $paid, 'balance_minor' => $balance, 'effective_status' => $payable->status === 'void' ? 'void' : ($paid >= $payable->amount_minor ? 'paid' : ($paid ? 'partial' : 'open'))];
    }

    public function payableProjection(Payable $payable): array
    {
        $data = $payable->toArray();
        $invoice = DB::table('supplier_invoices')->where('shop_id', $payable->shop_id)->where('payable_id',$payable->id)->first(['id','number','invoice_date']);
        if ($invoice) {
            $data['supplier_invoice_id'] = $invoice->id;
            $data['invoice_number'] = $invoice->number;
            $data['invoice_date'] = $invoice->invoice_date;
        }
        return $data;
    }

    private function rejectLinkedPayable(Payable $payable): void
    {
        abort_if(DB::table('supplier_invoices')->where('shop_id',$payable->shop_id)->where('payable_id',$payable->id)->exists(),409,'This payable is linked to a supplier invoice. Use its supplier schedule.');
    }

    public function payableDetail(Payable $payable): array
    {
        $payable->load(['supplier:id,code,name', 'purchaseOrder:id,reference,invoice_number', 'entries.actor:id,name']);
        $data = $this->payableProjection($payable);
        // The optimistic-concurrency token is part of the public payable
        // contract even if a model serializer is customized later.
        $data['version'] = (int) $payable->version;
        $data['summary'] = $this->payableSummary($payable);

        return $data;
    }

    public function savePayable(array $data, int $actor, ?int $id = null): Payable
    {
        return DB::transaction(function () use ($data, $actor, $id) {
            $shop = ShopLock::acquire();
            $amount = Money::parse($data['amount'], $shop->currency, 'amount');
            $hashPayload = ['supplier_id' => $data['supplier_id'] ?? null, 'purchase_order_id' => $data['purchase_order_id'] ?? null, 'reference' => trim($data['reference']), 'invoice_number' => $data['invoice_number'] ?? null, 'amount_minor' => $amount, 'due_on' => $data['due_on'], 'notes' => $data['notes'] ?? null];
            $hash = hash('sha256', json_encode($hashPayload, JSON_THROW_ON_ERROR));
            if (! $id && ($old = Payable::where('creation_key', $data['creation_key'])->first())) {
                abort_unless(hash_equals($old->creation_hash, $hash), 409, 'This payable request key was used with different details.');
                return $old;
            }
            $payable = $id ? Payable::lockForUpdate()->findOrFail($id) : new Payable;
            if ($id) {
                $this->rejectLinkedPayable($payable);
                abort_unless($payable->version === (int) $data['version'], 409, 'Payable changed. Refresh before saving.');
                abort_if($this->payableSummary($payable)['paid_minor'] > 0, 409, 'A payable with recorded payments cannot be edited. Add a correction instead.');
                $payable->version++;
            }
            if (! empty($data['purchase_order_id'])) {
                abort_unless(\App\Models\PurchaseOrder::find($data['purchase_order_id']), 422, 'Purchase order was not found.');
                abort_if(DB::table('vista_warehouse_receipts')->where('shop_id',$shop->id)->where('source_type','purchase_order')->where('source_id',$data['purchase_order_id'])->exists(),409,'This Vista Warehouse receipt is already paid externally. Do not create a duplicate payable.');
            }
            if (! empty($data['supplier_id'])) {
                abort_unless(\App\Models\Supplier::find($data['supplier_id']), 422, 'Supplier was not found.');
            }
            if (!empty($data['supplier_id']) && !empty($data['invoice_number'])) {
                abort_if(DB::table('supplier_invoices')->where('shop_id',$shop->id)->where('supplier_id',$data['supplier_id'])
                    ->where('number_normalized',mb_strtoupper(trim($data['invoice_number'])))->where('status','confirmed')->exists(),409,'This supplier invoice already has a payable.');
            }
            $payable->fill([...$hashPayload, 'currency' => $shop->currency, 'price_decimals' => Money::precision($shop->currency), 'amount_minor' => $amount, 'version' => $id ? $payable->version : 1, 'creation_key' => $data['creation_key'] ?? $payable->creation_key, 'creation_hash' => $hash, 'created_by' => $payable->created_by ?? $actor]);
            $payable->save();
            Audit::record($id ? 'payable.updated' : 'payable.created', $shop->id, $actor, 'payable', $payable->id);

            return $payable;
        }, 3);
    }

    public function recordPayablePayment(Payable $payable, array $data, int $actor): PayablePaymentEntry
    {
        return DB::transaction(function () use ($payable, $data, $actor) {
            $shop = ShopLock::acquire();
            $payable = Payable::lockForUpdate()->findOrFail($payable->id);
            $this->rejectLinkedPayable($payable);
            abort_unless($payable->version === (int) $data['version'], 409, 'Payable changed. Refresh before recording a payment.');
            abort_if($payable->status === 'void', 409, 'A void payable cannot receive payments.');
            $amount = Money::parse($data['amount'], $shop->currency, 'amount');
            $hash = hash('sha256', json_encode(['payable_id' => $payable->id, 'amount_minor' => $amount, 'method' => $data['method'], 'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null], JSON_THROW_ON_ERROR));
            if ($old = PayablePaymentEntry::where('creation_key', $data['creation_key'])->first()) {
                abort_unless(hash_equals($old->creation_hash, $hash), 409, 'This payment request key was used with different details.');
                return $old;
            }
            abort_if($amount === 0 || $amount > $this->payableSummary($payable)['balance_minor'], 422, 'Payment must not exceed the outstanding payable balance.');
            $entry = PayablePaymentEntry::create(['payable_id' => $payable->id, 'kind' => 'payment', 'method' => $data['method'], 'amount_minor' => $amount, 'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'creation_key' => $data['creation_key'], 'creation_hash' => $hash, 'actor_id' => $actor]);
            $this->cash($shop, ['kind' => 'supplier_payment', 'direction' => 'out', 'method' => $data['method'], 'amount_minor' => $amount, 'occurred_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'reason' => 'Supplier payment: '.$payable->reference, 'source_type' => 'payable_payment_entry', 'source_id' => $entry->id, 'creation_key' => 'payable-payment-'.$entry->id], $actor);
            Audit::record('payable.payment_recorded', $shop->id, $actor, 'payable_payment_entry', $entry->id);

            return $entry;
        }, 3);
    }

    public function cash($shop, array $data, int $actor): CashMovement
    {
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        if ($old = CashMovement::where('creation_key', $data['creation_key'])->first()) {
            abort_unless(hash_equals($old->creation_hash, $hash), 409, 'This cash-movement request key was used with different details.');
            return $old;
        }
        $movement = CashMovement::create([...$data, 'currency' => $shop->currency, 'price_decimals' => Money::precision($shop->currency), 'creation_hash' => $hash, 'actor_id' => $actor]);
        Audit::record('cash_movement.recorded', $shop->id, $actor, 'cash_movement', $movement->id);

        return $movement;
    }

    public function recordCash(array $data, int $actor): CashMovement
    {
        return DB::transaction(function () use ($data, $actor) {
            $shop = ShopLock::acquire();
            $amount = Money::parse($data['amount'], $shop->currency, 'amount');
            return $this->cash($shop, [...$data, 'amount_minor' => $amount, 'source_type' => null, 'source_id' => null], $actor);
        }, 3);
    }

    public function saveFiscal(array $data, int $actor, ?int $id = null): FiscalDocument
    {
        return DB::transaction(function () use ($data, $actor, $id) {
            $shop = ShopLock::acquire();
            $structured=!empty($data['payload']['editor']);
            $creationHash=null;
            if (!$id && $structured) {
                $creationHash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
                if ($old=FiscalDocument::where('creation_key',$data['creation_key'])->first()) {
                    abort_unless(hash_equals($old->creation_hash,$creationHash),409,'This document creation key was used with different details.');
                    FiscalDraftData::requireSourceRights($old);
                    return $old;
                }
            }
            $document = $id ? FiscalDocument::lockForUpdate()->findOrFail($id) : new FiscalDocument;
            abort_if($id && $document->status !== 'draft', 409, 'A finalized fiscal document cannot be edited. Issue a correction document instead.');
            if ($id) {
                abort_unless($document->version === (int) $data['version'], 409, 'Fiscal document changed. Refresh before saving.');
                FiscalDraftData::requireSourceRights($document);
                abort_if(isset($document->payload['editor']) && !$structured,422,'Use the structured document editor for this draft.');
            }
            if ($structured) {
                $fields=FiscalDraftData::normalize($data,$shop,$document);
            } else {
                $amount = Money::parse($data['amount'], $shop->currency, 'amount');
                if (! empty($data['customer_id'])) { Access::require('customers.read'); \App\Models\Customer::findOrFail($data['customer_id']); }
                if (! empty($data['order_id'])) {
                    Access::require('orders.read'); Access::require('customers.read');
                    $order=\App\Models\Order::findOrFail($data['order_id']);
                    abort_if(!empty($data['customer_id']) && $order->customer_id !== (int)$data['customer_id'],422,'The selected order belongs to a different customer.');
                }
                $fields=['customer_id'=>$data['customer_id'] ?? null,'order_id'=>$data['order_id'] ?? null,'currency'=>$shop->currency,
                    'price_decimals'=>Money::precision($shop->currency),'amount_minor'=>$amount,'payload'=>$data['payload']];
            }
            $document->fill([...$fields,'document_type'=>$data['document_type'],'provider'=>'disabled','version'=>$id ? $document->version + 1 : 1,'created_by'=>$document->created_by ?? $actor]);
            if (!$id && $structured) $document->fill(['creation_key'=>$data['creation_key'],'creation_hash'=>$creationHash]);
            $document->save();
            Audit::record($id ? 'fiscal_document.updated' : 'fiscal_document.created', $shop->id, $actor, 'fiscal_document', $document->id);

            return $document;
        }, 3);
    }

    public function finalizeFiscal(FiscalDocument $document, int $version, int $actor): FiscalDocument
    {
        return DB::transaction(function () use ($document, $version, $actor) {
            $shop = ShopLock::acquire();
            $document = FiscalDocument::lockForUpdate()->findOrFail($document->id);
            abort_unless($document->status === 'draft' && $document->version === $version, 409, 'Fiscal document changed or is already finalized.');
            FiscalDraftData::requireSourceRights($document);
            if ($document->order_id && isset($document->payload['editor'])) {
                $order=\App\Models\Order::lockForUpdate()->findOrFail($document->order_id);
                abort_unless(in_array($order->status,$document->document_type==='credit_note' ? ['reversed'] : ['confirmed','fulfilled'])
                    && $order->total_minor===$document->amount_minor && $order->currency===$document->currency,409,'The linked order changed. Review the source before finalizing.');
            }
            $shop->fiscal_sequence = (int) $shop->fiscal_sequence + 1;
            $shop->save();
            $document->forceFill(['number' => now($shop->timezone)->format('Y').'-'.str_pad((string) $shop->fiscal_sequence, 6, '0', STR_PAD_LEFT), 'status' => 'ready', 'finalized_at' => now(), 'version' => $document->version + 1])->save();
            Audit::record('fiscal_document.finalized', $shop->id, $actor, 'fiscal_document', $document->id);

            return $document;
        }, 3);
    }

    public function saveCompliance(array $data, int $actor, ?int $id = null): ComplianceRegister
    {
        return DB::transaction(function () use ($data, $actor, $id) {
            $shop = ShopLock::acquire();
            $record = $id ? ComplianceRegister::lockForUpdate()->findOrFail($id) : new ComplianceRegister;
            if ($id) abort_unless($record->version === (int) $data['version'], 409, 'Compliance record changed. Refresh before saving.');
            $record->fill(['code' => strtoupper($data['code']), 'area' => $data['area'], 'title' => $data['title'], 'status' => $data['status'], 'evidence' => $data['evidence'] ?? null, 'notes' => $data['notes'] ?? null, 'reviewed_at' => in_array($data['status'], ['reviewed', 'approved']) ? now() : null, 'reviewed_by' => in_array($data['status'], ['reviewed', 'approved']) ? $actor : null, 'version' => $id ? $record->version + 1 : 1]);
            $record->save();
            Audit::record('compliance.saved', $shop->id, $actor, 'compliance_register', $record->id);

            return $record;
        }, 3);
    }
}
