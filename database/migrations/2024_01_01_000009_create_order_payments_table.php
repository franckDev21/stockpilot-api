<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id');
            $table->integer('amount_fcfa');
            $table->date('payment_date');
            $table->enum('type', ['deposit', 'balance', 'full']);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('purchase_orders');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payments');
    }
};
