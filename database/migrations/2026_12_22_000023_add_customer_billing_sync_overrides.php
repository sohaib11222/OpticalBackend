<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing billing addresses are unchanged. Null denotes legacy records.
        Schema::table('customers', function (Blueprint $table) {
            $table->json('billing_sync_overrides')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('billing_sync_overrides');
        });
    }
};
