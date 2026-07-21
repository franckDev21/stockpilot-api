<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carton_size_compositions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_item_id');
            $table->string('size');
            $table->integer('pairs_count');

            $table->foreign('order_item_id')->references('id')->on('purchase_order_items');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carton_size_compositions');
    }
};
