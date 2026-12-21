<?php

use App\Services\AccessCatalog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AccessCatalog::installOperatorPresets();
    }

    public function down(): void
    {
        // Role assignments and audit history can outlive an application
        // rollback. Leave additive catalog data in place rather than
        // deleting assignments or silently replacing a user's access.
    }
};

