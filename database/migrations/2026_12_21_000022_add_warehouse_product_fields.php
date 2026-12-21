<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits ALTER TABLE separately; the backfill can resume if interrupted.
        if (! Schema::hasColumn('products', 'warehouse_category')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('warehouse_category', 32)->nullable();
                $table->json('warehouse_attributes')->nullable();
                $table->string('internal_code', 64)->nullable();
                $table->string('internal_barcode', 64)->nullable();
                $table->unsignedInteger('max_stock_threshold')->nullable();
                $table->unsignedBigInteger('minimum_selling_price_minor')->nullable();
                $table->unsignedBigInteger('sale_price_minor')->nullable();
                $table->decimal('vat_rate', 5, 2)->nullable();
                $table->unsignedBigInteger('front_image_id')->nullable();
                $table->unsignedBigInteger('side_image_id')->nullable();
                $table->unique(['shop_id', 'internal_code'], 'products_shop_internal_code_uq');
                $table->unique(['shop_id', 'internal_barcode'], 'products_shop_internal_barcode_uq');
                $table->index(['shop_id', 'warehouse_category'], 'products_shop_warehouse_category_idx');
            });
        }

        DB::table('products')->select(['id', 'shop_id', 'barcode'])->whereNull('internal_code')->chunkById(300, function ($products) {
            foreach ($products as $product) {
                $data = ['internal_code' => 'PRD-'.$product->shop_id.'-'.$product->id];
                if ($product->barcode === null || trim($product->barcode) === '') {
                    $prefix = 'WH-'.$product->shop_id.'-'.$product->id;
                    $code = $prefix;
                    $suffix = 1;
                    while (DB::table('products')->where('shop_id', $product->shop_id)->where(fn ($q) => $q->whereRaw('UPPER(barcode) = ?', [$code])->orWhere('sku', $code))->exists()) {
                        $code = $prefix.'-'.($suffix++);
                    }
                    $data['internal_barcode'] = $code;
                }
                DB::table('products')->where('id', $product->id)->update($data);
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_shop_internal_code_uq');
            $table->dropUnique('products_shop_internal_barcode_uq');
            $table->dropIndex('products_shop_warehouse_category_idx');
            $table->dropColumn([
                'warehouse_category', 'warehouse_attributes', 'internal_code', 'internal_barcode',
                'max_stock_threshold', 'minimum_selling_price_minor', 'sale_price_minor', 'vat_rate',
                'front_image_id', 'side_image_id',
            ]);
        });
    }
};
