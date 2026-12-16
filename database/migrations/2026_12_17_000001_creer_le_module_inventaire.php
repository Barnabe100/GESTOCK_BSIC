<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Inventaire (D-01) : inventaires, lignes et journal en ajout seul.
 *
 * Migration ADDITIVE : aucune table ni donnée existante n'est modifiée ici.
 *
 * - `inventaire_lignes.article_engage` : copie de l'article tant que
 *   l'inventaire n'est ni validé ni abandonné, NULL ensuite. L'index unique
 *   garantit en base qu'un article n'appartient jamais à deux inventaires
 *   non clos, y compris en cas de créations simultanées.
 * - Instantané du comptage : stock théorique (registre), stock opérationnel
 *   (projection), dernier mouvement connu, horodatage et auteur.
 * - Aucune suppression en cascade vers les mouvements ni les articles.
 *
 * Créée, NON exécutée sur une base réelle : à appliquer lors du déploiement
 * (procédure de mise à jour, après sauvegarde).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventaires', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('reference', 20)->unique();
            $table->string('type', 10);
            $table->string('libelle', 255)->nullable();
            $table->date('date_debut');
            $table->date('date_fin');
            $table->string('statut', 20);
            $table->text('participants')->nullable();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('comptage_demarre_le')->nullable();
            $table->foreignId('soumis_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('soumis_le')->nullable();
            $table->foreignId('valide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('valide_le')->nullable();
            $table->foreignId('abandonne_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abandonne_le')->nullable();
            $table->timestamps();

            $table->index(['statut', 'id']);
        });

        Schema::create('inventaire_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventaire_id')->constrained('inventaires')->restrictOnDelete();
            $table->foreignId('article_id')->constrained('articles')->restrictOnDelete();
            $table->unsignedBigInteger('article_engage')->nullable()->unique();
            $table->string('article_code', 255)->nullable();
            $table->string('article_libelle', 255);
            $table->string('statut_comptage', 20)->default('NON_COMPTE');

            // Instantané pris au moment de la saisie (jamais recalculé ensuite).
            $table->integer('stock_theorique')->nullable();
            $table->integer('stock_operationnel')->nullable();
            $table->integer('ecart_projection')->nullable();
            $table->unsignedBigInteger('dernier_mouvement_id')->nullable();
            $table->integer('quantite_physique')->nullable();
            $table->integer('ecart')->nullable();
            $table->timestamp('compte_le')->nullable();
            $table->foreignId('compte_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif_ecart')->nullable();

            // Régularisation explicite de la projection (distincte de l'ajustement physique).
            $table->boolean('regularisation_projection')->default(false);
            $table->text('motif_regularisation')->nullable();
            $table->integer('projection_avant_regularisation')->nullable();
            $table->integer('projection_apres_regularisation')->nullable();

            // Résultat de la validation.
            $table->unsignedBigInteger('mouvement_id')->nullable()->unique();
            $table->integer('ajustement')->nullable();
            $table->timestamps();

            $table->unique(['inventaire_id', 'article_id']);
            $table->index(['article_id', 'compte_le']);
        });

        Schema::create('historique_inventaires', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventaire_id')->constrained('inventaires')->restrictOnDelete();
            $table->unsignedBigInteger('inventaire_ligne_id')->nullable();
            $table->string('reference', 20);
            $table->string('action', 40);
            $table->string('statut_avant', 20)->nullable();
            $table->string('statut_apres', 20)->nullable();
            $table->unsignedBigInteger('article_id')->nullable();
            $table->string('article', 255)->nullable();
            $table->json('valeur_avant')->nullable();
            $table->json('valeur_apres')->nullable();
            $table->text('motif')->nullable();
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['inventaire_id', 'id']);
            $table->index(['effectue_par', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_inventaires');
        Schema::dropIfExists('inventaire_lignes');
        Schema::dropIfExists('inventaires');
    }
};
