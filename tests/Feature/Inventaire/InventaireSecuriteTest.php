<?php

namespace Tests\Feature\Inventaire;

use App\Autorisation\Capacites;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Module Inventaire : rôles, permissions, périmètres et accès directs. */
class InventaireSecuriteTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_roles_et_permissions_crees_sans_attribution_au_superadmin(): void
    {
        $this->assertTrue(Role::findByName('ControleurStock')->hasPermissionTo('gerer-inventaires'));
        $this->assertTrue(Role::findByName('ValidateurInventaire')->hasPermissionTo('valider-inventaires'));
        $superAdmin = Role::findByName('SuperAdmin');
        $this->assertFalse($superAdmin->hasPermissionTo('gerer-inventaires'));
        $this->assertFalse($superAdmin->hasPermissionTo('valider-inventaires'));
        // Les rôles existants ne reçoivent pas les nouvelles permissions.
        foreach (['Admin', 'Gestionnaire', 'Demandeur', 'ValidateurDemande', 'ValidateurCommande', 'Superieur', 'Consultant'] as $r) {
            $this->assertFalse(Role::findByName($r)->hasAnyPermission(['gerer-inventaires', 'valider-inventaires']), $r);
        }
        // Seeder rejoué : idempotent.
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->assertSame(1, Role::where('name', 'ControleurStock')->count());
        $this->assertSame(1, Permission::where('name', 'gerer-inventaires')->count());
        $this->assertFalse(Role::findByName('SuperAdmin')->hasPermissionTo('valider-inventaires'));
    }

    public function test_migration_des_roles_idempotente(): void
    {
        $migration = require database_path('migrations/2026_12_17_000003_creer_les_roles_de_l_inventaire.php');
        $migration->up();
        $migration->up();
        $this->assertSame(1, Role::where('name', 'ValidateurInventaire')->count());
        $this->assertSame(1, Permission::where('name', 'valider-inventaires')->count());
        $this->assertFalse(Role::findByName('SuperAdmin')->hasPermissionTo('gerer-inventaires'));
    }

    public function test_capacites_distinctes_des_permissions(): void
    {
        // Spatie accorde toute ability portant le nom d'une permission détenue.
        foreach (['gerer-inventaires', 'valider-inventaires'] as $permission) {
            $this->assertNotContains($permission, Capacites::noms());
        }
        foreach (['viewAny', 'view', 'create', 'piloter', 'decider'] as $methode) {
            $this->assertNotContains($methode, ['gerer-inventaires', 'valider-inventaires']);
        }
    }

    public function test_role_et_permission_exiges(): void
    {
        $permissionSeule = User::factory()->create();
        $permissionSeule->givePermissionTo(['gerer-inventaires', 'valider-inventaires']);
        $roleSansPermission = User::factory()->create();
        Role::findOrCreate('ControleurStockSansDroit', 'web');
        $roleSansPermission->assignRole('Demandeur');

        foreach ([$permissionSeule, $roleSansPermission, $this->superAdmin, $this->compte(['Admin']), $this->compte(['Demandeur'])] as $u) {
            $this->actingAs($u)->get(route('inventaires.index'))->assertForbidden();
            $this->actingAs($u)->get(route('inventaires.create'))->assertForbidden();
            $this->actingAs($u)->post(route('inventaires.store'), ['type' => 'GENERAL', 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString()])->assertForbidden();
        }
        $this->assertSame(0, Inventaire::count());

        // SuperAdmin à qui l'on attribue explicitement le rôle : accès.
        $this->superAdmin->assignRole('ControleurStock');
        $this->superAdmin->givePermissionTo('gerer-inventaires');
        $this->actingAs($this->superAdmin->fresh())->get(route('inventaires.create'))->assertOk();
    }

    public function test_acces_non_authentifie_redirige_vers_la_connexion(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        auth()->logout();
        $this->get(route('inventaires.index'))->assertRedirect(route('login'));
        $this->put(route('inventaires.valider', $i))->assertRedirect(route('login'));
    }

    public function test_perimetre_du_controleur_c_c(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $autre = $this->compte(['ControleurStock']);
        $j = $this->creer(Inventaire::TYPE_PARTIEL, [$b], $autre);
        $this->flushSession(); // message flash de la création précédente

        // C-C : un collègue ControleurStock voit et pilote l'inventaire non clos.
        $this->actingAs($this->controleur)->get(route('inventaires.index'))->assertOk()->assertSee($j->reference);
        $this->actingAs($this->controleur)->get(route('inventaires.show', $j))->assertOk()->assertSee('Démarrer le comptage');
        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.articles.ajouter', $j), ['articles' => [$a->id]])->assertSessionHas('success');

        // Inventaire clos d'un collègue auquel il n'a pas contribué : règle existante, invisible.
        $this->actingAs($autre)->from('/x')->put(route('inventaires.abandonner', $j), ['motif_abandon' => 'Doublon'])->assertSessionHas('success');
        $this->flushSession();
        $k = $this->creer(Inventaire::TYPE_PARTIEL, [$b], $autre);
        $this->actingAs($autre)->from('/x')->put(route('inventaires.abandonner', $k), ['motif_abandon' => 'Doublon'])->assertSessionHas('success');
        $this->flushSession();
        // $j : le contrôleur y a ajouté des articles (sans saisir, créer ni soumettre).
        $this->actingAs($this->controleur)->get(route('inventaires.show', $k))->assertForbidden();
        $this->actingAs($this->controleur)->get(route('inventaires.index'))->assertDontSee($k->reference);

        // Sans le rôle ControleurStock : aucun droit sur les inventaires ouverts.
        $l = $this->creer(Inventaire::TYPE_PARTIEL, [$b], $autre);
        foreach ([$this->validateur, $this->gestionnaire, $this->consultant, $this->compte(['Demandeur'])] as $u) {
            $this->actingAs($u)->from('/x')->put(route('inventaires.demarrer', $l))->assertForbidden();
            $this->actingAs($u)->from('/x')->post(route('inventaires.articles.ajouter', $l), ['articles' => [$a->id]])->assertForbidden();
        }
        $this->assertSame(Inventaire::BROUILLON, $l->fresh()->statut);
    }

    public function test_perimetre_du_validateur(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $brouillon = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $soumis = $this->inventaireSoumis([[$b, 10]]);

        $this->actingAs($this->validateur)->get(route('inventaires.index'))->assertOk()->assertSee($soumis->reference)->assertDontSee($brouillon->reference);
        $this->actingAs($this->validateur)->get(route('inventaires.show', $brouillon))->assertForbidden();
        $this->actingAs($this->validateur)->get(route('inventaires.validation', $brouillon))->assertForbidden();
        $this->actingAs($this->validateur)->get(route('inventaires.create'))->assertForbidden();
        $this->actingAs($this->validateur)->get(route('inventaires.validation', $soumis))->assertOk()->assertSee('Confirmer la validation');
        // Le contrôleur ne peut pas décider.
        $this->valider($soumis, $this->controleur)->assertForbidden();
        $this->actingAs($this->controleur)->get(route('inventaires.validation', $soumis))->assertForbidden();
    }

    public function test_gestionnaire_et_consultant_lisent_seulement_les_inventaires_valides(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $valide = $this->inventaireSoumis([[$a, 9]]);
        $this->valider($valide)->assertSessionHas('success');
        $soumis = $this->inventaireSoumis([[$b, 10]]);
        $this->flushSession();

        foreach ([$this->gestionnaire, $this->consultant] as $u) {
            $this->actingAs($u)->get(route('inventaires.index'))->assertOk()->assertSee($valide->reference)->assertDontSee($soumis->reference)->assertDontSee('Nouvel inventaire');
            $this->actingAs($u)->get(route('inventaires.show', $valide))->assertOk()->assertSee('mouvement n° ', false)
                ->assertDontSee('Abandonner')->assertDontSee('Examiner et décider');
            $this->actingAs($u)->get(route('inventaires.show', $soumis))->assertForbidden();
            $this->valider($soumis, $u)->assertForbidden();
            $this->actingAs($u)->get(route('inventaires.create'))->assertForbidden();
        }
    }

    public function test_menu_affiche_selon_les_droits(): void
    {
        $this->actingAs($this->controleur)->get(route('inventaires.index'))->assertSee('Inventaires');
        $demandeur = $this->compte(['Demandeur']);
        $this->actingAs($demandeur)->get(route('dashboard'))->assertDontSee(route('inventaires.index'));
        $this->actingAs($this->consultant)->get(route('dashboard'))->assertSee(route('inventaires.index'));
    }

    public function test_journal_en_ajout_seul(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $e = HistoriqueInventaire::where('inventaire_id', $i->id)->firstOrFail();
        try {
            $e->update(['motif' => 'falsifié']);
            $this->fail('Le journal ne doit pas être modifiable.');
        } catch (\LogicException $ex) {
            $this->assertStringContainsString('ne peut pas être modifié', $ex->getMessage());
        }
        $this->expectException(\LogicException::class);
        $e->delete();
    }

    public function test_journal_ecrit_hors_transaction_refuse(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->expectException(\LogicException::class);
        // RefreshDatabase ouvre une transaction : on en sort pour vérifier la garde.
        while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
            \Illuminate\Support\Facades\DB::rollBack();
        }
        app(\App\Inventaires\JournalInventaires::class)->consigner($i, 'creation');
    }

    public function test_identifiant_public_et_routes_d_action_protegees(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->assertStringContainsString($i->ulid, route('inventaires.show', $i));
        // Identifiant numérique : consultation redirigée, action refusée (404).
        $this->actingAs($this->controleur)->get('/inventaires/'.$i->id)->assertRedirect(route('inventaires.show', $i));
        $this->actingAs($this->controleur)->put('/inventaires/'.$i->id.'/demarrer')->assertNotFound();
    }
}
