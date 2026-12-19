<?php

namespace Tests\Feature\Parametrage;

use App\Demandes\JournalDemandes as J;
use App\Models\CalendrierJoursFeries;
use App\Models\HistoriqueJourFerie;
use App\Models\JourFerie;
use App\Parametrage\GestionJoursFeries;
use App\TableauxDeBord\Indicateurs;
use App\TableauxDeBord\JoursFeries;
use App\TableauxDeBord\JoursOuvres;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Feature\TableauxDeBord\DonneesTableauxDeBord;
use Tests\TestCase;

/**
 * Lot JF : paramétrage des jours fériés (JF-1 à JF-5).
 */
class JoursFeriesParametrageTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
        JoursFeries::oublierLesSignalements();
        $this->travelTo('2026-11-18 10:00:00'); // mercredi
    }

    private function jours(string $depart, string $fin): int
    {
        return JoursOuvres::ecoules(Carbon::parse($depart), Carbon::parse($fin));
    }

    private function admin()
    {
        return $this->compte(['Admin', 'Demandeur']);
    }

    /* ------------------------------------------------------------------
     | JF-5 : reprise et source de vérité
     * ------------------------------------------------------------------ */

    public function test_reprise_de_la_configuration_en_base(): void
    {
        $this->assertSame(11, JourFerie::whereYear('date', 2026)->where('actif', true)->count());
        $this->assertSame(7, JourFerie::whereYear('date', 2027)->count());
        $this->assertSame([2026 => true, 2027 => false], CalendrierJoursFeries::orderBy('annee')->pluck('complet', 'annee')->map(fn ($c) => (bool) $c)->all());
        $this->assertSame(18, HistoriqueJourFerie::where('action', 'reprise')->count());
        $this->assertTrue(JoursFeries::estFerie(Carbon::parse('2026-12-11')));
    }

    /* ------------------------------------------------------------------
     | JF-1 : autorisations
     * ------------------------------------------------------------------ */

    public function test_acces_reserve_a_l_admin_et_au_superadmin(): void
    {
        $jour = JourFerie::whereDate('date', '2026-12-25')->firstOrFail();

        foreach (['Admin', 'SuperAdmin'] as $role) {
            $u = $this->compte([$role, 'Demandeur']);
            $this->actingAs($u)->get(route('jours-feries.index'))->assertOk()->assertSee('Noël');
            $this->actingAs($u)->get(route('jours-feries.create'))->assertOk();
            $this->actingAs($u)->get(route('jours-feries.edit', $jour))->assertOk();
            $this->actingAs($u)->get(route('mes.demandes'))->assertSee(route('jours-feries.index'), false);
        }

        foreach (['Gestionnaire', 'Demandeur', 'Consultant', 'ValidateurDemande', 'ControleurStock', 'ValidateurInventaire'] as $role) {
            $u = $this->compte([$role]);
            $this->actingAs($u)->get(route('jours-feries.index'))->assertForbidden();
            $this->actingAs($u)->get(route('jours-feries.create'))->assertForbidden();
            $this->actingAs($u)->post(route('jours-feries.store'), ['date' => '2026-11-25', 'libelle' => 'X'])->assertForbidden();
            $this->actingAs($u)->put(route('jours-feries.update', $jour), ['date' => '2026-12-25', 'libelle' => 'X'])->assertForbidden();
            $this->actingAs($u)->patch(route('jours-feries.desactiver', $jour), ['motif' => 'X'])->assertForbidden();
            $this->actingAs($u)->patch(route('jours-feries.annee', 2027), ['complet' => 1])->assertForbidden();
            $this->actingAs($u)->get(route('mes.demandes'))->assertDontSee(route('jours-feries.index'), false);
        }
        $this->assertSame(['Noël', true], [$jour->fresh()->libelle, $jour->fresh()->actif]);
        $this->assertFalse(JourFerie::whereDate('date', '2026-11-25')->exists());
    }

    /* ------------------------------------------------------------------
     | Création et modification (JF-3)
     * ------------------------------------------------------------------ */

    public function test_creation_d_un_jour_ferie_oublie_et_effet_sur_les_jours_ouvres(): void
    {
        $admin = $this->admin();
        $this->assertSame(4, $this->jours('2026-11-23 09:00', '2026-11-27 17:00'));

        // Date future : motif facultatif.
        $this->actingAs($admin)->post(route('jours-feries.store'), ['date' => '2026-11-25', 'libelle' => 'Journée chômée exceptionnelle'])
            ->assertRedirect(route('jours-feries.index', ['annee' => 2026]))->assertSessionHas('success')->assertSessionMissing('warning');
        $this->assertSame(3, $this->jours('2026-11-23 09:00', '2026-11-27 17:00'), 'le 25 novembre n’est plus compté');
        $this->assertDatabaseHas('historique_jours_feries', ['action' => 'creation', 'effectue_par' => $admin->id, 'annee' => 2026]);

        // Refus : date déjà enregistrée, date invalide, libellé vide.
        foreach ([['2026-11-25', 'Doublon', 'date'], ['2026-02-30', 'Invalide', 'date'], ['2026-11-26', '', 'libelle']] as [$date, $libelle, $champ]) {
            $this->actingAs($admin)->from('/x')->post(route('jours-feries.store'), ['date' => $date, 'libelle' => $libelle])->assertSessionHasErrors($champ);
        }
        $this->assertSame(1, JourFerie::whereDate('date', '2026-11-25')->count());
    }

    public function test_date_passee_motif_obligatoire_et_consequences_signalees(): void
    {
        $admin = $this->admin();
        $avant = $this->jours('2026-11-09 09:00', '2026-11-13 17:00');

        // Jour férié oublié, dans le passé : motif obligatoire.
        $this->actingAs($admin)->from('/x')->post(route('jours-feries.store'), ['date' => '2026-11-11', 'libelle' => 'Oublié'])
            ->assertSessionHasErrors('motif');
        $this->assertFalse(JourFerie::whereDate('date', '2026-11-11')->exists());

        $this->actingAs($admin)->post(route('jours-feries.store'), ['date' => '2026-11-11', 'libelle' => 'Oublié', 'motif' => 'Communiqué du 10/11'])
            ->assertSessionHas('warning', GestionJoursFeries::AVERTISSEMENT_DATE_PASSEE);
        $this->assertSame($avant - 1, $this->jours('2026-11-09 09:00', '2026-11-13 17:00'));

        // Modification d'une date passée (libellé) : motif obligatoire, valeurs avant / après tracées.
        $jour = JourFerie::whereDate('date', '2026-11-11')->firstOrFail();
        $this->actingAs($admin)->from('/x')->put(route('jours-feries.update', $jour), ['date' => '2026-11-11', 'libelle' => 'Corrigé'])
            ->assertSessionHasErrors('motif');
        $this->actingAs($admin)->put(route('jours-feries.update', $jour), ['date' => '2026-11-11', 'libelle' => 'Corrigé', 'motif' => 'Libellé officiel'])
            ->assertSessionHas('warning');
        $h = HistoriqueJourFerie::where('jour_ferie_id', $jour->id)->where('action', 'modification')->sole();
        $this->assertSame(['Oublié', 'Corrigé', 'Libellé officiel'], [$h->avant['libelle'], $h->apres['libelle'], $h->motif]);

        // Une date future déplacée vers le passé : motif obligatoire aussi.
        $noel = JourFerie::whereDate('date', '2026-12-25')->firstOrFail();
        $this->actingAs($admin)->from('/x')->put(route('jours-feries.update', $noel), ['date' => '2026-11-16', 'libelle' => 'Noël'])
            ->assertSessionHasErrors('motif');
        // Une date future modifiée vers une autre date future : motif facultatif ; vers une date déjà prise : refus.
        $this->actingAs($admin)->put(route('jours-feries.update', $noel), ['date' => '2026-12-26', 'libelle' => 'Noël (report)'])
            ->assertSessionMissing('warning')->assertSessionHasNoErrors();
        $this->actingAs($admin)->from('/x')->put(route('jours-feries.update', $noel), ['date' => '2026-12-11', 'libelle' => 'Noël'])
            ->assertSessionHasErrors('date');
        $this->assertSame('2026-12-26', $noel->fresh()->date->format('Y-m-d'));
    }

    /* ------------------------------------------------------------------
     | JF-2 : désactivation
     * ------------------------------------------------------------------ */

    public function test_desactivation_motivee_trace_et_conservation(): void
    {
        $admin = $this->admin();
        $jour = JourFerie::whereDate('date', '2026-12-11')->firstOrFail();
        $this->assertSame(0, $this->jours('2026-12-10 09:00', '2026-12-11 17:00'));

        $this->actingAs($admin)->from('/x')->patch(route('jours-feries.desactiver', $jour), ['motif' => ''])->assertSessionHasErrors('motif');
        $this->assertTrue($jour->fresh()->actif);

        $this->actingAs($admin)->patch(route('jours-feries.desactiver', $jour), ['motif' => 'Saisie erronée'])->assertSessionHas('success');
        $jour->refresh();
        $this->assertSame([false, 'Saisie erronée', $admin->id], [$jour->actif, $jour->motif_desactivation, (int) $jour->desactive_par]);
        $this->assertNotNull($jour->desactive_le);
        $this->assertDatabaseHas('historique_jours_feries', ['jour_ferie_id' => $jour->id, 'action' => 'desactivation', 'motif' => 'Saisie erronée']);

        // Plus exclu des délais ; enregistrement conservé ; ni modifiable, ni recréable, ni supprimable.
        $this->assertSame(1, $this->jours('2026-12-10 09:00', '2026-12-11 17:00'));
        $this->assertSame(1, JourFerie::whereDate('date', '2026-12-11')->count());
        $this->actingAs($admin)->from('/x')->put(route('jours-feries.update', $jour), ['date' => '2026-12-11', 'libelle' => 'X', 'motif' => 'M'])->assertSessionHasErrors('date');
        $this->actingAs($admin)->from('/x')->post(route('jours-feries.store'), ['date' => '2026-12-11', 'libelle' => 'X', 'motif' => 'M'])->assertSessionHasErrors('date');
        $this->actingAs($admin)->delete('/jours-feries/'.$jour->id)->assertStatus(405);
        $this->assertSame(1, JourFerie::whereDate('date', '2026-12-11')->count());
    }

    /* ------------------------------------------------------------------
     | Arbitrages du 19/12/2026 : ajout rétroactif et réactivation
     * ------------------------------------------------------------------ */

    /** Point 2 : ajout d'un jour férié passé (exemple : oublié en juillet, ajouté en décembre). */
    public function test_ajout_retroactif_motif_obligatoire_trace_et_avertissement(): void
    {
        $admin = $this->admin();
        $this->travelTo('2026-12-10 10:00:00');

        // Requête directe sans motif (puis avec un motif blanc) : refusée côté serveur, rien d'enregistré.
        foreach ([[], ['motif' => '   ']] as $autres) {
            $this->actingAs($admin)->from('/x')->post(route('jours-feries.store'), ['date' => '2026-07-15', 'libelle' => 'Oublié en juillet'] + $autres)
                ->assertRedirect('/x')->assertSessionHasErrors('motif');
        }
        $this->assertFalse(JourFerie::whereDate('date', '2026-07-15')->exists());

        $this->actingAs($admin)->post(route('jours-feries.store'), ['date' => '2026-07-15', 'libelle' => 'Oublié en juillet', 'motif' => 'Communiqué retrouvé'])
            ->assertSessionHas('success')->assertSessionHas('warning', GestionJoursFeries::AVERTISSEMENT_DATE_PASSEE);
        $jour = JourFerie::whereDate('date', '2026-07-15')->sole();
        $h = HistoriqueJourFerie::where('jour_ferie_id', $jour->id)->sole();
        $this->assertSame(['creation', $admin->id, 'Communiqué retrouvé', 2026, '2026-12-10'],
            [$h->action, (int) $h->effectue_par, $h->motif, (int) $h->annee, $h->created_at->toDateString()]);
        // Mêmes clés, valeurs et types ; l'ordre des clés n'est pas significatif (MySQL 8
        // réordonne les objets de son type JSON natif, MariaDB conserve l'ordre).
        $attendu = ['date' => '2026-07-15', 'libelle' => 'Oublié en juillet', 'actif' => true];
        $apres = $h->apres;
        ksort($attendu);
        ksort($apres);
        $this->assertSame($attendu, $apres);

        // Date future : pas de motif rétroactif exigé, pas d'avertissement.
        $this->actingAs($admin)->post(route('jours-feries.store'), ['date' => '2026-12-24', 'libelle' => 'Veille de Noël'])
            ->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->assertNull(HistoriqueJourFerie::where('jour_ferie_id', JourFerie::whereDate('date', '2026-12-24')->value('id'))->value('motif'));
    }

    /** Point 3 : réactivation motivée, par l'Admin et par le SuperAdmin, du même enregistrement. */
    public function test_reactivation_motivee_tracee_sans_doublon_et_prise_en_compte(): void
    {
        $jour = JourFerie::whereDate('date', '2026-12-11')->firstOrFail();

        foreach (['Admin', 'SuperAdmin'] as $i => $role) {
            $u = $this->compte([$role, 'Demandeur']);
            app(GestionJoursFeries::class)->desactiver($jour, $u, "Désactivation {$i}");
            $this->assertSame(1, $this->jours('2026-12-10 09:00', '2026-12-11 17:00'), 'désactivé : compté');

            // Motif absent ou blanc : refus, rien ne change.
            foreach ([[], ['motif' => ' ']] as $autres) {
                $this->actingAs($u)->from('/x')->patch(route('jours-feries.reactiver', $jour), $autres)->assertSessionHasErrors('motif');
            }
            $this->assertFalse($jour->fresh()->actif);

            $this->actingAs($u)->patch(route('jours-feries.reactiver', $jour), ['motif' => "Désactivation erronée {$i}"])
                ->assertRedirect(route('jours-feries.index', ['annee' => 2026]))->assertSessionHas('success');
            $jour->refresh();
            // Même enregistrement, actif ; motif de la désactivation initiale conservé.
            $this->assertSame([true, "Désactivation {$i}"], [$jour->actif, $jour->motif_desactivation]);
            $this->assertSame(1, JourFerie::whereDate('date', '2026-12-11')->count(), 'aucune nouvelle entrée');
            $this->assertSame(0, $this->jours('2026-12-10 09:00', '2026-12-11 17:00'), 'réactivé : de nouveau exclu');
            $this->assertDatabaseHas('historique_jours_feries', ['jour_ferie_id' => $jour->id, 'action' => 'reactivation',
                'motif' => "Désactivation erronée {$i}", 'effectue_par' => $u->id]);

            // Déjà actif : refus.
            $this->actingAs($u)->from('/x')->patch(route('jours-feries.reactiver', $jour), ['motif' => 'Encore'])->assertSessionHasErrors('motif');
        }

        // Historique complet, dans l'ordre, sans événement modifié : reprise, puis deux cycles désactivation / réactivation.
        $this->assertSame(['reprise', 'desactivation', 'reactivation', 'desactivation', 'reactivation'],
            HistoriqueJourFerie::where('jour_ferie_id', $jour->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame(['Désactivation 0', 'Désactivation erronée 0', 'Désactivation 1', 'Désactivation erronée 1'],
            HistoriqueJourFerie::where('jour_ferie_id', $jour->id)->where('action', '!=', 'reprise')->orderBy('id')->pluck('motif')->all());

        // Après réactivation, le jour est de nouveau modifiable.
        $this->actingAs($this->admin())->put(route('jours-feries.update', $jour), ['date' => '2026-12-11', 'libelle' => 'Fête nationale'])
            ->assertSessionHasNoErrors();

        // L'écran propose la réactivation, avec confirmation et motif, pour un jour désactivé.
        app(GestionJoursFeries::class)->desactiver($jour, $this->admin(), 'Pour l’écran');
        $html = $this->actingAs($this->admin())->get(route('jours-feries.index', ['annee' => 2026]))->assertOk()->getContent();
        $this->assertStringContainsString(route('jours-feries.reactiver', $jour), $html);
        $this->assertStringContainsString('placeholder="Motif de la réactivation" required', $html);
        $this->assertStringContainsString('return confirm(', $html);
    }

    public function test_reactivation_refusee_aux_profils_non_autorises(): void
    {
        $jour = JourFerie::whereDate('date', '2026-12-11')->firstOrFail();
        app(GestionJoursFeries::class)->desactiver($jour, $this->admin(), 'Test');

        foreach (['Gestionnaire', 'Demandeur', 'Consultant', 'ValidateurInventaire'] as $role) {
            $this->actingAs($this->compte([$role]))->patch(route('jours-feries.reactiver', $jour), ['motif' => 'Tentative'])->assertForbidden();
        }
        $this->assertFalse($jour->fresh()->actif);
        $this->assertSame(0, HistoriqueJourFerie::where('jour_ferie_id', $jour->id)->where('action', 'reactivation')->count());
    }

    /* ------------------------------------------------------------------
     | JF-4 : année complète
     * ------------------------------------------------------------------ */

    public function test_indicateur_annee_complete_meme_signification(): void
    {
        $admin = $this->admin();
        Log::spy();

        $this->assertFalse(JoursFeries::calendrierComplet(2027));
        $this->jours('2027-01-04 09:00', '2027-01-08 17:00');
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, '2027 absent ou incomplet'))->once();

        $this->actingAs($admin)->patch(route('jours-feries.annee', 2027), ['complet' => 1, 'motif' => 'Fêtes mobiles publiées'])
            ->assertRedirect(route('jours-feries.index', ['annee' => 2027]))->assertSessionHas('success');
        $this->assertTrue(JoursFeries::calendrierComplet(2027));
        $this->assertDatabaseHas('historique_jours_feries', ['annee' => 2027, 'action' => 'annee_complete', 'motif' => 'Fêtes mobiles publiées', 'effectue_par' => $admin->id]);

        // Déjà complète : refus ; retour à « incomplète » possible et tracé.
        $this->actingAs($admin)->from('/x')->patch(route('jours-feries.annee', 2027), ['complet' => 1])->assertSessionHasErrors('annee');
        $this->actingAs($admin)->patch(route('jours-feries.annee', 2027), ['complet' => 0])->assertSessionHas('success');
        $this->assertFalse(JoursFeries::calendrierComplet(2027));

        // L'indicateur ne change aucun calcul : seules les dates enregistrées sont exclues.
        $this->assertSame(1, $this->jours('2026-12-31 09:00', '2027-01-04 09:00'));
    }

    /* ------------------------------------------------------------------
     | Cohérence entre les modules (JF-5)
     * ------------------------------------------------------------------ */

    public function test_alertes_de_retard_delai_moyen_et_file_utilisent_la_meme_source(): void
    {
        $admin = $this->admin();
        $sup = $this->superieurDe($this->agence);
        $gest = $this->compte(['Gestionnaire', 'Demandeur']);
        $dem = $this->compte('Demandeur');

        // Échéance qui traverse un jour férié ajouté : lundi 16 → mercredi 18 (17 et 18 ouvrés).
        $s = $this->demande($dem, 'En attente supérieur');
        $this->evenement($s, J::SOUMISSION, '2026-11-16 09:00:00', $dem);
        $g = $this->demande($dem, 'En attente gestionnaire');
        $this->evenement($g, J::VALIDATION_SUPERIEUR, '2026-11-16 09:00:00', $sup);
        $this->assertSame(2, $this->donnees($sup)['file'][0]['jours']);
        $this->assertSame(2, $this->donnees($gest)['file_demandes'][0]['jours']);

        $this->actingAs($admin)->post(route('jours-feries.store'), ['date' => '2026-11-17', 'libelle' => 'Exceptionnel', 'motif' => 'Communiqué']);

        // Alertes du supérieur, file du gestionnaire et calcul direct : même calendrier.
        $this->assertSame(1, $this->donnees($sup)['file'][0]['jours']);
        $this->assertSame(1, $this->donnees($gest)['file_demandes'][0]['jours']);
        $this->assertSame(1, $this->jours('2026-11-16 09:00', '2026-11-18 10:00'));

        // Délai moyen de décision : même calcul.
        $d = $this->demande($dem, 'En attente gestionnaire');
        $this->evenement($d, J::SOUMISSION, '2026-11-16 08:00:00', $dem);
        $this->evenement($d, J::VALIDATION_SUPERIEUR, '2026-11-18 09:00:00', $sup);
        $this->assertSame(1.0, Indicateurs::delaiMoyen($sup, 'superieur', [J::VALIDATION_SUPERIEUR]));
    }
}
