<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H3 (D-02) : chronologie face à des opérations RÉELLEMENT simultanées
 * (second processus PHP, autre connexion, vraie route HTTP).
 *
 * La première opération s'exécute dans une transaction ouverte (verrou de
 * l'article conservé) ; la seconde démarre dans l'autre processus et doit
 * ATTENDRE ; après validation de la première, elle relit le plancher sous
 * le verrou de l'article, à jour (lecture hors de son image de lecture, voir
 * App\Stock\Registre\LectureChronologie), et ne peut pas le contourner.
 */
class H3ChronologieConcurrenceTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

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

    private function articleCree(string $libelle, int $stock, float $prix, int $jours = 30): Article
    {
        $a = $this->article($libelle, $stock, $prix);
        $a->forceFill(['created_at' => now()->subDays($jours), 'updated_at' => now()->subDays($jours)])->saveQuietly();

        return $a->fresh();
    }

    /** @return array{0: Commande, 1: ArticleCommande} */
    private function commande(Article $a, int $quantite, float $prix): array
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-H3C-'.Str::random(6), 'date' => now()->subDays(20)->toDateString(), 'montant' => $quantite * $prix,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => $quantite, 'prix_unitaire' => $prix,
            'quantite_livree' => 0, 'quantite_restante' => $quantite]);

        return [$c, $l];
    }

    private function donneesReception(ArticleCommande $l, int $q, string $date): array
    {
        return ['date_livraison' => $date, 'quantites' => [$l->id => $q], 'jeton_reception' => (string) Str::uuid()];
    }

    private function chemin(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    /**
     * Une mise au rebut du jour tient le verrou de l'article ; une réception
     * datée de la veille, lancée en même temps, attend puis relit le dernier
     * mouvement : refus. Sans verrou ni lecture à jour, elle aurait vu un
     * article sans mouvement (plancher : sa création) et serait passée.
     */
    public function test_reception_antidatee_concurrente_d_un_mouvement_du_jour_refusee(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 5, 100);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1, 'motif' => 'Casse'])
            ->assertSessionHas('success', 'Article mis au rebut');

        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'PUT', $this->chemin(route('commandes.livrer', $c)),
            $this->donneesReception($l, 2, now()->subDay()->toDateString()));
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La réception doit attendre le verrou de l’article.');
        DB::commit();

        $resultat = $this->resultatProcessus($autre);
        $this->assertStringContainsString('antérieure au dernier mouvement de stock du '.now()->format('d-m-Y'), (string) ($resultat['error'] ?? ''), $resultat['brut']);
        $this->assertSame(['REBUT'], MouvementStock::where('article_id', $a->id)->pluck('type')->all());
        $this->assertSame([9, 0], [(int) $a->fresh()->stock_disponible, (int) $l->fresh()->quantite_livree]);
    }

    /**
     * Deux réceptions du même jour, simultanées : la seconde attend, puis est
     * acceptée (même date que le dernier mouvement). Ordre déterministe par
     * identifiant ; CMUP cohérent avec cet ordre.
     */
    public function test_deux_receptions_du_meme_jour_simultanees_ordre_deterministe_et_cmup_coherent(): void
    {
        $a = $this->articleCree('Toner', 0, 100);
        [$c1, $l1] = $this->commande($a, 4, 100);
        [$c2, $l2] = $this->commande($a, 6, 200);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c1), $this->donneesReception($l1, 4, $jour))
            ->assertSessionHas('success', 'Réception enregistrée');

        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'PUT', $this->chemin(route('commandes.livrer', $c2)),
            $this->donneesReception($l2, 6, $jour));
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La seconde réception doit attendre le verrou de l’article.');
        DB::commit();

        $resultat = $this->resultatProcessus($autre);
        $this->assertSame('Réception enregistrée', $resultat['success'] ?? null, $resultat['brut']);

        $entrees = MouvementStock::where('article_id', $a->id)->orderBy('date_mouvement')->orderBy('id')->get();
        $this->assertSame([[4, '100.00', $jour], [6, '200.00', $jour]],
            $entrees->map(fn ($m) => [(int) $m->quantite, (string) $m->prix_unitaire, substr((string) $m->date_mouvement, 0, 10)])->all());
        $this->assertSame(10, (int) $a->fresh()->stock_disponible);
        $this->assertEqualsWithDelta((4 * 100 + 6 * 200) / 10, Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour), 0.01);
    }
}
