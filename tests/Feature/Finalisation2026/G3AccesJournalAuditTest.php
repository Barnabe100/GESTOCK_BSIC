<?php

namespace Tests\Feature\Finalisation2026;

use App\Audit\JournalAudit;
use App\Autorisation\AccesJournalAudit;
use App\Autorisation\Capacites;
use App\Http\Controllers\AccesJournalAuditController;
use App\Models\HistoriqueCompte;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Accès au journal d'audit : permission Spatie « consulter-journal-audit »
 * héritée d'un rôle ou attribuée directement à un utilisateur par un
 * administrateur habilité ; attribution et retrait journalisés ; contrôle
 * côté serveur sur toutes les routes.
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
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    private function accede(User $u): bool
    {
        return $this->actingAs($u->fresh())->get(route('journal-audit.index'))->status() === 200;
    }

    public function test_roles_portant_la_permission_par_configuration(): void
    {
        $this->assertSame(['Admin', 'Gestionnaire', 'SuperAdmin'], AccesJournalAudit::rolesAutorises());
        foreach (['SuperAdmin', 'Admin', 'Gestionnaire'] as $role) {
            $u = $this->compte([$role]);
            $this->assertTrue($this->accede($u), "$role : accès hérité du rôle");
            $this->assertSame(['roles' => [$role], 'directe' => false, 'effectif' => true], AccesJournalAudit::etat($u));
        }
    }

    public function test_roles_sans_la_permission_refuses_cote_serveur_et_sans_menu(): void
    {
        foreach (['Demandeur', 'ValidateurCommande', 'ValidateurDemande', 'Consultant', 'ControleurStock'] as $role) {
            $u = $this->compte([$role]);
            $this->actingAs($u)->get(route('journal-audit.index'))->assertForbidden();
            $this->actingAs($u)->get(route('journal-audit.index', ['domaine' => 'comptes', 'page' => 2]))->assertForbidden();
            $this->assertFalse(Capacites::autorise($u, 'consulter-journal-audit'), $role);
        }
        $this->actingAs($this->compte(['Demandeur']))->get(route('dashboard'))->assertDontSee(route('journal-audit.index'), false);
    }

    public function test_attribution_individuelle_puis_retrait_journalises(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);

        $this->actingAs($this->admin)->from(route('users.edit', $validateur))->post(route('users.acces-journal-audit.accorder', $validateur))
            ->assertRedirect(route('users.edit', $validateur))->assertSessionHas('success', AccesJournalAuditController::MESSAGE_ACCORDE);
        $this->assertSame(['roles' => [], 'directe' => true, 'effectif' => true], AccesJournalAudit::etat($validateur->fresh()));
        $this->assertTrue($this->accede($validateur));
        // Périmètre : domaines de son rôle (commandes) seulement.
        $this->assertSame(['commandes'], JournalAudit::domainesAutorises($validateur->fresh()));
        $this->actingAs($validateur->fresh())->get(route('journal-audit.index', ['domaine' => 'comptes']))->assertSessionHasErrors('domaine');

        // Second envoi : rien de plus (aucune nouvelle trace).
        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $validateur))
            ->assertSessionHas('info', AccesJournalAuditController::MESSAGE_DEJA_ACCORDE);

        $this->actingAs($this->admin)->delete(route('users.acces-journal-audit.retirer', $validateur))
            ->assertSessionHas('success', AccesJournalAuditController::MESSAGE_RETIRE);
        $this->assertFalse($this->accede($validateur));

        $traces = HistoriqueCompte::where('user_id', $validateur->id)->orderBy('id')->get();
        $this->assertSame(['attribution_permission', 'retrait_permission'], $traces->pluck('action')->all());
        $this->assertSame([(int) $this->admin->id, (int) $this->admin->id], $traces->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('consulter-journal-audit', $traces[0]->donnees['permission']);
        $this->assertSame('Attribution d’une permission individuelle', $traces[0]->libelleAction());
    }

    public function test_utilisateur_sans_role_d_audit_obtient_le_perimetre_metier(): void
    {
        $demandeur = $this->compte(['Demandeur']);
        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $demandeur))->assertSessionHas('success');

        $this->assertSame(JournalAudit::PERIMETRE_PAR_DEFAUT, JournalAudit::domainesAutorises($demandeur->fresh()));
        $this->assertNotContains('comptes', JournalAudit::domainesAutorises($demandeur->fresh()));
        $this->actingAs($demandeur->fresh())->get(route('dashboard'))->assertSee(route('journal-audit.index'), false);
    }

    public function test_retrait_individuel_conserve_l_acces_herite_du_role(): void
    {
        $gestionnaire = $this->compte(['Gestionnaire']);
        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $gestionnaire));
        $this->assertSame(['roles' => ['Gestionnaire'], 'directe' => true, 'effectif' => true], AccesJournalAudit::etat($gestionnaire->fresh()));

        $this->actingAs($this->admin)->delete(route('users.acces-journal-audit.retirer', $gestionnaire))
            ->assertSessionHas('success', 'Accès individuel retiré ; l’accès reste accordé par le rôle : Gestionnaire.');
        $this->assertSame(['roles' => ['Gestionnaire'], 'directe' => false, 'effectif' => true], AccesJournalAudit::etat($gestionnaire->fresh()));
        $this->assertTrue($this->accede($gestionnaire));
        $this->assertTrue(Role::findByName('Gestionnaire')->hasPermissionTo('consulter-journal-audit'), 'Le rôle n’est pas modifié.');

        $this->actingAs($this->admin)->delete(route('users.acces-journal-audit.retirer', $gestionnaire))
            ->assertSessionHas('info', AccesJournalAuditController::MESSAGE_AUCUN_INDIVIDUEL);
    }

    public function test_seuls_les_administrateurs_habilites_gerent_l_acces(): void
    {
        $cible = $this->compte(['Demandeur']);
        $superAdmin = $this->compte(['SuperAdmin']);

        // Sans gerer-utilisateurs : refus, même avec l'accès au journal.
        foreach ([['Gestionnaire'], ['Consultant'], ['ValidateurCommande']] as $roles) {
            $u = $this->compte($roles);
            $this->actingAs($u)->post(route('users.acces-journal-audit.accorder', $cible))->assertForbidden();
            $this->actingAs($u)->delete(route('users.acces-journal-audit.retirer', $cible))->assertForbidden();
            $this->actingAs($u)->get(route('acces-journal-audit.index'))->assertForbidden();
        }
        // Jamais à soi-même.
        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $this->admin))->assertForbidden();
        $gestionnaireAdmin = $this->compte(['Gestionnaire', 'Admin']);
        $this->actingAs($gestionnaireAdmin)->delete(route('users.acces-journal-audit.retirer', $gestionnaireAdmin))->assertForbidden();
        // Un Admin n'agit pas sur un SuperAdmin ; un SuperAdmin le peut.
        $autreSuperAdmin = $this->compte(['SuperAdmin']);
        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $autreSuperAdmin))->assertForbidden();
        $this->actingAs($superAdmin)->post(route('users.acces-journal-audit.accorder', $autreSuperAdmin))->assertSessionHas('success');

        $this->assertFalse($cible->fresh()->hasDirectPermission('consulter-journal-audit'));
        $this->assertSame(1, HistoriqueCompte::where('action', 'attribution_permission')->count());
        \Illuminate\Support\Facades\Auth::logout();
        $this->post(route('users.acces-journal-audit.accorder', $cible))->assertRedirect('/login');
    }

    public function test_fiche_utilisateur_distingue_heritage_et_attribution_individuelle(): void
    {
        $gestionnaire = $this->compte(['Gestionnaire']);
        $page = $this->actingAs($this->admin)->get(route('users.edit', $gestionnaire))->assertOk();
        $page->assertSee('id="acces-journal-audit"', false)->assertSee('data-action="accorder-acces-audit"', false);
        $this->assertMatchesRegularExpression('#data-acces="role">\s*Oui — <span class="badge bg-primary me-1">Gestionnaire</span>#', $page->getContent());

        $this->actingAs($this->admin)->post(route('users.acces-journal-audit.accorder', $gestionnaire));
        $page = $this->actingAs($this->admin)->get(route('users.edit', $gestionnaire))->assertOk();
        $page->assertSee('Accordé à titre individuel')->assertSee('data-action="retirer-acces-audit"', false)->assertSee('L’accès hérité du rôle sera conservé.');

        $synthese = $this->actingAs($this->admin)->get(route('acces-journal-audit.index'))->assertOk();
        $synthese->assertSee('data-role-autorise="Gestionnaire"', false)->assertSee('data-individuel="'.$gestionnaire->id.'"', false);
    }

    public function test_toutes_les_routes_du_journal_sont_controlees_cote_serveur(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'journal-audit'));
        $this->assertSame(['acces-journal-audit', 'journal-audit', 'users/{user}/acces-journal-audit'], $routes->map->uri()->unique()->sort()->values()->all(),
            'Aucune autre route (export, API) n’expose le journal.');
        foreach ($routes as $r) {
            $mw = $r->gatherMiddleware();
            $this->assertContains('auth', $mw, $r->uri());
            $this->assertTrue(in_array('can:consulter-journal-audit', $mw, true) || in_array('can:gerer-utilisateurs', $mw, true), $r->uri());
        }
    }

    public function test_aucune_attribution_automatique_et_consultant_inchange(): void
    {
        $this->compte(['Demandeur']);
        $consultant = $this->compte(['Consultant']);
        $this->assertSame(0, User::permission('consulter-journal-audit')->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['SuperAdmin', 'Admin', 'Gestionnaire']))->count());
        $this->assertSame(['consulter-commandes-receptionnees', 'consulter-etats', 'consulter-mouvements'],
            $consultant->getAllPermissions()->pluck('name')->sort()->values()->all(), 'Droits du Consultant inchangés.');
    }

    public function test_migration_idempotente_conserve_l_acces_des_roles_actuels(): void
    {
        Permission::where('name', 'consulter-journal-audit')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $migration = require database_path('migrations/2026_12_20_000005_creer_la_permission_consulter_journal_audit.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::where('name', 'consulter-journal-audit')->count());
        $this->assertSame(['Admin', 'Gestionnaire', 'SuperAdmin'], AccesJournalAudit::rolesAutorises());
        $this->assertSame(0, \DB::table('model_has_permissions')->count(), 'Aucune attribution individuelle automatique.');
    }
}
