<?php

namespace Tests\Feature\Inventaire;

use App\Inventaires\GestionInventaires;
use App\Inventaires\RefusInventaire;
use App\Models\Article;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/** Corrections finales du module Inventaire : C-A, C-C, C-D et DM-4. */
class InventaireCorrectionsFinalesTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function enComptage(array $articles): Inventaire
    {
        $i = $this->creer(Inventaire::TYPE_PARTIEL, $articles);
        $this->demarrer($i);

        return $i;
    }

    /* ---------------- C-A : motif obligatoire ---------------- */

    public function test_c_a_soumission_refusee_pour_un_surplus_ou_un_manque_sans_motif(): void
    {
        $plus = $this->article('Surplus', 10);
        $moins = $this->article('Manque', 10);
        $nul = $this->article('Conforme', 10);
        $i = $this->enComptage([$plus, $moins, $nul]);
        $this->compter($i, [$plus->id => '12', $moins->id => '7', $nul->id => '10']);

        $this->soumettre($i, null, false)->assertSessionHas('error', 'Soumission impossible : chaque écart non nul doit avoir un motif.');
        $details = session('details_refus');
        $this->assertCount(2, $details);
        $this->assertStringContainsString('Surplus : motif d’écart obligatoire pour un écart de +2', implode(' ', $details));
        $this->assertStringContainsString('Manque : motif d’écart obligatoire pour un écart de -3', implode(' ', $details));
        $this->assertSame(Inventaire::EN_COMPTAGE, $i->fresh()->statut);

        // Un seul motif : toujours refusé ; les deux : accepté ; l'écart nul n'en exige aucun.
        $this->compter($i, [$plus->id => ['quantite' => '', 'motif_ecart' => 'Livraison non enregistrée']]);
        $this->soumettre($i, null, false)->assertSessionHas('error');
        $this->compter($i, [$moins->id => ['quantite' => '', 'motif_ecart' => 'Casse en réserve']]);
        $this->soumettre($i, null, false)->assertSessionHas('success');
        $this->assertNull($this->ligne($i, $nul)->motif_ecart);
    }

    public function test_c_a_longueur_minimale_hors_espaces_et_requetes_directes(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => '8']);

        foreach (['abcd', 'a b c d', '   ab   ', "a\tb\nc d"] as $court) {
            $this->compter($i, [$a->id => ['quantite' => '', 'motif_ecart' => $court]])->assertSessionHasErrors();
            $this->assertNull($this->ligne($i, $a)->motif_ecart);
        }
        // Motif fait d'espaces : vide, donc aucune modification et pas de motif.
        $this->compter($i, [$a->id => ['quantite' => '', 'motif_ecart' => '      ']])->assertSessionHas('error', 'Aucune modification à enregistrer.');
        // Requête directe de soumission : refusée côté serveur.
        $this->actingAs($this->controleur)->put(route('inventaires.soumettre', $i))->assertSessionHas('error');
        try {
            app(GestionInventaires::class)->soumettre($i, $this->controleur);
            $this->fail('La soumission sans motif doit être refusée par le service.');
        } catch (RefusInventaire $e) {
            $this->assertNotEmpty($e->details);
        }

        $this->compter($i, [$a->id => ['quantite' => '', 'motif_ecart' => 'a b c d e']])->assertSessionHas('success');
        $this->assertSame('a b c d e', $this->ligne($i, $a)->motif_ecart);
    }

    public function test_c_a_validation_refusee_si_un_motif_manque(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->enComptage([$a, $b]);
        $this->compter($i, [$a->id => ['quantite' => '12', 'motif_ecart' => 'Retour non saisi'], $b->id => '6']);
        // Inventaire mis « À valider » sans passer par la soumission (donnée antérieure à la règle, ou requête directe).
        DB::table('inventaires')->where('id', $i->id)->update(['statut' => Inventaire::A_VALIDER, 'soumis_par' => $this->controleur->id, 'soumis_le' => now()]);

        $this->valider($i)->assertSessionHas('error');
        $this->assertStringContainsString('Bloc-notes : motif d’écart obligatoire', implode(' ', session('details_refus')));
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);

        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk()
            ->assertSee('Motif obligatoire manquant')->assertSee('motif manquant ou nouveau comptage');
    }

    public function test_c_a_recomptage_qui_change_l_ecart_efface_le_motif_et_le_journalise(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => ['quantite' => '8', 'motif_ecart' => 'Casse de deux unités']]);

        // Le formulaire renvoie l'ancien motif prérempli : il n'est pas repris.
        $collegue = $this->compte(['ControleurStock']);
        $this->compter($i, [$a->id => ['quantite' => '13', 'motif_ecart' => 'Casse de deux unités']], $collegue)->assertSessionHas('success');
        $l = $this->ligne($i, $a);
        $this->assertSame(3, $l->ecart);
        $this->assertNull($l->motif_ecart);

        $efface = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'motif_efface')->sole();
        // Comparaison indépendante de l'ordre des clés : MySQL réordonne les clés des colonnes JSON.
        $this->assertEquals(['motif' => 'Casse de deux unités', 'ecart' => -2], $efface->valeur_avant);
        $this->assertEquals(['motif' => null, 'ecart' => 3], $efface->valeur_apres);
        $this->assertSame($collegue->id, (int) $efface->effectue_par);
        $this->assertNotNull($efface->created_at);

        // Recomptage avec un nouveau motif dans la même saisie : accepté.
        $this->compter($i, [$a->id => ['quantite' => '11', 'motif_ecart' => 'Rangement dans la réserve B']])->assertSessionHas('success');
        $this->assertSame('Rangement dans la réserve B', $this->ligne($i, $a)->motif_ecart);
        // Le motif était déjà effacé : rien de plus à effacer ni à journaliser.
        $this->assertSame(1, HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'motif_efface')->count());

        // Historique : anciens et nouveaux motifs, avec leurs auteurs.
        $motifs = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'motif_ecart')->orderBy('id')->get();
        $this->assertSame(['Casse de deux unités', 'Rangement dans la réserve B'], $motifs->pluck('motif')->all());
        $this->assertSame([$this->controleur->id, $this->controleur->id], $motifs->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());
    }

    public function test_c_a_recomptage_sans_changement_d_ecart_conserve_le_motif(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => ['quantite' => '8', 'motif_ecart' => 'Casse de deux unités']]);
        $this->compter($i, [$a->id => ['quantite' => '8', 'recompter' => '1', 'motif_ecart' => 'Casse de deux unités']])->assertSessionHas('success');
        $this->assertSame('Casse de deux unités', $this->ligne($i, $a)->motif_ecart);
        $this->assertFalse(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'motif_efface')->exists());
    }

    public function test_c_a_interface_signale_les_motifs_obligatoires(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->enComptage([$a, $b]);
        $this->compter($i, [$a->id => '7', $b->id => '10']);
        $this->flushSession();
        $this->actingAs($this->controleur)->get(route('inventaires.comptage', $i))->assertOk()
            ->assertSee('Motif obligatoire')->assertSee('Facultatif (écart nul)')->assertSee('is-invalid', false);
        $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertOk()
            ->assertSee('Motif d’écart obligatoire', false)->assertSee('Soumission impossible :', false);
    }

    /* ---------------- C-C : plusieurs contrôleurs ---------------- */

    public function test_c_c_collegue_saisit_corrige_soumet_et_auteur_reel_conserve(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->enComptage([$a, $b]);
        $collegue = $this->compte(['ControleurStock']);

        $this->compter($i, [$a->id => '9'])->assertSessionHas('success');
        $this->compter($i, [$b->id => '10', $a->id => ['quantite' => '8', 'motif_ecart' => 'Deux unités cassées']], $collegue)->assertSessionHas('success');

        $this->assertSame($collegue->id, (int) $this->ligne($i, $a)->compte_par);
        $this->assertSame($collegue->id, (int) $this->ligne($i, $b)->compte_par);
        $this->assertSame([$this->controleur->id], HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'saisie_quantite')->where('article_id', $a->id)->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$collegue->id], HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'correction_quantite')->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());

        $this->soumettre($i, $collegue)->assertSessionHas('success');
        $this->assertSame($collegue->id, (int) $i->fresh()->soumis_par);
        $this->flushSession();
        $this->actingAs($this->validateur)->get(route('inventaires.show', $i))->assertOk()
            ->assertSee(trim($this->controleur->prenom.' '.$this->controleur->name))->assertSee(trim($collegue->prenom.' '.$collegue->name));
    }

    public function test_c_c_aucun_participant_ne_decide_meme_avec_le_role_de_validateur(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        // Le collègue n'a fait qu'une saisie, puis il reçoit aussi le rôle de validateur.
        $collegue = $this->compte(['ControleurStock', 'ValidateurInventaire']);
        $this->compter($i, [$a->id => ['quantite' => '7', 'motif_ecart' => 'Écart constaté']], $collegue);
        $this->soumettre($i)->assertSessionHas('success');

        $this->valider($i, $collegue)->assertForbidden();
        $this->actingAs($collegue)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => 'Refus'])->assertForbidden();
        try {
            app(GestionInventaires::class)->valider($i->fresh(), $collegue);
            $this->fail('Un participant ne doit pas pouvoir valider.');
        } catch (RefusInventaire $e) {
            $this->assertStringContainsString('participé', $e->getMessage());
        }
        $this->assertSame(0, MouvementStock::count());

        // Un validateur qui n'a pas participé décide.
        $this->valider($i)->assertSessionHas('success');
    }

    public function test_c_c_tout_controleur_peut_abandonner_avec_motif(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        $collegue = $this->compte(['ControleurStock']);
        $this->actingAs($collegue)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => ''])->assertSessionHasErrors('motif_abandon');
        $this->actingAs($collegue)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Inventaire créé par erreur'])->assertSessionHas('success');
        $abandon = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'abandon')->sole();
        $this->assertSame($collegue->id, (int) $abandon->effectue_par);
        $this->assertSame(Inventaire::ABANDONNE, $i->fresh()->statut);
    }

    /* ---------------- C-D : réalignement ---------------- */

    public function test_c_d_realignement_refuse_sans_ecart_disponible_registre(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => '10']);
        $this->compter($i, [$a->id => ['quantite' => '10', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'Réalignement par précaution']])
            ->assertSessionHas('error', 'Aucun écart entre le stock disponible et le registre pour « Agrafes » : il n’y a rien à réaligner.');
        $this->assertFalse($this->ligne($i, $a)->regularisation_projection);
        $this->flushSession();
        $this->actingAs($this->controleur)->get(route('inventaires.comptage', $i))->assertSee('Aucun écart disponible / registre à réaligner');
    }

    public function test_c_d_realignement_devenu_sans_effet_trace_et_non_comptabilise(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 12]);
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => ['quantite' => '10', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'Projection faussée par le paramétrage']]);
        // L'écart disponible / registre disparaît avant la validation (puis recomptage : nouvel instantané cohérent).
        EtatStockHistorique::ecrire($a->id, ['stock_disponible' => 10]);
        $this->compter($i, [$a->id => ['quantite' => '10', 'recompter' => '1', 'regularisation_presente' => '1', 'regularisation' => '1']]);
        $this->assertTrue($this->ligne($i, $a)->regularisation_projection);
        $this->soumettre($i)->assertSessionHas('success');

        $this->flushSession();
        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk()->assertSee('sans effet (stock disponible 10 déjà égal au registre)', false);

        $this->valider($i)->assertSessionHas('success', 'Inventaire validé : 0 mouvement(s) d’ajustement, 0 régularisation(s) de projection, 0 ligne(s) non comptée(s) sans mouvement.');
        $this->assertSame(0, MouvementStock::count());
        $this->assertFalse(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'regularisation_projection')->exists());
        $sansEffet = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'regularisation_sans_effet')->sole();
        $this->assertSame($this->validateur->id, (int) $sansEffet->effectue_par);
        $this->assertNull($this->ligne($i, $a)->projection_apres_regularisation);
        $this->actingAs($this->validateur)->get(route('inventaires.show', $i))->assertSee('Sans effet à la validation');
    }

    public function test_c_d_realignement_avec_ecart_physique_sans_mouvement_supplementaire(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 4]); // disponible < registre
        $i = $this->enComptage([$a]);
        $this->compter($i, [$a->id => ['quantite' => '9', 'motif_ecart' => 'Une unité perdue',
            'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'Disponible sous-évalué par l’ancien paramétrage']]);
        $this->soumettre($i)->assertSessionHas('success');
        $this->valider($i)->assertSessionHas('success');

        // Un seul mouvement : l'ajustement physique (−1). Le réalignement n'en crée aucun.
        $this->assertSame(1, MouvementStock::count());
        $this->assertSame([9, 9], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
        $l = $this->ligne($i, $a);
        $this->assertSame([-1, 4, 9], [$l->ajustement, $l->projection_avant_regularisation, $l->projection_apres_regularisation]);
    }

    /* ---------------- DM-4 : abandon ---------------- */

    public function test_dm_4_abandon_interdit_a_valider_et_permis_ailleurs(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 10]]);
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Annuler la campagne'])
            ->assertSessionHas('error', 'Un inventaire à valider ne peut pas être abandonné : le validateur doit d’abord le rejeter avec un motif.');
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
        $this->flushSession();
        $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertOk()->assertDontSee('data-bs-target="#modale-abandonner"', false);

        // Rejeté : abandon permis, articles libérés, aucun mouvement.
        $this->actingAs($this->validateur)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => 'Campagne annulée'])->assertSessionHas('success');
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Annuler la campagne'])->assertSessionHas('success');
        $this->assertNull($this->ligne($i, $a)->article_engage);
        $this->assertSame(0, MouvementStock::count());

        // Brouillon et En comptage : permis.
        $b = $this->article('Bloc-notes', 5);
        $brouillon = $this->creer(Inventaire::TYPE_PARTIEL, [$b]);
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $brouillon), ['motif_abandon' => 'Erreur de sélection'])->assertSessionHas('success');
        $comptage = $this->enComptage([$b]);
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $comptage), ['motif_abandon' => 'Comptage interrompu'])->assertSessionHas('success');
    }
}
