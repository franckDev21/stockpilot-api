<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('product_id');
            $table->uuid('warehouse_id');
            $table->string('size');
            $table->integer('quantity');
            $table->enum('movement_type', ['reception', 'transfer_in', 'transfer_out', 'sale', 'adjustment', 'loss']);
            $table->uuid('reference_id')->nullable();
            $table->string('reference_type')->nullable();
            $table->integer('unit_cost_fcfa')->nullable();
            $table->date('movement_date');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('products');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');

            $table->index('product_id');
            $table->index('warehouse_id');
            $table->index('movement_date');
            $table->index('reference_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
