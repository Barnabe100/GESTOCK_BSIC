<?php

namespace Tests\Feature\Stock;

use App\Http\Controllers\ArticleController;
use App\Models\Article;
use App\Models\Categorie;
use App\Models\MouvementStock;
use App\Models\TypeArticle;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * H2b (C-01) : sécurisation du paramétrage des stocks.
 *
 * - création : stock disponible jamais saisi (0), valeur transmise refusée ;
 * - paramétrage : stock disponible non modifiable (refus explicite si la
 *   valeur transmise diffère, sans effet si elle est identique) ;
 * - stock initial modifiable seulement sans mouvement et sans écart ;
 * - prix unitaire et stock de sécurité toujours modifiables ;
 * - aucun mouvement créé, aucun réalignement automatique.
 *
 * Base gestok_test uniquement, données fictives.
 */
class ParametrageStockH2bTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    private TypeArticle $type;

    private Categorie $categorie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole('Gestionnaire');
        $this->type = TypeArticle::factory()->create(['code' => 'ARTIMP', 'libelle' => 'Articles d’impression', 'archiver' => 0]);
        $this->categorie = Categorie::factory()->create();
    }

    /** Article fictif ; état de stock posé directement en base (y compris incohérent). */
    private function article(int $initial, int $disponible, ?float $prix = 1000, int $securite = 2): Article
    {
        $a = Article::factory()->create(['prix_unitaire' => $prix, 'stock_securite' => $securite,
            'categorie_id' => $this->categorie->id, 'type_article_id' => $this->type->id]);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => $initial, 'stock_disponible' => $disponible]);

        return $a->fresh();
    }

    private function mouvement(Article $a, string $type, int $quantite): void
    {
        DB::table('mouvement_stocks')->insert(['article_id' => $a->id, 'type' => $type, 'quantite' => $quantite,
            'prix_unitaire' => 1000, 'motif' => 'Jeu d’essai', 'date_mouvement' => '2026-03-01',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function creer(array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.create'))->post(route('articles.store'),
            array_merge(['libelle' => 'Ramette A4', 'categorie_id' => $this->categorie->id,
                'type_article_id' => $this->type->id, 'code_suffixe' => 'RAM01'], $donnees));
    }

    /** Fenêtre « Stock » : par défaut, les valeurs affichées sont renvoyées telles quelles (comme l'écran). */
    private function parametrer(Article $a, array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.index'))->put(route('articles.update', $a->id),
            array_merge(['prix_unitaire' => $a->prix_unitaire, 'stock_initial' => $a->stock_initial,
                'stock_securite' => $a->stock_securite], $donnees));
    }

    private function etat(Article $a): array
    {
        $a = $a->fresh();

        return [(int) $a->stock_initial, (int) $a->stock_disponible];
    }

    private function registre(Article $a): int
    {
        $m = DB::table('mouvement_stocks')->where('article_id', $a->id)->get();

        return (int) $a->fresh()->stock_initial
            + (int) $m->whereIn('type', ['ENTREE'])->sum('quantite')
            - (int) $m->whereIn('type', ['SORTIE', 'REBUT'])->sum('quantite');
    }

    // Cas 1
    public function test_1_creation_sans_stock_disponible(): void
    {
        $this->creer(['prix_unitaire' => 2500, 'stock_securite' => 5])
            ->assertRedirect(route('articles.index'))->assertSessionHasNoErrors();

        $a = Article::sole();
        $this->assertSame(['ARTIMP_RAM01', 'Ramette A4', 2500.0, 5], [$a->code, $a->libelle, (float) $a->prix_unitaire, (int) $a->stock_securite]);
        $this->assertSame([0, 0], $this->etat($a));
        $this->assertSame(0, MouvementStock::count());
    }

    // Cas 2 (y compris requête HTTP directe et valeur nulle tolérée)
    public function test_2_creation_avec_stock_disponible_frauduleux_refusee(): void
    {
        $this->creer(['stock_disponible' => 500])
            ->assertSessionHasErrors(['stock_disponible' => ArticleController::MESSAGE_STOCK_DISPONIBLE_CREATION]);
        $this->creer(['stock_disponible' => -3])->assertSessionHasErrors('stock_disponible');
        $this->creer(['stock_disponible' => 'abc'])->assertSessionHasErrors('stock_disponible');
        $this->assertSame(0, Article::count(), 'Aucun article créé.');

        // Erreur de code et stock frauduleux : les deux refus sont signalés ensemble.
        $this->creer(['code_suffixe' => '', 'stock_disponible' => 9])->assertSessionHasErrors(['code_suffixe', 'stock_disponible']);

        // Valeur égale à la valeur imposée (0) ou vide : sans effet, création acceptée.
        $this->creer(['stock_disponible' => 0])->assertSessionHasNoErrors();
        $this->creer(['code_suffixe' => 'RAM02', 'stock_disponible' => ''])->assertSessionHasNoErrors();
        // Stock initial injecté : toujours ignoré (0), comme avant H2b.
        $this->creer(['code_suffixe' => 'RAM03', 'stock_initial' => 40])->assertSessionHasNoErrors();
        $this->assertSame([[0, 0], [0, 0], [0, 0]], Article::orderBy('id')->get()->map(fn ($a) => $this->etat($a))->all());
        $this->assertSame(0, MouvementStock::count());
    }

    // Cas 3 (article cohérent, article avec mouvements, article en écart)
    public function test_3_modification_normale_du_prix_et_du_stock_de_securite(): void
    {
        $neuf = $this->article(0, 0, null, 0);
        $this->parametrer($neuf, ['prix_unitaire' => 1500, 'stock_securite' => 3, 'stock_disponible' => 0])->assertSessionHasNoErrors()
            ->assertRedirect(route('articles.index'))->assertSessionHas('success', 'Stock paramétré avec succès.');
        $this->assertSame([1500.0, 3], [(float) $neuf->fresh()->prix_unitaire, (int) $neuf->fresh()->stock_securite]);

        $mouvemente = $this->article(10, 14);
        $this->mouvement($mouvemente, 'ENTREE', 4);
        $this->parametrer($mouvemente, ['prix_unitaire' => 1200, 'stock_securite' => 6])->assertSessionHasNoErrors();
        $this->assertSame([1200.0, 6], [(float) $mouvemente->fresh()->prix_unitaire, (int) $mouvemente->fresh()->stock_securite]);
        $this->assertSame([10, 14], $this->etat($mouvemente));

        $enEcart = $this->article(10, 7);
        $this->parametrer($enEcart, ['prix_unitaire' => 900, 'stock_disponible' => 7])->assertSessionHasNoErrors();
        $this->assertEquals(900, $enEcart->fresh()->prix_unitaire);
        $this->assertSame([10, 7], $this->etat($enEcart));

        // Prix effacé (comportement existant conservé) ; champ absent d'une requête directe : prix conservé.
        $this->parametrer($neuf->fresh(), ['prix_unitaire' => ''])->assertSessionHasNoErrors();
        $this->assertNull($neuf->fresh()->prix_unitaire);
        $this->actingAs($this->gestionnaire)->put(route('articles.update', $enEcart->id), ['stock_initial' => 10])->assertSessionHasNoErrors();
        $this->assertEquals(900, $enEcart->fresh()->prix_unitaire);

        // Champs vides : valeur actuelle conservée, sans erreur serveur.
        $this->parametrer($mouvemente->fresh(), ['stock_securite' => '', 'stock_initial' => ''])->assertSessionHasNoErrors();
        $this->assertSame(6, (int) $mouvemente->fresh()->stock_securite);
        $this->assertSame([10, 14], $this->etat($mouvemente));

        // Saisies invalides : refus explicites.
        $this->parametrer($neuf->fresh(), ['prix_unitaire' => 'abc'])->assertSessionHasErrors('prix_unitaire');
        $this->parametrer($neuf->fresh(), ['stock_securite' => '2,5'])->assertSessionHasErrors('stock_securite');
        $this->assertSame(0, MouvementStock::where('article_id', '!=', $mouvemente->id)->count());
    }

    // Cas 4 (fenêtre « Stock » et formulaire de modification classique)
    public function test_4_stock_disponible_different_refuse(): void
    {
        $a = $this->article(10, 10, 1000, 2);

        $this->parametrer($a, ['stock_disponible' => 50, 'prix_unitaire' => 1300])
            ->assertSessionHasErrors(['stock_disponible' => ArticleController::MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE]);
        $this->assertSame([10, 10], $this->etat($a));
        $this->assertEquals(1000, $a->fresh()->prix_unitaire, 'Requête refusée en bloc : aucun autre champ écrit.');

        // Même tentative accompagnée d'un stock initial cohérent : refusée aussi.
        $this->parametrer($a, ['stock_initial' => 50, 'stock_disponible' => 49])->assertSessionHasErrors('stock_disponible');
        $this->assertSame([10, 10], $this->etat($a));

        // Champ injecté dans le formulaire de modification de l'article.
        $this->actingAs($this->gestionnaire)->from(route('articles.edit', $a->id))->put(route('articles.update', $a->id), [
            'libelle' => 'Nouveau libellé', 'categorie_id' => $a->categorie_id, 'type_article_id' => $a->type_article_id,
            'stock_disponible' => 99,
        ])->assertSessionHasErrors(['stock_disponible' => ArticleController::MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE]);
        $this->assertNotSame('Nouveau libellé', $a->fresh()->libelle);
        // Valeur non entière injectée sur un article à 0 : refusée (pas de conversion silencieuse en 0).
        $zero = $this->article(0, 0);
        $this->actingAs($this->gestionnaire)->put(route('articles.update', $zero->id), [
            'libelle' => 'X', 'categorie_id' => $zero->categorie_id, 'type_article_id' => $zero->type_article_id, 'stock_disponible' => 'abc',
        ])->assertSessionHasErrors('stock_disponible');
        $this->parametrer($zero, ['stock_disponible' => 'abc'])->assertSessionHasErrors('stock_disponible');
        $this->assertSame([10, 10], $this->etat($a));
        $this->assertSame(0, MouvementStock::count());
    }

    // Cas 5
    public function test_5_stock_disponible_identique_accepte_sans_modification(): void
    {
        $a = $this->article(10, 7, 1000, 2);   // même en écart : la valeur identique est sans effet
        $avant = $a->fresh()->getAttributes();

        $this->parametrer($a, ['stock_disponible' => 7])->assertSessionHasNoErrors()->assertSessionHas('success');
        $apres = $a->fresh()->getAttributes();
        $this->assertSame([10, 7], $this->etat($a));
        $this->assertSame(
            array_diff_key($avant, ['updated_at' => 1, 'parametre_le' => 1]),
            array_diff_key($apres, ['updated_at' => 1, 'parametre_le' => 1]),
            'Aucune colonne modifiée par une valeur identique.'
        );

        $this->actingAs($this->gestionnaire)->from(route('articles.edit', $a->id))->put(route('articles.update', $a->id), [
            'libelle' => 'Libellé modifié', 'categorie_id' => $a->categorie_id, 'type_article_id' => $a->type_article_id,
            'stock_disponible' => 7,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Libellé modifié', $a->fresh()->libelle);
        $this->assertSame([10, 7], $this->etat($a));
        $this->assertSame(0, MouvementStock::count());
    }

    // Cas 6
    public function test_6_stock_initial_sans_mouvement_ni_ecart_autorise(): void
    {
        $neuf = $this->article(0, 0);
        $this->parametrer($neuf, ['stock_initial' => 25, 'stock_disponible' => 0])->assertSessionHasNoErrors();
        $this->assertSame([25, 25], $this->etat($neuf), 'Ouverture déplacée : la projection suit, l’article reste cohérent.');
        $this->assertSame(25, $this->registre($neuf));

        // Seconde correction (toujours sans mouvement), à la baisse puis à zéro.
        $this->parametrer($neuf->fresh(), ['stock_initial' => 12])->assertSessionHasNoErrors();
        $this->assertSame([12, 12], $this->etat($neuf));
        $this->parametrer($neuf->fresh(), ['stock_initial' => 0])->assertSessionHasNoErrors();
        $this->assertSame([0, 0], $this->etat($neuf));

        // Négatif toujours refusé.
        $this->parametrer($neuf->fresh(), ['stock_initial' => -2])->assertSessionHasErrors(['stock_initial' => 'Le stock initial ne peut pas être négatif.']);
        $this->assertSame([0, 0], $this->etat($neuf));
        $this->assertSame(0, MouvementStock::count());
    }

    // Cas 7
    public function test_7_stock_initial_refuse_des_qu_un_mouvement_existe(): void
    {
        foreach (['ENTREE' => [10, 13], 'SORTIE' => [10, 7], 'REBUT' => [10, 9]] as $type => [$initial, $disponible]) {
            $a = $this->article($initial, $disponible);
            $this->mouvement($a, $type, abs($disponible - $initial));
            $this->assertSame($disponible, $this->registre($a), "$type : article cohérent avant la tentative.");

            $this->parametrer($a, ['stock_initial' => 20, 'prix_unitaire' => 1700])
                ->assertSessionHasErrors(['stock_initial' => ArticleController::MESSAGE_STOCK_INITIAL_MOUVEMENTS]);
            $this->assertSame([$initial, $disponible], $this->etat($a), "$type : rien n’est modifié.");
            $this->assertEquals(1000, $a->fresh()->prix_unitaire);
            $this->assertSame(1, MouvementStock::where('article_id', $a->id)->count());
        }
    }

    // Cas 8
    public function test_8_stock_initial_refuse_en_cas_de_divergence(): void
    {
        $a = $this->article(10, 7);   // aucun mouvement, projection ≠ stock initial

        $reponse = $this->parametrer($a, ['stock_initial' => 7]);
        $reponse->assertSessionHasErrors('stock_initial');
        $this->assertStringContainsString('inventaire', session('errors')->first('stock_initial'));
        $this->assertStringContainsString('Le stock disponible (7) diffère déjà du stock initial (10)', session('errors')->first('stock_initial'));
        $this->assertSame([10, 7], $this->etat($a));
    }

    // Cas 9 : toutes les opérations H2b, réussies ou refusées, sans aucun mouvement créé.
    public function test_9_aucun_mouvement_cree(): void
    {
        $a = $this->article(0, 0);
        $b = $this->article(10, 7);
        $this->creer([]);
        $this->creer(['code_suffixe' => 'RAM09', 'stock_disponible' => 30]);
        $this->parametrer($a, ['stock_initial' => 30]);
        $this->parametrer($a->fresh(), ['stock_disponible' => 31]);
        $this->parametrer($b, ['stock_initial' => 7]);
        $this->parametrer($b, ['stock_disponible' => 10]);
        $this->parametrer($b, ['prix_unitaire' => 50, 'stock_securite' => 1]);

        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(0, DB::table('mouvement_stocks')->count());
    }

    // Cas 10 : écarts conservés, stock initial négatif existant non modifié.
    public function test_10_aucun_realignement_automatique(): void
    {
        // Écart sans mouvement.
        $sansMvt = $this->article(10, 7);
        // Écart avec mouvements : registre 10 + 5 − 3 = 12, projection 15.
        $avecMvt = $this->article(10, 15);
        $this->mouvement($avecMvt, 'ENTREE', 5);
        $this->mouvement($avecMvt, 'SORTIE', 3);
        // Stock initial négatif existant.
        $negatif = $this->article(-5, 2);

        foreach ([$sansMvt, $avecMvt, $negatif] as $x) {
            $this->parametrer($x, ['stock_initial' => 20])->assertSessionHasErrors('stock_initial');
            // « Réalignement » sur le registre demandé par le paramétrage : refusé.
            $this->parametrer($x->fresh(), ['stock_disponible' => $this->registre($x)])->assertSessionHasErrors('stock_disponible');
            $this->parametrer($x->fresh(), ['prix_unitaire' => 777, 'stock_securite' => 4])->assertSessionHasNoErrors();
        }

        $this->assertSame([10, 7], $this->etat($sansMvt));
        $this->assertSame([10, 15], $this->etat($avecMvt));
        $this->assertSame(12, $this->registre($avecMvt), 'Écart de +3 conservé jusqu’à un inventaire.');
        $this->assertSame([-5, 2], $this->etat($negatif));
        $this->assertSame([777.0, 777.0, 777.0], [(float) $sansMvt->fresh()->prix_unitaire, (float) $avecMvt->fresh()->prix_unitaire, (float) $negatif->fresh()->prix_unitaire]);
        $this->assertSame(2, MouvementStock::count());
    }

    // Interface : le champ n'est plus saisissable ni transmis ; verrou du stock initial signalé.
    public function test_fenetre_stock_affiche_le_stock_disponible_en_lecture_seule(): void
    {
        $a = $this->article(10, 10);
        $this->mouvement($a, 'ENTREE', 0);

        $page = $this->actingAs($this->gestionnaire)->get(route('articles.index'))->assertOk();
        $page->assertDontSee('name="stock_disponible"', false)
            ->assertSee('<input type="number" id="stockDisponible"', false)
            ->assertSee('readonly disabled', false)
            ->assertSee('Non modifiable : il évolue uniquement par les mouvements de stock et l’inventaire.', false)
            ->assertSee('data-mouvements="1"', false)
            ->assertSee('id="stockInitialVerrou"', false)
            ->assertSee('name="stock_initial" min="0"', false);
    }

    // Accès inchangé : sans la capacité gerer-stock, aucun paramétrage.
    public function test_sans_capacite_gerer_stock_parametrage_interdit(): void
    {
        $a = $this->article(10, 10);
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $this->actingAs($consultant)->put(route('articles.update', $a->id), ['stock_initial' => 10, 'stock_disponible' => 10, 'prix_unitaire' => 1])->assertForbidden();
        $this->assertEquals(1000, $a->fresh()->prix_unitaire);
    }
}
