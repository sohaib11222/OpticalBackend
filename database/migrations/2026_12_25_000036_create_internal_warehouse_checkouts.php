<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const PERMISSIONS = ['internal_warehouse.read', 'internal_warehouse.purchase', 'internal_warehouse.receive'];

    public function up(): void
    {
        Schema::create('internal_warehouse_checkouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shop_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('vista_connection_id');
            $t->foreign(['shop_id', 'vista_connection_id'], 'internal_wh_checkout_connection_fk')
                ->references(['shop_id', 'id'])->on('vista_connections')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('seller_subject', 100);
            $t->string('store_id', 100);
            $t->uuid('client_key');
            $t->string('provider_key', 64)->unique();
            $t->string('quote_fingerprint', 64);
            $t->string('state', 20)->default('pending');
            $t->unsignedBigInteger('remote_order_id')->nullable();
            $t->string('error_code', 80)->nullable();
            $t->timestamps();
            $t->unique(['shop_id', 'client_key'], 'internal_wh_checkout_client_uq');
            $t->index(['shop_id', 'state'], 'internal_wh_checkout_pending_ix');
        });

        // Only shop owners receive these capabilities automatically. Other
        // operators need explicit grants, and platform administrators cannot buy.
        $owner = DB::table('roles')->where('name', 'owner')->value('id');
        foreach (self::PERMISSIONS as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name]);
            $id = DB::table('permissions')->where('name', $name)->value('id');
            DB::table('permission_role')->insertOrIgnore(['role_id' => $owner, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_warehouse_checkouts');
        DB::table('permissions')->whereIn('name', self::PERMISSIONS)->delete();
    }
};
