<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un versement unique peut être réparti sur plusieurs commandes d'un même
 * fournisseur (débordement FIFO côté desktop). Les lignes issues du même
 * versement partagent ce group id, ce qui permet d'en réimprimer le reçu.
 *
 * Nullable : les paiements déjà enregistrés restent valides tels quels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->uuid('payment_group_id')->nullable()->after('type');
            $table->index('payment_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropIndex(['payment_group_id']);
            $table->dropColumn('payment_group_id');
        });
    }
};
