<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vista_warehouse_product_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('vista_connection_id');
            $t->unsignedBigInteger('warehouse_product_id');
            $t->unsignedBigInteger('product_id');
            $t->string('source_sku', 150);
            $t->char('source_identity_hash', 64);
            $t->char('local_identity_hash', 64);
            $t->json('source_identity');
            $t->string('identity_reference', 500)->nullable();
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign(['shop_id','vista_connection_id'],'vwpl_conn_fk')->references(['shop_id','id'])->on('vista_connections')->restrictOnDelete();
            $t->foreign(['shop_id','product_id'],'vwpl_product_fk')->references(['shop_id','id'])->on('products')->restrictOnDelete();
            $t->unique(['vista_connection_id','warehouse_product_id'],'vwpl_remote_uq');
            $t->unique(['vista_connection_id','product_id'],'vwpl_local_uq');
        });
        Schema::create('vista_warehouse_receipts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('vista_connection_id');
            $t->unsignedBigInteger('order_id');
            $t->string('order_number', 100);
            $t->json('order_evidence');
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('location_id');
            $t->date('received_on');
            $t->string('source_type', 30);
            $t->unsignedBigInteger('source_id');
            $t->string('reference', 100);
            $t->char('evidence_key', 64);
            $t->string('evidence_reference', 500);
            $t->text('notes')->nullable();
            $t->uuid('creation_key');
            $t->char('request_hash', 64);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('operator_name')->nullable();
            $t->timestamps();
            $t->foreign(['shop_id','vista_connection_id'],'vwr_conn_fk')->references(['shop_id','id'])->on('vista_connections')->restrictOnDelete();
            $t->foreign(['shop_id','supplier_id'],'vwr_supplier_fk')->references(['shop_id','id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id','location_id'],'vwr_location_fk')->references(['shop_id','id'])->on('stock_locations')->restrictOnDelete();
            $t->unique(['shop_id','id'],'vwr_shop_id_uq');
            $t->unique(['shop_id','creation_key'],'vwr_key_uq');
            $t->unique(['shop_id','source_type','source_id'],'vwr_source_uq');
            $t->index(['vista_connection_id','order_id'],'vwr_order_ix');
            $t->unique(['vista_connection_id','order_id','evidence_key'],'vwr_evidence_uq');
        });
        Schema::create('vista_warehouse_receipt_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('receipt_id');
            $t->unsignedBigInteger('order_item_id');
            $t->unsignedBigInteger('warehouse_product_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('source_line_id');
            $t->unsignedBigInteger('stock_movement_id');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('unit_cost_minor');
            $t->unsignedInteger('vat_basis_points')->nullable();
            $t->json('source_snapshot');
            $t->string('identity_reference', 500)->nullable();
            $t->text('discrepancy_note')->nullable();
            $t->timestamps();
            $t->foreign(['shop_id','receipt_id'],'vwrl_receipt_fk')->references(['shop_id','id'])->on('vista_warehouse_receipts')->restrictOnDelete();
            $t->foreign(['shop_id','product_id'],'vwrl_product_fk')->references(['shop_id','id'])->on('products')->restrictOnDelete();
            $t->foreign('stock_movement_id','vwrl_movement_fk')->references('id')->on('stock_movements')->restrictOnDelete();
            $t->unique(['receipt_id','order_item_id'],'vwrl_order_item_uq');
            $t->unique('stock_movement_id','vwrl_movement_uq');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('vista_warehouse_receipt_lines');
        Schema::dropIfExists('vista_warehouse_receipts');
        Schema::dropIfExists('vista_warehouse_product_links');
    }
};
