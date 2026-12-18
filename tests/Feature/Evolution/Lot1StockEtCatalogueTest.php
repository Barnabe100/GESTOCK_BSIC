<?php

namespace Tests\Feature\Evolution;

use App\Http\Controllers\ArticleDemandeController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Évolution du module Demandes, lot 1 (décisions D1 à D4) :
 * - D1 : le stock ne bloque plus l'ajout ni la modification d'une ligne ;
 *   avertissement informatif seulement ;
 * - D2 : catalogue = articles paramétrés et non archivés, quel que soit le stock ;
 * - D3 : la valeur du stock n'est jamais transmise au demandeur ;
 * - D4 : quantité accordée ≤ quantité demandée, contrôlé côté serveur ;
 * - la livraison garde son contrôle réel et atomique du stock.
 */
class Lot1StockEtCatalogueTest extends TestCase
{
    use RefreshDatabase;

    /** Valeur de stock reconnaissable dans le HTML. */
    private const STOCK_TEMOIN = 98765;

    private User $demandeur;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $agence = Agence::factory()->create();
        $this->demandeur = User::factory()->create(['agence_id' => $agence->id]);
        $this->demandeur->assignRole('Demandeur');
        $this->gestionnaire = User::factory()->create(['agence_id' => $agence->id]);
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire']);
    }

    private function demande(array $etat = []): Demande
    {
        return Demande::factory()->create(array_merge([
            'user_id' => $this->demandeur->id, 'statut' => 'En préparation',
            'validation_superieur' => 0, 'validation_gestionnaire' => 0, 'validation_finale' => 0, 'livraison' => 0,
        ], $etat));
    }

    private function article(array $attr = []): Article
    {
        return EtatStockHistorique::fabrique(array_merge(['stock_disponible' => 10, 'stock_initial' => 10], $attr));
    }

    private function ajouter(Demande $d, Article $a, int $q)
    {
        return $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->post(route('article_demande.store'), ['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q]);
    }

    // ---------------- D1 : ajout et modification ----------------

    public function test_1_ajout_stock_suffisant_sans_avertissement(): void
    {
        $d = $this->demande();
        $this->ajouter($d, $this->article(), 10)
            ->assertSessionHas('success', ArticleDemandeController::MESSAGE_AJOUT)
            ->assertSessionMissing('warning');
        $this->assertSame(1, ArticleDemande::where('demande_id', $d->id)->count());
    }

    public function test_2_ajout_stock_insuffisant_accepte_avec_avertissement(): void
    {
        $d = $this->demande();
        $a = $this->article();
        $this->ajouter($d, $a, 11)
            ->assertSessionHas('success', ArticleDemandeController::MESSAGE_AJOUT)
            ->assertSessionHas('warning', ArticleDemandeController::AVERTISSEMENT_STOCK);
        $this->assertSame(11, (int) ArticleDemande::sole()->quantite);
        $this->assertSame(10, (int) $a->fresh()->stock_disponible, 'Aucun mouvement de stock à la création d’une ligne.');
        $this->assertSame(0, MouvementStock::count());
    }

    public function test_3_ajout_stock_nul_accepte_avec_avertissement(): void
    {
        $d = $this->demande();
        $this->ajouter($d, $this->article(['stock_disponible' => 0]), 3)
            ->assertSessionHas('success', ArticleDemandeController::MESSAGE_AJOUT)
            ->assertSessionHas('warning', ArticleDemandeController::AVERTISSEMENT_STOCK);
        $this->assertSame(1, ArticleDemande::count());
    }

    public function test_4_modification_alors_que_le_stock_est_devenu_nul(): void
    {
        $d = $this->demande();
        $a = $this->article(['libelle' => 'Article épuisé']);
        $ligne = ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 2]);
        $autre = $this->article(['libelle' => 'AAA premier par ordre alphabétique']);
        EtatStockHistorique::poser($a, ['stock_disponible' => 0]);

        // La fenêtre de modification présélectionne toujours l'article de la ligne.
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<option value="'.$a->id.'"\s+selected>\s*Article épuisé#', $html);
        $this->assertDoesNotMatchRegularExpression('#<option value="'.$autre->id.'"\s+selected>#', $html);

        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->put(route('article-demandes.update', $ligne), ['article_id' => $a->id, 'quantite' => 5])
            ->assertSessionHas('success', 'Article modifié avec succès.')
            ->assertSessionHas('warning', ArticleDemandeController::AVERTISSEMENT_STOCK);
        $this->assertSame([$a->id, 5], [(int) $ligne->fresh()->article_id, (int) $ligne->fresh()->quantite]);
    }

    // ---------------- D2 : catalogue ----------------

    public function test_5_6_7_catalogue_parametres_seulement_quel_que_soit_le_stock(): void
    {
        $epuise = $this->article(['libelle' => 'Parametre stock nul', 'stock_disponible' => 0]);
        $jamais = $this->article(['libelle' => 'Jamais parametre', 'prix_unitaire' => null]);
        $archive = $this->article(['libelle' => 'Article archive', 'archiver' => 1]);
        $d = $this->demande();

        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString('Parametre stock nul', $html, 'Un article paramétré à stock nul reste au catalogue.');
        $this->assertStringNotContainsString('Jamais parametre', $html);
        $this->assertStringNotContainsString('Article archive', $html);

        // Les requêtes construites sont refusées de la même façon.
        $this->ajouter($d, $jamais, 1)->assertSessionHas('error', ArticleDemandeController::MESSAGE_HORS_CATALOGUE);
        $this->ajouter($d, $archive, 1)->assertSessionHas('error', ArticleDemandeController::MESSAGE_HORS_CATALOGUE);
        $this->assertSame(0, ArticleDemande::count());
        $this->ajouter($d, $epuise, 1)->assertSessionHas('success');
    }

    public function test_7_modification_vers_un_article_hors_catalogue_refusee_article_actuel_conserve(): void
    {
        $d = $this->demande();
        $a = $this->article();
        $ligne = ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 2]);
        $archive = $this->article(['archiver' => 1]);

        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->put(route('article-demandes.update', $ligne), ['article_id' => $archive->id, 'quantite' => 2])
            ->assertSessionHas('error', ArticleDemandeController::MESSAGE_HORS_CATALOGUE);
        $this->assertSame($a->id, (int) $ligne->fresh()->article_id);

        // L'article actuel, archivé depuis l'ajout, garde une quantité corrigeable.
        $a->update(['archiver' => 1]);
        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->put(route('article-demandes.update', $ligne), ['article_id' => $a->id, 'quantite' => 3])
            ->assertSessionHas('success');
        $this->assertSame(3, (int) $ligne->fresh()->quantite);
    }

    // ---------------- D3 : confidentialité du stock ----------------

    public function test_8_le_demandeur_ne_recoit_jamais_la_valeur_du_stock(): void
    {
        $a = $this->article(['stock_disponible' => self::STOCK_TEMOIN, 'libelle' => 'Article témoin']);
        $etats = [
            ['statut' => 'En préparation'],
            ['statut' => 'En attente supérieur'],
            ['statut' => 'En attente validation finale', 'validation_superieur' => 1, 'validation_gestionnaire' => 1],
            ['statut' => 'En attente livraison', 'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1],
        ];
        foreach ($etats as $etat) {
            $d = $this->demande($etat);
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 2, 'quantite_accordee' => 1]);

            $reponse = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk();
            $this->assertStringNotContainsString((string) self::STOCK_TEMOIN, $reponse->getContent(), $etat['statut']);
            $this->assertStringNotContainsString('Disponible', $reponse->getContent(), $etat['statut']);
            // Données transmises à la vue : aucune valeur de stock dans le catalogue.
            foreach ($reponse->viewData('articles') as $option) {
                $this->assertArrayNotHasKey('stock_disponible', $option->getAttributes());
            }
        }

        foreach (['mes.demandes', 'demandes.index', 'dashboard'] as $route) {
            $page = $this->actingAs($this->demandeur)->get(route($route))->getContent();
            $this->assertStringNotContainsString((string) self::STOCK_TEMOIN, $page, $route);
        }

        // Le gestionnaire conserve l'affichage prévu par ses droits.
        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.show', $d))->getContent();
        $this->assertStringNotContainsString((string) self::STOCK_TEMOIN, $page, 'Validation finale faite : pas de fenêtre.');
        $d2 = $this->demande(['statut' => 'En attente validation finale', 'validation_superieur' => 1, 'validation_gestionnaire' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $d2->id, 'article_id' => $a->id, 'quantite' => 2, 'quantite_accordee' => 1]);
        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.show', $d2))->getContent();
        $this->assertStringContainsString((string) self::STOCK_TEMOIN, $page);
        $this->assertSame(1, substr_count($page, 'id="validationModal'.$d2->ulid.'"'), 'Fenêtre rendue une seule fois.');
    }

    // ---------------- D4 : quantités accordées ----------------

    public function test_9_quantite_accordee_superieure_a_la_demandee_refusee_par_requete_directe(): void
    {
        $d = $this->demande(['statut' => 'En attente gestionnaire', 'validation_superieur' => 1]);
        $a = $this->article(['stock_disponible' => 100, 'libelle' => 'Ramette']);
        $ligne = ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 10]);

        $this->actingAs($this->gestionnaire)->from('/x')
            ->put(route('demandes.valider', $d), ['quantite_accordee' => [$a->id => 12]])
            ->assertSessionHas('error', 'La quantité accordée pour « Ramette » (12) ne peut pas dépasser la quantité demandée (10).');
        $d->refresh();
        $this->assertNull($ligne->fresh()->quantite_accordee);
        $this->assertSame(['En attente gestionnaire', 0], [$d->statut, (int) $d->validation_gestionnaire]);

        $this->actingAs($this->gestionnaire)->from('/x')
            ->put(route('demandes.valider', $d), ['quantite_accordee' => [$a->id => 10]])
            ->assertSessionHas('success');
        $this->assertSame(10, (int) $ligne->fresh()->quantite_accordee);
        $this->assertSame(10, (int) $ligne->fresh()->quantite, 'La quantité demandée n’est jamais modifiée.');
    }

    // ---------------- Livraison inchangée ----------------

    public function test_10_11_livraison_stock_insuffisant_refus_global_atomique(): void
    {
        $d = $this->demande(['statut' => 'En attente livraison', 'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1]);
        $suffisant = $this->article(['stock_disponible' => 50, 'libelle' => 'Suffisant']);
        $insuffisant = $this->article(['stock_disponible' => 1, 'libelle' => 'Insuffisant']);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $suffisant->id, 'quantite' => 5, 'quantite_accordee' => 5]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $insuffisant->id, 'quantite' => 3, 'quantite_accordee' => 3]);

        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))
            ->assertSessionHas('error', 'Stock insuffisant pour Insuffisant');
        $this->assertSame([50, 1], [(int) $suffisant->fresh()->stock_disponible, (int) $insuffisant->fresh()->stock_disponible]);
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame([0, 'En attente livraison'], [(int) $d->fresh()->livraison, $d->fresh()->statut]);

        EtatStockHistorique::poser($insuffisant, ['stock_disponible' => 3]);
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $this->assertSame([45, 0], [(int) $suffisant->fresh()->stock_disponible, (int) $insuffisant->fresh()->stock_disponible]);
        $this->assertSame(2, MouvementStock::count());
    }

    // ---------------- Messages ----------------

    public function test_12_messages_affiches(): void
    {
        $d = $this->demande();
        $a = $this->article(['stock_disponible' => 0]);
        $this->ajouter($d, $a, 4);

        $page = $this->actingAs($this->demandeur)->withSession([
            'success' => ArticleDemandeController::MESSAGE_AJOUT,
            'warning' => ArticleDemandeController::AVERTISSEMENT_STOCK,
        ])->get(route('demandes.show', $d))->getContent();
        $this->assertStringContainsString('alert alert-warning m-3', $page);
        $this->assertStringContainsString('la disponibilité sera vérifiée lors de la livraison', $page);

        $ligne = ArticleDemande::sole();
        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->delete(route('article_demande.destroy', $ligne))
            ->assertSessionHas('success', ArticleDemandeController::MESSAGE_SUPPRESSION);
    }
}
