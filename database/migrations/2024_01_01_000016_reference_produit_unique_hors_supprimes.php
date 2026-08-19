<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * L'unicite de `products.reference` ignorait la suppression logique.
 *
 * Le poste, lui, a un index PARTIEL depuis le 22/07 : il rend la reference d'un
 * produit supprime a nouveau disponible. Le serveur la gardait prise pour
 * toujours -- donc le jour ou le client reutilise la reference d'un produit
 * supprime, son envoi est refuse definitivement, sans qu'il puisse rien y faire.
 *
 * Meme famille de bug que celui du backoffice FEUJIO (11/08) : un index unique
 * aveugle au soft delete transforme une suppression en reservation eternelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        // La base de production est PostgreSQL ; la suite de tests tourne sur
        // SQLite, qui ne sait pas retirer une contrainte de colonne (il faudrait
        // reconstruire la table). Le poste a deja son index partiel, pose a la
        // creation de sa base : il n'y a rien a rattraper la-bas.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_reference_unique');
        DB::statement('DROP INDEX IF EXISTS products_reference_unique');
        DB::statement('CREATE UNIQUE INDEX products_reference_unique ON products (reference) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS products_reference_unique');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_reference_unique UNIQUE (reference)');
    }
};
