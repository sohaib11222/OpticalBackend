<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->string('code', 40);
            $t->string('name', 150);
            $t->string('kind', 30)->default('supplier'); // supplier, laboratory, carrier
            $t->string('vat_number', 32)->nullable();
            $t->string('tax_code', 32)->nullable();
            $t->string('contact_name', 120)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('phone', 50)->nullable();
            $t->string('payment_terms', 120)->nullable();
            $t->text('address')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->foreign('shop_id', 'supplier_shop_fk')->references('id')->on('shops')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'supplier_shop_id_uq');
            $t->unique(['shop_id', 'code'], 'supplier_shop_code_uq');
            $t->index(['shop_id', 'kind', 'active'], 'supplier_kind_active_ix');
        });
        }

        // MySQL auto-commits ALTER TABLE. Guard this block so a retry after an
        // earlier migration failure resumes instead of attempting to add columns twice.
        if (! Schema::hasColumn('stock_locations', 'code')) {
        Schema::table('stock_locations', function (Blueprint $t) {
            $t->dropUnique('stock_locations_shop_id_unique');
            $t->string('code', 40)->nullable()->after('shop_id');
            $t->string('location_type', 30)->default('warehouse')->after('name');
            $t->boolean('is_default')->default(false)->after('location_type');
            $t->boolean('active')->default(true)->after('is_default');
            $t->unique(['shop_id', 'code'], 'stock_location_code_uq');
            $t->index(['shop_id', 'is_default', 'active'], 'stock_location_default_ix');
        });
        DB::table('stock_locations')->orderBy('id')->get()->groupBy('shop_id')->each(function ($locations) {
            foreach ($locations as $index => $location) {
                DB::table('stock_locations')->where('id', $location->id)->update([
                    'code' => 'LOC-'.$location->id,
                    'is_default' => $index === 0,
                ]);
            }
        });
        Schema::table('stock_locations', function (Blueprint $t) {
            $t->string('code', 40)->nullable(false)->change();
        });
        }

        Schema::table('stock_balances', function (Blueprint $t) {
            // The old unique index is also the child-side index used by the
            // existing (shop_id, product_id) -> products FK. MySQL therefore
            // requires this left-prefix-compatible replacement before it can
            // remove the old one.
            $t->unique(['shop_id', 'product_id', 'location_id'], 'stock_balance_product_location_uq');
            $t->index(['shop_id', 'location_id', 'product_id'], 'stock_balance_location_product_ix');
        });
        Schema::table('stock_balances', function (Blueprint $t) {
            $t->dropUnique('stock_balances_shop_id_product_id_unique');
        });

        Schema::table('products', function (Blueprint $t) {
            $t->unsignedBigInteger('supplier_id')->nullable()->after('category_id');
            $t->string('barcode', 100)->nullable()->after('sku');
            $t->string('product_line', 100)->nullable()->after('brand');
            $t->string('material', 100)->nullable()->after('color');
            $t->json('optical_attributes')->nullable()->after('material');
            $t->unsignedSmallInteger('warranty_months')->nullable()->after('optical_attributes');
            $t->json('tags')->nullable()->after('warranty_months');
            $t->unsignedBigInteger('cost_minor')->default(0)->after('price_minor');
            $t->unsignedBigInteger('average_cost_minor')->default(0)->after('cost_minor');
            $t->foreign(['shop_id', 'supplier_id'], 'product_supplier_fk')->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $t->unique(['shop_id', 'barcode'], 'product_shop_barcode_uq');
            $t->index(['shop_id', 'supplier_id'], 'product_supplier_ix');
        });

        Schema::create('supplier_price_list_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('product_id');
            $t->string('supplier_sku', 100)->nullable();
            $t->unsignedBigInteger('cost_minor');
            $t->char('currency', 3);
            $t->unsignedTinyInteger('price_decimals');
            $t->date('valid_from')->nullable();
            $t->date('valid_until')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->foreign(['shop_id', 'supplier_id'], 'price_list_supplier_fk')->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id', 'product_id'], 'price_list_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'supplier_id', 'product_id'], 'price_list_supplier_product_uq');
        });

        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('location_id');
            $t->string('number', 50);
            $t->string('status', 30)->default('draft');
            $t->date('expected_on')->nullable();
            $t->timestamp('ordered_at')->nullable();
            $t->string('invoice_number', 100)->nullable();
            $t->date('invoice_due_on')->nullable();
            $t->string('invoice_status', 30)->default('not_received');
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('creation_key');
            $t->char('creation_hash', 64);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign('shop_id', 'po_shop_fk')->references('id')->on('shops')->restrictOnDelete();
            $t->foreign(['shop_id', 'supplier_id'], 'po_supplier_fk')->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id', 'location_id'], 'po_location_fk')->references(['shop_id', 'id'])->on('stock_locations')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'po_shop_id_uq');
            $t->unique(['shop_id', 'number'], 'po_shop_number_uq');
            $t->unique(['shop_id', 'creation_key'], 'po_shop_creation_uq');
            $t->index(['shop_id', 'status', 'expected_on'], 'po_status_expected_ix');
        });
        Schema::create('purchase_order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('purchase_order_id');
            $t->unsignedBigInteger('product_id');
            $t->string('product_name', 200);
            $t->string('product_sku', 80);
            $t->unsignedInteger('ordered_quantity');
            $t->unsignedInteger('received_quantity')->default(0);
            $t->unsignedInteger('returned_quantity')->default(0);
            $t->unsignedBigInteger('unit_cost_minor');
            $t->char('currency', 3);
            $t->unsignedTinyInteger('price_decimals');
            $t->timestamps();
            $t->foreign(['shop_id', 'purchase_order_id'], 'po_item_parent_fk')->references(['shop_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $t->foreign(['shop_id', 'product_id'], 'po_item_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'po_item_shop_id_uq');
            $t->unique(['shop_id', 'purchase_order_id', 'product_id'], 'po_item_product_uq');
        });
        Schema::create('inventory_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('location_id');
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->unsignedBigInteger('purchase_order_item_id')->nullable();
            $t->string('lot_number', 100);
            $t->date('expires_on')->nullable();
            $t->unsignedInteger('received_quantity')->default(0);
            $t->unsignedInteger('quantity_on_hand')->default(0);
            $t->string('status', 30)->default('available');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->foreign(['shop_id', 'product_id'], 'batch_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->foreign(['shop_id', 'location_id'], 'batch_location_fk')->references(['shop_id', 'id'])->on('stock_locations')->restrictOnDelete();
            $t->foreign(['shop_id', 'supplier_id'], 'batch_supplier_fk')->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id', 'purchase_order_item_id'], 'batch_po_item_fk')->references(['shop_id', 'id'])->on('purchase_order_items')->restrictOnDelete();
            $t->unique(['shop_id', 'product_id', 'location_id', 'lot_number'], 'batch_product_lot_uq');
            $t->index(['shop_id', 'expires_on', 'status'], 'batch_expiry_ix');
        });
        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('from_location_id');
            $t->unsignedBigInteger('to_location_id');
            $t->string('number', 50);
            $t->string('status', 30)->default('draft');
            $t->text('notes')->nullable();
            $t->timestamp('dispatched_at')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('creation_key');
            $t->char('creation_hash', 64);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign('shop_id', 'transfer_shop_fk')->references('id')->on('shops')->restrictOnDelete();
            $t->foreign(['shop_id', 'from_location_id'], 'transfer_from_location_fk')->references(['shop_id', 'id'])->on('stock_locations')->restrictOnDelete();
            $t->foreign(['shop_id', 'to_location_id'], 'transfer_to_location_fk')->references(['shop_id', 'id'])->on('stock_locations')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'transfer_shop_id_uq');
            $t->unique(['shop_id', 'number'], 'transfer_number_uq');
            $t->unique(['shop_id', 'creation_key'], 'transfer_creation_uq');
            $t->index(['shop_id', 'status'], 'transfer_status_ix');
        });
        Schema::create('stock_transfer_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('stock_transfer_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedInteger('quantity');
            $t->timestamps();
            $t->foreign(['shop_id', 'stock_transfer_id'], 'transfer_item_parent_fk')->references(['shop_id', 'id'])->on('stock_transfers')->restrictOnDelete();
            $t->foreign(['shop_id', 'product_id'], 'transfer_item_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'stock_transfer_id', 'product_id'], 'transfer_item_product_uq');
        });

        $owner = DB::table('roles')->where('name', 'owner')->value('id');
        foreach (['suppliers.read', 'suppliers.write', 'procurement.read', 'procurement.write'] as $name) {
            $id = DB::table('permissions')->insertGetId(['name' => $name]);
            DB::table('permission_role')->insert(['role_id' => $owner, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_batches');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('supplier_price_list_items');
        Schema::table('products', function (Blueprint $t) {
            $t->dropForeign('product_supplier_fk');
            $t->dropUnique('product_shop_barcode_uq');
            $t->dropIndex('product_supplier_ix');
            $t->dropColumn(['supplier_id', 'barcode', 'product_line', 'material', 'optical_attributes', 'warranty_months', 'tags', 'cost_minor', 'average_cost_minor']);
        });
        Schema::table('stock_balances', function (Blueprint $t) {
            $t->dropUnique('stock_balance_product_location_uq');
            $t->dropIndex('stock_balance_location_product_ix');
            $t->unique(['shop_id', 'product_id']);
        });
        Schema::table('stock_locations', function (Blueprint $t) {
            $t->dropUnique('stock_location_code_uq');
            $t->dropIndex('stock_location_default_ix');
            $t->dropColumn(['code', 'location_type', 'is_default', 'active']);
            $t->unique(['shop_id']);
        });
        Schema::dropIfExists('suppliers');
        DB::table('permissions')->whereIn('name', ['suppliers.read', 'suppliers.write', 'procurement.read', 'procurement.write'])->delete();
    }
};
