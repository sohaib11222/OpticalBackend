<?php

use App\Services\AccessCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function base(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('shop_id')->constrained()->restrictOnDelete();
        $table->unique(['shop_id', 'id']);
    }

    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedBigInteger('fiscal_sequence')->default(0);
        });

        Schema::create('payables', function (Blueprint $table) {
            $this->base($table);
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->foreign(['shop_id', 'supplier_id'])->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->foreign(['shop_id', 'purchase_order_id'])->references(['shop_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->string('reference', 120);
            $table->string('invoice_number', 100)->nullable();
            $table->char('currency', 3);
            $table->unsignedTinyInteger('price_decimals');
            $table->unsignedBigInteger('amount_minor');
            $table->date('due_on');
            $table->string('status', 20)->default('open');
            $table->text('notes')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('creation_key');
            $table->char('creation_hash', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['shop_id', 'creation_key'], 'payables_shop_creation_uq');
            $table->unique(['shop_id', 'supplier_id', 'invoice_number'], 'payables_shop_supplier_invoice_uq');
            $table->index(['shop_id', 'status', 'due_on'], 'payables_shop_status_due_ix');
        });

        Schema::create('payable_payment_entries', function (Blueprint $table) {
            $this->base($table);
            $table->unsignedBigInteger('payable_id');
            $table->foreign(['shop_id', 'payable_id'])->references(['shop_id', 'id'])->on('payables')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('method', 30);
            $table->unsignedBigInteger('amount_minor');
            $table->date('paid_on');
            $table->string('reference', 150)->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('reverses_id')->nullable();
            $table->foreign(['shop_id', 'reverses_id'])->references(['shop_id', 'id'])->on('payable_payment_entries')->restrictOnDelete();
            $table->uuid('creation_key');
            $table->char('creation_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['shop_id', 'creation_key'], 'payable_entries_shop_creation_uq');
            $table->unique(['shop_id', 'reverses_id'], 'payable_entries_shop_reverse_uq');
            $table->index(['shop_id', 'payable_id', 'id'], 'payable_entries_shop_payable_ix');
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $this->base($table);
            $table->string('kind', 30);
            $table->string('direction', 3);
            $table->string('method', 30);
            $table->char('currency', 3);
            $table->unsignedTinyInteger('price_decimals');
            $table->unsignedBigInteger('amount_minor');
            $table->date('occurred_on');
            $table->string('reference', 150)->nullable();
            $table->text('reason');
            $table->string('source_type', 50)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->uuid('creation_key');
            $table->char('creation_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['shop_id', 'creation_key'], 'cash_moves_shop_creation_uq');
            $table->index(['shop_id', 'occurred_on', 'id'], 'cash_moves_shop_date_ix');
        });

        Schema::create('fiscal_documents', function (Blueprint $table) {
            $this->base($table);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->restrictOnDelete();
            $table->string('document_type', 30);
            $table->string('status', 20)->default('draft');
            $table->string('number', 50)->nullable();
            $table->char('currency', 3);
            $table->unsignedTinyInteger('price_decimals');
            $table->unsignedBigInteger('amount_minor');
            $table->json('payload');
            $table->string('provider', 40)->default('disabled');
            $table->string('provider_reference', 150)->nullable();
            $table->json('provider_response')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['shop_id', 'number'], 'fiscal_docs_shop_number_uq');
            $table->index(['shop_id', 'status', 'created_at'], 'fiscal_docs_shop_status_ix');
        });

        Schema::create('compliance_registers', function (Blueprint $table) {
            $this->base($table);
            $table->string('code', 80);
            $table->string('area', 40);
            $table->string('title', 160);
            $table->string('status', 30)->default('not_started');
            $table->text('evidence')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['shop_id', 'code'], 'compliance_shop_code_uq');
            $table->index(['shop_id', 'area', 'status'], 'compliance_shop_area_ix');
        });

        AccessCatalog::install();
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_registers');
        Schema::dropIfExists('fiscal_documents');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('payable_payment_entries');
        Schema::dropIfExists('payables');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('fiscal_sequence'));
    }
};
