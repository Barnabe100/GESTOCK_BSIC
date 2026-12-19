<?php

namespace Tests\Feature\TableauxDeBord;

use App\Demandes\JournalDemandes as J;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\JoursFeries;
use App\TableauxDeBord\JoursOuvres;
use App\TableauxDeBord\LectureJoursFeries;
use App\Models\CalendrierJoursFeries;
use App\Models\JourFerie;
use App\Parametrage\GestionJoursFeries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Décision validée du 30/11/2026 : les jours fériés du Burkina Faso
 * enregistrés (lot JF : paramétrage en base, repris de la configuration) sont exclus du calcul des délais
 * de retard des demandes, en plus des samedis et dimanches.
 */
class JoursFeriesTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        JoursFeries::oublierLesSignalements();
    }

    private function jours(string $depart, string $fin): int
    {
        return JoursOuvres::ecoules(Carbon::parse($depart), Carbon::parse($fin));
    }

    public function test_calendrier_2026_conforme_a_la_loi_001_2026_alt(): void
    {
        $this->assertTrue(JoursFeries::calendrierComplet(2026));
        $this->assertSame([], JoursFeries::anomalies());
        $dates2026 = array_values(array_filter(array_keys(JoursFeries::dates()), fn ($d) => str_starts_with($d, '2026-')));
        $this->assertSame(['2026-01-01', '2026-03-08', '2026-03-20', '2026-05-01', '2026-05-14', '2026-05-15', '2026-05-27',
            '2026-08-15', '2026-08-26', '2026-12-11', '2026-12-25'], $dates2026, 'onze jours chômés et payés');

        // Journées de commémoration NON chômées et lundi de Pâques : jamais fériés.
        foreach (['2026-01-03', '2026-04-06', '2026-08-04', '2026-08-05', '2026-10-15', '2026-10-31', '2026-11-01'] as $date) {
            $this->assertFalse(JoursFeries::estFerie(Carbon::parse($date)), $date);
        }

        // 2027 : dates fixes de la loi seulement, déclaré incomplet.
        $this->assertFalse(JoursFeries::calendrierComplet(2027));
        $this->assertTrue(JoursFeries::estFerie(Carbon::parse('2027-01-01')));
    }

    public function test_semaine_normale_et_fin_de_semaine(): void
    {
        $this->assertSame(4, $this->jours('2026-11-23 09:00', '2026-11-27 17:00'), 'lundi → vendredi');
        $this->assertSame(1, $this->jours('2026-11-27 17:00', '2026-11-30 08:00'), 'vendredi → lundi');
        $this->assertSame(0, $this->jours('2026-11-28 10:00', '2026-11-29 10:00'), 'samedi → dimanche');
        $this->assertSame(0, $this->jours('2026-11-27 17:00', '2026-11-29 12:00'), 'vendredi → dimanche');
    }

    public function test_jour_ferie_a_date_fixe(): void
    {
        $this->assertSame(1, $this->jours('2026-04-30 09:00', '2026-05-04 09:00'), '1er mai (vendredi) exclu');
        $this->assertSame(0, $this->jours('2026-12-10 09:00', '2026-12-11 17:00'), '11 décembre (vendredi) exclu');
        $this->assertSame(1, $this->jours('2026-12-31 09:00', '2027-01-04 09:00'), '1er janvier 2027 (vendredi) exclu');
    }

    public function test_fete_mobile_configuree(): void
    {
        $this->assertSame(1, $this->jours('2026-03-19 09:00', '2026-03-23 09:00'), 'Aïd el-Fitr (vendredi 20 mars) exclu');
        $this->assertSame(1, $this->jours('2026-08-25 09:00', '2026-08-27 09:00'), 'Maouloud (mercredi 26 août) exclu');
        $this->assertSame(1, $this->jours('2026-05-26 09:00', '2026-05-28 09:00'), 'Tabaski (mercredi 27 mai) exclue');
    }

    public function test_jours_feries_consecutifs_et_traversee_d_une_fin_de_semaine(): void
    {
        // Ascension (jeudi 14 mai) et coutumes et traditions (vendredi 15 mai), puis le week-end.
        $this->assertSame(1, $this->jours('2026-05-13 09:00', '2026-05-18 09:00'));
        $this->assertSame(0, $this->jours('2026-05-13 09:00', '2026-05-17 18:00'));
        // Noël (vendredi), week-end, lundi et mardi.
        $this->assertSame(2, $this->jours('2026-12-24 09:00', '2026-12-29 09:00'));
    }

    public function test_un_ferie_tombant_un_week_end_n_est_pas_retire_deux_fois(): void
    {
        // 15 août 2026 : samedi.
        $this->assertSame(1, $this->jours('2026-08-14 09:00', '2026-08-17 09:00'));
        // 8 mars 2026 : dimanche.
        $this->assertSame(1, $this->jours('2026-03-06 09:00', '2026-03-09 09:00'));

        // Même date déclarée deux fois (libellés différents) : la seconde est refusée
        // à la saisie (lot JF, date unique) ; une seule exclusion.
        $admin = \App\Models\User::factory()->create();
        $gestion = app(GestionJoursFeries::class);
        $gestion->creer($admin, '2026-11-25', 'A', 'Test');
        $this->assertThrows(fn () => $gestion->creer($admin, '2026-11-25', 'B', 'Test'), ValidationException::class);
        $this->assertSame(1, JourFerie::whereDate('date', '2026-11-25')->count());
        $this->assertSame(3, $this->jours('2026-11-23 09:00', '2026-11-27 09:00'));
    }

    /**
     * Lot JF : le calendrier est lu en base (source de vérité). Année absente
     * ou non déclarée complète : signalée ; saisies invalides : refusées à la
     * saisie (elles ne peuvent plus être enregistrées, donc plus ignorées en
     * silence) ; aucun jour férié enregistré : seuls les week-ends comptent.
     */
    public function test_annee_sans_calendrier_ou_configuration_incomplete(): void
    {
        Log::spy();

        // Sans calendrier 2026 : seuls les samedis et dimanches sont exclus, et la lacune est signalée.
        JourFerie::whereYear('date', 2026)->get()->each(fn ($j) => DB::table('historique_jours_feries')->where('jour_ferie_id', $j->id)->delete());
        JourFerie::whereYear('date', 2026)->delete();
        CalendrierJoursFeries::where('annee', 2026)->delete();
        app(LectureJoursFeries::class)->oublier();
        $this->assertSame(3, $this->jours('2026-05-13 09:00', '2026-05-18 09:00'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'Calendrier des jours fériés 2026 absent ou incomplet'))->once();

        // 2027 incomplet : ses dates connues restent exclues ; signalé une seule fois.
        $this->assertSame(1, $this->jours('2026-12-31 09:00', '2027-01-04 09:00'));
        $this->assertSame(1, $this->jours('2026-12-31 09:00', '2027-01-04 09:00'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, '2027 absent ou incomplet'))->once();

        // Saisies invalides : refusées, rien n'est enregistré, le calcul est inchangé.
        $admin = \App\Models\User::factory()->create();
        foreach (['2026-02-30', 'abc', ''] as $date) {
            $this->assertThrows(fn () => app(GestionJoursFeries::class)->creer($admin, $date, 'invalide', 'Test'), ValidationException::class);
        }
        $this->assertSame([], JoursFeries::anomalies());
        $this->assertSame(4, $this->jours('2026-11-23 09:00', '2026-11-27 17:00'));

        // La configuration n'est plus lue : la modifier est sans effet.
        config(['tableaux_de_bord.jours_feries' => [2026 => ['complet' => true, 'dates' => ['2026-11-25' => 'config']]]]);
        $this->assertFalse(JoursFeries::estFerie(Carbon::parse('2026-11-25')));

        // Aucun jour férié en base : aucune exclusion, aucune erreur.
        DB::table('historique_jours_feries')->whereNotNull('jour_ferie_id')->delete();
        JourFerie::query()->delete();
        app(LectureJoursFeries::class)->oublier();
        $this->assertSame([], JoursFeries::dates());
        $this->assertSame(4, $this->jours('2026-11-23 09:00', '2026-11-27 17:00'));
    }

    public function test_les_trois_etapes_de_validation_excluent_les_jours_feries(): void
    {
        $this->preparerDonnees();
        $this->travelTo('2026-05-19 10:00:00'); // mardi, après l'Ascension (14) et le 15 mai

        $sup = $this->superieurDe($this->agence);
        $gest = $this->compte(['Gestionnaire', 'Demandeur']);
        $vd = $this->compte(['ValidateurDemande', 'Demandeur']);
        $dem = $this->compte('Demandeur');

        $s = $this->demande($dem, 'En attente supérieur');
        $this->evenement($s, J::SOUMISSION, '2026-05-11 09:00:00', $dem);                 // 12, 13, 18, 19 : 4
        $g = $this->demande($dem, 'En attente gestionnaire');
        $this->evenement($g, J::VALIDATION_SUPERIEUR, '2026-05-13 09:00:00', $sup);        // 18, 19 : 2 (4 sans les fériés)
        $f = $this->demande($dem, 'En attente validation finale');
        $this->evenement($f, J::VALIDATION_GESTIONNAIRE, '2026-05-12 09:00:00', $gest);    // 13, 18, 19 : 3 (5 sans les fériés)

        $ds = $this->donnees($sup);
        $this->assertSame([4, true], [$ds['file'][0]['jours'], $ds['file'][0]['en_retard']]);

        $dg = $this->donnees($gest);
        $this->assertSame([2, 'Normale'], [$dg['file_demandes'][0]['jours'], $dg['file_demandes'][0]['priorite']]);
        $this->assertSame(0, $dg['retards']);

        $dv = $this->donnees($vd);
        $this->assertSame([3, false], [$dv['file'][0]['jours'], $dv['file'][0]['en_retard']]);
        $this->assertSame(0, $dv['retards']);

        // Seuils indépendants inchangés (3 par défaut).
        $this->assertSame([3, 3, 3], [DelaisDemandes::seuil('superieur'), DelaisDemandes::seuil('gestionnaire'), DelaisDemandes::seuil('validation_finale')]);
    }
}
