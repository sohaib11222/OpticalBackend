<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_document_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shop_id')->constrained()->restrictOnDelete();
            $t->string('code', 60);
            $t->string('label', 120);
            $t->string('label_it', 120);
            $t->boolean('active')->default(true);
            $t->json('fields');
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['shop_id','code'], 'bdt_code_uq');
            $t->unique(['shop_id','id'], 'bdt_shop_id_uq');
        });
        Schema::create('business_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shop_id')->constrained()->restrictOnDelete();
            $t->string('type', 40);
            $t->string('number', 100);
            // Hash the case/whitespace-normalized number, keeping the original for display.
            $t->char('number_key', 64);
            $t->unsignedSmallInteger('document_year');
            $t->date('document_on');
            $t->string('counterparty', 200)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('amount_minor')->nullable();
            $t->char('currency',3);
            $t->unsignedTinyInteger('price_decimals');
            $t->string('source_type', 40)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->json('source_snapshot')->nullable();
            $t->foreignId('attachment_id')->nullable()->constrained('private_files')->restrictOnDelete();
            $t->unsignedBigInteger('template_id')->nullable();
            $t->json('template_snapshot')->nullable();
            $t->json('template_values')->nullable();
            $t->foreign(['shop_id','template_id'], 'bd_template_fk')->references(['shop_id','id'])->on('business_document_types')->restrictOnDelete();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['shop_id','type','document_year','number_key'], 'bd_number_uq');
            $t->index(['shop_id','type','document_on'], 'bd_date_ix');
            $t->index(['shop_id','source_type','source_id'], 'bd_source_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_documents');
        Schema::dropIfExists('business_document_types');
    }
};

