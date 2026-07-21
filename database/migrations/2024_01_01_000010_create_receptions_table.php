<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->uuid('warehouse_id');
            $table->date('reception_date');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('order_id')->references('id')->on('purchase_orders');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');
        });

        Schema::create('reception_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('reception_id');
            $table->uuid('order_item_id');
            $table->integer('cartons_received');
            $table->timestamps();

            $table->foreign('reception_id')->references('id')->on('receptions');
            $table->foreign('order_item_id')->references('id')->on('purchase_order_items');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reception_items');
        Schema::dropIfExists('receptions');
    }
};
