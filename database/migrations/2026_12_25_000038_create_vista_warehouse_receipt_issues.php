<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('vista_warehouse_receipt_issues', function(Blueprint $t){
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('vista_connection_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('order_item_id');
            $t->string('source_sku',150);
            $t->string('kind',20);
            $t->unsignedInteger('quantity');
            $t->text('note');
            $t->uuid('creation_key');
            $t->char('request_hash',64);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('operator_name')->nullable();
            $t->timestamps();
            $t->foreign(['shop_id','vista_connection_id'],'vwri_conn_fk')->references(['shop_id','id'])->on('vista_connections')->restrictOnDelete();
            $t->unique(['shop_id','creation_key'],'vwri_key_uq');
            $t->index(['vista_connection_id','order_id'],'vwri_order_ix');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('vista_warehouse_receipt_issues');
    }
};
