<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('shop_id')->constrained()->restrictOnDelete();
        $t->unique(['shop_id', 'id']);
    }

    private function scoped(Blueprint $t, string $field, string $table, bool $nullable = false): void
    {
        $t->unsignedBigInteger($field)->nullable($nullable);
        $t->foreign(['shop_id', $field])->references(['shop_id', 'id'])->on($table)->restrictOnDelete();
    }

    private function money(Blueprint $t): void
    {
        $t->char('currency', 3);
        $t->unsignedTinyInteger('price_decimals');
    }

    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'supplier_id', 'suppliers');
            $this->scoped($t, 'payable_id', 'payables', true);
            $t->unique(['shop_id', 'payable_id']);
            $t->string('number', 100);
            $t->string('number_normalized', 100);
            $t->unsignedSmallInteger('document_year');
            $t->date('invoice_date');
            $t->date('received_on')->nullable();
            $t->string('status', 20)->default('draft');
            $t->json('delivery_ids');
            $t->json('vat_rows');
            $t->json('installment_plan');
            $t->json('payment_terms')->nullable();
            $this->money($t);
            foreach (['net_minor', 'vat_minor', 'gross_minor'] as $name) $t->unsignedBigInteger($name);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('source_document_id')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->unique(['shop_id', 'supplier_id', 'document_year', 'number_normalized'], 'supplier_invoice_identity_uq');
        });
        Schema::create('supplier_invoice_deliveries', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'invoice_id', 'supplier_invoices');
            $this->scoped($t, 'delivery_id', 'supplier_deliveries');
            $t->unique(['shop_id', 'delivery_id'], 'supplier_invoice_one_delivery_uq');
        });
        Schema::create('supplier_invoice_installments', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'invoice_id', 'supplier_invoices');
            $t->unsignedSmallInteger('installment_number');
            $t->date('due_on');
            $t->string('method', 30);
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('paid_minor')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['shop_id', 'invoice_id', 'installment_number'], 'supplier_invoice_rate_uq');
            $t->index(['shop_id', 'due_on']);
        });
        Schema::create('supplier_payment_defaults', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'supplier_id', 'suppliers');
            $t->string('method', 30);
            $t->json('days');
            $t->string('basis', 20);
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['shop_id', 'supplier_id']);
        });
        Schema::create('supplier_advances', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'supplier_id', 'suppliers');
            $this->scoped($t, 'delivery_id', 'supplier_deliveries');
            $this->scoped($t, 'cash_movement_id', 'cash_movements', true);
            $this->scoped($t, 'reversed_cash_movement_id', 'cash_movements', true);
            $this->money($t);
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('allocated_minor')->default(0);
            $t->date('paid_on');
            $t->string('method', 30);
            $t->string('settlement_channel', 30);
            $t->string('reference', 150)->nullable();
            $t->string('status', 20)->default('available');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('purchase_credit_notes', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'supplier_id', 'suppliers');
            $this->scoped($t, 'invoice_id', 'supplier_invoices', true);
            $t->string('number', 100);
            $t->string('number_normalized', 100);
            $t->unsignedSmallInteger('document_year');
            $t->date('credit_date');
            $t->json('vat_rows');
            $this->money($t);
            foreach (['net_minor', 'vat_minor', 'gross_minor'] as $name) $t->unsignedBigInteger($name);
            $t->unsignedBigInteger('allocated_minor')->default(0);
            $t->string('status', 20)->default('available');
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('source_document_id')->nullable();
            $t->text('reversal_reason')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('reversed_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['shop_id', 'supplier_id', 'document_year', 'number_normalized'], 'supplier_credit_identity_uq');
        });
        Schema::create('supplier_invoice_settlements', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'invoice_id', 'supplier_invoices');
            $t->string('status', 20)->default('posted');
            $t->date('paid_on');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('supplier_settlement_allocations', function (Blueprint $t) {
            $this->base($t);
            $this->scoped($t, 'installment_id', 'supplier_invoice_installments');
            $this->scoped($t, 'payable_entry_id', 'payable_payment_entries');
            $this->scoped($t, 'advance_id', 'supplier_advances', true);
            $this->scoped($t, 'credit_id', 'purchase_credit_notes', true);
            $this->scoped($t, 'quick_batch_id', 'supplier_invoice_settlements', true);
            $t->unsignedBigInteger('reverses_id')->nullable();
            $t->foreign(['shop_id', 'reverses_id'], 'supplier_alloc_reverse_fk')->references(['shop_id', 'id'])->on('supplier_settlement_allocations')->restrictOnDelete();
            $t->unique(['shop_id', 'reverses_id'], 'supplier_alloc_reverse_uq');
            $t->unique(['shop_id', 'payable_entry_id'], 'supplier_alloc_entry_uq');
            $t->string('kind', 20);
            $t->unsignedBigInteger('amount_minor');
            $t->string('settlement_channel', 30)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('supplier_finance_operations', function (Blueprint $t) {
            $this->base($t);
            $t->uuid('creation_key');
            $t->string('action', 60);
            $t->unsignedBigInteger('subject_id');
            $t->char('request_hash', 64);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['shop_id', 'creation_key']);
        });
    }

    public function down(): void
    {
        foreach (['supplier_finance_operations', 'supplier_settlement_allocations', 'supplier_invoice_settlements', 'purchase_credit_notes', 'supplier_advances', 'supplier_payment_defaults', 'supplier_invoice_installments', 'supplier_invoice_deliveries', 'supplier_invoices'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
