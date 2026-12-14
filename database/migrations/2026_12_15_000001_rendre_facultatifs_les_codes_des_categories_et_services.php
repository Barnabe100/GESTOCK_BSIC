<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot F (décision validée) : les codes des catégories et des services ne sont
 * plus demandés, générés ni affichés. Les colonnes `code` deviennent donc
 * FACULTATIVES (NULL autorisé) :
 * - aucune donnée n'est modifiée : les anciens codes restent tels quels
 *   (historique) ;
 * - l'index d'unicité existant est conservé (plusieurs NULL sont admis) ;
 * - aucune relation ne repose sur ces colonnes (clés étrangères par id).
 *
 * Sans cette migration, la création d'une catégorie ou d'un service (désormais
 * sans code) échoue : à appliquer au déploiement, après sauvegarde.
 *
 * Pas de doctrine/dbal dans le projet : modification native de la colonne
 * pour MySQL/MariaDB (type et longueur d'origine : VARCHAR(255)).
 */
return new class extends Migration
{
    private const TABLES = ['categories', 'services'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->modifier($table, true);
        }
    }

    /**
     * Retour arrière possible seulement si aucune ligne n'a de code vide :
     * les enregistrements créés sans code devraient d'abord en recevoir un.
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->whereNull('code')->exists()) {
                throw new RuntimeException("Retour arrière impossible : la table {$table} contient des lignes sans code.");
            }
        }
        foreach (self::TABLES as $table) {
            $this->modifier($table, false);
        }
    }

    private function modifier(string $table, bool $facultatif): void
    {
        $pilote = DB::connection()->getDriverName();

        if (in_array($pilote, ['mysql', 'mariadb'], true)) {
            DB::statement(sprintf(
                'ALTER TABLE `%s` MODIFY `code` VARCHAR(255) %s',
                $table,
                $facultatif ? 'NULL' : 'NOT NULL'
            ));

            return;
        }

        Schema::table($table, function ($t) use ($facultatif) {
            $t->string('code')->nullable($facultatif)->change();
        });
    }
};
