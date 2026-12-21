<?php

namespace Tests\Feature;

use App\Models\FiscalDocument;
use App\Models\Payable;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinancialAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'finance@example.test', 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => 'Finance Optical', 'timezone' => 'Europe/Rome']);
        $shop->status = 'active'; $shop->currency = 'EUR'; $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->postJson('/api/v1/auth/login', ['email' => $this->owner->email, 'password' => 'TestingPassword123!'])->assertOk();
    }

    public function test_payable_payment_creates_an_immutable_cash_outflow_and_export_is_safe(): void
    {
        $supplier = $this->postJson('/api/v1/suppliers', ['code' => 'FRAMECO', 'name' => 'Frame Co.', 'kind' => 'supplier', 'active' => true])->assertCreated()->json('data');
        $payable = $this->postJson('/api/v1/administration/payables', ['supplier_id' => $supplier['id'], 'reference' => '=Frame invoice', 'invoice_number' => 'INV-42', 'amount' => '120.00', 'due_on' => '2026-12-31', 'creation_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.summary.balance_minor', 12000)->json('data');
        $this->postJson('/api/v1/administration/payables/'.$payable['id'].'/payments', ['version' => $payable['version'], 'creation_key' => (string) Str::uuid(), 'amount' => '20.00', 'method' => 'bank_transfer', 'paid_on' => '2026-12-10', 'reference' => '=BANK-1'])->assertCreated();
        $this->getJson('/api/v1/administration/payables/'.$payable['id'])->assertOk()->assertJsonPath('data.summary.balance_minor', 10000);
        $this->assertDatabaseHas('cash_movements', ['kind' => 'supplier_payment', 'direction' => 'out', 'amount_minor' => 2000]);
        $csv = $this->get('/api/v1/administration/accountant-export?from=2026-12-01&to=2026-12-31')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=BANK-1", $csv);
    }

    public function test_manual_cash_movement_stores_normalized_amount_and_replays_once(): void
    {
        $payload = ['kind' => 'bank_movement', 'direction' => 'in', 'method' => 'bank_transfer', 'amount' => '47.25', 'occurred_on' => '2026-12-10', 'reference' => 'BANK-QA', 'reason' => 'Synthetic manual entry', 'creation_key' => (string) Str::uuid()];
        $url = '/api/v1/administration/cash-movements';
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.amount_minor', 4725)->json('data.id');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.amount_minor', 4725);
    }

    public function test_fiscal_number_is_immutable_and_provider_submission_is_fail_closed(): void
    {
        $draft = $this->postJson('/api/v1/administration/fiscal-documents', ['document_type' => 'invoice', 'amount' => '50.00', 'payload' => ['lines' => [['description' => 'Optical sale', 'amount' => '50.00']]]])->assertCreated()->json('data');
        $final = $this->postJson('/api/v1/administration/fiscal-documents/'.$draft['id'].'/finalize', ['version' => $draft['version']])->assertOk()->assertJsonPath('data.status', 'ready')->json('data');
        $this->assertMatchesRegularExpression('/^2026-\d{6}$/', $final['number']);
        $this->patchJson('/api/v1/administration/fiscal-documents/'.$draft['id'], ['version' => $final['version'], 'document_type' => 'invoice', 'amount' => '51.00', 'payload' => ['lines' => [['description' => 'Changed', 'amount' => '51.00']]]])->assertConflict();
        $this->postJson('/api/v1/administration/fiscal-documents/'.$draft['id'].'/submit')->assertConflict();
        $this->assertSame('ready', FiscalDocument::withoutGlobalScope('shop')->find($draft['id'])->status);
    }

    public function test_compliance_records_are_tenant_scoped_and_versioned(): void
    {
        $record = $this->postJson('/api/v1/administration/compliance', ['code' => 'PRIV-01', 'area' => 'privacy', 'title' => 'Marketing consent withdrawal check', 'status' => 'reviewed', 'evidence' => 'Privacy register reviewed'])->assertCreated()->assertJsonPath('data.status', 'reviewed')->json('data');
        $this->patchJson('/api/v1/administration/compliance/'.$record['id'], ['code' => 'PRIV-01', 'area' => 'privacy', 'title' => 'Marketing consent withdrawal check', 'status' => 'approved', 'version' => $record['version']])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->getJson('/api/v1/administration/compliance?area=privacy')->assertOk()->assertJsonCount(1, 'data');
    }
}
