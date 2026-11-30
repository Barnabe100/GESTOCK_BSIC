<?php

namespace Tests\Feature\TableauxDeBord;

use App\Autorisation\Capacites;
use App\Demandes\JournalDemandes as J;
use App\Http\Controllers\DashboardController;
use App\TableauxDeBord\Espaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Q1 et Q1-P1 : espace principal selon l'ordre de priorité, onglets limités
 * aux rôles détenus avec leurs capacités, synthèse « Mes demandes »
 * personnelle ; accès direct refusé côté serveur ; Q6.
 */
class EspacesEtAccesTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
    }

    private function principal(array $roles): array
    {
        $u = $this->compte($roles, in_array('Superieur', $roles, true) ? ['superieur' => 1] : []);
        if (in_array('ValidateurCommande', $roles, true)) {
            $u->givePermissionTo('valider-commande');
        }
        $vue = $this->tableau($u)->assertOk()->assertViewIs('dashboard')->original->getData();

        return [$vue['espace'], array_column($vue['onglets'], 'espace')];
    }

    public function test_chaque_role_obtient_son_tableau_de_bord(): void
    {
        $attendus = [
            'SuperAdmin' => 'superadmin', 'Admin' => 'admin', 'Gestionnaire' => 'gestionnaire', 'ValidateurCommande' => 'validateur-commande',
            'ValidateurDemande' => 'validateur-demande', 'Superieur' => 'superieur', 'Consultant' => 'consultant', 'Demandeur' => 'demandeur',
        ];

        foreach ($attendus as $role => $espace) {
            [$principal, $onglets] = $this->principal([$role]);
            $this->assertSame($espace, $principal, $role);
            $this->assertSame([$espace], $onglets, "$role : aucun autre espace");
        }
    }

    public function test_ordre_de_priorite_et_onglets_des_multiroles(): void
    {
        $cas = [
            [['Demandeur', 'Gestionnaire'], 'gestionnaire', ['gestionnaire', 'demandeur']],
            [['Demandeur', 'Superieur', 'ValidateurDemande'], 'validateur-demande', ['validateur-demande', 'superieur', 'demandeur']],
            [['Gestionnaire', 'ValidateurCommande'], 'gestionnaire', ['gestionnaire', 'validateur-commande']],
            [['Consultant', 'Superieur'], 'superieur', ['superieur', 'consultant']],
            [['Admin', 'Gestionnaire', 'Demandeur'], 'admin', ['admin', 'gestionnaire', 'demandeur']],
            [['SuperAdmin', 'Admin'], 'superadmin', ['superadmin', 'admin']],
            [['ValidateurCommande', 'ValidateurDemande'], 'validateur-commande', ['validateur-commande', 'validateur-demande']],
        ];

        foreach ($cas as [$roles, $principal, $onglets]) {
            $this->assertSame([$principal, $onglets], $this->principal($roles), implode('+', $roles));
        }
    }

    public function test_le_superadmin_n_obtient_pas_les_espaces_metier_par_ses_capacites(): void
    {
        $sa = $this->compte('SuperAdmin');

        // Il détient les capacités, mais pas les rôles : ni onglet ni accès.
        $this->assertTrue(Capacites::autorise($sa, 'traiter-demandes'));
        $this->assertTrue(Capacites::autorise($sa, 'valider-finale-demandes'));
        $this->assertSame(['superadmin'], Espaces::accessibles($sa));

        foreach (['gestionnaire', 'validateur-commande', 'validateur-demande', 'superieur', 'consultant', 'demandeur', 'admin'] as $espace) {
            $this->tableau($sa, ['espace' => $espace])->assertForbidden();
        }

        $page = $this->tableau($sa)->assertOk()->getContent();
        $this->assertStringNotContainsString('espace=gestionnaire', $page);
        $this->assertStringNotContainsString('espace=validateur-commande', $page);
        // Sans le rôle Demandeur, « Mes demandes » renvoie à la liste personnelle existante.
        $this->assertStringContainsString(route('mes.demandes'), $page);

        // Avec le rôle Gestionnaire en plus, l'onglet apparaît.
        $sa->assignRole('Gestionnaire');
        $this->assertSame(['superadmin', 'gestionnaire'], Espaces::accessibles($sa->fresh()));
        $this->tableau($sa->fresh(), ['espace' => 'gestionnaire'])->assertOk();
    }

    public function test_le_role_sans_les_capacites_ne_donne_pas_l_espace(): void
    {
        // Rôle Consultant dont les permissions de consultation ont été retirées.
        $c = $this->compte(['Consultant', 'Demandeur']);
        \Spatie\Permission\Models\Role::findByName('Consultant')->syncPermissions([]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame(['demandeur'], Espaces::accessibles($c->fresh()));
        $this->tableau($c->fresh(), ['espace' => 'consultant'])->assertForbidden();
        $this->assertSame('demandeur', $this->tableau($c->fresh())->original->getData()['espace']);
    }

    public function test_acces_direct_aux_espaces_non_autorises_refuse(): void
    {
        $dem = $this->compte('Demandeur');
        foreach (['superadmin', 'admin', 'gestionnaire', 'validateur-commande', 'validateur-demande', 'superieur', 'consultant', 'inconnu', 'Demandeur', '../admin'] as $espace) {
            $this->tableau($dem, ['espace' => $espace])->assertForbidden();
        }
        $this->actingAs($dem)->get(route('dashboard').'?espace[]=admin')->assertForbidden();

        $admin = $this->compte('Admin');
        $this->tableau($admin, ['espace' => 'superadmin'])->assertForbidden();
        $this->tableau($admin, ['espace' => 'gestionnaire'])->assertForbidden();

        // Invité : redirigé vers la connexion ; sans rôle : comportement existant.
        auth()->logout();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $sansRole = \App\Models\User::factory()->create(['agence_id' => $this->agence->id]);
        $this->actingAs($sansRole)->get(route('dashboard'))->assertRedirect(route('mon.profil'))
            ->assertSessionHas('error', DashboardController::MESSAGE_SANS_ROLE);
    }

    public function test_un_onglet_ne_confere_aucun_droit(): void
    {
        $u = $this->compte(['Superieur', 'ValidateurDemande'], ['superieur' => 1]);
        $autre = $this->compte('Demandeur');
        $d = $this->demande($autre, 'En attente supérieur');

        // L'espace consulté ne change pas les droits sur les opérations.
        foreach (['superieur', 'validateur-demande'] as $espace) {
            $this->tableau($u, ['espace' => $espace])->assertOk();
        }
        $this->actingAs($u)->post(route('commandes.valider', $this->commande()->ulid))->assertForbidden();
        $this->actingAs($u)->post(route('demandes.livrer', $d->ulid))->assertForbidden();
        $this->assertSame('En attente supérieur', $d->fresh()->statut);
    }

    public function test_synthese_mes_demandes_strictement_personnelle_et_compteurs_d_onglets(): void
    {
        $u = $this->compte(['ValidateurDemande', 'Superieur', 'Demandeur'], ['superieur' => 1]);
        $collegue = $this->compte('Demandeur');
        $this->demande($u, 'En préparation');
        $this->demande($u, 'En attente gestionnaire');
        $this->demande($u, 'En attente réception demandeur');
        $this->demande($u, 'En attente supérieur', ['archiver' => 1]);
        foreach (['En préparation', 'En attente gestionnaire', 'En attente réception demandeur'] as $s) {
            $this->demande($collegue, $s);
        }
        $retard = $this->demande($collegue, 'En attente supérieur');
        $this->evenement($retard, J::SOUMISSION, '2026-11-20 09:00:00', $collegue);

        $vue = $this->tableau($u)->assertOk()->original->getData();
        $this->assertSame(['preparation' => 1, 'validation' => 1, 'reception' => 1, 'rejets' => 0], $vue['mesDemandes']);
        $onglets = collect($vue['onglets'])->keyBy('espace');
        $this->assertSame(1, $onglets['superieur']['compteur'], 'compteur d’alerte de l’onglet « Supérieur »');
        $this->assertNull($onglets['validateur-demande']['compteur'], 'aucun compteur sur l’onglet actif');

        // Dans l'espace Demandeur, la synthèse n'est pas répétée.
        $this->assertNull($this->tableau($u, ['espace' => 'demandeur'])->original->getData()['mesDemandes']);
    }

    public function test_q6_superieur_et_validateur_demande_retires_du_tableau_global(): void
    {
        foreach (['Superieur' => false, 'ValidateurDemande' => false, 'Gestionnaire' => true, 'SuperAdmin' => true, 'Admin' => true, 'ValidateurCommande' => true] as $role => $attendu) {
            $this->assertSame($attendu, Capacites::autorise($this->compte($role), 'voir-tableau-de-bord-global'), $role);
        }
    }

    public function test_q5_capacite_des_montants_limitee_aux_trois_profils(): void
    {
        foreach (['SuperAdmin' => true, 'Gestionnaire' => true, 'ValidateurCommande' => true, 'Admin' => false, 'Superieur' => false,
            'Demandeur' => false, 'Consultant' => false, 'ValidateurDemande' => false] as $role => $attendu) {
            $this->assertSame($attendu, Capacites::autorise($this->compte($role), 'voir-montant-commandes'), $role);
        }
    }
}
