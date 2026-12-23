<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\ComplianceRegister;
use App\Models\FiscalDocument;
use App\Models\Payable;
use App\Services\Commerce\Money;
use App\Services\FinancialVisibility;
use App\Services\Operations\Access;
use App\Services\Operations\FinancialAdministration;
use App\Services\Operations\FiscalDraftData;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

class FinancialAdministrationController extends Controller
{
    private function rules(bool $updating = false): array
    {
        return ['supplier_id' => 'nullable|integer|min:1', 'purchase_order_id' => 'nullable|integer|min:1', 'reference' => 'required|string|max:120', 'invoice_number' => 'nullable|string|max:100', 'amount' => 'required|string|max:24', 'due_on' => 'required|date_format:Y-m-d', 'notes' => 'nullable|string|max:4000', 'creation_key' => $updating ? 'prohibited' : 'required|uuid', 'version' => $updating ? 'required|integer|min:1' : 'prohibited'];
    }

    public function payables(Request $request, FinancialAdministration $finance)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.read');
        $data = $request->validate(['status' => 'nullable|in:open,void', 'supplier_id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1']);
        return Payable::with('supplier:id,code,name')->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($data['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))->orderBy('due_on')->orderByDesc('id')->paginate(30)->through(fn ($payable) => $finance->payableProjection($payable));
    }

    public function savePayable(Request $request, FinancialAdministration $finance, ?int $id = null)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.write');
        $payable = $finance->savePayable($request->validate($this->rules((bool) $id)), $request->user()->id, $id);
        return response()->json(['data' => $finance->payableDetail($payable)], $id ? 200 : 201);
    }

    public function payable(Request $request, FinancialAdministration $finance, int $id)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.read');
        return ['data' => $finance->payableDetail(Payable::findOrFail($id))];
    }

    public function payablePayment(Request $request, FinancialAdministration $finance, int $id)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.write');
        $data = $request->validate(['version' => 'required|integer|min:1', 'creation_key' => 'required|uuid', 'amount' => 'required|string|max:24', 'method' => 'required|in:cash,card,bank_transfer,other', 'paid_on' => 'required|date_format:Y-m-d', 'reference' => 'nullable|string|max:150']);
        $entry = $finance->recordPayablePayment(Payable::findOrFail($id), $data, $request->user()->id);
        return response()->json(['data' => $entry], 201);
    }

    public function cash(Request $request)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.read');
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'page' => 'nullable|integer|min:1']);
        return CashMovement::with('actor:id,name')->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('occurred_on', '>=', $v))->when($data['to'] ?? null, fn ($q, $v) => $q->whereDate('occurred_on', '<=', $v))->orderByDesc('occurred_on')->orderByDesc('id')->paginate(50);
    }

    public function recordCash(Request $request, FinancialAdministration $finance)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.write');
        $data = $request->validate(['kind' => 'required|in:daily_receipt,bank_movement,expense,adjustment', 'direction' => 'required|in:in,out', 'method' => 'required|in:cash,card,bank_transfer,other', 'amount' => 'required|string|max:24', 'occurred_on' => 'required|date_format:Y-m-d', 'reference' => 'nullable|string|max:150', 'reason' => 'required|string|min:3|max:2000', 'creation_key' => 'required|uuid']);
        return response()->json(['data' => $finance->recordCash($data, $request->user()->id)], 201);
    }

    public function fiscal(Request $request)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('fiscal.read');
        $data = $request->validate(['status' => 'nullable|in:draft,ready,submitted,accepted,rejected,void', 'page' => 'nullable|integer|min:1', 'id' => 'nullable|integer|min:1', 'kind'=>'nullable|in:retail_invoice,wholesale_invoice,sales_credit_note,professional_receipt']);
        $query = FiscalDocument::with(['customer:id,first_name,last_name', 'order:id,number'])->when($data['id'] ?? null, fn ($q, $v) => $q->whereKey($v))->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
        if (!empty($data['kind']) && empty($data['id'])) {
            $kind=$data['kind'];
            $query->where('document_type',FiscalDraftData::KINDS[$kind])->where(function ($q) use ($kind) {
                $q->where('payload->editor->kind',$kind);
                if ($kind !== 'wholesale_invoice') $q->orWhereNull('payload->editor->kind');
            });
        }
        return $query->orderByDesc('id')->paginate(30)->through(fn($row)=>FiscalDraftData::projection($row));
    }

    public function fiscalOptions(Request $request)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('fiscal.read');
        $data=$request->validate(['customer_id'=>'nullable|integer|min:1','order_id'=>'nullable|integer|min:1',
            'customer_search'=>'nullable|string|max:100','order_search'=>'nullable|string|max:100']);
        return ['data'=>FiscalDraftData::options($data)];
    }

    public function saveFiscal(Request $request, FinancialAdministration $finance, ?int $id = null)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('fiscal.write');
        $structured=$request->filled('payload.editor');
        $linked=$structured && $request->filled('order_id');
        $data = $request->validate(['customer_id' => 'nullable|integer|min:1', 'order_id' => 'nullable|integer|min:1', 'document_type' => 'required|in:invoice,receipt,credit_note', 'amount' => 'required|string|max:24', 'payload' => 'required|array', 'payload.lines' => $linked ? 'prohibited' : 'required|array|min:1|max:100', 'payload.lines.*.description' => 'required|string|max:400', 'payload.lines.*.amount' => $structured ? 'sometimes|string|max:24' : 'required|string|max:24', 'version' => $id ? 'required|integer|min:1' : 'prohibited',
            'creation_key'=>$id ? 'prohibited' : ($structured ? 'required|uuid' : 'prohibited'), ...FiscalDraftData::rules()]);
        $document = $finance->saveFiscal($data, $request->user()->id, $id);
        return response()->json(['data' => FiscalDraftData::projection($document)], $id ? 200 : 201);
    }

    public function finalizeFiscal(Request $request, FinancialAdministration $finance, int $id)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('fiscal.write');
        $data = $request->validate(['version' => 'required|integer|min:1']);
        return ['data' => FiscalDraftData::projection($finance->finalizeFiscal(FiscalDocument::findOrFail($id), $data['version'], $request->user()->id))];
    }

    public function submitFiscal(int $id)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('fiscal.submit');
        $document = FiscalDocument::findOrFail($id);
        abort_unless($document->status === 'ready', 409, 'Finalize the fiscal document before submission.');
        abort(409, 'Fiscal transmission is disabled until an approved Italian provider adapter is installed and activated.');
    }

    public function compliance(Request $request)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('compliance.read');
        $data = $request->validate(['area' => 'nullable|in:privacy,fiscal,security,retention,operations', 'page' => 'nullable|integer|min:1']);
        return ComplianceRegister::with('reviewer:id,name')->when($data['area'] ?? null, fn ($q, $v) => $q->where('area', $v))->orderBy('area')->orderBy('code')->paginate(50);
    }

    public function saveCompliance(Request $request, FinancialAdministration $finance, ?int $id = null)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('compliance.write');
        $data = $request->validate(['code' => 'required|string|max:80', 'area' => 'required|in:privacy,fiscal,security,retention,operations', 'title' => 'required|string|max:160', 'status' => 'required|in:not_started,in_progress,reviewed,approved,not_applicable', 'evidence' => 'nullable|string|max:4000', 'notes' => 'nullable|string|max:4000', 'version' => $id ? 'required|integer|min:1' : 'prohibited']);
        $record = $finance->saveCompliance($data, $request->user()->id, $id);
        return response()->json(['data' => $record], $id ? 200 : 201);
    }

    public function accountantExport(Request $request)
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.export');
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $shop = app(TenantContext::class)->membership()->shop;
        $rows = CashMovement::whereBetween('occurred_on', [$data['from'], $data['to']])->orderBy('occurred_on')->orderBy('id')->get();
        $escape = static fn (?string $value) => ($value !== null && preg_match('/^[=+@-]/', $value)) ? "'".$value : $value;
        return response()->streamDownload(function () use ($rows, $shop, $escape) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date', 'direction', 'kind', 'method', 'amount', 'reference', 'reason']);
            foreach ($rows as $row) fputcsv($out, [$row->occurred_on->format('Y-m-d'), $row->direction, $row->kind, $row->method, Money::decimal($row->amount_minor, $row->price_decimals), $escape($row->reference), $escape($row->reason)]);
            fclose($out);
        }, 'accountant-'.$data['from'].'-'.$data['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
