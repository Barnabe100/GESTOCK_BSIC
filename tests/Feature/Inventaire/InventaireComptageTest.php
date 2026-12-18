<?php

namespace Tests\Feature\Inventaire;

use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/** Module Inventaire : saisie du comptage, instantané théorique, plancher de dates. */
class InventaireComptageTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_saisie_nulle_positive_et_calcul_exact_des_ecarts(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $c = $this->article('Crayons', 7);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b, $c]);
        $this->demarrer($i);

        $this->compter($i, [$a->id => '0', $b->id => '6', $c->id => '7'])->assertSessionHas('success', '3 saisie(s) enregistrée(s).');

        $la = $this->ligne($i, $a);
        $this->assertSame(['COMPTE', 0, 10, -10, 'manque'], [$la->statut_comptage, $la->quantite_physique, $la->stock_theorique, $la->ecart, $la->natureEcart()]);
        $lb = $this->ligne($i, $b);
        $this->assertSame([6, 4, 2, 'surplus'], [$lb->quantite_physique, $lb->stock_theorique, $lb->ecart, $lb->natureEcart()]);
        $lc = $this->ligne($i, $c);
        $this->assertSame([7, 0, 'conforme'], [$lc->quantite_physique, $lc->ecart, $lc->natureEcart()]);
        $this->assertNotNull($la->compte_le);
        $this->assertSame($this->controleur->id, (int) $la->compte_par);
        // Aucun stock modifié avant la validation.
        $this->assertSame(10, (int) $a->fresh()->stock_disponible);
        $this->assertSame(0, MouvementStock::count());
    }

    public function test_quantite_negative_ou_non_entiere_refusee(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);

        foreach (['-1', '2.5', 'abc'] as $valeur) {
            $this->compter($i, [$a->id => $valeur])->assertSessionHasErrors();
            $this->assertFalse($this->ligne($i, $a)->estComptee());
        }
    }

    public function test_ligne_non_comptee_jamais_transformee_en_zero(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);

        $this->compter($i, [$a->id => '8', $b->id => ''])->assertSessionHas('success', '1 saisie(s) enregistrée(s).');
        $lb = $this->ligne($i, $b);
        $this->assertSame('NON_COMPTE', $lb->statut_comptage);
        $this->assertNull($lb->quantite_physique);
        $this->assertNull($lb->ecart);
        $this->assertNull($lb->natureEcart());

        // Champ vide seul : aucune modification, jamais un zéro.
        $this->compter($i, [$b->id => ''])->assertSessionHas('error', 'Aucune modification à enregistrer.');
        $this->assertNull($this->ligne($i, $b)->quantite_physique);
    }

    public function test_instantane_theorique_conserve_apres_des_mouvements(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '9']);

        // Mouvements postérieurs au comptage : l'écart constaté ne change pas.
        $this->sortie($a, 3);
        $this->entree($a, 5, 100);
        $l = $this->ligne($i, $a);
        $this->assertSame([10, 9, -1, 10], [$l->stock_theorique, $l->quantite_physique, $l->ecart, $l->stock_operationnel]);

        $page = $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertOk();
        $page->assertSee('2 mouvement(s) depuis le comptage (variation +2).');
    }

    public function test_correction_est_un_nouveau_comptage_trace(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '9']);
        $this->sortie($a, 2);

        $this->compter($i, [$a->id => '7'])->assertSessionHas('success');
        $l = $this->ligne($i, $a);
        $this->assertSame([8, 7, -1], [$l->stock_theorique, $l->quantite_physique, $l->ecart]);

        $correction = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'correction_quantite')->firstOrFail();
        $this->assertSame(9, $correction->valeur_avant['quantite_physique']);
        $this->assertSame(10, $correction->valeur_avant['stock_theorique']);
        $this->assertSame(7, $correction->valeur_apres['quantite_physique']);
        $this->assertSame(8, $correction->valeur_apres['stock_theorique']);
        $this->assertSame($this->controleur->id, (int) $correction->effectue_par);

        // Même valeur sans « recompter » : rien ; avec « recompter » : nouveau comptage.
        $this->compter($i, [$a->id => '7'])->assertSessionHas('error', 'Aucune modification à enregistrer.');
        $this->compter($i, [$a->id => ['quantite' => '7', 'recompter' => '1']])->assertSessionHas('success');
        $this->assertSame(2, HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'correction_quantite')->count());
    }

    public function test_motif_d_ecart_et_demande_de_regularisation_journalises(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 12]); // écart disponible / registre à réaligner
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);

        // Motif avant comptage : refusé.
        $this->compter($i, [$a->id => ['quantite' => '', 'motif_ecart' => 'Casse en rayon']])->assertSessionHas('error');

        $this->compter($i, [$a->id => ['quantite' => '8', 'motif_ecart' => 'Casse constatée en rayon']])->assertSessionHas('success', '2 saisie(s) enregistrée(s).');
        $this->assertSame('Casse constatée en rayon', $this->ligne($i, $a)->motif_ecart);
        $this->assertTrue(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'motif_ecart')->where('motif', 'Casse constatée en rayon')->exists());

        $this->compter($i, [$a->id => ['quantite' => '8', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'court']])
            ->assertSessionHasErrors();
        $this->compter($i, [$a->id => ['quantite' => '8', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'Projection faussée par l’ancien paramétrage']])
            ->assertSessionHas('success');
        $this->assertTrue($this->ligne($i, $a)->regularisation_projection);
        $this->compter($i, [$a->id => ['quantite' => '8', 'regularisation_presente' => '1']])->assertSessionHas('success');
        $this->assertFalse($this->ligne($i, $a)->regularisation_projection);
        $this->assertSame(['regularisation_demandee', 'regularisation_retiree'], HistoriqueInventaire::where('inventaire_id', $i->id)
            ->whereIn('action', ['regularisation_demandee', 'regularisation_retiree'])->orderBy('id')->pluck('action')->all());
    }

    public function test_saisie_refusee_hors_periode_ou_hors_comptage(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        // Brouillon : pas de saisie.
        $this->compter($i, [$a->id => '5'])->assertSessionHas('error', 'La saisie n’est possible que pendant le comptage.');

        $this->demarrer($i);
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.update', $i), [
            'date_debut' => now()->addDay()->toDateString(), 'date_fin' => now()->addDays(2)->toDateString(),
        ])->assertSessionHas('success');
        $this->compter($i, [$a->id => '5'])->assertSessionHas('error');
        $this->assertFalse($this->ligne($i, $a)->estComptee());
        $this->assertTrue(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'modification_entete')->exists());
    }

    public function test_aucun_mouvement_antidate_avant_le_comptage(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '10']);
        $hier = now()->subDay()->toDateString();

        // H3 : une mise au rebut ne peut plus être antidatée : la date transmise
        // est ignorée, le mouvement est daté du jour (jour du comptage : accepté).
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1, 'motif' => 'Casse', 'date_rebut' => $hier])
            ->assertSessionHas('success', 'Article mis au rebut');
        $this->assertSame(now()->toDateString(), substr((string) MouvementStock::where('type', 'REBUT')->sole()->date_mouvement, 0, 10));

        // Réception antidatée : refusée, sans aucune écriture.
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-INV', 'date' => now()->subMonth()->toDateString(), 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 5]);
        $avant = MouvementStock::count();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), ['date_livraison' => $hier, 'quantites' => [$l->id => 2], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('error');
        $this->assertSame($avant, MouvementStock::count());
        $this->assertSame(0, (int) $l->fresh()->quantite_livree);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(), 'quantites' => [$l->id => 2], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('success', 'Réception enregistrée');

        // Inventaire abandonné : plus de plancher de comptage pour l'article.
        $this->assertSame([$a->id => now()->toDateString()], app(\App\Inventaires\PlancherComptage::class)->planchers([$a->id]));
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Recommencer'])->assertSessionHas('success');
        $this->assertSame([], app(\App\Inventaires\PlancherComptage::class)->planchers([$a->id]));
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1, 'motif' => 'Casse'])
            ->assertSessionHas('success');
    }

    public function test_ecran_de_comptage(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 12]);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->actingAs($this->controleur)->get(route('inventaires.comptage', $i))->assertRedirect(route('inventaires.show', $i));
        $this->demarrer($i);
        $this->actingAs($this->controleur)->get(route('inventaires.comptage', $i))->assertOk()
            ->assertSee('Comptage — '.$i->reference)->assertSee('Non comptée')->assertSee('Recompter', false)
            ->assertSee('Écart entre stock opérationnel et registre', false);
    }
}
