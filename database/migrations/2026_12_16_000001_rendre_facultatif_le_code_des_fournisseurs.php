<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot G (décision validée, alignée sur le lot F) : le code fournisseur n'est
 * plus demandé, généré ni affiché. La colonne `fournisseurs.code` devient
 * FACULTATIVE (NULL autorisé) :
 * - aucune donnée modifiée : les anciens codes restent tels quels ;
 * - index d'unicité conservé (plusieurs NULL admis) ;
 * - aucune relation ne repose sur cette colonne (commandes.fournisseur_id).
 *
 * Sans cette migration, la création d'un fournisseur (désormais sans code)
 * échoue : à appliquer au déploiement, après sauvegarde.
 * Modification native MySQL/MariaDB (pas de doctrine/dbal), VARCHAR(255).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->modifier(true);
    }

    /** Retour arrière seulement si aucun fournisseur n'est sans code. */
    public function down(): void
    {
        if (DB::table('fournisseurs')->whereNull('code')->exists()) {
            throw new RuntimeException('Retour arrière impossible : la table fournisseurs contient des lignes sans code.');
        }
        $this->modifier(false);
    }

    private function modifier(bool $facultatif): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `fournisseurs` MODIFY `code` VARCHAR(255) '.($facultatif ? 'NULL' : 'NOT NULL'));

            return;
        }

        Schema::table('fournisseurs', function ($t) use ($facultatif) {
            $t->string('code')->nullable($facultatif)->change();
        });
    }
};
