<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot JF (JF-5) : la base devient la source de vérité des jours fériés.
 *
 * Migration ADDITIVE (trois nouvelles tables), sans effet sur les données
 * existantes :
 * - jours_feries : un jour férié par date (jamais supprimé : désactivé, JF-2) ;
 * - calendriers_jours_feries : indicateur « année complète » (JF-4), même
 *   signification qu'avant (toutes les dates de l'année sont connues, fêtes
 *   mobiles comprises) ;
 * - historique_jours_feries : journal en ajout seul (avant, après, motif,
 *   auteur).
 *
 * Reprise : la liste tenue jusqu'ici dans config/tableaux_de_bord.php
 * (clé « jours_feries ») est recopiée telle quelle, avec les mêmes règles de
 * lecture (une entrée mal formée est ignorée), puis tracée (action « reprise »).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jours_feries', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('libelle', 150);
            $table->boolean('actif')->default(true);
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('desactive_le')->nullable();
            $table->foreignId('desactive_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motif_desactivation')->nullable();
            $table->timestamps();
            $table->index(['actif', 'date']);
        });

        Schema::create('calendriers_jours_feries', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('annee')->unique();
            $table->boolean('complet')->default(false);
            $table->timestamps();
        });

        Schema::create('historique_jours_feries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jour_ferie_id')->nullable()->constrained('jours_feries')->restrictOnDelete();
            $table->unsignedSmallInteger('annee');
            $table->string('action', 30);
            $table->json('avant')->nullable();
            $table->json('apres')->nullable();
            $table->text('motif')->nullable();
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['annee', 'id']);
        });

        $this->reprendreLaConfiguration();
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_jours_feries');
        Schema::dropIfExists('calendriers_jours_feries');
        Schema::dropIfExists('jours_feries');
    }

    /** Recopie de config('tableaux_de_bord.jours_feries'), mêmes règles de validation qu'avant. */
    private function reprendreLaConfiguration(): void
    {
        $annees = config('tableaux_de_bord.jours_feries', []);
        $maintenant = now();

        foreach (is_array($annees) ? $annees : [] as $annee => $definition) {
            if (filter_var($annee, FILTER_VALIDATE_INT) === false || ! is_array($definition)) {
                continue;
            }
            $complet = ($definition['complet'] ?? false) === true;
            DB::table('calendriers_jours_feries')->insert(['annee' => (int) $annee, 'complet' => $complet,
                'created_at' => $maintenant, 'updated_at' => $maintenant]);
            DB::table('historique_jours_feries')->insert(['jour_ferie_id' => null, 'annee' => (int) $annee,
                'action' => $complet ? 'annee_complete' : 'annee_incomplete', 'avant' => null,
                'apres' => json_encode(['complet' => $complet]), 'motif' => 'Reprise de config/tableaux_de_bord.php',
                'effectue_par' => null, 'created_at' => $maintenant, 'updated_at' => $maintenant]);

            $liste = is_array($definition['dates'] ?? null) ? $definition['dates'] : [];
            foreach ($liste as $date => $libelle) {
                $date = (string) $date;
                $valide = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1
                    && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    && (int) $m[1] === (int) $annee;
                if (! $valide || DB::table('jours_feries')->where('date', $date)->exists()) {
                    continue;
                }
                $libelle = mb_substr((string) $libelle, 0, 150);
                $id = DB::table('jours_feries')->insertGetId(['date' => $date, 'libelle' => $libelle, 'actif' => true,
                    'created_at' => $maintenant, 'updated_at' => $maintenant]);
                DB::table('historique_jours_feries')->insert(['jour_ferie_id' => $id, 'annee' => (int) $annee, 'action' => 'reprise',
                    'avant' => null, 'apres' => json_encode(['date' => $date, 'libelle' => $libelle]),
                    'motif' => 'Reprise de config/tableaux_de_bord.php', 'effectue_par' => null,
                    'created_at' => $maintenant, 'updated_at' => $maintenant]);
            }
        }
    }
};
