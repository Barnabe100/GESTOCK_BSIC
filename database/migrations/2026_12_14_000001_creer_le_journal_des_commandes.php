<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot C (C2, C3) : journal des décisions des commandes, sur le modèle de
 * historique_demandes. Une ligne par événement (soumission, rejet, nouvelle
 * soumission, validation), en ajout seul (garde dans HistoriqueCommande).
 *
 * Migration ADDITIVE : aucune table ni donnée existante n'est modifiée. Le
 * motif d'un rejet n'a pas d'autre emplacement : sans cette table, le rejet
 * d'une commande est refusé (erreur), jamais enregistré sans son motif.
 *
 * Créée, NON exécutée : à appliquer lors du déploiement (procédure de mise à
 * jour, après sauvegarde), puis contrôler avec « php artisan gestok:verifier-prerequis ».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historique_commandes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commande_id')->constrained('commandes')->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('statut_avant', 100)->nullable();
            $table->string('statut_apres', 100)->nullable();
            $table->text('motif')->nullable();
            $table->json('donnees')->nullable();
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['commande_id', 'id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_commandes');
    }
};
