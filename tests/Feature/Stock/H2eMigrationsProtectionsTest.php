<?php

namespace Tests\Feature\Stock;

use App\Models\MouvementStock;
use App\Support\ProtectionsBase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * H2e : migration des protections en base, sur de VRAIES migrations
 * (DatabaseMigrations : les instructions DDL valident implicitement toute
 * transaction, elles ne peuvent pas être annulées par RefreshDatabase).
 *
 * - installation complète sur une base neuve ;
 * - retour arrière de la SEULE migration H2e, puis nouvelle exécution sur une
 *   base déjà initialisée et contenant des données ;
 * - déclencheurs historiques jamais supprimés par la migration H2e ;
 * - références orphelines : migration interrompue, rien n'est modifié ;
 * - vérification : déclencheur absent, au contenu altéré ou clé revenue en
 *   CASCADE détectés (code de sortie non nul, gestok:verifier-prerequis aussi).
 */
class H2eMigrationsProtectionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;

    private const MIGRATION = '2026_12_18_000001_proteger_les_mouvements_de_stock_en_base';

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    /** @return array<string, string> déclencheurs présents => propriétaire */
    private function declencheurs(): array
    {
        return DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->orderBy('TRIGGER_NAME')->pluck('DEFINER', 'TRIGGER_NAME')->all();
    }

    /** @return array<string, string> « table.colonne » => règle ON DELETE, pour les trois clés M-2 */
    private function regles(): array
    {
        $regles = [];
        foreach (ProtectionsBase::CLES_RESTRICT as [$table, $colonne, $reference]) {
            $regles["{$table}.{$colonne}"] = (string) DB::table('information_schema.KEY_COLUMN_USAGE as k')
                ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', fn ($j) => $j->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME'))
                ->where('k.TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('k.TABLE_NAME', $table)->where('k.COLUMN_NAME', $colonne)
                ->where('k.REFERENCED_TABLE_NAME', $reference)->value('r.DELETE_RULE');
        }

        return $regles;
    }

    private function migrationEnregistree(): bool
    {
        return DB::table('migrations')->where('migration', self::MIGRATION)->exists();
    }

    /**
     * Retour arrière de la SEULE migration H2e, par la commande de la procédure
     * de mise à jour (§ 4 bis : migrate:rollback --path). Lot JF : une migration
     * plus récente existe désormais ; elle doit rester en place.
     */
    private function revenirAvantH2e(): void
    {
        $avant = DB::table('migrations')->pluck('migration')->all();
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => 'database/migrations/'.self::MIGRATION.'.php']));
        $this->assertFalse($this->migrationEnregistree(), 'Le retour arrière ciblé retire la migration H2e.');
        $this->assertSame(array_values(array_diff($avant, [self::MIGRATION])), DB::table('migrations')->pluck('migration')->all(),
            'Le retour arrière ciblé ne touche qu’à la migration H2e.');
    }

    private function rebuter(int $articleId, int $q): void
    {
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $articleId),
            ['quantite' => $q, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])->assertSessionHas('success');
    }

    public function test_installation_complete_sur_une_base_neuve(): void
    {
        // DatabaseMigrations a exécuté migrate:fresh : toutes les migrations, sur une base vide.
        $this->assertTrue($this->migrationEnregistree());
        $this->assertSame(array_keys(ProtectionsBase::DEFINITIONS), array_values(array_intersect(array_keys(ProtectionsBase::DEFINITIONS), array_keys($this->declencheurs()))));
        $this->assertSame(['mouvement_stocks.article_id' => 'RESTRICT', 'articles.categorie_id' => 'RESTRICT', 'articles.type_article_id' => 'RESTRICT'], $this->regles());
        $this->assertTrue(ProtectionsBase::conformes());
        $this->artisan('gestok:verifier-protections-base')->assertExitCode(0)->run();

        // Propriétaire : le compte de migration.
        $courant = str_replace(['`', "'"], '', (string) DB::selectOne('SELECT CURRENT_USER() AS u')->u);
        $attendus = array_fill_keys(array_keys(ProtectionsBase::DEFINITIONS), $courant);
        $proprietaires = array_intersect_key($this->declencheurs(), ProtectionsBase::DEFINITIONS);
        ksort($attendus);
        ksort($proprietaires);
        $this->assertSame($attendus, $proprietaires);
    }

    public function test_retour_arriere_de_la_seule_migration_h2e_puis_nouvelle_execution_sur_une_base_initialisee(): void
    {
        $this->preparerInventaire();
        $a = $this->article('Ramette', 10);
        $this->rebuter($a->id, 2);
        $donnees = [DB::table('mouvement_stocks')->get()->map(fn ($l) => (array) $l)->all(), DB::table('articles')->get()->map(fn ($l) => (array) $l)->all()];

        // Retour arrière : déclencheurs H2e supprimés, historiques CONSERVÉS, clés revenues en CASCADE.
        $this->revenirAvantH2e();
        $presents = array_keys($this->declencheurs());
        $this->assertSame(['demandes_interdire_suppression_si_mouvements', 'mouvements_origine_immuable'], $presents);
        $this->assertSame(['mouvement_stocks.article_id' => 'CASCADE', 'articles.categorie_id' => 'CASCADE', 'articles.type_article_id' => 'CASCADE'], $this->regles());
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_modification_interdite (h2e) : ABSENT')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_suppression_interdite (h2e) : ABSENT')
            ->expectsOutputToContain('ON DELETE CASCADE : RESTRICT attendu')
            ->assertExitCode(1)->run();
        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Protections en base : absentes, incorrectes ou impossibles à vérifier')->assertFailed()->run();

        // Nouvelle exécution sur la base initialisée (données présentes, conservées).
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertTrue($this->migrationEnregistree());
        $this->assertTrue(ProtectionsBase::conformes());
        $this->assertSame($donnees, [DB::table('mouvement_stocks')->get()->map(fn ($l) => (array) $l)->all(), DB::table('articles')->get()->map(fn ($l) => (array) $l)->all()]);

        // Rejouable : un second retour arrière puis une nouvelle exécution redonnent le même état.
        $this->revenirAvantH2e();
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertTrue(ProtectionsBase::conformes());
        $this->artisan('gestok:verifier-protections-base')->assertExitCode(0)->run();
    }

    public function test_les_declencheurs_historiques_absents_sont_recrees_par_la_migration_h2e(): void
    {
        $this->revenirAvantH2e();
        DB::unprepared('DROP TRIGGER IF EXISTS mouvements_origine_immuable');
        DB::unprepared('DROP TRIGGER IF EXISTS demandes_interdire_suppression_si_mouvements');

        $this->assertSame(0, Artisan::call('migrate'));

        $this->assertSame(array_keys(ProtectionsBase::DEFINITIONS), array_values(array_intersect(array_keys(ProtectionsBase::DEFINITIONS), array_keys($this->declencheurs()))));
        $this->assertTrue(ProtectionsBase::conformes());
    }

    public function test_references_orphelines_migration_interrompue_sans_aucune_modification(): void
    {
        $this->preparerInventaire();
        $a = $this->article('Ramette', 10);
        $this->revenirAvantH2e();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $orphelin = DB::table('mouvement_stocks')->insertGetId(['article_id' => 999999, 'type' => 'ENTREE', 'quantite' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('articles')->where('id', $a->id)->update(['categorie_id' => 888888]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        try {
            Artisan::call('migrate');
            $this->fail('La migration H2e devait s’interrompre sur les références orphelines.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('références orphelines détectées', $e->getMessage());
            $this->assertStringContainsString("1 mouvements dont l’article n’existe pas (identifiants : {$orphelin})", $e->getMessage());
            $this->assertStringContainsString("1 articles dont la catégorie n’existe pas (identifiants : {$a->id})", $e->getMessage());
        }

        // Rien n'a été modifié ni corrigé automatiquement.
        $this->assertFalse($this->migrationEnregistree());
        $this->assertSame(['mouvement_stocks.article_id' => 'CASCADE', 'articles.categorie_id' => 'CASCADE', 'articles.type_article_id' => 'CASCADE'], $this->regles());
        $this->assertArrayNotHasKey('mouvements_modification_interdite', $this->declencheurs());
        $this->assertTrue(DB::table('mouvement_stocks')->where('id', $orphelin)->exists());
        $this->assertSame(888888, (int) DB::table('articles')->where('id', $a->id)->value('categorie_id'));

        // Une fois les données traitées (par l'exploitant), la migration aboutit.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('mouvement_stocks')->where('id', $orphelin)->delete();
        DB::table('articles')->where('id', $a->id)->update(['categorie_id' => \App\Models\Categorie::factory()->create()->id]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertTrue(ProtectionsBase::conformes());
    }

    public function test_verification_detecte_declencheur_absent_altere_et_cle_en_cascade(): void
    {
        $this->assertTrue(ProtectionsBase::conformes());

        // Déclencheur présent sous le bon nom, mais qui ne protège plus rien.
        DB::unprepared('DROP TRIGGER mouvements_suppression_interdite');
        DB::unprepared("CREATE TRIGGER mouvements_suppression_interdite BEFORE DELETE ON mouvement_stocks FOR EACH ROW BEGIN SET @gestok_rien = 1; END");
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_suppression_interdite (h2e) : présent mais NON CONFORME : contenu différent de la protection attendue')
            ->assertExitCode(1)->run();
        $this->assertThrows(fn () => ProtectionsBase::exigerProtectionsConformes(), RuntimeException::class, 'mouvements_suppression_interdite');

        // Déclencheur absent.
        DB::unprepared('DROP TRIGGER mouvements_modification_interdite');
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_modification_interdite (h2e) : ABSENT')->assertExitCode(1)->run();

        // Restauration du groupe H2e, puis clé revenue en CASCADE.
        ProtectionsBase::creer(ProtectionsBase::GROUPE_H2E);
        $this->assertTrue(ProtectionsBase::conformes());
        DB::statement('ALTER TABLE articles DROP FOREIGN KEY articles_categorie_id_foreign');
        DB::statement('ALTER TABLE articles ADD CONSTRAINT articles_categorie_id_foreign FOREIGN KEY (categorie_id) REFERENCES categories (id) ON DELETE CASCADE');
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain('[ANOMALIE] Clé étrangère articles.categorie_id → categories : articles_categorie_id_foreign, ON DELETE CASCADE : RESTRICT attendu')
            ->assertExitCode(1)->run();
        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Clé étrangère articles.categorie_id')->assertFailed()->run();

        // L'application de RESTRICT est idempotente et ne touche que la clé à corriger.
        ProtectionsBase::appliquerRestrict();
        $this->assertTrue(ProtectionsBase::conformes());
    }

    public function test_les_protections_s_appliquent_juste_apres_la_migration(): void
    {
        $this->preparerInventaire();
        $a = $this->article('Ramette', 10);
        $this->rebuter($a->id, 1);
        $m = MouvementStock::sole();

        $this->assertThrows(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->update(['quantite' => 5]), QueryException::class, 'immuable');
        $this->assertThrows(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->delete(), QueryException::class, 'suppression interdite');
        $this->assertThrows(fn () => DB::table('articles')->where('id', $a->id)->delete(), QueryException::class, '1451');
        $this->assertSame(1, (int) DB::table('mouvement_stocks')->where('id', $m->id)->value('quantite'));
    }
}
