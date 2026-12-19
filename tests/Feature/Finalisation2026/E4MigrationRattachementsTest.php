<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Departement;
use App\Support\ClesEtrangeresProtegees;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Lot J : migration 2026_12_20_000003 sur de vraies migrations
 * (DatabaseMigrations), y compris sur des structures dérivées d'une base
 * existante : clé en CASCADE, clé absente, référence orpheline.
 */
class E4MigrationRattachementsTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = '2026_12_20_000003_proteger_les_rattachements_organisationnels';

    private const CLES = [
        'departements_agence_id_foreign' => ['departements', 'agence_id', 'agences'],
        'services_departement_id_foreign' => ['services', 'departement_id', 'departements'],
    ];

    private function chemin(): string
    {
        return 'database/migrations/'.self::MIGRATION.'.php';
    }

    private function revenirEnArriere(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $this->chemin()]));
        $this->assertSame(['departements.agence_id' => 'CASCADE', 'services.departement_id' => 'CASCADE'], ClesEtrangeresProtegees::regles(self::CLES));
    }

    public function test_retour_arriere_puis_nouvelle_execution(): void
    {
        $this->revenirEnArriere();
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $this->chemin(), '--force' => true]));
        $this->assertSame(['departements.agence_id' => 'RESTRICT', 'services.departement_id' => 'RESTRICT'], ClesEtrangeresProtegees::regles(self::CLES));

        // Rejouable : déjà en RESTRICT, aucune instruction de schéma.
        $ddl = [];
        DB::listen(function ($q) use (&$ddl) {
            if (preg_match('/^\s*alter/i', $q->sql)) {
                $ddl[] = $q->sql;
            }
        });
        ClesEtrangeresProtegees::appliquer(self::CLES, 'restrict', 'essai');
        $this->assertSame([], $ddl);
    }

    public function test_reference_orpheline_aucune_cle_modifiee(): void
    {
        $this->revenirEnArriere();
        $departement = Departement::factory()->create();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $orphelin = DB::table('services')->insertGetId(['nom' => 'Orphelin', 'departement_id' => 999999, 'archiver' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        try {
            Artisan::call('migrate', ['--path' => $this->chemin(), '--force' => true]);
            $this->fail('La migration devait s’interrompre.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('aucune contrainte modifiée', $e->getMessage());
            $this->assertStringContainsString("services.departement_id : références orphelines (identifiants : {$orphelin})", $e->getMessage());
        }
        $this->assertSame(['departements.agence_id' => 'CASCADE', 'services.departement_id' => 'CASCADE'], ClesEtrangeresProtegees::regles(self::CLES));
        $this->assertFalse(DB::table('migrations')->where('migration', self::MIGRATION)->exists());

        // Donnée traitée par l'exploitant : la migration aboutit.
        DB::table('services')->where('id', $orphelin)->update(['departement_id' => $departement->id]);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $this->chemin(), '--force' => true]));
        $this->assertSame(['departements.agence_id' => 'RESTRICT', 'services.departement_id' => 'RESTRICT'], ClesEtrangeresProtegees::regles(self::CLES));
    }

    public function test_cle_absente_sur_une_base_derivee_creee_en_restrict(): void
    {
        $this->revenirEnArriere();
        DB::statement('ALTER TABLE services DROP FOREIGN KEY services_departement_id_foreign');
        $this->assertNull(ClesEtrangeresProtegees::regles(self::CLES)['services.departement_id']);

        $this->assertSame(0, Artisan::call('migrate', ['--path' => $this->chemin(), '--force' => true]));
        $this->assertSame(['departements.agence_id' => 'RESTRICT', 'services.departement_id' => 'RESTRICT'], ClesEtrangeresProtegees::regles(self::CLES));
    }
}
