<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\AccessCatalog;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $t) {
            $t->unsignedBigInteger('laboratory_sequence')->default(0);
        });

        Schema::table('orders', function (Blueprint $t) {
            // Monetary values stay in the shop's minor unit, like the existing
            // order total, so quotes remain lossless for every supported currency.
            $t->json('intended_uses')->nullable();
            $t->unsignedBigInteger('subtotal_minor')->default(0);
            $t->decimal('discount_percent', 5, 2)->default(0);
            $t->unsignedBigInteger('discount_minor')->default(0);
            $t->timestamp('quoted_at')->nullable();
        });

        Schema::table('order_items', function (Blueprint $t) {
            // The original unique key made it impossible to use the same lens
            // catalogue product for both OD and OS.  Retain an indexed product
            // relationship but allow a product to occupy more than one optical slot.
            // Its (shop_id, order_id) left prefix also supports the parent FK,
            // so install this explicit replacement before removing the key.
            $t->index(['shop_id', 'order_id'], 'order_item_order_ix');
            $t->dropForeign(['shop_id', 'product_id']);
            $t->dropUnique(['shop_id', 'order_id', 'product_id']);
            $t->unsignedBigInteger('product_id')->nullable()->change();
            $t->string('line_type', 20)->default('product'); // product or service
            $t->string('slot', 30)->default('additional'); // frame, lens_od, lens_os, laboratory, additional
            $t->string('service_code', 80)->nullable();
            $t->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->index(['shop_id', 'order_id', 'slot'], 'order_item_slot_ix');
        });

        Schema::create('laboratory_jobs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('prescription_id')->nullable();
            $t->unsignedBigInteger('laboratory_supplier_id')->nullable();
            $t->unsignedBigInteger('purchase_order_id')->nullable();
            $t->string('number', 40);
            $t->string('status', 30)->default('ordered');
            $t->date('expected_on')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('quality_checked_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->json('order_snapshot');
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->foreign('shop_id', 'lab_job_shop_fk')->references('id')->on('shops')->restrictOnDelete();
            $t->foreign(['shop_id', 'order_id'], 'lab_job_order_fk')->references(['shop_id', 'id'])->on('orders')->restrictOnDelete();
            $t->foreign(['shop_id', 'customer_id'], 'lab_job_customer_fk')->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $t->foreign(['shop_id', 'customer_id', 'prescription_id'], 'lab_job_rx_fk')->references(['shop_id', 'customer_id', 'id'])->on('optical_records')->restrictOnDelete();
            $t->foreign(['shop_id', 'laboratory_supplier_id'], 'lab_job_supplier_fk')->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $t->foreign(['shop_id', 'purchase_order_id'], 'lab_job_po_fk')->references(['shop_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $t->unique(['shop_id', 'id'], 'lab_job_shop_id_uq');
            $t->unique(['shop_id', 'number'], 'lab_job_number_uq');
            $t->unique(['shop_id', 'order_id'], 'lab_job_order_uq');
            $t->index(['shop_id', 'status', 'expected_on'], 'lab_job_status_due_ix');
            $t->index(['shop_id', 'customer_id', 'created_at'], 'lab_job_customer_ix');
        });

        Schema::create('laboratory_job_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('laboratory_job_id');
            $t->string('action', 40);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->unsignedInteger('version');
            $t->text('reason')->nullable();
            $t->uuid('request_key')->nullable();
            $t->char('request_hash', 64)->nullable();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['shop_id', 'laboratory_job_id'], 'lab_event_job_fk')->references(['shop_id', 'id'])->on('laboratory_jobs')->restrictOnDelete();
            $t->unique(['shop_id', 'request_key'], 'lab_event_request_uq');
            $t->index(['shop_id', 'laboratory_job_id', 'id'], 'lab_event_job_ix');
        });

        $owner = DB::table('roles')->where('name', 'owner')->value('id');
        foreach (['laboratory.read', 'laboratory.write', 'laboratory.deliver'] as $name) {
            if (! DB::table('permissions')->where('name', $name)->exists()) {
                $id = DB::table('permissions')->insertGetId(['name' => $name]);
                DB::table('permission_role')->insert(['role_id' => $owner, 'permission_id' => $id]);
            }
        }
        AccessCatalog::install();
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', ['laboratory.read', 'laboratory.write', 'laboratory.deliver'])->delete();
        Schema::dropIfExists('laboratory_job_events');
        Schema::dropIfExists('laboratory_jobs');

        Schema::table('order_items', function (Blueprint $t) {
            $t->dropForeign(['shop_id', 'product_id']);
            $t->dropIndex('order_item_slot_ix');
            $t->dropColumn(['line_type', 'slot', 'service_code']);
            $t->unsignedBigInteger('product_id')->nullable(false)->change();
            $t->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $t->unique(['shop_id', 'order_id', 'product_id']);
            $t->dropIndex('order_item_order_ix');
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->dropColumn(['intended_uses', 'subtotal_minor', 'discount_percent', 'discount_minor', 'quoted_at']);
        });
        Schema::table('shops', fn (Blueprint $t) => $t->dropColumn('laboratory_sequence'));
    }
};
