<?php

namespace Tests\Feature;

use App\Models\OperatorWorkstation;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Notifications\ResetAccountPassword;
use App\Services\OperatorAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperatorAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PASS = 'TestingPassword123!';
    private const PIN = '049015';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function member(Shop $shop, string $email, string $role, ?string $username = null, bool $verified = true, string $status = 'active'): ShopMembership
    {
        $user = User::factory()->create(['email' => $email, 'password' => self::PASS, 'email_verified_at' => $verified ? now() : null]);

        return ShopMembership::create([
            'user_id' => $user->id, 'shop_id' => $shop->id, 'role_id' => Role::where('name', $role)->value('id'),
            'status' => $status, 'operator_username' => $username, 'operator_first_name' => 'First',
            'operator_last_name' => 'Operator', 'operator_pin_hash' => OperatorAccess::pinHash(self::PIN),
        ]);
    }

    private function shop(): Shop
    {
        return Shop::factory()->create(['status' => 'active']);
    }

    private function login(ShopMembership $m): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => $m->user->email, 'password' => self::PASS])
            ->assertOk()->assertJsonPath('data.id', $m->user_id);
        Auth::forgetGuards();
    }

    private function trust(ShopMembership $owner): string
    {
        $this->login($owner);
        $q = $this->postJson('/api/v1/auth/operators/trust', ['password' => self::PASS])->assertOk();
        Auth::forgetGuards();

        return $q->json('data.operator_context');
    }

    public function test_read_responses_cannot_overwrite_the_rotated_shop_session_cookie(): void
    {
        $this->withCredentials();
        $cookie = config('session.cookie');
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertCookieMissing($cookie);
        $this->getJson('/api/v1/auth/csrf')->assertOk()->assertCookie($cookie);
        $s = $this->shop();
        $owner = $this->member($s, 'owner@example.test', 'owner');
        $staff = $this->member($s, 'staff@example.test', 'operator_sales');
        $this->postJson('/api/v1/auth/login', ['email' => $owner->user->email, 'password' => self::PASS])
            ->assertOk()->assertCookie($cookie);
        $this->withCookie($cookie, session()->getId());
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertCookieMissing($cookie);
        $this->getJson('/api/v1/customers')->assertOk()->assertCookieMissing($cookie);
        $context = $this->postJson('/api/v1/auth/operators/trust', ['password' => self::PASS])
            ->assertOk()->assertCookie($cookie)->json('data.operator_context');
        $oldId = session()->getId();
        $this->withCookie($cookie, $oldId);
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/csrf')->assertOk()->assertCookie($cookie);
        $this->getJson('/api/v1/auth/csrf', ['X-Operator-Context' => $context])
            ->assertOk()->assertCookieMissing($cookie)->assertJsonStructure(['token']);
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => '999999'],
            ['X-Operator-Context' => $context])->assertUnprocessable()->assertCookieMissing($cookie);
        $newContext = $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => self::PIN],
            ['X-Operator-Context' => $context])->assertOk()->assertCookie($cookie)->json('data.operator_context');
        $newId = session()->getId();
        $this->assertNotSame($oldId, $newId);
        // Test requests share a Store object; clear its in-memory data
        // so each simulated browser cookie loads only its persisted session.
        session()->flush();
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertCookieMissing($cookie);
        session()->flush();
        Auth::forgetGuards();
        $this->withCookie($cookie, $newId)->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('data.id', $staff->user_id)->assertCookieMissing($cookie);
        $this->postJson('/api/v1/customers', [
            'first_name' => 'Cookie', 'last_name' => 'Regression', 'email' => 'cookie@example.test',
            'creation_key' => (string) Str::uuid(),
        ], ['X-Operator-Context' => $newContext])->assertCreated()->assertCookieMissing($cookie);
        $this->postJson('/api/v1/auth/logout', [], ['X-Operator-Context' => $newContext])->assertNoContent()->assertCookie($cookie);
    }

    public function test_username_login_is_store_scoped_and_email_login_still_works(): void
    {
        $s = $this->shop();
        $other = $this->shop();
        $m = $this->member($s, 'staff@example.test', 'operator_sales', 'marco');
        $n = $this->member($other, 'other@example.test', 'operator_sales', 'marco');
        $this->postJson('/api/v1/auth/login', ['store_code' => OperatorAccess::code($s->id), 'username' => ' MARCO ', 'password' => self::PASS])
            ->assertOk()->assertJsonPath('data.id', $m->user_id)->assertJsonPath('data.shop.id', $s->id)
            ->assertJsonPath('data.operator_username', 'marco');
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['store_code' => OperatorAccess::code($other->id), 'username' => 'marco', 'password' => self::PASS])
            ->assertOk()->assertJsonPath('data.id', $n->user_id);
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        Auth::forgetGuards();
        $this->login($m);
    }

    public function test_switch_preserves_owner_on_failure_and_uses_new_permissions_and_attribution_on_success(): void
    {
        $s = $this->shop();
        $other = $this->shop();
        $owner = $this->member($s, 'owner@example.test', 'owner', 'owner');
        $staff = $this->member($s, 'staff@example.test', 'operator_sales', 'staff');
        $foreign = $this->member($other, 'foreign@example.test', 'operator_sales', 'foreign');
        $this->member($s, 'unverified@example.test', 'operator_sales', 'pending', false);
        $this->member($s, 'suspended@example.test', 'operator_sales', 'suspended', true, 'suspended');
        $this->login($owner);
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => self::PIN])->assertForbidden();
        $this->postJson('/api/v1/auth/operators/trust', ['password' => 'wrong'])->assertUnprocessable();
        $context = $this->postJson('/api/v1/auth/operators/trust', ['password' => self::PASS])->assertOk()->json('data.operator_context');
        Auth::forgetGuards();
        $headers = ['X-Operator-Context' => $context];
        $initialSessionId = session()->getId();
        $initialCsrf = $this->getJson('/api/v1/auth/csrf')->assertOk()->json('token');
        $this->getJson('/api/v1/auth/operators?search=first%20operator', $headers)
            ->assertOk()->assertJsonCount(1, 'data.employees');
        $this->getJson('/api/v1/auth/operators', $headers)->assertOk()->assertJsonCount(1, 'data.employees')
            ->assertJsonPath('data.employees.0.id', $staff->id)->assertJsonPath('data.employees.0.credential', 'pin')
            ->assertJsonMissingPath('data.employees.0.email');
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $foreign->id, 'credential' => self::PIN], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => '123456'], $headers)->assertUnprocessable();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id', $owner->user_id);
        $newContext = $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => self::PIN], $headers)
            ->assertOk()->assertJsonPath('data.id', $staff->user_id)->assertJsonPath('data.shop.id', $s->id)->json('data.operator_context');
        Auth::forgetGuards();
        $this->assertNotSame($context, $newContext);
        $this->assertNotSame($initialSessionId, session()->getId());
        $this->assertNotSame($initialCsrf, $this->getJson('/api/v1/auth/csrf')->assertOk()->json('token'));
        $this->getJson('/api/v1/customers', $headers)->assertConflict()->assertJsonPath('code', 'operator_context_changed');
        $this->postJson('/api/v1/customers', [], $headers)->assertConflict();
        $this->getJson('/api/v1/customers', ['X-Operator-Context' => $newContext])->assertOk();
        $this->getJson('/api/v1/employees', ['X-Operator-Context' => $newContext])->assertForbidden();
        $customerId = $this->postJson('/api/v1/customers', [
            'first_name' => 'Demo', 'last_name' => 'Customer', 'email' => 'customer@example.test',
            'creation_key' => (string) Str::uuid(),
        ], ['X-Operator-Context' => $newContext])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('audit_events', [
            'shop_id' => $s->id, 'actor_id' => $staff->user_id, 'actor_name' => $staff->operatorName(),
            'action' => 'customer.created', 'subject_type' => 'customer', 'subject_id' => $customerId,
        ]);
        $this->assertDatabaseHas('audit_events', ['shop_id' => $s->id, 'actor_id' => $owner->user_id, 'actor_name' => $owner->operatorName(),
            'action' => 'operator.switched', 'subject_id' => $staff->id, 'target_operator_name' => $staff->operatorName()]);
        $this->assertDatabaseMissing('audit_events', ['shop_id' => $other->id, 'action' => 'operator.switched']);
    }

    public function test_admin_target_requires_its_password_even_when_a_pin_is_set_and_expires(): void
    {
        $s = $this->shop();
        $owner = $this->member($s, 'owner@example.test', 'owner');
        $admin = $this->member($s, 'admin@example.test', 'operator_administrator');
        $targetPassword = 'TargetOperatorPassword123!';
        $admin->user->update(['password' => $targetPassword]);
        $context = $this->trust($owner);
        $headers = ['X-Operator-Context' => $context];
        $this->getJson('/api/v1/auth/operators', $headers)->assertOk()->assertJsonPath('data.employees.0.credential', 'password');
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $admin->id, 'credential' => self::PIN], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $admin->id, 'credential' => self::PASS], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $admin->id, 'credential' => $targetPassword], $headers)
            ->assertOk()->assertJsonPath('data.id', $admin->user_id);
        Auth::forgetGuards();
        OperatorWorkstation::query()->update(['expires_at' => now()->subSecond()]);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'operator_workstation_expired');
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_workstation_rate_limits_wrong_credentials_and_approver_revocation_ends_access(): void
    {
        $s = $this->shop();
        $owner = $this->member($s, 'owner@example.test', 'owner');
        $staff = $this->member($s, 'staff@example.test', 'operator_sales');
        $context = $this->trust($owner);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => '999999'], ['X-Operator-Context' => $context])->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/operators/switch', ['id' => $staff->id, 'credential' => self::PIN], ['X-Operator-Context' => $context])->assertStatus(429)->assertHeader('Retry-After');
        $owner->increment('version');
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'operator_workstation_expired');
    }

    public function test_employee_identity_invite_search_reset_pin_and_verified_email_reset(): void
    {
        $s = $this->shop();
        $owner = $this->member($s, 'owner@example.test', 'owner');
        $this->login($owner);
        $payload = ['first_name' => 'Ada', 'last_name' => 'Smith', 'username' => ' ada.s ', 'email' => 'ada@example.test',
            'role' => 'operator_sales', 'permission_overrides' => [], 'status' => 'active'];
        $q = $this->postJson('/api/v1/employees', $payload)->assertCreated()->assertJsonPath('data.name', 'Ada Smith')
            ->assertJsonPath('data.username', 'ada.s')->assertJsonPath('data.pin_set', false);
        $id = $q->json('data.id');
        $token = $q->json('invitation_token');
        $this->postJson('/api/v1/employees', [...$payload, 'email' => 'another@example.test'])->assertUnprocessable();
        $this->getJson('/api/v1/employees?role=operator_sales&status=invited&search=ada.s')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/accept-invitation', ['token' => $token, 'password' => self::PASS, 'password_confirmation' => self::PASS,
            'pin' => self::PIN, 'pin_confirmation' => self::PIN])->assertOk();
        $staff = ShopMembership::findOrFail($id);
        $this->assertTrue(Hash::check(OperatorAccess::pinMaterial(self::PIN), $staff->operator_pin_hash));
        $this->assertArrayNotHasKey('operator_pin_hash', $staff->toArray());
        $this->login($owner);
        $payload = ['version' => $staff->version, 'password' => self::PASS];
        $this->postJson("/api/v1/employees/{$id}/reset-password", $payload)->assertConflict();
        $staff->user->markEmailAsVerified();
        $reset = $this->postJson("/api/v1/employees/{$id}/reset-pin", $payload)->assertOk()->assertJsonPath('data.pin_set', false);
        $this->assertNull($staff->fresh()->operator_pin_hash);
        $this->postJson("/api/v1/employees/{$id}/reset-password", [...$payload, 'version' => $reset->json('data.version')])
            ->assertOk()->assertJsonPath('data.email_verified', true);
        Notification::assertSentTo($staff->user, ResetAccountPassword::class);
        $this->assertFalse(Hash::check(self::PASS, $staff->user->fresh()->password));
    }

    public function test_setting_pin_requires_the_operator_password_and_does_not_expose_the_pin(): void
    {
        $s = $this->shop();
        $staff = $this->member($s, 'staff@example.test', 'operator_sales');
        $this->login($staff);
        $data = ['pin' => '001193', 'pin_confirmation' => '001193', 'password' => 'wrong'];
        $this->putJson('/api/v1/auth/operators/pin', $data)->assertUnprocessable();
        $q = $this->putJson('/api/v1/auth/operators/pin', [...$data, 'password' => self::PASS])->assertOk()->assertJsonPath('data.pin_set', true);
        $this->assertStringNotContainsString('001193', $q->getContent());
        $this->assertTrue(Hash::check(OperatorAccess::pinMaterial('001193'), $staff->fresh()->operator_pin_hash));
    }
}

