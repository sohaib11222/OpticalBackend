<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Models\VistaConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnalyticsMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create(['email' => 'analytics@example.test', 'password' => 'TestingPassword123!']);
        $this->shop = new Shop(['name' => 'Analytics Optical', 'timezone' => 'Europe/Rome']); $this->shop->status = 'active'; $this->shop->currency = 'EUR'; $this->shop->save();
        ShopMembership::create(['shop_id' => $this->shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        DB::table('vista_connections')->insert(['shop_id' => $this->shop->id, 'provider' => 'vista', 'subject' => 'seller-analytics', 'store_id' => 'store-analytics', 'store_name' => 'Marketplace shop', 'user_id' => $user->id, 'access_token' => 'test', 'expires_at' => now()->addDay(), 'status' => 'connected', 'inventory_mode' => 'allocated', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_analytics_returns_empty_but_reconciled_read_models_and_vista_sync_is_guarded(): void
    {
        $this->getJson('/api/v1/reports/analytics?from=2026-12-01&to=2026-12-10')->assertOk()->assertJsonPath('products.0', null)->assertJsonPath('inventory.0', null);
        $this->getJson('/api/v1/integrations/vista/inventory-health')->assertOk()->assertJsonPath('data.mode', 'allocated')->assertJsonPath('data.synchronization_available', false);
        $this->postJson('/api/v1/integrations/vista/reconcile-inventory')->assertOk()->assertJsonPath('data.mode', 'allocated');
        $this->patchJson('/api/v1/integrations/vista/inventory-mode', ['mode' => 'synchronized'])->assertConflict();
        $this->patchJson('/api/v1/integrations/vista/inventory-mode', ['mode' => 'allocated'])->assertOk()->assertJsonPath('data.inventory_mode', 'allocated');
    }
}
