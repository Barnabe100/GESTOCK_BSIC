<?php

namespace Tests\Feature\Inventaire;

use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/** Module Inventaire : mécanismes existants modifiés (rebut, réception, mouvements). */
class InventaireNonRegressionTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_mise_au_rebut_inchangee_et_desormais_atomique(): void
    {
        $a = $this->article('Agrafes', 5);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 2, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertSessionHas('success', 'Article mis au rebut');
        $m = MouvementStock::sole();
        $this->assertSame(['REBUT', 2, OrigineMouvement::MISE_AU_REBUT, 'Casse', $this->gestionnaire->id], [$m->type, (int) $m->quantite, $m->source_type, $m->motif, (int) $m->user_id]);
        $this->assertSame(3, (int) $a->fresh()->stock_disponible);

        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 4, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertSessionHas('error', 'Stock insuffisant');
        $this->assertSame(1, MouvementStock::count());
        $this->assertSame(3, (int) $a->fresh()->stock_disponible);

        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', 999999), ['quantite' => 1, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertNotFound();
        $this->actingAs($this->consultant)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertForbidden();
    }

    public function test_reception_multi_lignes_avec_verrouillage_ordonne(): void
    {
        $premier = $this->article('Premier', 0);
        $second = $this->article('Second', 0);
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-REG', 'date' => now()->subWeek()->toDateString(), 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        // Lignes dans l'ordre inverse des identifiants d'article.
        $l2 = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $second->id, 'quantite' => 3, 'prix_unitaire' => 50, 'quantite_livree' => 0, 'quantite_restante' => 3]);
        $l1 = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $premier->id, 'quantite' => 2, 'prix_unitaire' => 80, 'quantite_livree' => 0, 'quantite_restante' => 2]);

        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), [
            'date_livraison' => now()->toDateString(), 'quantites' => [$l2->id => 3, $l1->id => 2], 'jeton_reception' => (string) Str::uuid(),
        ])->assertSessionHas('success', 'Réception enregistrée');

        $this->assertSame([3, 2], [(int) $second->fresh()->stock_disponible, (int) $premier->fresh()->stock_disponible]);
        $this->assertSame(2, MouvementStock::where('type', 'ENTREE')->where('source_type', OrigineMouvement::COMMANDE)->count());
        $this->assertSame(1, (int) $c->fresh()->livraison);
    }

    public function test_liste_des_mouvements_affiche_le_sens_des_ajustements(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->inventaireSoumis([[$a, 12], [$b, 9]]);
        $this->valider($i)->assertSessionHas('success');

        $page = $this->actingAs($this->gestionnaire)->get(route('mouvements.index'))->assertOk();
        $page->assertSee('Ajustement +')->assertSee('Ajustement −')->assertSee('Ajustement d’inventaire '.$i->reference.' (surplus)', false);
    }

    public function test_sens_reserve_aux_ajustements(): void
    {
        $a = $this->article('Agrafes', 10);
        $this->expectException(\LogicException::class);
        // H2d : le contrôle de sens (saving) refuse AVANT la garde d'écriture hors registre.
        $this->expectExceptionMessage('Sens de mouvement invalide');
        MouvementStock::create(['article_id' => $a->id, 'type' => 'ENTREE', 'sens' => '+', 'quantite' => 1, 'prix_unitaire' => 10, 'date_mouvement' => now()->toDateString()]);
    }

    public function test_origine_inventaire_exige_un_inventaire_existant(): void
    {
        $a = $this->article('Agrafes', 10);
        $this->expectException(\LogicException::class);
        // H2d : le contrôle d'origine (saving) refuse AVANT la garde d'écriture hors registre.
        $this->expectExceptionMessage('Origine de mouvement invalide');
        MouvementStock::create(['article_id' => $a->id, 'type' => 'AJUSTEMENT', 'sens' => '+', 'quantite' => 1, 'source_type' => OrigineMouvement::INVENTAIRE,
            'source_id' => 999999, 'reference_source' => 'INV-0000-0000', 'date_mouvement' => now()->toDateString()]);
    }

    public function test_inventaire_general_de_reprise_aligne_explicitement_la_projection(): void
    {
        // Situation H1 : projection et registre divergent sur plusieurs articles.
        $a = $this->article('Toner', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 999]);
        $b = $this->article('Ramette', 4);
        EtatStockHistorique::poser($b, ['stock_disponible' => 0]);
        $c = $this->article('Gomme', 3);

        $i = $this->creer(Inventaire::TYPE_GENERAL);
        $this->demarrer($i);
        $motif = 'Inventaire général de reprise avant mise en production';
        $this->compter($i, [
            $a->id => ['quantite' => '9', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => $motif],
            $b->id => ['quantite' => '4', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => $motif],
            $c->id => ['quantite' => '3'],
        ])->assertSessionHas('success');
        $this->soumettre($i)->assertSessionHas('success');
        $this->valider($i)->assertSessionHas('success');

        foreach ([[$a, 9], [$b, 4], [$c, 3]] as [$article, $attendu]) {
            $this->assertSame([$attendu, $attendu], [$this->registre($article), (int) $article->fresh()->stock_disponible], $article->libelle);
        }
    }
}
