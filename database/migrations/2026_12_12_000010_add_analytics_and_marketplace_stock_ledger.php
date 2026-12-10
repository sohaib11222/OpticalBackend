<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            // Cost is a sale-time snapshot. Existing order lines remain honest
            // (zero means historical cost was not captured) rather than being
            // retroactively valued using today's catalogue price.
            $table->unsignedBigInteger('unit_cost_minor')->default(0);
        });
        Schema::table('vista_connections', function (Blueprint $table) {
            $table->string('inventory_mode', 20)->default('allocated');
            $table->timestamp('inventory_checked_at')->nullable();
        });
        Schema::create('marketplace_stock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('vista_connection_id');
            $table->foreign(['shop_id', 'vista_connection_id'], 'market_stock_connection_fk')->references(['shop_id', 'id'])->on('vista_connections')->restrictOnDelete();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->foreign(['shop_id', 'product_id'], 'market_stock_product_fk')->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->string('external_event_key', 150);
            $table->string('kind', 40);
            $table->integer('quantity_delta')->default(0);
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['shop_id', 'external_event_key'], 'market_stock_event_shop_uq');
            $table->index(['shop_id', 'vista_connection_id', 'processed_at'], 'market_stock_event_connection_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_stock_events');
        Schema::table('vista_connections', function (Blueprint $table) {
            $table->dropColumn(['inventory_mode', 'inventory_checked_at']);
        });
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('unit_cost_minor'));
    }
};
