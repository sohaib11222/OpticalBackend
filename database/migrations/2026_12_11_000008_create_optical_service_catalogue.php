<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('optical_services', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->string('code', 80);
            $t->string('name', 150);
            $t->string('category', 30)->default('additional');
            $t->unsignedBigInteger('price_minor')->default(0);
            $t->char('currency', 3);
            $t->unsignedTinyInteger('price_decimals');
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->foreign('shop_id', 'opt_service_shop_fk')->references('id')->on('shops')->restrictOnDelete();
            $t->unique(['shop_id', 'code'], 'opt_service_code_uq');
            $t->index(['shop_id', 'active', 'category'], 'opt_service_active_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('optical_services');
    }
};
