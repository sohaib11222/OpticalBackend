<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('location_id');
            $t->string('number', 100);
            $t->string('number_normalized', 100);
            $t->date('entry_date');
            $t->string('status', 24)->default('draft');
            $t->text('reason');
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('creation_key');
            $t->char('creation_hash', 64);
            $t->uuid('confirmation_key')->nullable();
            $t->char('confirmation_hash', 64)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->foreign('shop_id')->references('id')->on('shops')->restrictOnDelete();
            $t->foreign(['shop_id', 'location_id'], 'se_location_fk')->references(['shop_id', 'id'])->on('stock_locations')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'se_shop_id_uq');
            $t->unique(['shop_id', 'number_normalized'], 'se_number_uq');
            $t->unique(['shop_id', 'creation_key'], 'se_key_uq');
            $t->unique(['shop_id', 'confirmation_key'], 'se_confirm_key_uq');
            $t->index(['shop_id', 'status', 'entry_date'], 'se_status_date_ix');
        });
        Schema::create('stock_entry_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('entry_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('stock_movement_id')->nullable();
            $t->string('product_name', 200);
            $t->string('product_sku', 80);
            $t->string('warehouse_category', 40)->nullable();
            $t->text('description')->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('returned_quantity')->default(0);
            $t->timestamps();
            $t->foreign(['shop_id', 'entry_id'], 'se_line_parent_fk')->references(['shop_id', 'id'])->on('stock_entries')->restrictOnDelete();
            $t->foreign(['shop_id', 'product_id'], 'se_line_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'entry_id', 'product_id'], 'se_line_product_uq');
        });
        Schema::create('stock_entry_corrections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('entry_id');
            $t->uuid('creation_key');
            $t->char('request_hash', 64);
            $t->text('reason');
            $t->json('items');
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign(['shop_id', 'entry_id'], 'se_correct_parent_fk')->references(['shop_id', 'id'])->on('stock_entries')->restrictOnDelete();
            $t->unique(['shop_id', 'entry_id', 'creation_key'], 'se_correction_key_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_entry_corrections');
        Schema::dropIfExists('stock_entry_lines');
        Schema::dropIfExists('stock_entries');
    }
};
