<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Ajout d'un article à une demande ou à une commande : aucun article n'est
 * présélectionné, un texte indicatif invite au choix, la quantité (et le prix)
 * ne sont utilisables qu'après ce choix, et une ligne sans article est
 * refusée par le serveur avec un message explicite. Les lignes existantes ne
 * sont pas modifiées.
 */
class G2AjoutArticleSansPreselectionTest extends TestCase
{
    use RefreshDatabase;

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

    private function article(string $libelle)
    {
        return EtatStockHistorique::fabrique(['libelle' => $libelle, 'stock_disponible' => 20, 'stock_initial' => 20, 'parametre_le' => now()]);
    }

    /** Options de la liste d'ajout : [valeur => sélectionnée ?], dans l'ordre. */
    private function optionsAjout(string $html, string $marqueur): array
    {
        $debut = strpos($html, $marqueur);
        $this->assertNotFalse($debut, 'Formulaire d’ajout présent.');
        $select = substr($html, $debut, strpos($html, '</select>', $debut) - $debut);
        preg_match_all('#<option value="([^"]*)"([^>]*)>#', $select, $m, PREG_SET_ORDER);

        return array_map(fn ($o) => [$o[1], str_contains($o[2], 'selected')], $m);
    }

    private function demandeEnPreparation(): Demande
    {
        return Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation', 'validation_superieur' => 0]);
    }

    private function commandeEnPreparation(): Commande
    {
        return Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-20', 'montant' => 10000,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0,
            'archiver' => 0]);
    }

    public function test_demande_aucun_article_preselectionne_et_texte_indicatif(): void
    {
        $this->article('Agrafe');
        $this->article('Bloc-notes');
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $this->demandeEnPreparation()))->assertOk()->getContent();

        $options = $this->optionsAjout($html, 'id="ajout_article_id"');
        $this->assertSame(['', false], $options[0], 'Première option vide : rien de choisi par défaut.');
        $this->assertNotContains(true, array_column($options, 1), 'Aucun article sélectionné initialement.');
        $this->assertCount(3, $options);
        $this->assertStringContainsString('data-placeholder="Sélectionner un article..."', $html);
        $this->assertMatchesRegularExpression('#<select name="article_id" id="ajout_article_id" required#', $html);
        $this->assertMatchesRegularExpression('#name="quantite" id="ajout_quantite"[^>]*data-apres-article#', $html);
        $this->assertStringContainsString('data-ajout-article', $html);
    }

    public function test_demande_ligne_sans_article_refusee_avec_message_et_lignes_conservees(): void
    {
        $d = $this->demandeEnPreparation();
        $existant = $this->article('Agrafe');
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $existant->id, 'quantite' => 4]);

        foreach ([[], ['article_id' => ''], ['article_id' => 'abc']] as $article) {
            $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
                ->post(route('article_demande.store'), ['demande_id' => $d->ulid, 'quantite' => 5] + $article)
                ->assertRedirect(route('demandes.show', $d))
                ->assertSessionHasErrors(['article_id' => 'Veuillez sélectionner un article.']);
        }

        $this->assertSame([[$existant->id, 4]], ArticleDemande::where('demande_id', $d->id)->get()->map(fn ($l) => [(int) $l->article_id, (int) $l->quantite])->all());
        // Le message est affiché sous la liste, après la redirection.
        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))->followingRedirects()
            ->post(route('article_demande.store'), ['demande_id' => $d->ulid, 'quantite' => 5])
            ->assertOk()->assertSee('Veuillez sélectionner un article.')->assertSee('is-invalid', false);
    }

    public function test_demande_ajout_avec_article_choisi_inchange(): void
    {
        $d = $this->demandeEnPreparation();
        $a = $this->article('Agrafe');
        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))
            ->post(route('article_demande.store'), ['demande_id' => $d->ulid, 'article_id' => $a->id, 'quantite' => 3])
            ->assertSessionHas('success');
        $this->assertSame(3, (int) ArticleDemande::where('demande_id', $d->id)->value('quantite'));
    }

    public function test_commande_aucun_article_preselectionne_et_ligne_sans_article_refusee(): void
    {
        $c = $this->commandeEnPreparation();
        $existant = $this->article('Agrafe');
        $this->article('Ramette');
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $existant->id, 'quantite' => 2, 'prix_unitaire' => 100,
            'quantite_livree' => 0, 'quantite_restante' => 2]);

        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.show', $c))->assertOk()->getContent();
        $options = $this->optionsAjout($html, '<select name="article_id" id="article_id"');
        $this->assertSame(['', false], $options[0]);
        $this->assertNotContains(true, array_column($options, 1));
        $this->assertStringContainsString('data-placeholder="Sélectionner un article..."', $html);
        $this->assertMatchesRegularExpression('#id="prix_unitaire" data-apres-article#', $html);
        $this->assertMatchesRegularExpression('#id="quantite" name="quantite"[^>]*data-apres-article#', $html);

        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $c))
            ->post(route('article_commande.store'), ['commande_id' => $c->ulid, 'article_id' => '', 'quantite' => 5, 'prix_unitaire' => 10])
            ->assertSessionHasErrors(['article_id' => 'Veuillez sélectionner un article.']);
        $this->assertSame([[$existant->id, 2]], ArticleCommande::where('commande_id', $c->id)->get()->map(fn ($l) => [(int) $l->article_id, (int) $l->quantite])->all());
    }

    public function test_modification_d_une_ligne_existante_garde_son_article(): void
    {
        $d = $this->demandeEnPreparation();
        $this->article('Agrafe');
        $existant = $this->article('Bloc-notes');
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $existant->id, 'quantite' => 4]);

        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        // Fenêtre de modification de la ligne : l'article de la ligne reste sélectionné.
        $debut = strpos($html, 'class="form-control article-select2"');
        $select = substr($html, $debut, strpos($html, '</select>', $debut) - $debut);
        $this->assertMatchesRegularExpression('#<option value="'.$existant->id.'"\s+selected#', $select);
    }

    public function test_script_commun_rend_la_quantite_dependante_du_choix(): void
    {
        $script = file_get_contents(public_path('assets/js/gestok-select.js'));
        $this->assertStringContainsString("form[data-ajout-article]", $script);
        $this->assertStringContainsString("[data-apres-article]", $script);
        $this->assertStringContainsString('e.preventDefault()', $script);
    }
}
