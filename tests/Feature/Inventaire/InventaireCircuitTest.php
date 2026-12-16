<?php

namespace Tests\Feature\Inventaire;

use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Module Inventaire : soumission, rejet, reprise, resoumission et abandon. */
class InventaireCircuitTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_soumission_toutes_lignes_comptees(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 10]]);
        $this->assertSame(Inventaire::A_VALIDER, $i->statut);
        $this->assertSame($this->controleur->id, (int) $i->soumis_par);
        $this->assertNotNull($i->soumis_le);
        $soumission = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'soumission')->firstOrFail();
        $this->assertSame(1, $soumission->valeur_apres['comptees']);
        $this->assertSame(0, $soumission->valeur_apres['non_comptees']);

        // Plus aucune saisie après la soumission (refus métier, rien n'est modifié).
        $this->compter($i, [$a->id => '3'])->assertSessionHas('error', 'La saisie n’est possible que pendant le comptage.');
        $this->assertSame(10, $this->ligne($i, $a)->quantite_physique);
    }

    public function test_soumission_avec_lignes_non_comptees_identifiees(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '10']);
        $this->soumettre($i)->assertSessionHas('success');
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);

        $page = $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk();
        $page->assertSee('1 article(s) non compté(s) : ils ne produiront aucun mouvement.', false);
        $page->assertSee('Non comptée');
    }

    public function test_soumission_sans_aucun_comptage_refusee(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->soumettre($i)->assertSessionHas('error', 'Aucun article n’a été compté : l’inventaire ne peut pas être soumis.');
        $this->assertSame(Inventaire::EN_COMPTAGE, $i->fresh()->statut);
    }

    public function test_rejet_exige_un_motif_puis_correction_et_resoumission(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 4]]);

        $this->actingAs($this->validateur)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => '   '])->assertSessionHasErrors('motif_rejet');
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);

        $this->actingAs($this->validateur)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => 'Recompter les agrafes du rayon B'])->assertSessionHas('success');
        $this->assertSame(Inventaire::REJETE, $i->fresh()->statut);
        $rejet = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'rejet')->firstOrFail();
        $this->assertSame('Recompter les agrafes du rayon B', $rejet->motif);
        $this->assertSame([Inventaire::A_VALIDER, Inventaire::REJETE], [$rejet->statut_avant, $rejet->statut_apres]);
        $this->assertSame($this->validateur->id, (int) $rejet->effectue_par);

        // Le motif est affiché au contrôleur ; pas de saisie avant la reprise.
        $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertOk()->assertSee('Recompter les agrafes du rayon B');
        $this->compter($i, [$a->id => '9'])->assertSessionHas('error');

        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.reprendre', $i))->assertSessionHas('success');
        $this->assertSame(Inventaire::EN_COMPTAGE, $i->fresh()->statut);
        $this->compter($i, [$a->id => '9'])->assertSessionHas('success');
        $this->soumettre($i)->assertSessionHas('success');
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
        // C-A : le motif saisi avant la 1re soumission est effacé par le recomptage
        // qui change l'écart (−6 → −1), puis un nouveau motif est saisi.
        $this->assertSame(['creation', 'ajout_articles', 'demarrage_comptage', 'saisie_quantite', 'motif_ecart', 'soumission', 'rejet', 'reprise_comptage',
            'correction_quantite', 'motif_efface', 'motif_ecart', 'resoumission'],
            HistoriqueInventaire::where('inventaire_id', $i->id)->orderBy('id')->pluck('action')->all());

        $this->valider($i)->assertSessionHas('success');
        $this->assertSame(9, (int) $a->fresh()->stock_disponible);
    }

    public function test_abandon_avec_motif_sans_mouvement_et_definitif(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '3']);

        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => ''])->assertSessionHasErrors('motif_abandon');
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Comptage interrompu'])->assertSessionHas('success');

        $i->refresh();
        $this->assertSame(Inventaire::ABANDONNE, $i->statut);
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(10, (int) $a->fresh()->stock_disponible);
        // Inventaire et lignes conservés (comptage compris), article libéré.
        $l = $this->ligne($i, $a);
        $this->assertSame(3, $l->quantite_physique);
        $this->assertNull($l->article_engage);
        $this->assertSame('Comptage interrompu', HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'abandon')->value('motif'));

        // Impossible de reprendre, de compter, de soumettre ou de supprimer.
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.reprendre', $i))->assertForbidden();
        $this->compter($i, [$a->id => '5'])->assertForbidden();
        $this->soumettre($i)->assertForbidden();
        $this->expectException(\LogicException::class);
        $i->delete();
    }

    public function test_inventaire_valide_definitif(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 8]]);
        $this->valider($i)->assertSessionHas('success');
        $i->refresh();

        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Annuler'])->assertForbidden();
        $this->actingAs($this->controleur)->get(route('inventaires.edit', $i))->assertForbidden();
        $this->actingAs($this->validateur)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => 'Trop tard'])->assertForbidden();

        try {
            $i->update(['libelle' => 'Modifié']);
            $this->fail('Un inventaire validé ne doit pas être modifiable.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('ne peut plus être modifié', $e->getMessage());
        }
        try {
            $this->ligne($i, $a)->update(['quantite_physique' => 1]);
            $this->fail('Une ligne ajustée ne doit pas être modifiable.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('ne peut plus être modifiée', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        $i->delete();
    }

    public function test_ecrans_du_detail_et_de_la_liste(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a], null, ['libelle' => 'Inventaire du rayon A', 'participants' => 'Awa, Issa']);
        $this->actingAs($this->controleur)->get(route('inventaires.index'))->assertOk()->assertSee($i->reference)->assertSee('Nouvel inventaire');
        $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertOk()
            ->assertSee('Inventaire du rayon A')->assertSee('Awa, Issa')->assertSee('Démarrer le comptage')
            ->assertSee('Ajouter des articles')->assertSee('Abandonner')->assertSee('Historique')->assertDontSee('Examiner et décider');
    }
}
