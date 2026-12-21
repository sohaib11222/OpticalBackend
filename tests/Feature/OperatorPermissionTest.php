<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Services\AccessCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class OperatorPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $role, array $overrides = []): ShopMembership
    {
        $shop = Shop::create(['name' => fake()->company()]);
        $shop->forceFill(['status' => 'active'])->save();
        $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'TestingPassword123!']);

        return ShopMembership::create([
            'shop_id' => $shop->id,
            'user_id' => $user->id,
            'role_id' => Role::where('name', $role)->firstOrFail()->id,
            'permission_overrides' => $overrides,
            'status' => 'active',
        ]);
    }

    private function login(ShopMembership $membership): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'email' => $membership->user->email,
            'password' => 'TestingPassword123!',
        ])->assertOk();
        Auth::forgetGuards();
    }

    public function test_eight_assignable_operator_presets_exist_without_widening_legacy_roles(): void
    {
        $this->assertCount(8, AccessCatalog::operatorPresets());
        $this->assertCount(8, Role::whereIn('name', array_keys(AccessCatalog::operatorPresets()))->get());
        $this->assertArrayNotHasKey('owner', AccessCatalog::presets());
        $this->assertArrayNotHasKey('system_admin', AccessCatalog::presets());
        $this->assertSame(
            AccessCatalog::legacyPresets()['salesperson'],
            Role::where('name', 'salesperson')->firstOrFail()->permissions()->pluck('name')->sortBy(fn ($v) => array_search($v, AccessCatalog::legacyPresets()['salesperson'], true))->values()->all(),
        );

        $sales = $this->member('operator_sales');
        $this->assertTrue($sales->can('orders.create'));
        $this->assertTrue($sales->can('products.read'));
        foreach (['financial.cost', 'financial.margin', 'financial.accounting', 'financial.turnover', 'sales.reverse', 'orders.archive'] as $permission) {
            $this->assertFalse($sales->can($permission), $permission);
        }
        $administrator = $this->member('operator_administrator');
        $this->assertTrue($administrator->can('employees.manage'));
        $this->assertFalse($administrator->can('platform.view'));
        $this->assertFalse($administrator->can('shops.workspace'));
    }

    public function test_procurement_cancellation_and_warehouse_location_have_independent_checks(): void
    {
        $membership = $this->member('operator_warehouse', ['stock.location_create' => false]);
        $this->login($membership);
        $this->postJson('/api/v1/stock-locations', [])->assertForbidden();
        $this->postJson('/api/v1/purchase-orders/1/transition', ['action' => 'cancel'])->assertForbidden();
        // Allowed action reaches normal validations, not an authorization failure.
        $this->postJson('/api/v1/purchase-orders/1/receive', [])->assertUnprocessable();
        $this->postJson('/api/v1/stock-transfers', [])->assertUnprocessable();
    }

    public function test_cashier_can_record_but_cannot_void_and_can_explicitly_be_denied_receivable_creation(): void
    {
        $this->login($this->member('operator_cashier', ['payments.create' => false]));
        $this->postJson('/api/v1/receivables', [])->assertForbidden();
        $this->postJson('/api/v1/receivables/1/void', [])->assertForbidden();
        $this->postJson('/api/v1/receivables/1/payments', [])->assertUnprocessable();
    }

    public function test_legacy_warehouse_keeps_existing_location_access_and_respects_explicit_deny(): void
    {
        $membership = $this->member('warehouse');
        $this->assertTrue($membership->can('stock.location_create'));
        $this->assertTrue($membership->can('financial.cost'));
        $this->login($membership);
        $this->postJson('/api/v1/stock-locations', [])->assertUnprocessable();
        $membership->update(['permission_overrides' => ['stock.location_create' => false]]);
        $this->assertFalse($membership->fresh()->can('stock.location_create'));
        $this->postJson('/api/v1/stock-locations', [])->assertForbidden();
    }

    public function test_lab_operator_can_work_on_a_job_without_unrelated_sales_or_customer_details(): void
    {
        $owner = $this->member('owner');
        $this->login($owner);
        $this->patchJson('/api/v1/shop/settings', [
            'name' => $owner->shop->name, 'currency' => 'EUR', 'stock_location' => 'Main', 'settings_version' => 1,
            'notification_preferences' => ['orders' => true, 'stock' => true, 'imports' => true, 'agenda' => true],
        ])->assertOk();
        $customer = $this->postJson('/api/v1/customers', [
            'first_name' => 'Sample', 'last_name' => 'Lab', 'email' => 'sample@example.test', 'creation_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertCreated()->json('data.id');
        $order = $this->postJson('/api/v1/orders', [
            'customer_id' => $customer,
            'intended_uses' => ['progressive'],
            'creation_key' => (string) \Illuminate\Support\Str::uuid(),
            'items' => [['line_type' => 'service', 'slot' => 'laboratory', 'name' => 'Mounting', 'unit_price' => '20.00', 'quantity' => 1]],
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/orders/'.$order['id'].'/confirm', [
            'version' => $order['version'], 'creation_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertOk();
        $job = $this->getJson('/api/v1/laboratory-jobs')->assertOk()->json('data.0.id');

        $operator = $this->member('operator_laboratory');
        $operator->update(['shop_id' => $owner->shop_id]);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->login($operator);
        $this->getJson('/api/v1/orders/'.$order['id'])->assertForbidden();
        $this->getJson('/api/v1/customers/'.$customer)->assertForbidden();
        $this->getJson('/api/v1/laboratory-jobs/'.$job)->assertOk()
            ->assertJsonPath('data.customer.first_name', 'Sample')
            ->assertJsonMissingPath('data.customer.email')->assertJsonMissingPath('data.order.total_minor');
        $this->postJson('/api/v1/laboratory-jobs/'.$job.'/cancel', [])->assertForbidden();
        $this->postJson('/api/v1/laboratory-jobs/'.$job.'/start', [
            'version' => 1, 'creation_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonMissingPath('data.order.total_minor');
    }

}

