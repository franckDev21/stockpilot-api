<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference');
            $table->uuid('customer_id')->nullable();
            $table->uuid('warehouse_id');
            $table->date('sale_date');
            $table->string('sale_type');               // wholesale | retail
            $table->integer('total_amount_fcfa')->default(0);
            $table->integer('paid_amount_fcfa')->default(0);
            $table->string('status')->default('pending'); // pending | partial | paid
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('warehouse_id')->references('id')->on('warehouses');

            $table->index('customer_id');
            $table->index('sale_date');
        });

        // Unicité de la référence AVEUGLE AU SOFT DELETE = piège déjà vécu deux fois
        // (products.reference côté desktop, puis l'audit des index uniques côté Feujio) :
        // une vente supprimée garderait sa référence réservée à vie. Index partiel.
        DB::statement(
            'CREATE UNIQUE INDEX sales_reference_unique ON sales (reference) WHERE deleted_at IS NULL'
        );

        Schema::create('sale_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('sale_id');
            $table->uuid('product_id');
            $table->string('size');
            $table->integer('quantity');              // paires
            $table->integer('unit_price_fcfa');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('sale_id')->references('id')->on('sales');
            $table->foreign('product_id')->references('id')->on('products');

            $table->index('sale_id');
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('sale_id');
            $table->integer('amount_fcfa');
            $table->date('payment_date');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('sale_id')->references('id')->on('sales');

            $table->index('sale_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
