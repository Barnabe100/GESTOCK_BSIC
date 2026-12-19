<?php

use App\Support\ClesEtrangeresProtegees;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot J (E-03, A-22) : plus aucune cascade entre entités organisationnelles.
 *
 * `departements.agence_id` et `services.departement_id` passent de CASCADE à
 * RESTRICT : la suppression d'une agence ou d'un département ne peut plus
 * effacer silencieusement ses départements ou services (les entités sont
 * désormais archivées, jamais supprimées).
 *
 * Sûreté (même méthode que H2e) : types et références orphelines contrôlés
 * pour les deux clés AVANT toute instruction DDL ; clés identifiées par
 * leurs colonnes ; idempotente et rejouable ; aucune donnée modifiée.
 * Retour arrière : retour des deux clés à CASCADE (état antérieur).
 */
return new class extends Migration
{
    public const CLES = [
        'departements_agence_id_foreign' => ['departements', 'agence_id', 'agences'],
        'services_departement_id_foreign' => ['services', 'departement_id', 'departements'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        ClesEtrangeresProtegees::appliquer(self::CLES, 'restrict', 'Lot J');
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        ClesEtrangeresProtegees::appliquer(self::CLES, 'cascade', 'Lot J (retour arrière)');
    }
};
