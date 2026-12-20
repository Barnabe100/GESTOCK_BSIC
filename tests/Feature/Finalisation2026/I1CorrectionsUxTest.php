<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\HistoriqueRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Corrections UX (phase A) : libellé GESTOCK du pied de page, bouton
 * « Ajouter » retiré de l'espace de traitement du Gestionnaire (conservé dans
 * « Mes demandes »), rôle JournalAudit visible et attribuable, case
 * « Directeur / Supérieur hiérarchique » pilotant seule le rôle Superieur.
 */
class I1CorrectionsUxTest extends TestCase
{
    use RefreshDatabase;

    private const MDP = 'Nouveau#Motdp2026';

    private User $admin;

    private User $gestionnaire;

    private Agence $agence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->admin = User::factory()->create(['agence_id' => $this->agence->id]);
        $this->admin->assignRole('Admin');
        $this->gestionnaire = User::factory()->create(['agence_id' => $this->agence->id]);
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire']);
    }

    public function test_a1_libelle_gestock_du_pied_de_page(): void
    {
        $html = $this->actingAs($this->gestionnaire)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('GESTOCK — Gestion de Stocks', $html);
        $this->assertStringNotContainsString('GESTOK — Gestion de Stocks', $html);
    }

    public function test_a2_pas_de_bouton_ajouter_dans_l_espace_du_gestionnaire(): void
    {
        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->assertOk()->getContent();
        $entete = substr($page, strpos($page, '<div class="card-header'), 1500);
        $this->assertStringNotContainsString(route('demandes.create'), $entete);
        $this->assertStringNotContainsString('+ Ajouter', $page);
        // Exports et onglets conservés.
        $this->assertStringContainsString(route('demandes.export.excel'), $entete);
        $this->assertStringContainsString(route('demandes.export.csv'), $entete);
        $this->assertStringContainsString('data-bs-target="#cloturees"', $page);

        // Conservé dans « Mes demandes » ; création toujours possible (route et droits inchangés).
        $mes = $this->actingAs($this->gestionnaire)->get(route('mes.demandes'))->assertOk()->getContent();
        $this->assertStringContainsString(route('demandes.create'), $mes);
        $this->assertStringContainsString('+ Ajouter', $mes);
        $this->actingAs($this->gestionnaire)->get(route('demandes.create'))->assertOk();
    }

    public function test_a3_journal_audit_visible_a_la_creation_et_a_la_modification(): void
    {
        $cible = User::factory()->create(['agence_id' => $this->agence->id]);
        $cible->assignRole('Demandeur');

        foreach ([route('users.create'), route('users.edit', $cible)] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('name="roles[]" value="JournalAudit"', $html, $url);
            $this->assertStringNotContainsString('data-role-manquant="JournalAudit"', $html);
        }
        // Rôle unique, permission unique, aucun titulaire par défaut.
        $this->assertSame(1, Role::where('name', 'JournalAudit')->count());
        $this->assertSame(0, User::role('JournalAudit')->count());
    }

    public function test_a3_role_non_installe_signale_sans_etre_invente(): void
    {
        Role::where('name', 'JournalAudit')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $html = $this->actingAs($this->admin)->get(route('users.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-role-manquant="JournalAudit"', $html);
        $this->assertStringContainsString('2026_12_20_000005_creer_le_role_journal_audit', $html);
        $this->assertStringNotContainsString('value="JournalAudit"', $html);
        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Rôles absents : JournalAudit');
    }

    public function test_a4_case_superieur_pilote_seule_le_role_a_la_creation(): void
    {
        $base = ['prenom' => 'Awa', 'password' => self::MDP, 'password_confirmation' => self::MDP, 'agence_id' => $this->agence->id];

        // Case cochée : rôle Superieur attribué (désignation tracée), sans le cocher dans la liste.
        $this->actingAs($this->admin)->post(route('users.store'), $base + ['name' => 'CHEF', 'email' => 'chef@ex.test', 'superieur' => 1])
            ->assertRedirect(route('users.index'));
        $chef = User::where('email', 'chef@ex.test')->first();
        $this->assertTrue($chef->hasRole('Superieur'));
        $this->assertTrue((bool) $chef->superieur);
        $this->assertSame('designation', HistoriqueRole::where('user_id', $chef->id)->where('role', 'Superieur')->value('origine'));

        // Rôle Superieur coché dans la liste mais case décochée : NON attribué.
        $this->actingAs($this->admin)->post(route('users.store'), $base + ['name' => 'AGENT', 'email' => 'agent@ex.test', 'roles' => ['Superieur', 'Gestionnaire']])
            ->assertRedirect(route('users.index'));
        $agent = User::where('email', 'agent@ex.test')->first();
        $this->assertFalse($agent->hasRole('Superieur'));
        $this->assertFalse((bool) $agent->superieur);
        $this->assertTrue($agent->hasRole('Gestionnaire'));
    }

    public function test_a4_case_superieur_pilote_le_role_a_la_modification(): void
    {
        $u = User::factory()->create(['agence_id' => $this->agence->id, 'departement_id' => null]);
        $u->assignRole('Demandeur');
        $fiche = fn (array $extra) => ['name' => $u->name, 'prenom' => $u->prenom, 'email' => $u->email, 'agence_id' => $this->agence->id,
            'roles' => ['Demandeur'], 'habilitations_envoyees' => 1] + $extra;

        $this->actingAs($this->admin)->put(route('users.update', $u), $fiche(['superieur' => 1]))->assertRedirect(route('users.index'));
        $this->assertTrue($u->fresh()->hasRole('Superieur'));

        // Case décochée : rôle retiré, même si « Superieur » est envoyé dans la liste.
        $this->actingAs($this->admin)->put(route('users.update', $u), $fiche(['roles' => ['Demandeur', 'Superieur']]))->assertRedirect(route('users.index'));
        $this->assertFalse($u->fresh()->hasRole('Superieur'));
        $this->assertFalse((bool) $u->fresh()->superieur);
        $this->assertSame(['attribue', 'retire'], HistoriqueRole::where('user_id', $u->id)->where('role', 'Superieur')->orderBy('id')->pluck('action')->all());
    }

    public function test_a4_superieur_jamais_propose_dans_la_liste_et_case_expliquee(): void
    {
        $cible = User::factory()->create(['agence_id' => $this->agence->id]);
        foreach ([route('users.create'), route('users.edit', $cible)] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('value="Superieur"', $html, $url);
            $this->assertStringContainsString('name="superieur" value="1"', $html);
            $this->assertStringContainsString('le rôle « Superieur » est attribué automatiquement', $html);
        }
    }
}
