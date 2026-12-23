<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->uuid('creation_key')->nullable();
            $table->char('creation_hash',64)->nullable();
            $table->unique(['shop_id','creation_key'],'fiscal_docs_creation_key_uq');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropUnique('fiscal_docs_creation_key_uq');
            $table->dropColumn(['creation_key','creation_hash']);
        });
    }
};
