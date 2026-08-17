<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Envoi de la base SQLite complète d'un poste vers le serveur.
        // Le FICHIER va sur le disque (storage/app/backups, monté en bind) ; cette
        // table ne porte que ses métadonnées — on ne met pas 30 Mo dans Postgres.
        Schema::create('database_backups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('poste_label');              // « bureau », « portable »…
            $table->string('stored_path');              // chemin relatif dans le disque local
            $table->string('original_name')->nullable();
            $table->bigInteger('size_bytes');
            $table->string('sha256', 64);
            $table->string('app_version')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('poste_label');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backups');
    }
};
