<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('territory_municipalities')) {
            return;
        }

        Schema::table('territory_municipalities', function (Blueprint $table) {
            if (! Schema::hasColumn('territory_municipalities', 'cadastral_source_version')) {
                $table->string('cadastral_source_version', 150)->nullable()->after('cadastral_code');
            }
            if (! Schema::hasColumn('territory_municipalities', 'cadastral_synced_at')) {
                $table->timestamp('cadastral_synced_at')->nullable()->after('cadastral_source_version');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('territory_municipalities')) {
            return;
        }

        Schema::table('territory_municipalities', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('territory_municipalities', 'cadastral_synced_at')) {
                $columns[] = 'cadastral_synced_at';
            }
            if (Schema::hasColumn('territory_municipalities', 'cadastral_source_version')) {
                $columns[] = 'cadastral_source_version';
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
