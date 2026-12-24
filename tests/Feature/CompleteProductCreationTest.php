<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Services\Files\FileScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompleteProductCreationTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/v1/products/complete';
    private Shop $shop;
    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('private');
        $this->scanner([true, true, true, true, true, true]);
        $this->shop = $this->owner('complete-owner@example.test');
        $this->category = $this->postJson('/api/v1/product-categories', ['name' => 'Complete Frames', 'status' => 'active'])->assertCreated()->json('data.id');
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function owner(string $email): Shop
    {
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now(), 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => $email, 'timezone' => 'Europe/Rome']);
        $shop->status = 'active';
        $shop->currency = 'EUR';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id'), 'status' => 'active']);
        $this->login($user);

        return $shop;
    }

    private function scanner(array $responses): void
    {
        $this->app->instance(FileScanner::class, new class($responses) implements FileScanner
        {
            public function __construct(private array $responses) {}

            public function scan($stream): bool
            {
                $response = array_shift($this->responses);
                if (! is_bool($response)) {
                    throw new \RuntimeException('Synthetic scanner unavailable');
                }

                return $response;
            }
        });
    }

    private function data(array $extra = []): array
    {
        return array_replace([
            'name' => 'Complete frame', 'sku' => 'COMPLETE-FRAME', 'brand' => 'Reference', 'model' => 'One',
            'color' => 'Blue', 'description' => 'Two photo frame', 'category_id' => $this->category,
            'warehouse_category' => 'optical_frames', 'warehouse_attributes' => ['frame_size' => '52'],
            'price' => '120.45', 'sale_price' => '', 'vat_rate' => '', 'warranty_months' => null,
            'low_stock_threshold' => 0, 'initial_quantity' => 0,
            'creation_key' => (string) Str::uuid(),
        ], $extra);
    }

    private function photo(string $name, int $width = 60): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, 60);
    }

    private function complete(array $data, array $photos)
    {
        return $this->post($this->url, ['details' => json_encode($data, JSON_THROW_ON_ERROR)] + $photos, ['Accept' => 'application/json']);
    }

    private function noPartialCreation(): void
    {
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_images', 0);
        $this->assertDatabaseCount('stock_balances', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_complete_product_saves_clean_photos_once_and_receipt_is_the_only_stock_movement(): void
    {
        // Even when ordinary image processing is queued, this explicit atomic
        // creation waits for safety processing and returns a ready product.
        config(['documents.product_images_sync' => false]);
        $data = $this->data();
        $front = $this->photo('front.png');
        $side = $this->photo('side.jpg', 80);
        $p = $this->complete($data, ['front_photo' => $front, 'side_photo' => $side])
            ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.balance.on_hand', 0)
            ->assertJsonPath('data.warehouse_attributes.frame_size', '52')->assertJsonPath('data.price_minor', 12045)
            ->assertJsonCount(2, 'data.images')->json('data');
        $this->assertNotNull($p['front_image_id']);
        $this->assertNotNull($p['side_image_id']);
        $this->assertSame($p['front_image_id'], $p['primary_image_id']);
        $this->assertNotSame($p['front_image_id'], $p['side_image_id']);
        foreach ($p['images'] as $image) {
            $this->assertSame('clean', $image['scan_status']);
            $this->assertArrayNotHasKey('storage_key', $image);
            $this->get('/api/v1/catalog-images/'.$image['id'])->assertOk();
            $record = ProductImage::withoutGlobalScopes()->findOrFail($image['id']);
            Storage::disk('private')->assertExists([$record->storage_key, $record->display_key]);
        }
        $this->assertCount(4, Storage::disk('private')->allFiles());
        $this->complete($data, ['front_photo' => $front, 'side_photo' => $side])->assertOk()->assertJsonPath('data.id', $p['id']);
        $this->complete($data, ['front_photo' => $this->photo('different.png', 90), 'side_photo' => $side])->assertConflict();
        $this->complete(array_replace($data, ['name' => 'Changed product']), ['front_photo' => $front, 'side_photo' => $side])->assertConflict();
        $this->complete($data, ['front_photo' => $front])->assertConflict();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_images', 2);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertCount(4, Storage::disk('private')->allFiles());
        $this->getJson('/api/v1/products?status=active&search=COMPLETE-FRAME')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products/'.$p['id'])->assertOk()->assertJsonPath('data.front_image_id', $p['front_image_id'])
            ->assertJsonPath('data.side_image_id', $p['side_image_id']);
        $location = $this->getJson('/api/v1/stock-locations')->assertOk()->json('data.0.id');
        $options = $this->getJson('/api/v1/warehouse/stock-entries/options?location_id='.$location.'&search=COMPLETE-FRAME')->assertOk();
        $options->assertJsonPath('data.products.0.id', $p['id'])->assertJsonPath('data.products.0.on_hand', 0);
        $entry = $this->postJson('/api/v1/warehouse/stock-entries', [
            'entry_date' => '2026-01-02', 'location_id' => $location, 'reason' => 'Manual opening stock',
            'creation_key' => (string) Str::uuid(), 'lines' => [['product_id' => $p['id'], 'quantity' => 3]],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->assertDatabaseCount('stock_movements', 0);
        $confirmation = ['version' => $entry['version'], 'creation_key' => (string) Str::uuid()];
        $confirm = '/api/v1/warehouse/stock-entries/'.$entry['id'].'/confirm';
        $this->postJson($confirm, $confirmation)->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.lines.0.on_hand', 3);
        $this->postJson($confirm, $confirmation)->assertOk();
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $p['id'], 'on_hand' => 3]);
        $this->assertDatabaseHas('audit_events', ['action' => 'product.active', 'subject_id' => $p['id']]);
    }

    public function test_complete_product_validation_and_rejected_second_photo_rollback_entire_attempt(): void
    {
        $data = $this->data();
        $this->complete($data, [])->assertUnprocessable()->assertJsonValidationErrors('front_photo');
        $this->complete(array_replace($data, ['description' => '  ']), ['front_photo' => $this->photo('front.png')])->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->complete(array_replace($data, ['initial_quantity' => 3]), ['front_photo' => $this->photo('front.png')])->assertUnprocessable()->assertJsonValidationErrors('initial_quantity');
        $this->complete(array_replace($data, ['shop_id' => $this->shop->id]), ['front_photo' => $this->photo('front.png')])->assertUnprocessable()->assertJsonValidationErrors('shop_id');
        $this->complete($data, ['front_photo' => UploadedFile::fake()->createWithContent('not-photo.png', '<script>not an image</script>')])->assertUnprocessable()->assertJsonValidationErrors('front_photo');
        $this->noPartialCreation();

        // First photo finishes scanning and display normalization. Rejection of
        // the second must remove both rows and every source/display object.
        $this->scanner([true, false]);
        $this->complete($data, ['front_photo' => $this->photo('front.png'), 'side_photo' => $this->photo('side.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors('side_photo');
        $this->noPartialCreation();
        $this->scanner([true]);
        $this->complete($data, ['front_photo' => $this->photo('front.png'), 'side_photo' => UploadedFile::fake()->createWithContent('not-photo.gif', 'invalid')])
            ->assertUnprocessable()->assertJsonValidationErrors('side_photo');
        $this->noPartialCreation();

        // A scanner outage must likewise leave nothing persisted, and retry
        // with the original creation key must be possible.
        $this->scanner([null]);
        $this->complete($data, ['front_photo' => $this->photo('front.png')])->assertStatus(503);
        $this->noPartialCreation();
        $this->scanner([true]);
        $this->complete($data, ['front_photo' => $this->photo('front.png')])
            ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonCount(1, 'data.images')
            ->assertJsonPath('data.side_image_id', null);
        $this->assertCount(2, Storage::disk('private')->allFiles());
    }

    public function test_complete_product_rolls_back_when_processed_display_storage_fails(): void
    {
        $disk = Storage::disk('private');
        $proxy = \Mockery::mock($disk);
        $proxy->shouldReceive('put')
            ->withArgs(fn ($key, $contents) => str_contains($key, '/catalog/source/'))
            ->andReturnUsing(fn ($key, $contents) => $disk->put($key, $contents));
        $proxy->shouldReceive('put')
            ->withArgs(fn ($key, $contents) => str_contains($key, '/catalog/display/'))
            ->andReturn(false);
        Storage::shouldReceive('disk')->with('private')->andReturn($proxy);
        $this->complete($this->data(), ['front_photo' => $this->photo('front.png')])->assertStatus(503);
        $this->noPartialCreation();
    }

    public function test_duplicate_and_legacy_drafts_are_preserved_and_foreign_ids_cannot_be_used(): void
    {
        $data = $this->data(['barcode' => '8053672044577']);
        $old = $this->postJson('/api/v1/products', $data)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->complete($data, ['front_photo' => $this->photo('front.png')])->assertConflict();
        $this->complete(array_replace($data, ['barcode' => null, 'creation_key' => (string) Str::uuid()]), ['front_photo' => $this->photo('front.png')])->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->complete(array_replace($data, ['sku' => 'ANOTHER', 'creation_key' => (string) Str::uuid()]), ['front_photo' => $this->photo('front.png')])->assertUnprocessable()->assertJsonValidationErrors('barcode');
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_images', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame('draft', Product::withoutGlobalScopes()->findOrFail($old['id'])->status);
        $other = $this->owner('complete-other@example.test');
        $this->complete($data, ['front_photo' => $this->photo('front.png')])->assertNotFound();
        $this->getJson('/api/v1/products/'.$old['id'])->assertNotFound();
        $category = $this->postJson('/api/v1/product-categories', ['name' => 'Other Frames', 'status' => 'active'])->assertCreated()->json('data.id');
        $p = $this->complete(array_replace($data, ['category_id' => $category]), ['front_photo' => $this->photo('front.png')])
            ->assertCreated()->assertJsonPath('data.status', 'active')->json('data');
        $this->assertNotSame($old['id'], $p['id']);
        $this->assertSame($other->id, $p['shop_id']);
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('product_images', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_managed_workspace_complete_creation_preserves_scope_and_actual_admin_audit(): void
    {
        $admin = User::factory()->create(['account_type' => 'admin', 'password' => 'TestingPassword123!', 'email_verified_at' => now()]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/admin/auth/login', ['email' => $admin->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
        $this->url = '/api/v1/admin/shops/'.$this->shop->id.'/workspace/products/complete';
        $p = $this->complete($this->data(), ['front_photo' => $this->photo('managed.png')])
            ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.shop_id', $this->shop->id)->json('data');
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id, 'shop_id' => $this->shop->id, 'action' => 'product.active', 'subject_id' => $p['id']]);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id, 'shop_id' => $this->shop->id, 'action' => 'admin.workspace.write']);
        $other = Shop::forceCreate(['name' => 'Foreign shop', 'currency' => 'EUR', 'status' => 'active']);
        $this->url = '/api/v1/admin/shops/'.$other->id.'/workspace/products/complete';
        $this->complete($this->data(), ['front_photo' => $this->photo('foreign.png')])->assertNotFound();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_images', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_complete_product_requires_create_upload_and_activation_permissions_with_old_drafts_still_allowed(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'TestingPassword123!']);
        $membership = ShopMembership::create([
            'shop_id' => $this->shop->id, 'user_id' => $user->id,
            'role_id' => Role::where('name', 'operator_warehouse')->value('id'),
            'permission_overrides' => ['products.read' => true, 'products.write' => true, 'products.create' => true, 'products.edit' => true, 'products.archive' => false],
            'status' => 'active',
        ]);
        $this->login($user);
        $this->complete($this->data(), ['front_photo' => $this->photo('front.png')])->assertForbidden();
        $this->noPartialCreation();
        $membership->update(['permission_overrides' => ['products.read' => true, 'products.write' => true, 'products.create' => true, 'products.edit' => false, 'products.archive' => true]]);
        $this->complete($this->data(), ['front_photo' => $this->photo('front.png')])->assertForbidden();
        $this->noPartialCreation();
        $this->postJson('/api/v1/products', $this->data())->assertCreated()->assertJsonPath('data.status', 'draft');
        $membership->update(['permission_overrides' => ['products.read' => true, 'products.write' => true, 'products.create' => false, 'products.edit' => true, 'products.archive' => true]]);
        $this->complete($this->data(['sku' => 'NEW']), ['front_photo' => $this->photo('front.png')])->assertForbidden();
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_images', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $membership->update(['permission_overrides' => ['products.read' => true, 'products.write' => true, 'products.create' => true, 'products.edit' => true, 'products.archive' => true, 'financial.cost' => false]]);
        $this->complete($this->data(['sku' => 'NEW', 'cost' => '8.50']), ['front_photo' => $this->photo('front.png')])->assertForbidden();
        $this->complete($this->data(['sku' => 'NEW']), ['front_photo' => $this->photo('front.png')])->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonMissingPath('data.cost_minor');
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('product_images', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
