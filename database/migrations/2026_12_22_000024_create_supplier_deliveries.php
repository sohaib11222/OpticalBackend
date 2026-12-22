<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_deliveries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('location_id');
            $t->unsignedBigInteger('purchase_order_id')->nullable();
            $t->unsignedBigInteger('source_document_id')->nullable();
            $t->string('number', 100);
            $t->string('number_normalized', 100);
            $t->unsignedSmallInteger('document_year');
            $t->date('document_date');
            $t->date('received_on');
            $t->string('status', 30)->default('draft');
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('net_minor')->default(0);
            $t->unsignedBigInteger('vat_minor')->default(0);
            $t->unsignedBigInteger('gross_minor')->default(0);
            $t->char('currency', 3);
            $t->unsignedTinyInteger('price_decimals');
            $t->uuid('creation_key');
            $t->char('creation_hash', 64);
            $t->uuid('confirmation_key')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->foreign('shop_id')->references('id')->on('shops')->restrictOnDelete();
            $t->foreign(['shop_id','supplier_id'], 'ddt_supplier_fk')->references(['shop_id','id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id','location_id'], 'ddt_location_fk')->references(['shop_id','id'])->on('stock_locations')->restrictOnDelete();
            $t->foreign(['shop_id','purchase_order_id'], 'ddt_po_fk')->references(['shop_id','id'])->on('purchase_orders')->restrictOnDelete();
            $t->unique(['shop_id','id'], 'ddt_shop_id_uq');
            $t->unique(['shop_id','supplier_id','document_year','number_normalized'], 'ddt_identity_uq');
            $t->unique(['shop_id','creation_key'], 'ddt_creation_uq');
            $t->unique(['shop_id','confirmation_key'], 'ddt_confirmation_uq');
            $t->index(['shop_id','status','document_date'], 'ddt_register_ix');
        });
        Schema::create('supplier_delivery_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('delivery_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('purchase_order_item_id')->nullable();
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->unsignedBigInteger('stock_movement_id')->nullable();
            $t->string('product_name', 200);
            $t->string('product_sku', 80);
            $t->string('description', 500)->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('returned_quantity')->default(0);
            $t->string('lot_number',100)->nullable();
            $t->date('expires_on')->nullable();
            $t->unsignedBigInteger('unit_cost_minor');
            $t->unsignedSmallInteger('vat_basis_points')->default(0);
            $t->char('currency',3);
            $t->unsignedTinyInteger('price_decimals');
            $t->timestamps();
            $t->foreign(['shop_id','delivery_id'], 'ddt_line_parent_fk')->references(['shop_id','id'])->on('supplier_deliveries')->restrictOnDelete();
            $t->foreign(['shop_id','product_id'], 'ddt_line_product_fk')->references(['shop_id','id'])->on('products')->restrictOnDelete();
            $t->foreign(['shop_id','purchase_order_item_id'], 'ddt_line_po_fk')->references(['shop_id','id'])->on('purchase_order_items')->restrictOnDelete();
            $t->index(['shop_id','batch_id'], 'ddt_line_batch_ix');
        });
        Schema::create('supplier_delivery_corrections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('delivery_id');
            $t->uuid('creation_key');
            $t->char('request_hash',64);
            $t->text('reason');
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign(['shop_id','delivery_id'], 'ddt_correction_parent_fk')->references(['shop_id','id'])->on('supplier_deliveries')->restrictOnDelete();
            $t->unique(['shop_id','delivery_id','creation_key'], 'ddt_correction_key_uq');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('supplier_delivery_corrections');
        Schema::dropIfExists('supplier_delivery_lines');
        Schema::dropIfExists('supplier_deliveries');
    }
};
