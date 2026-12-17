<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Models\User;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * H2c-0 : tests de référence complémentaires, avant la centralisation des
 * écritures de stock (RegistreStock). Ils figent le comportement ACTUEL des
 * chemins d'écriture sur les points que les tests existants ne couvraient pas :
 *
 * - invariant différentiel (Δ stock disponible = Δ registre) sur un article
 *   portant déjà un écart historique, qui doit rester constant ;
 * - mouvements antérieurs jamais modifiés ni supprimés par les opérations ;
 * - prix de l'entrée et CMUP après une réception réelle (route HTTP) ;
 * - régularisation d'un stock initial négatif par l'écran : stock disponible
 *   inchangé ;
 * - atomicité de la mise au rebut et de la régularisation ;
 * - comportement CIBLE de H2c-4 pour une ligne dont l'article a disparu
 *   (test ignoré tant que H2c-4 n'est pas réalisé).
 *
 * Aucun code applicatif n'est modifié. Base gestok_test, données fictives.
 */
class H2c0ReferenceEcrituresTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    private const MOTIF = 'Régularisation constatée lors de la reprise du stock';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    /** Article avec un mouvement antérieur et un écart historique (projection − registre). */
    private function articleEnEcart(string $libelle, int $initial, int $ecart, ?float $prix = 100): Article
    {
        $a = $this->article($libelle, $initial, $prix);
        $this->sortie($a, 2, now()->subDays(3)->toDateString());
        Article::whereKey($a->id)->increment('stock_disponible', $ecart);

        return $a->fresh();
    }

    private function ecart(Article $a): int
    {
        return (int) $a->fresh()->stock_disponible - $this->registre($a);
    }

    /** Copie exacte des mouvements existants (toutes colonnes). */
    private function instantaneMouvements(): array
    {
        return DB::table('mouvement_stocks')->orderBy('id')->get()->map(fn ($m) => (array) $m)->keyBy('id')->all();
    }

    private function commandeValidee(Article $a, int $quantite, float $prix): array
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-H2C0-'.Str::random(5), 'date' => now()->subWeek()->toDateString(), 'montant' => $quantite * $prix,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => $quantite, 'prix_unitaire' => $prix,
            'quantite_livree' => 0, 'quantite_restante' => $quantite]);

        return [$c, $l];
    }

    private function receptionner(Commande $c, ArticleCommande $l, int $q)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), [
            'date_livraison' => now()->toDateString(), 'quantites' => [$l->id => $q], 'jeton_reception' => (string) Str::uuid(),
        ]);
    }

    /** @param list<array{0: Article, 1: int}> $lignes */
    private function demandePrete(array $lignes): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        foreach ($lignes as [$article, $q]) {
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => $q, 'quantite_accordee' => $q]);
        }

        return $d;
    }

    private function livrer(Demande $d)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d));
    }

    private function rebuter(Article $a, int $q)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => $q, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()]);
    }

    private function regulariser(Article $a, int $stock)
    {
        return $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => $stock, 'motif' => self::MOTIF]);
    }

    /* ------------------------------------------------------------------
     | Invariant différentiel et écarts historiques
     * ------------------------------------------------------------------ */

    public function test_reception_sur_article_en_ecart_meme_variation_prix_et_cmup(): void
    {
        $a = $this->articleEnEcart('Ramette', 10, 3);            // registre 8, projection 11
        $this->assertSame([8, 11, 3], [$this->registre($a), (int) $a->stock_disponible, $this->ecart($a)]);
        [$c, $l] = $this->commandeValidee($a, 4, 130);

        $this->receptionner($c, $l, 4)->assertSessionHas('success', 'Réception enregistrée');

        $this->assertSame([12, 15, 3], [$this->registre($a), (int) $a->fresh()->stock_disponible, $this->ecart($a)], 'Δ = +4 des deux côtés ; écart conservé.');
        $m = MouvementStock::where('type', 'ENTREE')->sole();
        $this->assertSame([4, 130.0, OrigineMouvement::COMMANDE, (int) $c->id, $c->numero_bon_commande, $this->gestionnaire->id],
            [(int) $m->quantite, (float) $m->prix_unitaire, $m->source_type, (int) $m->source_id, $m->reference_source, (int) $m->user_id]);
        $this->assertSame(10, (int) $a->fresh()->stock_initial, 'P1-04 : la réception ne touche jamais le stock initial.');
        // CMUP : (8 × 100 + 4 × 130) / 12 = 110 (la sortie ne change pas le CMUP).
        $this->assertSame(110.0, Valorisation::cmupPresente(Valorisation::pour([$a->fresh()])->cmupA($a->id, now()->toDateString())));
    }

    public function test_livraison_sur_article_en_ecart_meme_variation(): void
    {
        $a = $this->articleEnEcart('Stylo', 10, -1);             // registre 8, projection 7
        $d = $this->demandePrete([[$a, 5]]);

        $this->livrer($d)->assertSessionHas('success', 'Demande livrée');

        $this->assertSame([3, 2, -1], [$this->registre($a), (int) $a->fresh()->stock_disponible, $this->ecart($a)]);
        // Le contrôle de disponibilité porte sur la projection (règle actuelle) :
        // 3 disponibles seulement, alors que le registre en compte 4.
        $d2 = $this->demandePrete([[$a, 3]]);
        $this->livrer($d2)->assertSessionHas('error', 'Stock insuffisant pour '.$a->libelle);
        $this->assertSame([3, 2], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
    }

    public function test_mise_au_rebut_sur_article_en_ecart_meme_variation(): void
    {
        $a = $this->articleEnEcart('Classeur', 10, 2);           // registre 8, projection 10

        $this->rebuter($a, 4)->assertSessionHas('success', 'Article mis au rebut');

        $this->assertSame([4, 6, 2], [$this->registre($a), (int) $a->fresh()->stock_disponible, $this->ecart($a)]);
        $this->assertSame(1, MouvementStock::where('type', 'REBUT')->count());
    }

    public function test_regularisation_par_l_ecran_ne_modifie_pas_le_stock_disponible(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        $avant = MouvementStock::count();

        $this->regulariser($a, 3)->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Stock initial régularisé ; la régularisation est enregistrée dans le journal.');

        $a->refresh();
        $this->assertSame([3, 4], [(int) $a->stock_initial, (int) $a->stock_disponible], 'Registre modifié, projection inchangée (P-D5).');
        $this->assertSame($avant, MouvementStock::count(), 'Aucun mouvement.');
        $j = JournalRegularisation::sole();
        $this->assertSame([-5, 3, 'ecran', $this->superAdmin->id], [(int) $j->ancien_stock_initial, (int) $j->nouveau_stock_initial, $j->origine, (int) $j->effectue_par]);
    }

    /**
     * Toutes les opérations d'écriture, réussies ou refusées, laissent les
     * mouvements antérieurs strictement intacts et ne corrigent aucun écart.
     */
    public function test_aucune_operation_ne_modifie_ni_ne_supprime_un_mouvement_existant(): void
    {
        $a = $this->articleEnEcart('Agrafes', 20, 3);            // registre 18, projection 21
        $b = $this->articleEnEcart('Bloc-notes', 10, -2);        // registre 8, projection 6
        $this->entree($b, 5, 120, now()->subDays(2)->toDateString());   // registre 13, projection 11
        $neg = $this->article('Perforatrice', 0, 900);
        DB::table('articles')->where('id', $neg->id)->update(['stock_initial' => -4, 'stock_disponible' => 1]);
        $avant = $this->instantaneMouvements();
        $this->assertCount(3, $avant);

        // 1. Création, 2. paramétrage tardif (refusé : mouvements existants).
        $this->actingAs($this->gestionnaire)->post(route('articles.store'), ['libelle' => 'Nouveau', 'categorie_id' => $a->categorie_id,
            'type_article_id' => $a->type_article_id, 'code_suffixe' => 'H2C0', 'stock_disponible' => 99])->assertSessionHasErrors('stock_disponible');
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.update', $a->id), ['prix_unitaire' => 150, 'stock_initial' => 50, 'stock_securite' => 1])
            ->assertSessionHasErrors('stock_initial');
        // 3. Réception, 4. livraison, 5. rebut.
        [$c, $l] = $this->commandeValidee($a, 2, 100);
        $this->receptionner($c, $l, 2)->assertSessionHas('success');
        $this->livrer($this->demandePrete([[$a, 3], [$b, 1]]))->assertSessionHas('success');
        $this->rebuter($b, 1)->assertSessionHas('success');
        // 6. Validation d'inventaire (sans réalignement), 7. régularisation.
        $i = $this->inventaireSoumis([[$a, 19]]);
        $this->valider($i)->assertSessionHas('success');
        $this->regulariser($neg, 2)->assertSessionHasNoErrors();

        $apres = $this->instantaneMouvements();
        foreach ($avant as $id => $ligne) {
            $this->assertSame($ligne, $apres[$id] ?? null, "Mouvement antérieur n° $id modifié ou supprimé.");
        }
        $this->assertCount(3 + 5, $apres, '1 entrée, 2 sorties, 1 rebut, 1 ajustement ajoutés.');
        $this->assertSame([3, -2], [$this->ecart($a), $this->ecart($b)], 'Écarts historiques conservés, jamais corrigés automatiquement.');
        $this->assertSame(1, (int) $neg->fresh()->stock_disponible);
    }

    /* ------------------------------------------------------------------
     | Atomicité
     * ------------------------------------------------------------------ */

    public function test_mise_au_rebut_echec_a_l_ecriture_du_mouvement_rien_n_est_ecrit(): void
    {
        $a = $this->article('Toner', 5);
        MouvementStock::creating(function () {
            throw new RuntimeException('Interruption simulée');
        });

        $this->withoutExceptionHandling();
        try {
            $this->rebuter($a, 2);
            $this->fail('L’interruption simulée devait interrompre la mise au rebut.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interruption simulée', $e->getMessage());
        }

        $this->assertSame(5, (int) $a->fresh()->stock_disponible, 'Décrément annulé avec le mouvement.');
        $this->assertSame(0, MouvementStock::count());
    }

    public function test_regularisation_echec_a_l_ecriture_du_stock_initial_journal_annule(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        Article::saving(function (Article $x) {
            if ($x->isDirty('stock_initial')) {
                throw new RuntimeException('Interruption simulée');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->regulariser($a, 3);
            $this->fail('L’interruption simulée devait interrompre la régularisation.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interruption simulée', $e->getMessage());
        }

        $this->assertSame([-5, 4], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible]);
        $this->assertSame(0, JournalRegularisation::count(), 'Journal écrit dans la même transaction : annulé.');
    }

    /* ------------------------------------------------------------------
     | Comportement cible de H2c-4 (ignoré jusqu'à sa réalisation)
     * ------------------------------------------------------------------ */

    /**
     * Ligne dont l'article a disparu (suppression SQL directe, contraintes
     * désactivées) : la livraison doit être REFUSÉE explicitement, sans aucune
     * écriture partielle ni changement de statut.
     *
     * Comportement ACTUEL (constaté en H2c-0, voir le rapport) : la ligne est
     * ignorée en silence et la demande est déclarée livrée. Ce test décrit le
     * comportement CIBLE retenu pour H2c-4 ; il est ignoré tant que H2c-4 n'est
     * pas réalisé, pour ne pas introduire de test rouge dans la suite.
     */
    public function test_cible_h2c4_livraison_refusee_si_un_article_a_disparu(): void
    {
        $this->markTestSkipped('Comportement cible de H2c-4 (refus atomique et explicite) : à activer avec H2c-4.');

        $x = $this->article('Présent', 10);
        $y = $this->article('Disparu', 10);
        $d = $this->demandePrete([[$x, 2], [$y, 3]]);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('articles')->where('id', $y->id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->livrer($d)->assertSessionHas('error');

        $this->assertSame(10, (int) $x->fresh()->stock_disponible, 'Aucune sortie partielle.');
        $this->assertSame(0, MouvementStock::count());
        $d->refresh();
        $this->assertSame(['En attente livraison', 0], [$d->statut, (int) $d->livraison], 'Statut inchangé.');
    }
}
