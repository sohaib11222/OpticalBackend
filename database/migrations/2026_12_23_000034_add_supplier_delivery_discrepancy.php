<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('declared_quantity')->nullable();
            $table->text('discrepancy_reason')->nullable();
        });
    }

    public function down(): void
    {
        // Preserve recorded declarations and discrepancy audit evidence.
        if (\Illuminate\Support\Facades\DB::table('supplier_deliveries')->whereNotNull('declared_quantity')->orWhereNotNull('discrepancy_reason')->exists()) {
            throw new \RuntimeException('Preserve supplier delivery discrepancy evidence before rolling back.');
        }
        Schema::table('supplier_deliveries', function (Blueprint $table) {
            $table->dropColumn(['declared_quantity','discrepancy_reason']);
        });
    }
};
