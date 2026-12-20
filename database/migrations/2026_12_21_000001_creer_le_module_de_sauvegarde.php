<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module de sauvegarde et de restauration : catalogue, politiques, réglages,
 * vérifications, demandes de restauration, restaurations et journal.
 *
 * - Création de tables seulement : aucune donnée existante n'est modifiée.
 * - Les manifestes enregistrés à côté des archives font foi : le catalogue
 *   peut être reconstruit (gestok:sauvegarde:inventorier) s'il est perdu ou
 *   ramené à un état antérieur par une restauration.
 * - Les clés vers `users` sont en SET NULL (les comptes ne sont jamais
 *   supprimés physiquement ; les journaux conservent le nom de l'auteur).
 *
 * Créée, NON exécutée sur une base réelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sauvegarde_politiques', function (Blueprint $table) {
            $table->id();
            $table->string('nom', 100)->unique();
            $table->boolean('active')->default(true);
            $table->string('frequence', 15); // quotidienne, hebdomadaire, mensuelle
            $table->json('jours')->nullable(); // hebdomadaire : jours ISO 1 (lundi) à 7
            $table->unsignedTinyInteger('jour_du_mois')->nullable(); // mensuelle : 1 à 28
            $table->string('heure', 5); // HH:MM, fuseau de l'application
            $table->unsignedSmallInteger('conserver_quotidiennes')->default(7);
            $table->unsignedSmallInteger('conserver_hebdomadaires')->default(4);
            $table->unsignedSmallInteger('conserver_mensuelles')->default(12);
            $table->unsignedSmallInteger('duree_max_jours')->nullable();
            $table->timestamp('derniere_execution_le')->nullable();
            $table->timestamp('prochaine_execution_le')->nullable()->index();
            $table->foreignId('modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sauvegarde_parametres', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('minimum_verifiees')->default(3);
            $table->unsignedSmallInteger('conservation_manuelles_jours')->default(90);
            $table->unsignedTinyInteger('seuil_alerte_pourcent')->default(15);
            $table->unsignedInteger('seuil_alerte_mo')->default(2048);
            $table->timestamp('dernier_passage_planificateur_le')->nullable();
            $table->foreignId('modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sauvegardes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('politique_id')->nullable()->constrained('sauvegarde_politiques')->nullOnDelete();
            $table->string('type', 15); // manuelle, automatique
            $table->text('motif')->nullable();
            $table->string('statut', 20)->index();
            $table->boolean('protegee')->default(false);
            $table->text('protection_motif')->nullable();
            $table->foreignId('protegee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('protegee_le')->nullable();
            $table->string('fichier')->nullable();
            $table->unsignedBigInteger('taille')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('cle_id', 32)->nullable();
            $table->string('moteur', 10)->nullable();
            $table->string('version_serveur', 100)->nullable();
            $table->string('outil')->nullable();
            $table->string('base_source', 64)->nullable();
            $table->string('version_application', 50)->nullable();
            $table->string('commit', 64)->nullable();
            $table->timestamp('demarree_le')->nullable();
            $table->timestamp('terminee_le')->nullable();
            $table->unsignedBigInteger('duree_ms')->nullable();
            $table->timestamp('verifiee_standard_le')->nullable();
            $table->timestamp('verifiee_complete_le')->nullable();
            $table->text('erreur')->nullable();
            $table->foreignId('demandee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('supprimee_le')->nullable();
            $table->text('suppression_motif')->nullable();
            $table->foreignId('supprimee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['politique_id', 'statut']);
        });

        Schema::create('sauvegarde_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sauvegarde_id')->constrained('sauvegardes')->restrictOnDelete();
            $table->string('niveau', 10); // standard, complete
            $table->string('statut', 15)->index(); // demandee, en_cours, reussie, echec
            $table->json('details')->nullable();
            $table->unsignedBigInteger('duree_ms')->nullable();
            $table->foreignId('demandee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('demarree_le')->nullable();
            $table->timestamp('terminee_le')->nullable();
            $table->timestamps();
        });

        Schema::create('restauration_demandes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sauvegarde_id')->constrained('sauvegardes')->restrictOnDelete();
            $table->string('base_cible', 64)->unique();
            $table->text('motif');
            $table->string('statut', 15)->index(); // en_attente, approuvee, refusee, annulee, en_cours, terminee, echec
            $table->boolean('reconstituer_declencheurs')->default(false);
            $table->foreignId('demandeur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approbateur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decision_le')->nullable();
            $table->text('decision_motif')->nullable();
            $table->timestamps();
        });

        Schema::create('restaurations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('type', 10); // demande, essai
            $table->foreignId('restauration_demande_id')->nullable()->constrained('restauration_demandes')->restrictOnDelete();
            $table->foreignId('sauvegarde_id')->constrained('sauvegardes')->restrictOnDelete();
            $table->string('base_cible', 64)->index();
            $table->boolean('base_creee')->default(false);
            $table->boolean('conservee')->default(true);
            $table->timestamp('base_supprimee_le')->nullable();
            $table->string('statut', 25)->index(); // en_cours, reussie, reussie_avec_anomalies, echec
            $table->boolean('reconstitution_declencheurs')->default(false);
            $table->timestamp('demarree_le')->nullable();
            $table->timestamp('terminee_le')->nullable();
            $table->json('rapport')->nullable();
            $table->text('erreur')->nullable();
            $table->string('execute_par', 100)->nullable();
            $table->foreignId('lancee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('historique_sauvegardes', function (Blueprint $table) {
            $table->id();
            $table->string('objet_type', 20);
            $table->unsignedBigInteger('objet_id')->nullable();
            $table->string('objet_libelle')->nullable();
            $table->string('action', 40)->index();
            $table->json('details')->nullable();
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur')->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->index(['objet_type', 'objet_id']);
        });

        // Réglages globaux : une seule ligne, valeurs par défaut prudentes.
        DB::table('sauvegarde_parametres')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_sauvegardes');
        Schema::dropIfExists('restaurations');
        Schema::dropIfExists('restauration_demandes');
        Schema::dropIfExists('sauvegarde_verifications');
        Schema::dropIfExists('sauvegardes');
        Schema::dropIfExists('sauvegarde_parametres');
        Schema::dropIfExists('sauvegarde_politiques');
    }
};
