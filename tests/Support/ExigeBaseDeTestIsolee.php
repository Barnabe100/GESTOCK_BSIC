<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Garde des tests qui VALIDENT réellement des données (DatabaseMigrations,
 * transactions validées, processus concurrents) : ils ne s'exécutent que
 * sur une base de test isolée et jetable, quel que soit son nom exact.
 *
 * Remplace l'ancienne comparaison au nom figé « gestok_test », qui faisait
 * échouer ces tests sur toute autre base de test (par exemple une instance
 * MySQL 8 dédiée) sans rien apporter à la sécurité : la règle d'isolement
 * est celle de GardeBaseDeTest (environnement « testing », nom suffixé
 * « _test »), vérifiée ici sur la connexion EFFECTIVE.
 */
trait ExigeBaseDeTestIsolee
{
    protected function exigerBaseDeTestIsolee(): void
    {
        $connexion = config('database.default');
        $configuree = config("database.connections.{$connexion}.database");
        $effective = DB::connection()->getDatabaseName();

        $this->assertSame('mysql', $connexion, 'Ces tests exigent une base MySQL ou MariaDB.');
        $this->assertSame($configuree, $effective, 'La connexion effective doit être la base de test configurée.');
        $this->assertStringEndsWith(GardeBaseDeTest::SUFFIXE_OBLIGATOIRE, (string) $effective, 'Base de test isolée obligatoire.');
        GardeBaseDeTest::verifier((string) app()->environment(), (string) $connexion, $effective);
    }
}
