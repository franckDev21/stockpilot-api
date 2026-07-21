<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference')->unique();
            $table->uuid('supplier_id');
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->enum('status', ['draft', 'confirmed', 'partial', 'complete', 'cancelled'])->default('confirmed');
            $table->integer('product_cost_fcfa')->default(0);
            $table->integer('freight_cost_fcfa')->default(0);
            $table->integer('customs_cost_fcfa')->default(0);
            $table->integer('other_costs_fcfa')->default(0);
            $table->integer('total_cost_fcfa')->default(0);
            $table->integer('simulated_sale_price_per_carton_fcfa')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('supplier_id')->references('id')->on('suppliers');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
