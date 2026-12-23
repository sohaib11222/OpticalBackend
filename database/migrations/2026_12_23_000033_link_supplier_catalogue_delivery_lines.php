<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_delivery_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
            $table->unsignedBigInteger('catalogue_item_id')->nullable();
            $table->unsignedInteger('catalogue_version')->nullable();
            $table->json('catalogue_snapshot')->nullable();
            $table->unsignedBigInteger('verified_retail_price_minor')->nullable();
            $table->foreign(['shop_id','catalogue_item_id'],'ddt_line_catalogue_fk')->references(['shop_id','id'])->on('supplier_catalogue_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Do not destroy pending catalogue-only drafts during a rollback.
        if (\Illuminate\Support\Facades\DB::table('supplier_delivery_lines')->whereNull('product_id')->exists()) {
            throw new \RuntimeException('Resolve pending catalogue delivery drafts before rolling back.');
        }
        Schema::table('supplier_delivery_lines', function (Blueprint $table) {
            $table->dropForeign('ddt_line_catalogue_fk');
            $table->dropColumn(['catalogue_item_id','catalogue_version','catalogue_snapshot','verified_retail_price_minor']);
            $table->unsignedBigInteger('product_id')->nullable(false)->change();
        });
    }
};
