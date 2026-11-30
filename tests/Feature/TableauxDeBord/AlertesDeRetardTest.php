<?php

namespace Tests\Feature\TableauxDeBord;

use App\Demandes\JournalDemandes as J;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\JoursOuvres;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Q4 (décision définitive) : alertes de retard de 3 jours ouvrés sur les
 * tableaux de bord Supérieur, Gestionnaire et ValidateurDemande ; seuil
 * configurable par étape ; aucun seuil pour les commandes.
 */
class AlertesDeRetardTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
    }

    public function test_calcul_des_jours_ouvres_du_lundi_au_vendredi(): void
    {
        $cas = [
            // départ, lecture, jours ouvrés écoulés
            ['2026-11-23 09:00', '2026-11-26 18:00', 3],   // lundi → jeudi
            ['2026-11-27 17:00', '2026-11-30 08:00', 1],   // vendredi → lundi
            ['2026-11-27 17:00', '2026-11-28 12:00', 0],   // vendredi → samedi
            ['2026-11-27 17:00', '2026-11-29 12:00', 0],   // vendredi → dimanche
            ['2026-11-28 10:00', '2026-11-29 10:00', 0],   // samedi → dimanche
            ['2026-11-28 10:00', '2026-11-30 10:00', 1],   // samedi → lundi
            ['2026-11-30 08:00', '2026-11-30 18:00', 0],   // même jour
            ['2026-11-30 08:00', '2026-11-27 08:00', 0],   // lecture antérieure
            ['2026-11-16 09:00', '2026-11-30 09:00', 10],  // deux semaines
        ];

        foreach ($cas as [$depart, $lecture, $attendu]) {
            $this->assertSame($attendu, JoursOuvres::ecoules(Carbon::parse($depart), Carbon::parse($lecture)), "$depart → $lecture");
        }
    }

    public function test_aucun_declenchement_le_samedi_ni_le_dimanche(): void
    {
        $depart = Carbon::parse('2026-11-24 09:00'); // mardi

        $this->assertFalse(DelaisDemandes::situation('superieur', $depart, Carbon::parse('2026-11-27 18:00'))['en_retard'], 'vendredi : 3 jours, pas de retard');
        $this->assertFalse(DelaisDemandes::situation('superieur', $depart, Carbon::parse('2026-11-28 12:00'))['en_retard'], 'samedi');
        $this->assertFalse(DelaisDemandes::situation('superieur', $depart, Carbon::parse('2026-11-29 12:00'))['en_retard'], 'dimanche');
        $this->assertTrue(DelaisDemandes::situation('superieur', $depart, Carbon::parse('2026-11-30 08:00'))['en_retard'], 'lundi : 4 jours');
    }

    public function test_seuils_independants_par_etape_dans_la_configuration(): void
    {
        foreach (['superieur', 'gestionnaire', 'validation_finale'] as $etape) {
            $this->assertSame(3, DelaisDemandes::seuil($etape), "valeur initiale : $etape");
        }

        config(['tableaux_de_bord.seuils_retard_jours_ouvres.gestionnaire' => 5]);
        $this->assertSame([3, 5, 3], [DelaisDemandes::seuil('superieur'), DelaisDemandes::seuil('gestionnaire'), DelaisDemandes::seuil('validation_finale')]);

        $this->expectException(\InvalidArgumentException::class);
        DelaisDemandes::seuil('commande');
    }

    public function test_alerte_du_superieur_depuis_la_derniere_soumission(): void
    {
        $sup = $this->superieurDe($this->agence);
        $demandeur = $this->compte('Demandeur');

        $enRetard = $this->demande($demandeur, 'En attente supérieur', ['objet' => 'Retard']);
        $this->evenement($enRetard, J::SOUMISSION, '2026-11-24 09:00:00', $demandeur);            // mardi : 4 jours ouvrés

        // Re-soumise après rejet : le délai repart de la NOUVELLE soumission.
        $resoumise = $this->demande($demandeur, 'En attente supérieur', ['objet' => 'Resoumise']);
        $this->evenement($resoumise, J::SOUMISSION, '2026-11-10 09:00:00', $demandeur);
        $this->evenement($resoumise, J::REJET_SUPERIEUR, '2026-11-11 09:00:00', $sup, 'x');
        $this->evenement($resoumise, J::NOUVELLE_SOUMISSION, '2026-11-26 09:00:00', $demandeur);  // jeudi : 2 jours ouvrés

        // Avant le journal : départ inconnu, aucune alerte.
        $this->demande($demandeur, 'En attente supérieur', ['objet' => 'Ancienne']);

        $d = $this->donnees($sup);
        $this->assertSame(1, $d['retards']);
        $parObjet = collect($d['file'])->keyBy('objet');
        $this->assertSame([4, true], [$parObjet['Retard']['jours'], $parObjet['Retard']['en_retard']]);
        $this->assertSame([2, false], [$parObjet['Resoumise']['jours'], $parObjet['Resoumise']['en_retard']]);
        $this->assertSame([null, false], [$parObjet['Ancienne']['jours'], $parObjet['Ancienne']['en_retard']]);
        $this->assertSame(['Retard', 'Resoumise', 'Ancienne'], collect($d['file'])->pluck('objet')->all(), 'tri par ancienneté');

        $this->tableau($sup)->assertSee('data-alerte="retard"', false)->assertSee('1 demande(s) attendent votre décision depuis plus de 3 jours ouvrés');
    }

    public function test_alerte_du_gestionnaire_depuis_la_validation_du_superieur(): void
    {
        $gest = $this->compte(['Gestionnaire', 'Demandeur']);
        $demandeur = $this->compte('Demandeur');

        $retard = $this->demande($demandeur, 'En attente gestionnaire', ['objet' => 'Retard']);
        $this->evenement($retard, J::SOUMISSION, '2026-11-27 09:00:00', $demandeur);               // ignoré à cette étape
        $this->evenement($retard, J::VALIDATION_SUPERIEUR, '2026-11-24 15:00:00');                 // 4 jours ouvrés

        $recente = $this->demande($demandeur, 'En attente gestionnaire', ['objet' => 'Récente']);
        $this->evenement($recente, J::VALIDATION_SUPERIEUR, '2026-11-27 15:00:00');                // 1 jour ouvré

        // Avant le journal : repli sur la date de validation enregistrée.
        $this->demande($demandeur, 'En attente gestionnaire', ['objet' => 'Repli', 'date_validation_superieur' => '2026-11-20 10:00:00']);

        $d = $this->donnees($gest);
        $this->assertSame(2, $d['retards']);
        $file = collect($d['file_demandes'])->keyBy(fn ($l) => \App\Models\Demande::where('numero', $l['numero'])->value('objet'));
        $this->assertSame([4, 'En retard'], [$file['Retard']['jours'], $file['Retard']['priorite']]);
        $this->assertSame([1, 'Normale'], [$file['Récente']['jours'], $file['Récente']['priorite']]);
        $this->assertSame([6, 'En retard'], [$file['Repli']['jours'], $file['Repli']['priorite']]);
        $this->tableau($gest)->assertSee('data-alerte="retard"', false);

        // Seuil propre à l'étape « Gestionnaire » : aucune alerte avec 10 jours.
        config(['tableaux_de_bord.seuils_retard_jours_ouvres.gestionnaire' => 10]);
        $this->assertSame(0, $this->donnees($gest)['retards']);
        $this->tableau($gest)->assertDontSee('data-alerte="retard"', false);
    }

    public function test_alerte_de_validation_finale_depuis_le_gestionnaire_ou_la_derniere_modification(): void
    {
        $vd = $this->compte(['ValidateurDemande', 'Demandeur']);
        $demandeur = $this->compte('Demandeur');

        $retard = $this->demande($demandeur, 'En attente validation finale', ['objet' => 'Retard']);
        $this->evenement($retard, J::VALIDATION_GESTIONNAIRE, '2026-11-23 10:00:00');              // 5 jours ouvrés

        $modifiee = $this->demande($demandeur, 'En attente validation finale', ['objet' => 'Modifiée']);
        $this->evenement($modifiee, J::VALIDATION_GESTIONNAIRE, '2026-11-16 10:00:00');
        $this->evenement($modifiee, J::MODIFICATION_QUANTITES, '2026-11-27 10:00:00', null, 'Budget'); // repart : 1 jour

        $d = $this->donnees($vd);
        $this->assertSame(1, $d['retards']);
        $file = collect($d['file'])->keyBy('objet');
        $this->assertSame([5, true], [$file['Retard']['jours'], $file['Retard']['en_retard']]);
        $this->assertSame([1, false], [$file['Modifiée']['jours'], $file['Modifiée']['en_retard']]);
        $this->tableau($vd)->assertSee('data-alerte="retard"', false);
    }

    public function test_aucun_seuil_de_retard_pour_les_commandes(): void
    {
        $vc = $this->compte(['ValidateurCommande', 'Demandeur']);
        $gest = $this->compte(['Gestionnaire', 'Demandeur']);
        $this->commande(['soumise_le' => '2026-10-01 10:00:00']);                               // soumise il y a deux mois
        $this->commande(['statut' => 'En préparation', 'created_at' => '2026-10-01 10:00:00']);
        $this->commande(['validation' => 1, 'validee_le' => '2026-10-02 10:00:00']);

        $dvc = $this->donnees($vc);
        $this->assertArrayNotHasKey('retards', $dvc);
        $this->assertArrayNotHasKey('seuil', $dvc);
        $this->tableau($vc)->assertDontSee('data-alerte="retard"', false)->assertDontSee('j. ouvré');

        $dg = $this->donnees($gest);
        $this->assertSame(0, $dg['retards'], 'les commandes ne comptent pas dans les retards');
        foreach ($dg['file_commandes'] as $c) {
            $this->assertArrayNotHasKey('jours', $c);
        }
        $this->tableau($gest)->assertDontSee('data-alerte="retard"', false);
    }
}
