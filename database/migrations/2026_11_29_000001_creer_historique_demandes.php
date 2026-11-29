<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Évolution du module Demandes, lot 2 (décision D6) : journal des décisions.
 *
 * Une ligne par événement du circuit (création, soumission, validations,
 * rejets, quantités accordées, livraison, réception), en ajout seul : les
 * événements ne sont jamais modifiés ni supprimés par les opérations
 * ordinaires (garde dans le modèle HistoriqueDemande).
 *
 * Migration additive : aucune table ni donnée existante n'est modifiée ; les
 * colonnes commentaire_* des demandes sont conservées avec leurs valeurs (D10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historique_demandes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('demande_id')->constrained('demandes')->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('etape', 30);
            $table->string('statut_avant', 100)->nullable();
            $table->string('statut_apres', 100)->nullable();
            $table->text('motif')->nullable();
            $table->json('donnees')->nullable();
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['demande_id', 'id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_demandes');
    }
};
