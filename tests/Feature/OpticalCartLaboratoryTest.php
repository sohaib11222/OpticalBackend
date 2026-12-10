<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OpticalCartLaboratoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private int $customer;
    private int $frame;
    private int $lens;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'cart@example.test', 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => 'Cart optical']); $shop->status = 'active'; $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $this->owner->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $this->owner->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
        $this->patchJson('/api/v1/shop/settings', ['name' => 'Cart optical', 'currency' => 'EUR', 'stock_location' => 'Main', 'settings_version' => 1, 'notification_preferences' => ['orders' => true, 'stock' => true, 'imports' => true, 'agenda' => true]])->assertOk();
        $category = $this->postJson('/api/v1/product-categories', ['name' => 'Optical', 'status' => 'active'])->assertCreated()->json('data.id');
        $this->frame = $this->product($category, 'FRAME-1', 'Frame', '125.00', 2);
        $this->lens = $this->product($category, 'LENS-1', 'Lens', '50.00', 4);
        $this->customer = $this->postJson('/api/v1/customers', ['first_name' => 'Cart', 'last_name' => 'Customer', 'email' => 'cart.customer@example.test', 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    }

    private function product(int $category, string $sku, string $name, string $price, int $stock): int
    {
        $id = $this->postJson('/api/v1/products', ['name' => $name, 'sku' => $sku, 'brand' => 'Optical', 'model' => $sku, 'color' => 'Black', 'description' => $name, 'category_id' => $category, 'price' => $price, 'low_stock_threshold' => 1, 'initial_quantity' => $stock, 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        DB::table('products')->where('id', $id)->update(['status' => 'active']);
        return $id;
    }

    private function action(array $row, string $action, array $more = []): array
    {
        return ['version' => $row['version'], 'creation_key' => (string) Str::uuid(), ...$more];
    }

    public function test_optical_cart_calculates_discount_and_generates_a_laboratory_job_that_delivers_the_sale(): void
    {
        $service = $this->postJson('/api/v1/optical-services', ['code' => 'BLUE_FILTER', 'name' => 'Blue-light filter', 'category' => 'laboratory', 'price' => '15.50', 'active' => true])->assertCreated()->assertJsonPath('data.price_minor', 1550)->json('data');
        $this->patchJson('/api/v1/optical-services/'.$service['id'], ['code' => 'BLUE_FILTER', 'name' => 'Premium blue-light filter', 'category' => 'laboratory', 'price' => '17.00', 'active' => false, 'version' => $service['version']])->assertOk()->assertJsonPath('data.active', false);
        $this->getJson('/api/v1/optical-services?active=0')->assertOk()->assertJsonCount(1, 'data');
        $order = $this->postJson('/api/v1/orders', [
            'customer_id' => $this->customer,
            'intended_uses' => ['progressive', 'occupational'],
            'discount_percent' => '10.00',
            'notes' => 'Patient requires blue-light finish.',
            'creation_key' => (string) Str::uuid(),
            'items' => [
                ['line_type' => 'product', 'slot' => 'frame', 'product_id' => $this->frame, 'quantity' => 1],
                ['line_type' => 'product', 'slot' => 'lens_od', 'product_id' => $this->lens, 'quantity' => 1],
                ['line_type' => 'product', 'slot' => 'lens_os', 'product_id' => $this->lens, 'quantity' => 1],
                ['line_type' => 'service', 'slot' => 'laboratory', 'service_code' => 'MOUNT', 'name' => 'Mounting', 'unit_price' => '20.00', 'quantity' => 1],
                ['line_type' => 'service', 'slot' => 'additional', 'service_code' => 'TINT', 'name' => 'Tinting', 'unit_price' => '10.00', 'quantity' => 1],
            ],
        ])->assertCreated()->assertJsonPath('data.subtotal_minor', 25500)->assertJsonPath('data.discount_minor', 2550)->assertJsonPath('data.total_minor', 22950)->assertJsonCount(5, 'data.items')->json('data');

        $checkout = $this->postJson('/api/v1/orders/'.$order['id'].'/checkout', [
            'version' => $order['version'],
            'order_creation_key' => (string) Str::uuid(),
            'receivable_creation_key' => (string) Str::uuid(),
            'deposit_creation_key' => (string) Str::uuid(),
            'deposit' => '50.00',
            'deposit_method' => 'card',
            'deposit_paid_on' => now()->toDateString(),
            'reference' => 'Optical sale deposit',
            'due_on' => now()->addDays(14)->toDateString(),
        ])->assertOk()->assertJsonPath('data.order.status', 'confirmed')->assertJsonPath('data.receivable.paid_minor', 5000)->assertJsonPath('data.receivable.balance_minor', 17950)->json('data');
        $order = $checkout['order'];
        $job = $this->getJson('/api/v1/laboratory-jobs?customer_id='.$this->customer)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'ordered')->json('data.0');
        $this->assertDatabaseHas('laboratory_jobs', ['order_id' => $order['id'], 'customer_id' => $this->customer, 'number' => 'LAB-000001']);
        $this->getJson('/api/v1/products/'.$this->lens)->assertJsonPath('data.balance.reserved', 2);

        $job = $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/start', $this->action($job, 'start'))->assertOk()->assertJsonPath('data.status', 'in_progress')->json('data');
        $job = $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/quality_check', $this->action($job, 'quality_check'))->assertOk()->assertJsonPath('data.status', 'quality_control')->json('data');
        $job = $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/mark_ready', $this->action($job, 'mark_ready'))->assertOk()->assertJsonPath('data.status', 'ready')->json('data');
        $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/notify-ready')->assertCreated()->assertJsonPath('data.purpose', 'service')->assertJsonPath('data.customer_id', $this->customer);
        $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/notify-ready')->assertCreated()->assertJsonPath('data.customer_id', $this->customer);
        $this->assertDatabaseCount('customer_messages', 1);
        $this->postJson('/api/v1/laboratory-jobs/'.$job['id'].'/deliver', $this->action($job, 'deliver'))->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.order.status', 'fulfilled');
        $this->getJson('/api/v1/products/'.$this->lens)->assertJsonPath('data.balance.on_hand', 2)->assertJsonPath('data.balance.reserved', 0);
        $this->assertDatabaseHas('sale_entries', ['order_id' => $order['id'], 'amount_minor' => 22950, 'kind' => 'sale']);
    }
}
