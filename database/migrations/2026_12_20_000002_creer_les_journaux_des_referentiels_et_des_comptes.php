<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lots J et L1 : journaux immuables des opérations sensibles.
 *
 * - historique_referentiels (M-05, A-28) : archivages, réactivations,
 *   modifications de prix, de seuils et de libellés des référentiels
 *   (articles, catégories, types, départements, services, fournisseurs) ;
 * - historique_comptes (C6) : blocages, déblocages, désactivations,
 *   réactivations et réinitialisations de mot de passe des comptes.
 *
 * Création de tables seulement (aucune donnée existante modifiée). Les
 * clés vers `users` sont en SET NULL (le libellé de l'auteur est conservé),
 * comme les autres journaux.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('historique_referentiels')) {
            Schema::create('historique_referentiels', function (Blueprint $table) {
                $table->id();
                $table->string('objet_type', 40);
                $table->unsignedBigInteger('objet_id');
                $table->string('objet_libelle')->nullable();
                $table->string('action', 40);
                $table->json('avant')->nullable();
                $table->json('apres')->nullable();
                $table->text('motif')->nullable();
                $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
                $table->string('auteur')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['objet_type', 'objet_id', 'id'], 'historique_referentiels_objet_index');
                $table->index(['action', 'created_at']);
            });
        }

        if (! Schema::hasTable('historique_comptes')) {
            Schema::create('historique_comptes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('compte_libelle')->nullable();
                $table->string('action', 40);
                $table->json('donnees')->nullable();
                $table->text('motif')->nullable();
                $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
                $table->string('auteur')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['user_id', 'id']);
                $table->index(['action', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_comptes');
        Schema::dropIfExists('historique_referentiels');
    }
};
