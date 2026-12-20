<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use App\Support\FormatDate;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Horodatage des opérations : heure réelle enregistrée et affichée ; une
 * date seule reste une date seule (aucune heure fabriquée) ; fuseau
 * Africa/Ouagadougou (UTC+0, sans heure d'été), cohérent avec la base.
 */
class H3HorodatageTest extends TestCase
{
    use RefreshDatabase;

    private User $demandeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->demandeur = User::factory()->create();
        $this->demandeur->assignRole('Demandeur');
    }

    private function heuresAffichees(string $html): array
    {
        preg_match_all('#\d\d-\d\d-\d{4} \d\d:\d\d#', $html, $m);

        return array_values(array_unique($m[0]));
    }

    public function test_confirmation_de_reception_enregistre_et_affiche_l_heure_reelle(): void
    {
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En attente réception demandeur']);
        $this->travelTo(Carbon::parse('2026-12-20 14:35:12'));

        $this->actingAs($this->demandeur)->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'Bien reçu'])->assertSessionHas('success');

        $this->assertSame('2026-12-20 14:35:12', DB::table('demandes')->where('id', $d->id)->value('date_reception'));
        $this->assertSame('2026-12-20 14:35:12', HistoriqueDemande::where('demande_id', $d->id)->where('action', 'reception')->sole()->created_at->format('Y-m-d H:i:s'));
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertContains('20-12-2026 14:35', $this->heuresAffichees($html));
        $this->assertNotContains('20-12-2026 00:00', $this->heuresAffichees($html));
    }

    public function test_une_date_seule_n_est_jamais_affichee_avec_une_heure_fabriquee(): void
    {
        $this->assertSame('20-12-2026', FormatDate::jourHeure('2026-12-20'));
        $this->assertSame('20-12-2026 14:35', FormatDate::jourHeure('2026-12-20 14:35:12'));
        $this->assertSame('20-12-2026 00:00', FormatDate::jourHeure('2026-12-20 00:00:00'), 'Une heure réellement enregistrée est conservée.');
        $this->assertSame('—', FormatDate::jourHeure(null));
        $this->assertTrue(FormatDate::estDateSeule('2026-12-20'));
        $this->assertFalse(FormatDate::estDateSeule(Carbon::parse('2026-12-20')));
    }

    public function test_colonne_de_type_date_l_heure_vient_du_journal_ou_la_date_reste_seule(): void
    {
        // Base où la colonne aurait été créée en DATE : la valeur lue est une date seule.
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'Livrée - Demande clôturée', 'confirmation_reception' => 1]);
        $d->setRawAttributes(array_merge($d->getAttributes(), ['date_reception' => '2026-12-20']), true);

        // Sans événement de journal : date seule, jamais « 00:00 ».
        $this->assertSame('2026-12-20', $d->horodatage('date_reception'));
        $this->assertSame('20-12-2026', FormatDate::jourHeure($d->horodatage('date_reception')));

        // Avec l'événement du même jour : heure exacte de l'opération.
        HistoriqueDemande::create(['demande_id' => $d->id, 'action' => 'reception', 'etape' => 'demandeur', 'statut_avant' => 'En attente réception demandeur',
            'statut_apres' => 'Livrée - Demande clôturée', 'effectue_par' => $this->demandeur->id, 'created_at' => '2026-12-20 09:07:00']);
        $d->unsetRelation('historique');
        $this->assertSame('20-12-2026 09:07', FormatDate::jourHeure($d->horodatage('date_reception')));

        // Un événement d'un autre jour n'est jamais substitué à la date enregistrée.
        $d->setRawAttributes(array_merge($d->getAttributes(), ['date_reception' => '2026-12-21']), true);
        $d->unsetRelation('historique');
        $this->assertSame('21-12-2026', FormatDate::jourHeure($d->horodatage('date_reception')));
    }

    public function test_etape_non_realisee_n_affiche_rien(): void
    {
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation']);
        $this->assertNull($d->horodatage('date_validation_finale'));
    }

    public function test_validation_du_superieur_horodatee_a_l_heure_reelle(): void
    {
        $agence = \App\Models\Agence::factory()->create();
        $this->demandeur->forceFill(['agence_id' => $agence->id, 'departement_id' => null])->save();
        $superieur = User::factory()->create(['agence_id' => $agence->id, 'departement_id' => null, 'superieur' => 1]);
        $superieur->assignRole(['Demandeur', 'Superieur']);
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'superieur_id' => $superieur->id, 'statut' => 'En attente supérieur']);
        \App\Models\ArticleDemande::factory()->create(['demande_id' => $d->id, 'quantite' => 2]);
        $this->travelTo(Carbon::parse('2026-12-20 08:42:05'));

        $this->actingAs($superieur)->from('/x')->put(route('demandes.valider.superieur', $d))->assertSessionHas('success');

        $this->assertSame('2026-12-20 08:42:05', DB::table('demandes')->where('id', $d->id)->value('date_validation_superieur'));
        $this->assertSame('20-12-2026 08:42', FormatDate::jourHeure($d->fresh()->horodatage('date_validation_superieur')));
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertContains('20-12-2026 08:42', $this->heuresAffichees($html));
    }

    public function test_fuseau_de_l_application_coherent_avec_le_burkina_faso_et_la_base(): void
    {
        $this->assertSame('Africa/Ouagadougou', config('app.timezone'));
        $this->assertSame(0, Carbon::parse('2026-07-01 12:00', 'Africa/Ouagadougou')->utcOffset(), 'UTC+0 en été.');
        $this->assertSame(0, Carbon::parse('2026-12-20 12:00', 'Africa/Ouagadougou')->utcOffset(), 'UTC+0 en hiver.');
        // Une valeur écrite par Laravel est relue à l'identique (pas de décalage).
        $this->travelTo(Carbon::parse('2026-12-20 23:59:30'));
        $id = DB::table('historique_comptes')->insertGetId(['user_id' => $this->demandeur->id, 'compte_libelle' => 'x', 'action' => 'modification', 'created_at' => now()]);
        $this->assertSame('2026-12-20 23:59:30', DB::table('historique_comptes')->where('id', $id)->value('created_at'));
    }

    public function test_diagnostic_en_lecture_seule_conforme_sur_une_base_a_jour(): void
    {
        $avant = DB::table('demandes')->count();
        $this->artisan('gestok:diagnostic-horodatage')->expectsOutputToContain('Types conformes.')->assertSuccessful();
        $this->assertSame($avant, DB::table('demandes')->count());
    }
}
