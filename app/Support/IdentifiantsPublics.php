<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Évolution du module Demandes, lot 3 (D11) : ajout NON destructif d'un
 * identifiant public ULID à une table existante (migrations).
 *
 * 1. colonne `ulid` nullable ajoutée ;
 * 2. chaque ligne existante reçoit un ULID (aucune autre colonne modifiée) ;
 * 3. colonne rendue obligatoire, avec contrainte d'unicité.
 */
class IdentifiantsPublics
{
    public static function ajouter(string $table, string $apres = 'id'): void
    {
        Schema::table($table, function (Blueprint $t) use ($apres) {
            $t->char('ulid', 26)->nullable()->after($apres);
        });

        DB::table($table)->whereNull('ulid')->orderBy('id')->select('id')
            ->chunkById(500, function ($lignes) use ($table) {
                foreach ($lignes as $ligne) {
                    DB::table($table)->where('id', $ligne->id)->update(['ulid' => strtolower((string) Str::ulid())]);
                }
            });

        // Passage à NOT NULL sans dépendance doctrine/dbal (MySQL et MariaDB).
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `{$table}` MODIFY `ulid` CHAR(26) NOT NULL");
        }

        Schema::table($table, function (Blueprint $t) use ($table) {
            $t->unique('ulid', "{$table}_ulid_unique");
        });
    }

    public static function retirer(string $table): void
    {
        Schema::table($table, function (Blueprint $t) use ($table) {
            $t->dropUnique("{$table}_ulid_unique");
            $t->dropColumn('ulid');
        });
    }
}
