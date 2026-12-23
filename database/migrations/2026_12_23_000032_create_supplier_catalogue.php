<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('supplier_catalogue_profiles', function(Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('shop_id'); $t->unsignedBigInteger('supplier_id');
            $t->unsignedInteger('version')->default(1); $t->json('groups'); $t->json('brands'); $t->json('prices')->nullable(); $t->timestamps();
            $t->foreign(['shop_id','supplier_id'],'scp_supplier_fk')->references(['shop_id','id'])->on('suppliers')->restrictOnDelete();
            $t->unique(['shop_id','supplier_id'],'scp_shop_supplier_uq');
        });
        Schema::create('supplier_catalogue_imports', function(Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('shop_id'); $t->unsignedBigInteger('supplier_id');
            $t->string('filename',255); $t->char('hash',64); $t->char('source_hash',64)->nullable(); $t->date('source_date')->nullable();
            $t->unsignedInteger('profile_version'); $t->unsignedBigInteger('base_import_id')->nullable(); $t->string('status',20);
            $t->json('counts'); $t->json('groups'); $t->json('brands'); $t->json('issues'); $t->json('sample');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->foreignId('committed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('committed_at')->nullable(); $t->timestamps();
            $t->foreign(['shop_id','supplier_id'],'sci_supplier_fk')->references(['shop_id','id'])->on('suppliers')->restrictOnDelete();
            $t->unique(['shop_id','id'],'sci_shop_id_uq'); $t->index(['shop_id','supplier_id','status','id'],'sci_lookup_ix');
            $t->index(['shop_id','supplier_id','hash','profile_version'],'sci_hash_ix');
        });
        Schema::create('supplier_catalogue_items', function(Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('shop_id'); $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('product_id')->nullable(); $t->string('source_key',64); $t->char('barcode',13);
            $t->string('name',200); $t->string('brand',100)->nullable(); $t->string('model',100); $t->string('color',80);
            $t->string('source_group',16); $t->string('brand_code',16); $t->string('size_code',16); $t->string('colour_description',80);
            foreach (['frame_size','bridge_size','temple_length'] as $dimension) $t->string($dimension,16)->nullable();
            $t->unsignedBigInteger('category_id')->nullable(); $t->string('warehouse_category',40)->nullable();
            $t->json('warehouse_attributes')->nullable(); $t->json('raw_fields');
            $t->char('price_a_raw',8); $t->char('price_b_raw',8);
            $t->unsignedBigInteger('cost_minor')->nullable(); $t->unsignedBigInteger('retail_price_minor')->nullable();
            $t->char('currency',3)->nullable(); $t->unsignedTinyInteger('price_decimals')->nullable(); $t->unsignedInteger('vat_basis_points')->nullable();
            $t->unsignedInteger('version')->default(1); $t->boolean('active')->default(true); $t->date('source_date');
            $t->char('content_hash',64); $t->unsignedBigInteger('last_import_id'); $t->timestamps();
            $t->foreign(['shop_id','supplier_id'],'sc_item_supplier_fk')->references(['shop_id','id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id','product_id'],'sc_item_product_fk')->references(['shop_id','id'])->on('products')->restrictOnDelete();
            $t->foreign(['shop_id','category_id'],'sc_item_category_fk')->references(['shop_id','id'])->on('product_categories')->restrictOnDelete();
            $t->foreign(['shop_id','last_import_id'],'sc_item_import_fk')->references(['shop_id','id'])->on('supplier_catalogue_imports')->restrictOnDelete();
            $t->unique(['shop_id','id'],'sc_item_shop_id_uq');
            $t->unique(['shop_id','supplier_id','source_key'],'sc_item_source_uq');
            $t->unique(['shop_id','supplier_id','barcode'],'sc_item_barcode_uq');
            $t->index(['shop_id','supplier_id','source_group'],'sc_item_group_ix');
            $t->index(['shop_id','product_id'],'sc_item_product_ix');
            $t->index(['shop_id','barcode'],'sc_item_barcode_ix');
        });
        Schema::table('supplier_price_list_items', function(Blueprint $t) {
            $t->unsignedBigInteger('supplier_catalogue_item_id')->nullable();
            $t->foreign(['shop_id','supplier_catalogue_item_id'],'price_list_catalogue_fk')->references(['shop_id','id'])->on('supplier_catalogue_items')->restrictOnDelete();
        });
        Schema::create('supplier_catalogue_import_rows', function(Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('shop_id'); $t->unsignedBigInteger('import_id'); $t->unsignedInteger('row_number');
            $t->string('action',16); $t->unsignedBigInteger('target_id')->nullable(); $t->unsignedInteger('target_version')->nullable();
            $t->json('payload'); $t->foreign(['shop_id','import_id'],'scir_import_fk')->references(['shop_id','id'])->on('supplier_catalogue_imports')->cascadeOnDelete();
            $t->unique(['shop_id','import_id','row_number'],'scir_row_uq');
        });
    }
    public function down(): void {
        Schema::dropIfExists('supplier_catalogue_import_rows');
        Schema::table('supplier_price_list_items', function(Blueprint $t) {
            $t->dropForeign('price_list_catalogue_fk');
            $t->dropColumn('supplier_catalogue_item_id');
        });
        Schema::dropIfExists('supplier_catalogue_items');
        Schema::dropIfExists('supplier_catalogue_imports');
        Schema::dropIfExists('supplier_catalogue_profiles');
    }
};
