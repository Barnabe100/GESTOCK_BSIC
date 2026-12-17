<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Demande;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Models\TypeArticle;
use App\Models\User;
use App\Stock\CoutStockInitial;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-6 : transactions RÉELLES (DatabaseMigrations) et concurrence (second
 * processus, vraies routes) sur la création, le paramétrage du stock initial
 * et la régularisation d'un stock initial négatif.
 */
class H2c6StockInitialTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    private const INTERBLOCAGE = 'Deadlock found when trying to get lock; try restarting transaction';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function chemin(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    private function donneesCreation(string $suffixe): array
    {
        $type = TypeArticle::firstWhere('code', 'ARTT') ?? TypeArticle::factory()->create(['code' => 'ARTT', 'libelle' => 'Type T', 'archiver' => 0]);

        return ['libelle' => 'Article '.$suffixe, 'categorie_id' => (Categorie::first() ?? Categorie::factory()->create())->id,
            'type_article_id' => $type->id, 'code_suffixe' => $suffixe, 'prix_unitaire' => 100, 'stock_securite' => 1];
    }

    private function demandePrete(Article $a, int $q): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q, 'quantite_accordee' => $q]);

        return $d;
    }

    /* ------------------------------------------------------------------
     | Reprises après interblocage (3 tentatives)
     * ------------------------------------------------------------------ */

    public function test_creation_interblocage_transitoire_puis_persistant(): void
    {
        $compteur = (object) ['n' => 0, 'limite' => 1];
        Article::creating(function () use ($compteur) {
            if (++$compteur->n <= $compteur->limite) {
                throw new RuntimeException(self::INTERBLOCAGE);
            }
        });

        $this->actingAs($this->gestionnaire)->from(route('articles.create'))->post(route('articles.store'), $this->donneesCreation('T1'))
            ->assertSessionHas('success', 'Article créé avec succès');
        $this->assertSame([2, 1], [$compteur->n, Article::where('code', 'ARTT_T1')->count()], 'Rejouée : une seule création.');
        $this->assertSame([0, 0], [(int) Article::firstWhere('code', 'ARTT_T1')->stock_initial, (int) Article::firstWhere('code', 'ARTT_T1')->stock_disponible]);

        [$compteur->n, $compteur->limite] = [0, 99];
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->post(route('articles.store'), $this->donneesCreation('T2'));
            $this->fail('Interblocage persistant attendu.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }
        $this->assertSame([3, 0, 0], [$compteur->n, Article::where('code', 'ARTT_T2')->count(), DB::transactionLevel()]);
    }

    public function test_parametrage_interblocage_transitoire_puis_persistant(): void
    {
        $a = $this->article('Toner', 0, 100);
        $compteur = (object) ['n' => 0, 'limite' => 1];
        Article::saving(function (Article $x) use ($compteur) {
            if ($x->isDirty('prix_unitaire') && ++$compteur->n <= $compteur->limite) {
                throw new RuntimeException(self::INTERBLOCAGE);
            }
        });

        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.update', $a->id), ['prix_unitaire' => 150, 'stock_initial' => 25, 'stock_securite' => 1])
            ->assertSessionHas('success', 'Stock paramétré avec succès.');
        $this->assertSame([2, 25, 25, 150.0], [$compteur->n, (int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, (float) $a->fresh()->prix_unitaire]);

        [$compteur->n, $compteur->limite] = [0, 99];
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->put(route('articles.update', $a->id), ['prix_unitaire' => 300, 'stock_initial' => 40, 'stock_securite' => 1]);
            $this->fail('Interblocage persistant attendu.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }
        $this->assertSame([3, 25, 25, 150.0], [$compteur->n, (int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, (float) $a->fresh()->prix_unitaire], 'Rien n’est écrit.');
    }

    public function test_regularisation_interblocage_transitoire_puis_persistant(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        $b = $this->article('Perforatrice', 0, 900);
        DB::table('articles')->whereIn('id', [$a->id, $b->id])->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        $compteur = (object) ['n' => 0, 'limite' => 1];
        JournalRegularisation::creating(function () use ($compteur) {
            if (++$compteur->n <= $compteur->limite) {
                throw new RuntimeException(self::INTERBLOCAGE);
            }
        });
        $motif = 'Inventaire de reprise du 01/01/2026';

        $this->actingAs($this->superAdmin)->from('/x')->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => $motif])
            ->assertSessionHas('success');
        $this->assertSame([2, 3, 4, 1], [$compteur->n, (int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, JournalRegularisation::count()]);

        [$compteur->n, $compteur->limite] = [0, 99];
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->superAdmin)->post(route('articles.stock_initial.regulariser', $b->id), ['stock_initial' => 2, 'motif' => $motif]);
            $this->fail('Interblocage persistant attendu.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }
        $this->assertSame([3, -5, 4, 1], [$compteur->n, (int) $b->fresh()->stock_initial, (int) $b->fresh()->stock_disponible, JournalRegularisation::count()]);
    }

    /* ------------------------------------------------------------------
     | Concurrence (second processus)
     * ------------------------------------------------------------------ */

    /** Cas 6 : deux paramétrages simultanés du même article : le second attend, relit, s'applique ; aucune mise à jour perdue. */
    public function test_deux_parametrages_simultanes_du_stock_initial(): void
    {
        $a = $this->article('Ramette', 0, 100);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.update', $a->id), ['prix_unitaire' => 100, 'stock_initial' => 25, 'stock_securite' => 1])
            ->assertSessionHas('success', 'Stock paramétré avec succès.');
        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('articles.update', $a->id)),
            ['_method' => 'PUT', 'prix_unitaire' => 120, 'stock_initial' => 30, 'stock_securite' => 1]);
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'Le second paramétrage attend le verrou de l’article.');
        DB::commit();
        $r = $this->resultatProcessus($autre);

        $this->assertSame('Stock paramétré avec succès.', $r['success'] ?? null, $r['brut']);
        $this->assertSame([30, 30, 120.0, 0], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, (float) $a->fresh()->prix_unitaire, MouvementStock::count()],
            'Article cohérent : aucun écart créé, aucun mouvement.');
    }

    /** Cas 7 : paramétrage puis premier mouvement concurrent : la livraison attend, sort du stock initial paramétré ; coût figé une fois. */
    public function test_parametrage_puis_premiere_livraison_concurrente_cout_fige_une_fois(): void
    {
        $a = $this->article('Toner', 0, 100);
        $d = $this->demandePrete($a, 4);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.update', $a->id), ['prix_unitaire' => 1500, 'stock_initial' => 25, 'stock_securite' => 1])
            ->assertSessionHas('success', 'Stock paramétré avec succès.');
        $livraison = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('demandes.livrer', $d)));
        usleep(800_000);
        $this->assertTrue($livraison->isRunning(), 'La livraison attend le verrou de l’article.');
        DB::commit();
        $r = $this->resultatProcessus($livraison);

        $this->assertSame('Demande livrée', $r['success'] ?? null, $r['brut']);
        $a->refresh();
        $this->assertSame([25, 21, 21, 1], [(int) $a->stock_initial, (int) $a->stock_disponible, $this->registre($a), MouvementStock::count()]);
        $this->assertSame([CoutStockInitial::FIGE, 1500.0], [CoutStockInitial::statut($a), (float) $a->cout_stock_initial], 'Coût figé au prix paramétré, au premier mouvement.');
    }

    /** Cas 7 (inverse) : premier mouvement d'abord, paramétrage concurrent : refusé après relecture sous verrou. */
    public function test_premiere_livraison_puis_parametrage_concurrent_refuse(): void
    {
        $a = $this->article('Classeur', 10, 100);
        $d = $this->demandePrete($a, 4);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $param = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('articles.update', $a->id)),
            ['_method' => 'PUT', 'prix_unitaire' => 100, 'stock_initial' => 30, 'stock_securite' => 1]);
        usleep(800_000);
        $this->assertTrue($param->isRunning());
        DB::commit();
        $r = $this->resultatProcessus($param);

        $this->assertArrayHasKey('stock_initial', $r['errors'] ?? [], $r['brut']);
        $this->assertSame([10, 6, 1], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    /**
     * Gel du coût : deux premiers mouvements simultanés (rebut et livraison) sur
     * un article au coût non figé. Le second attend le verrou ; son contrôle
     * « premier mouvement ? » lit une image ancienne, mais la mise à jour du gel
     * (WHERE cout_stock_initial_fige_le IS NULL, lecture à jour) ne s'applique
     * plus : coût figé une seule fois, au prix d'origine.
     */
    public function test_deux_premiers_mouvements_simultanes_cout_fige_une_seule_fois(): void
    {
        $a = $this->article('Agrafes', 20, 100);
        $d = $this->demandePrete($a, 3);

        DB::beginTransaction();
        $this->assertSame(0, MouvementStock::where('article_id', $a->id)->count());   // image de lecture du test figée avant tout mouvement
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 2, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertSessionHas('success', 'Article mis au rebut');
        $figeAuPremier = Article::whereKey($a->id)->value('cout_stock_initial_fige_le');
        Article::whereKey($a->id)->update(['prix_unitaire' => 999]);                    // prix de la fiche modifié avant la seconde opération
        $livraison = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('demandes.livrer', $d)));
        usleep(800_000);
        $this->assertTrue($livraison->isRunning());
        DB::commit();
        $r = $this->resultatProcessus($livraison);

        $this->assertSame('Demande livrée', $r['success'] ?? null, $r['brut']);
        $a->refresh();
        $this->assertNotNull($figeAuPremier);
        $this->assertSame([100.0, (string) $figeAuPremier], [(float) $a->cout_stock_initial, (string) $a->cout_stock_initial_fige_le], 'Coût figé une seule fois, au prix du premier mouvement.');
        $this->assertSame([15, 15, 2], [(int) $a->stock_disponible, $this->registre($a), MouvementStock::count()]);
    }
}
