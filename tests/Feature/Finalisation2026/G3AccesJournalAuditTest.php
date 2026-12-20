<?php

namespace Tests\Feature\Finalisation2026;

use App\Audit\JournalAudit;
use App\Autorisation\Capacites;
use App\Models\HistoriqueRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Journal d'audit : rôle métier « JournalAudit ».
 *
 * Par défaut, personne ne consulte le journal (Admin et SuperAdmin compris).
 * L'accès est accordé par l'attribution explicite du rôle JournalAudit, dans
 * la gestion des utilisateurs, par un administrateur habilité ; attributions
 * et retraits tracés dans l'historique des rôles ; contrôle côté serveur.
 */
class G3AccesJournalAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = $this->compte(['Admin']);
    }

    private function compte(array $roles): User
    {
        // Arbitrage métier : tout compte relevant du rattachement a une agence.
        $u = User::factory()->create(['agence_id' => \App\Models\Agence::factory()->create()->id]);
        $u->assignRole($roles);

        return $u;
    }

    private function accede(User $u): bool
    {
        return $this->actingAs($u->fresh())->get(route('journal-audit.index'))->status() === 200;
    }

    /** Formulaire de la fiche (valeurs actuelles) avec la liste de rôles donnée. */
    private function fiche(User $u, array $roles): array
    {
        return ['name' => $u->name, 'prenom' => $u->prenom, 'email' => $u->email, 'agence_id' => $u->agence_id,
            'departement_id' => $u->departement_id, 'service_id' => $u->service_id, 'roles' => $roles, 'habilitations_envoyees' => 1];
    }

    public function test_aucun_acces_par_defaut_meme_pour_les_administrateurs(): void
    {
        foreach (['SuperAdmin', 'Admin', 'Gestionnaire', 'Consultant', 'Demandeur', 'ValidateurCommande', 'ValidateurDemande',
            'ControleurStock', 'ValidateurInventaire', 'Superieur'] as $role) {
            $u = $this->compte([$role]);
            $this->actingAs($u)->get(route('journal-audit.index'))->assertForbidden();
            $this->assertFalse(Capacites::autorise($u, 'consulter-journal-audit'), $role);
            $this->assertSame([], JournalAudit::domainesAutorises($u), $role);
        }
        $this->actingAs($this->compte(['SuperAdmin']))->get(route('dashboard'))->assertDontSee(route('journal-audit.index'), false);
    }

    public function test_le_role_journal_audit_donne_l_acces_seul_ou_cumule(): void
    {
        foreach ([['JournalAudit'], ['Gestionnaire', 'JournalAudit'], ['Admin', 'JournalAudit'], ['Consultant', 'JournalAudit']] as $roles) {
            $u = $this->compte($roles);
            $this->assertTrue($this->accede($u), implode('+', $roles));
            $this->assertSame(array_keys(JournalAudit::DOMAINES), JournalAudit::domainesAutorises($u));
        }
        // Un titulaire du seul rôle JournalAudit dispose d'un tableau de bord (sans espace) et du lien.
        $seul = $this->compte(['JournalAudit']);
        $this->actingAs($seul)->get(route('dashboard'))->assertOk()->assertSee(route('journal-audit.index'), false);
    }

    public function test_attribution_et_retrait_par_un_administrateur_habilite_traces(): void
    {
        $gestionnaire = $this->compte(['Gestionnaire']);
        $this->assertFalse($this->accede($gestionnaire));

        $this->actingAs($this->admin)->put(route('users.update', $gestionnaire), $this->fiche($gestionnaire, ['Gestionnaire', 'JournalAudit']))
            ->assertRedirect(route('users.index'));
        $this->assertTrue($this->accede($gestionnaire), 'Attribution : accès immédiat.');

        $this->actingAs($this->admin)->put(route('users.update', $gestionnaire), $this->fiche($gestionnaire->fresh(), ['Gestionnaire']))
            ->assertRedirect(route('users.index'));
        $this->assertFalse($this->accede($gestionnaire), 'Retrait : accès immédiatement refusé.');
        $this->assertTrue($gestionnaire->fresh()->hasRole('Gestionnaire'), 'Les autres rôles sont conservés.');

        $traces = HistoriqueRole::where('user_id', $gestionnaire->id)->where('role', 'JournalAudit')->orderBy('id')->get();
        $this->assertSame(['attribue', 'retire'], $traces->pluck('action')->all());
        $this->assertSame([(int) $this->admin->id, (int) $this->admin->id], $traces->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());
    }

    public function test_attribution_refusee_aux_non_habilites_et_a_soi_meme(): void
    {
        $cible = $this->compte(['Demandeur']);
        foreach ([['Gestionnaire'], ['Consultant'], ['ValidateurCommande'], ['Demandeur']] as $roles) {
            $this->actingAs($this->compte($roles))->put(route('users.update', $cible), $this->fiche($cible, ['Demandeur', 'JournalAudit']))->assertForbidden();
        }
        // Un administrateur ne s'attribue pas lui-même le rôle (sa fiche n'écrit rien).
        $this->actingAs($this->admin)->put(route('users.update', $this->admin), $this->fiche($this->admin, ['Admin', 'JournalAudit']))
            ->assertRedirect(route('mon.profil'));
        $this->assertFalse($this->admin->fresh()->hasRole('JournalAudit'));
        // Un Admin n'agit pas sur un SuperAdmin.
        $superAdmin = $this->compte(['SuperAdmin']);
        $this->compte(['SuperAdmin']);
        $this->actingAs($this->admin)->put(route('users.update', $superAdmin), $this->fiche($superAdmin, ['SuperAdmin', 'JournalAudit']))->assertForbidden();

        $this->assertFalse($cible->fresh()->hasRole('JournalAudit'));
        $this->assertSame(0, HistoriqueRole::where('role', 'JournalAudit')->count());
    }

    public function test_une_permission_directe_sans_le_role_ne_donne_aucun_acces(): void
    {
        $u = $this->compte(['Gestionnaire']);
        $u->givePermissionTo('consulter-journal-audit');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse($this->accede($u));
    }

    public function test_configuration_permission_reservee_au_role_et_aucune_attribution_automatique(): void
    {
        $this->assertSame(['JournalAudit'], Permission::findByName('consulter-journal-audit')->roles()->pluck('name')->all());
        $this->assertFalse(Role::findByName('SuperAdmin')->hasPermissionTo('consulter-journal-audit'));
        $this->assertFalse(Role::findByName('Admin')->hasPermissionTo('consulter-journal-audit'));
        $this->assertSame(0, User::role('JournalAudit')->count(), 'Le rôle n’est attribué à personne par défaut.');
        // Le seeder relancé ne change rien.
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertSame(['JournalAudit'], Permission::findByName('consulter-journal-audit')->roles()->pluck('name')->all());
    }

    public function test_les_autres_roles_et_permissions_ne_sont_pas_affectes(): void
    {
        $this->assertTrue(Role::findByName('SuperAdmin')->hasPermissionTo('gerer-utilisateurs'));
        $this->assertTrue(Role::findByName('Admin')->hasPermissionTo('gerer-utilisateurs'));
        $this->assertTrue(Role::findByName('Gestionnaire')->hasPermissionTo('gerer-stock'));
        $this->assertSame(['consulter-commandes-receptionnees', 'consulter-etats', 'consulter-mouvements'],
            Role::findByName('Consultant')->permissions->pluck('name')->sort()->values()->all());
        $this->assertSame(['consulter-journal-audit'], Role::findByName('JournalAudit')->permissions->pluck('name')->all(),
            'Le rôle JournalAudit ne donne que la consultation du journal.');
        $auditeur = $this->compte(['JournalAudit']);
        foreach (['gerer-stock', 'gerer-utilisateurs', 'voir-commandes', 'voir-etats', 'consulter-toutes-demandes'] as $capacite) {
            $this->assertFalse(Capacites::autorise($auditeur, $capacite), $capacite);
        }
    }

    public function test_toutes_les_routes_du_journal_sont_controlees_cote_serveur(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'journal-audit'));
        $this->assertSame(['journal-audit'], $routes->map->uri()->unique()->values()->all(), 'Aucune autre route (export, API, gestion parallèle).');
        foreach ($routes as $r) {
            $this->assertContains('auth', $r->gatherMiddleware());
            $this->assertContains('can:consulter-journal-audit', $r->gatherMiddleware());
        }
        \Illuminate\Support\Facades\Auth::logout();
        $this->get(route('journal-audit.index'))->assertRedirect('/login');
    }

    public function test_migration_idempotente_supprime_tout_acces_implicite(): void
    {
        // Situation d'une version précédente : permission accordée à des rôles et à un utilisateur.
        $ancien = $this->compte(['Demandeur']);
        $permission = Permission::findByName('consulter-journal-audit');
        Role::findByName('Admin')->givePermissionTo($permission);
        Role::findByName('Gestionnaire')->givePermissionTo($permission);
        $ancien->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_20_000005_creer_le_role_journal_audit.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, Role::where('name', 'JournalAudit')->count());
        $this->assertSame(['JournalAudit'], Permission::findByName('consulter-journal-audit')->roles()->pluck('name')->all());
        $this->assertSame(0, DB::table('model_has_permissions')->where('permission_id', $permission->id)->count());
        $this->assertSame(0, User::role('JournalAudit')->count(), 'Aucune attribution automatique du rôle.');
        $this->assertFalse($this->accede($ancien));
        $this->assertFalse($this->accede($this->compte(['Admin'])));
    }
}
