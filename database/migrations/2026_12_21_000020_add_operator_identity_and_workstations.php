<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_memberships', function (Blueprint $table) {
            $table->string('operator_first_name', 75)->nullable();
            $table->string('operator_last_name', 75)->nullable();
            $table->string('operator_username', 64)->nullable();
            $table->string('operator_pin_hash')->nullable();
            $table->unique(['shop_id', 'operator_username'], 'membership_shop_operator_username_unique');
        });
        Schema::table('audit_events', function (Blueprint $table) {
            $table->string('actor_name', 255)->nullable();
            $table->string('target_operator_name', 255)->nullable();
        });
        Schema::create('operator_workstations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approver_membership_id')->constrained('shop_memberships')->cascadeOnDelete();
            $table->unsignedInteger('approver_membership_version');
            $table->unsignedInteger('approver_auth_version');
            $table->unsignedInteger('generation')->default(1);
            $table->char('retired_session_digest', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_workstations');
        Schema::table('audit_events', fn (Blueprint $table) => $table->dropColumn(['actor_name', 'target_operator_name']));
        Schema::table('shop_memberships', function (Blueprint $table) {
            $table->dropUnique('membership_shop_operator_username_unique');
            $table->dropColumn(['operator_first_name', 'operator_last_name', 'operator_username', 'operator_pin_hash']);
        });
    }
};

