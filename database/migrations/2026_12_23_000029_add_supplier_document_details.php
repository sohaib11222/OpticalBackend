<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        foreach (['supplier_deliveries','supplier_invoices','purchase_credit_notes'] as $table) {
            if (!Schema::hasColumn($table,'document_identity')) Schema::table($table,fn(Blueprint $t)=>$t->json('document_identity')->nullable());
            if ($table!=='supplier_deliveries' && !Schema::hasColumn($table,'document_lines')) Schema::table($table,fn(Blueprint $t)=>$t->json('document_lines')->nullable());
        }
    }
    public function down(): void {
        foreach (['supplier_deliveries','supplier_invoices','purchase_credit_notes'] as $table) {
            if ($table!=='supplier_deliveries') Schema::table($table,fn(Blueprint $t)=>$t->dropColumn('document_lines'));
            Schema::table($table,fn(Blueprint $t)=>$t->dropColumn('document_identity'));
        }
    }
};
