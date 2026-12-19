<?php

namespace Tests\Feature\Evolution;

use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\OrigineMouvement;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\ExigeBaseDeTestIsolee;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Mission corrective finale, scénarios nécessitant des transactions VALIDÉES
 * (base de test locale et jetable uniquement) :
 * - 17 : migration D2 appliquée à des mouvements existants ;
 * - 22 : D3, stock modifié par une autre connexion pendant l'attribution.
 */
class CorrectifsFinauxTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use ExigeBaseDeTestIsolee;

    private const MIGRATION_D2 = '2026_11_29_000006_tracer_l_origine_des_mouvements_de_stock';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exigerBaseDeTestIsolee();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_d2_17_migration_des_mouvements_existants_sans_invention(): void
    {
        // Les migrations postérieures à D2 sont annulées puis réappliquées avec elle.
        $posterieures = DB::table('migrations')->where('migration', '>=', self::MIGRATION_D2)->count();
        $this->assertGreaterThanOrEqual(1, $posterieures);
        $u = User::factory()->create();
        $a = EtatStockHistorique::fabrique(['stock_disponible' => 50]);
        $d = Demande::factory()->create(['user_id' => $u->id]);
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-HIST-01', 'date' => '2026-11-01', 'montant' => 1,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Livrée', 'validation' => 1, 'livraison' => 1, 'archiver' => 0]);

        // Retour à l'état antérieur : les mouvements n'ont pas encore d'origine.
        Artisan::call('migrate:rollback', ['--step' => $posterieures, '--force' => true]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('mouvement_stocks', 'source_type'));
        $insert = fn (string $type, string $motif) => DB::table('mouvement_stocks')->insertGetId(['article_id' => $a->id, 'type' => $type,
            'quantite' => 1, 'motif' => $motif, 'date_mouvement' => '2026-11-02', 'created_at' => now(), 'updated_at' => now()]);
        $ids = [
            'livraison' => $insert('SORTIE', 'Livraison demande N° '.$d->id),
            'livraison_orpheline' => $insert('SORTIE', 'Livraison demande N° 999999'),
            'livraison_mal_formee' => $insert('SORTIE', 'Livraison demande N° '.$d->id.' (bis)'),
            'reception' => $insert('ENTREE', 'Réception commande N° BC-HIST-01'),
            'reception_inconnue' => $insert('ENTREE', 'Réception commande N° BC-INCONNU'),
            'rebut' => $insert('REBUT', 'Cassé'),
            'entree_libre' => $insert('ENTREE', 'Stock initial'),
        ];
        $avant = DB::table('mouvement_stocks')->orderBy('id')->get(['id', 'article_id', 'type', 'quantite', 'motif', 'date_mouvement'])->toArray();

        Artisan::call('migrate', ['--force' => true]);

        $m = fn (string $cle) => DB::table('mouvement_stocks')->find($ids[$cle]);
        $this->assertSame([OrigineMouvement::DEMANDE, $d->id, $d->numero],
            [$m('livraison')->source_type, (int) $m('livraison')->source_id, $m('livraison')->reference_source]);
        $this->assertSame([OrigineMouvement::COMMANDE, $c->id, 'BC-HIST-01'],
            [$m('reception')->source_type, (int) $m('reception')->source_id, $m('reception')->reference_source]);
        foreach (['livraison_orpheline', 'livraison_mal_formee', 'reception_inconnue', 'rebut', 'entree_libre'] as $cle) {
            $this->assertSame([null, null, null], [$m($cle)->source_type, $m($cle)->source_id, $m($cle)->reference_source], "$cle : aucune origine inventée");
        }
        // Rien d'autre n'a changé (motifs compris).
        $this->assertEquals($avant, DB::table('mouvement_stocks')->orderBy('id')->get(['id', 'article_id', 'type', 'quantite', 'motif', 'date_mouvement'])->toArray());

        // L'anti-double livraison reconnaît la sortie reprise.
        $this->assertTrue($d->fresh()->aGenereDesMouvementsDeStock());
    }

    public function test_d3_22_stock_modifie_en_concurrence_pendant_l_attribution(): void
    {
        $gest = User::factory()->create();
        $gest->assignRole(['Demandeur', 'Gestionnaire']);
        $a = EtatStockHistorique::fabrique(['stock_disponible' => 7, 'libelle' => 'Toner']);
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente gestionnaire', 'validation_superieur' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 10]);

        // Une autre connexion verrouille l'article, ramène son stock à 3 et ne valide qu'après 1,5 s.
        $c = config('database.connections.mysql');
        $script = <<<'PHP'
$pdo = new PDO('mysql:host='.getenv('C_HOST').';port='.getenv('C_PORT').';dbname='.getenv('C_DB'), getenv('C_USER'), getenv('C_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->prepare('SELECT id FROM articles WHERE id = ? FOR UPDATE')->execute([(int) getenv('C_ARTICLE')]);
$pdo->prepare('UPDATE articles SET stock_disponible = 3 WHERE id = ?')->execute([(int) getenv('C_ARTICLE')]);
echo "verrou\n";
usleep(1500000);
$pdo->commit();
echo "valide\n";
PHP;
        $autre = new Process([PHP_BINARY, '-r', $script], null, ['C_HOST' => $c['host'], 'C_PORT' => (string) $c['port'], 'C_DB' => $c['database'],
            'C_USER' => $c['username'], 'C_PASS' => (string) $c['password'], 'C_ARTICLE' => (string) $a->id], null, 30);
        $autre->start();
        $autre->waitUntil(fn ($type, $sortie) => str_contains($sortie, 'verrou'));

        $debut = microtime(true);
        $this->actingAs($gest)->from('/x')->put(route('demandes.valider', $d), ['quantite_accordee' => [$a->id => 5]])
            ->assertSessionHas('error', 'La quantité accordée pour « Toner » (5) dépasse le stock disponible (3).');
        $attente = microtime(true) - $debut;
        $autre->wait();

        $this->assertStringContainsString('valide', $autre->getOutput());
        $this->assertGreaterThanOrEqual(1.0, $attente, 'L’attribution attend la fin de la modification concurrente du stock.');
        $this->assertNull(ArticleDemande::where('demande_id', $d->id)->value('quantite_accordee'));
        $this->assertSame(0, (int) $d->fresh()->validation_gestionnaire);
    }

    public function test_a_reprise_du_parametrage_des_articles_existants(): void
    {
        // Annule la migration du paramétrage (et celles qui la suivent), puis la réapplique.
        $n = DB::table('migrations')->where('migration', '>=', '2026_11_30_000001_memoriser_le_parametrage_des_articles')->count();
        Artisan::call('migrate:rollback', ['--step' => $n, '--force' => true]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('articles', 'parametre_le'));
        $cat = DB::table('categories')->insertGetId(['code' => 'C1', 'libelle' => 'C', 'created_at' => now(), 'updated_at' => now()]);
        $type = DB::table('type_articles')->insertGetId(['code' => 'T1', 'libelle' => 'T', 'created_at' => now(), 'updated_at' => now()]);
        $art = fn (string $code, ?float $prix) => DB::table('articles')->insertGetId(['code' => $code, 'libelle' => $code, 'prix_unitaire' => $prix,
            'stock_initial' => 0, 'stock_disponible' => 0, 'stock_securite' => 0, 'archiver' => 0, 'categorie_id' => $cat, 'type_article_id' => $type,
            'created_at' => '2026-10-01 08:00:00', 'updated_at' => '2026-10-02 09:00:00']);
        $parametre = $art('P1', 1500);
        $nonParametre = $art('N1', null);

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame('2026-10-02 09:00:00', (string) DB::table('articles')->where('id', $parametre)->value('parametre_le'));
        $this->assertNull(DB::table('articles')->where('id', $nonParametre)->value('parametre_le'), 'Aucune date inventée.');
        $this->assertTrue(Article::find($parametre)->estEligibleCatalogue());
        $this->assertFalse(Article::find($nonParametre)->estEligibleCatalogue());
    }
}
