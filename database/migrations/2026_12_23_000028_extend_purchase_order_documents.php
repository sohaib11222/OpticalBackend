<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->date('document_on')->nullable();
            $t->json('company_snapshot')->nullable();
            $t->json('supplier_snapshot')->nullable();
            $t->string('payment_method', 40)->nullable();
            $t->string('payment_terms', 120)->nullable();
            $t->date('payment_due_on')->nullable();
            $t->char('document_currency', 3)->nullable();
            $t->unsignedTinyInteger('document_price_decimals')->nullable();
            $t->unsignedBigInteger('net_minor')->nullable();
            $t->unsignedBigInteger('vat_minor')->nullable();
            $t->unsignedBigInteger('gross_minor')->nullable();
        });
        Schema::table('purchase_order_items', function (Blueprint $t) {
            $t->string('description', 1000)->nullable();
            $t->unsignedSmallInteger('vat_basis_points')->nullable();
            $t->unsignedBigInteger('net_minor')->nullable();
            $t->unsignedBigInteger('vat_minor')->nullable();
            $t->unsignedBigInteger('gross_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $t) {
            $t->dropColumn(['description', 'vat_basis_points', 'net_minor', 'vat_minor', 'gross_minor']);
        });
        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->dropColumn(['document_on', 'company_snapshot', 'supplier_snapshot', 'payment_method', 'payment_terms', 'payment_due_on', 'document_currency', 'document_price_decimals', 'net_minor', 'vat_minor', 'gross_minor']);
        });
    }
};
