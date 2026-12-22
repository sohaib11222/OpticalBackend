<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerBillingSyncTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => $email]);
        $shop->status = 'active';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id')]);

        return $user;
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function details(array $extra = []): array
    {
        return array_merge(['first_name' => 'Synthetic', 'last_name' => 'Billing', 'street_address' => 'Via Uno 1', 'city' => 'Roma', 'postal_code' => '00100'], $extra);
    }

    public function test_billing_overrides_preserve_explicitly_cleared_fields_and_legacy_updates(): void
    {
        $this->login($this->owner('billing@example.test'));
        $id = $this->postJson('/api/v1/customers', $this->details([
            'creation_key' => (string) Str::uuid(), 'billing_street_address' => null, 'billing_city' => 'Milano',
            'billing_sync_overrides' => ['billing_street_address', 'billing_city'],
        ]))->assertCreated()->assertJsonPath('data.billing_sync_overrides', ['billing_city', 'billing_street_address'])->assertJsonPath('data.billing_street_address', null)->json('data.id');
        $this->getJson('/api/v1/customers/'.$id)
            ->assertOk()->assertJsonPath('data.billing_street_address', null)->assertJsonPath('data.billing_city', 'Milano')
            ->assertJsonPath('data.billing_sync_overrides', ['billing_city', 'billing_street_address']);

        // Old API consumers do not know the override list. Updating only
        // profile data must preserve both billing values and metadata.
        $this->patchJson('/api/v1/customers/'.$id, $this->details(['version' => 1, 'street_address' => 'Via Due 2']))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.street_address', 'Via Due 2')
            ->assertJsonPath('data.billing_street_address', null)->assertJsonPath('data.billing_city', 'Milano')
            ->assertJsonPath('data.billing_sync_overrides', ['billing_city', 'billing_street_address']);

        // A reset to synchronization is explicit and does not recalculate
        // address values server-side: the same profile request supplies them.
        $this->patchJson('/api/v1/customers/'.$id, $this->details([
            'version' => 2, 'street_address' => 'Via Due 2', 'billing_street_address' => 'Via Due 2',
            'billing_city' => 'Roma', 'billing_sync_overrides' => [],
        ]))->assertOk()->assertJsonPath('data.billing_sync_overrides', [])->assertJsonPath('data.billing_street_address', 'Via Due 2');
        $this->getJson('/api/v1/customers/'.$id)->assertOk()->assertJsonPath('data.billing_sync_overrides', [])->assertJsonPath('data.billing_city', 'Roma');
        $changes = $this->getJson('/api/v1/customers/'.$id.'/history')->assertOk()->json('data.0.changed_fields');
        $this->assertContains('billing_sync_overrides', $changes);
    }

    public function test_legacy_null_and_order_independent_create_idempotency(): void
    {
        $this->login($this->owner('billing-idempotency@example.test'));
        $legacy = $this->details(['creation_key' => (string) Str::uuid()]);
        $id = $this->postJson('/api/v1/customers', $legacy)->assertCreated()->assertJsonPath('data.billing_sync_overrides', null)->json('data.id');
        $this->postJson('/api/v1/customers', $legacy)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.billing_sync_overrides', null);

        $d = $this->details(['creation_key' => (string) Str::uuid(), 'billing_sync_overrides' => ['billing_postal_code', 'billing_city']]);
        $new = $this->postJson('/api/v1/customers', $d)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/customers', array_replace($d, ['billing_sync_overrides' => ['billing_city', 'billing_postal_code']]))
            ->assertOk()->assertJsonPath('data.id', $new);
        $this->postJson('/api/v1/customers', array_replace($d, ['billing_sync_overrides' => []]))->assertConflict();
        $this->assertDatabaseCount('customers', 2);
    }

    public function test_override_validation_and_tenant_isolation(): void
    {
        $a = $this->owner('billing-a@example.test');
        $b = $this->owner('billing-b@example.test');
        $this->login($a);
        $d = $this->details(['creation_key' => (string) Str::uuid()]);
        foreach ([null, 'billing_city', ['city'], ['billing_city', 'billing_city'], ['custom' => 'billing_city']] as $bad) {
            $this->postJson('/api/v1/customers', array_replace($d, ['billing_sync_overrides' => $bad]))->assertUnprocessable();
        }
        $id = $this->postJson('/api/v1/customers', array_replace($d, ['billing_sync_overrides' => ['billing_city']]))->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/customers/'.$id, $this->details(['version' => 0, 'billing_sync_overrides' => []]))->assertUnprocessable();
        $this->login($b);
        $this->getJson('/api/v1/customers/'.$id)->assertNotFound();
        $this->patchJson('/api/v1/customers/'.$id, $this->details(['version' => 1, 'billing_sync_overrides' => []]))->assertNotFound();
        $this->login($a);
        $this->getJson('/api/v1/customers/'.$id)->assertOk()->assertJsonPath('data.billing_sync_overrides', ['billing_city'])->assertJsonPath('data.version', 1);
    }
}
