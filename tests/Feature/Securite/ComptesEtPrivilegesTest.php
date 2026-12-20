<?php

namespace Tests\Feature\Securite;

use App\Models\Agence;
use App\Models\Demande;
use App\Models\HistoriqueSuperieur;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Socle des droits : gestion des comptes et des privilèges.
 * Toutes les requêtes sont des appels HTTP directs (formulaires contournés).
 */
class ComptesEtPrivilegesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['gestok.mot_de_passe_initial' => 'Initial#Socle2026']);
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        // Arbitrage métier : tout compte relevant du rattachement a une agence.
        $u = User::factory()->create($attr + ['agence_id' => Agence::factory()->create()->id]);
        $u->assignRole($roles);

        return $u;
    }

    private function fichierCsv(string $contenu): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('utilisateurs.csv', $contenu);
    }

    // ---------------- Élévation de privilèges ----------------

    public function test_un_demandeur_ne_peut_pas_creer_de_compte_ni_devenir_superadmin(): void
    {
        $dem = $this->compte('Demandeur');
        $autre = $this->compte('Demandeur');

        $this->actingAs($dem)->post(route('users.store'), ['name' => 'X', 'prenom' => 'Y', 'email' => 'complice@ex.test',
            'password' => 'Complice#2026', 'password_confirmation' => 'Complice#2026'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'complice@ex.test']);

        $this->actingAs($dem)->put(route('users.update', $autre), ['name' => 'X', 'prenom' => 'Y', 'email' => $autre->email,
            'roles' => ['SuperAdmin']])->assertForbidden();
        $this->assertFalse($autre->fresh()->hasRole('SuperAdmin'));
    }

    public function test_un_demandeur_ne_peut_pas_s_attribuer_superadmin_par_son_profil(): void
    {
        $dem = $this->compte('Demandeur', ['password' => Hash::make('Ancien#Motdp1')]);

        $this->actingAs($dem)->put(route('users.update', $dem), ['name' => 'X', 'prenom' => 'Y', 'email' => $dem->email,
            'roles' => ['SuperAdmin'], 'superieur' => 1]);

        $dem->refresh();
        $this->assertSame(['Demandeur'], $dem->getRoleNames()->all());
        $this->assertFalse((bool) $dem->superieur);
    }

    public function test_un_gestionnaire_ne_peut_ni_s_attribuer_de_privileges_ni_modifier_un_autre_compte(): void
    {
        $gest = $this->compte('Gestionnaire');
        $autre = $this->compte('Demandeur');

        $this->actingAs($gest)->put(route('users.update', $gest), ['roles' => ['Admin', 'SuperAdmin']]);
        $this->assertSame(['Gestionnaire'], $gest->fresh()->getRoleNames()->all());

        $this->actingAs($gest)->put(route('users.update', $autre), ['name' => 'X', 'prenom' => 'Y', 'email' => $autre->email,
            'roles' => ['Gestionnaire']])->assertForbidden();
        $this->assertSame(['Demandeur'], $autre->fresh()->getRoleNames()->all());
    }

    public function test_prise_de_controle_d_un_superadmin_impossible(): void
    {
        $admin = $this->compte('Admin');
        $dem = $this->compte('Demandeur');
        $superAdmin = $this->compte('SuperAdmin', ['email' => 'sa@ex.test']);

        foreach ([$dem, $admin] as $acteur) {
            $this->actingAs($acteur)->put(route('users.update', $superAdmin), ['name' => 'A', 'prenom' => 'B',
                'email' => 'pirate@ex.test', 'password' => 'Pirate#20261', 'password_confirmation' => 'Pirate#20261',
                'roles' => ['SuperAdmin']])->assertForbidden();
        }

        $superAdmin->refresh();
        $this->assertSame('sa@ex.test', $superAdmin->email);
        $this->assertFalse(Hash::check('Pirate#20261', $superAdmin->password));
    }

    public function test_seul_un_superadmin_attribue_le_role_superadmin(): void
    {
        $admin = $this->compte('Admin');
        $superAdmin = $this->compte('SuperAdmin');
        $cible = $this->compte('Demandeur');

        $this->actingAs($admin)->put(route('users.update', $cible), ['name' => 'X', 'prenom' => 'Y', 'email' => $cible->email,
            'roles' => ['SuperAdmin']])->assertForbidden();
        $this->assertFalse($cible->fresh()->hasRole('SuperAdmin'));

        $this->actingAs($superAdmin)->put(route('users.update', $cible), ['name' => 'X', 'prenom' => 'Y', 'email' => $cible->email,
            'roles' => ['SuperAdmin']])->assertRedirect(route('users.index'));
        $this->assertTrue($cible->fresh()->hasRole('SuperAdmin'));
    }

    public function test_role_inconnu_refuse(): void
    {
        $admin = $this->compte('Admin');
        $cible = $this->compte('Demandeur');

        $this->actingAs($admin)->from('/users')->put(route('users.update', $cible), ['name' => 'X', 'prenom' => 'Y',
            'email' => $cible->email, 'roles' => ['RoleInexistant']])->assertSessionHasErrors('roles.0');
        $this->assertSame(['Demandeur'], $cible->fresh()->getRoleNames()->all());
    }

    // ---------------- Parcours légitimes de l'administrateur ----------------

    public function test_un_admin_cree_un_compte_et_attribue_un_role_non_privilegie(): void
    {
        $admin = $this->compte('Admin');

        $this->actingAs($admin)->post(route('users.store'), ['name' => 'N', 'prenom' => 'P', 'email' => 'nouveau@ex.test', 'agence_id' => Agence::factory()->create()->id,
            'password' => 'Provisoire#2026', 'password_confirmation' => 'Provisoire#2026'])->assertRedirect(route('users.index'));
        $nouveau = User::where('email', 'nouveau@ex.test')->firstOrFail();
        $this->assertSame(['Demandeur'], $nouveau->getRoleNames()->all());

        $this->actingAs($admin)->put(route('users.update', $nouveau), ['name' => 'N', 'prenom' => 'P', 'email' => 'nouveau@ex.test',
            'roles' => ['Demandeur', 'Gestionnaire']])->assertRedirect(route('users.index'));
        $this->assertEqualsCanonicalizing(['Demandeur', 'Gestionnaire'], $nouveau->fresh()->getRoleNames()->all());
    }

    public function test_le_role_superieur_n_est_plus_perdu_sans_autre_case_cochee(): void
    {
        $admin = $this->compte('Admin');
        $u = $this->compte('Gestionnaire', ['agence_id' => Agence::factory()->create()->id]);
        // Lot K (A-24) : un second Gestionnaire actif ; sinon la garde du dernier
        // titulaire refuserait l'opération, qui n'est pas l'objet de ce test.
        $this->compte('Gestionnaire');

        // Formulaire réel : section des habilitations transmise (marqueur), aucune
        // case de rôle cochée, case « supérieur » cochée (lot U, C8).
        $this->actingAs($admin)->put(route('users.update', $u), ['name' => 'A', 'prenom' => 'B', 'email' => $u->email,
            'agence_id' => $u->agence_id, 'superieur' => 1, 'habilitations_envoyees' => 1])->assertRedirect(route('users.index'));

        $u->refresh();
        $this->assertTrue((bool) $u->superieur);
        $this->assertSame(['Superieur'], $u->getRoleNames()->all());
    }

    // ---------------- Supérieur remplaçant (décision validée) ----------------

    public function test_designer_un_remplacant_retire_la_fonction_au_precedent_avec_historique(): void
    {
        $admin = $this->compte('Admin');
        $agence = Agence::factory()->create();
        $ancien = $this->compte(['Demandeur', 'Superieur'], ['agence_id' => $agence->id, 'superieur' => 1]);
        $remplacant = $this->compte('Demandeur', ['agence_id' => $agence->id]);

        $this->actingAs($admin)->put(route('users.update', $remplacant), ['name' => 'R', 'prenom' => 'P', 'email' => $remplacant->email,
            'agence_id' => $agence->id, 'superieur' => 1, 'superieur_remplace_id' => $ancien->id, 'roles' => ['Demandeur']])->assertRedirect(route('users.index'));

        $this->assertFalse((bool) $ancien->fresh()->superieur);
        $this->assertFalse($ancien->fresh()->hasRole('Superieur'));
        $this->assertTrue((bool) $remplacant->fresh()->superieur);
        $this->assertTrue($remplacant->fresh()->hasRole('Superieur'));
        $this->assertDatabaseHas('historique_superieurs', ['entite_type' => 'agence', 'entite_id' => $agence->id,
            'ancien_superieur_id' => $ancien->id, 'nouveau_superieur_id' => $remplacant->id, 'designe_par' => $admin->id]);

        // Retrait de la fonction : tracé également.
        $this->actingAs($admin)->put(route('users.update', $remplacant), ['name' => 'R', 'prenom' => 'P', 'email' => $remplacant->email,
            'agence_id' => $agence->id, 'roles' => ['Demandeur']]);
        $this->assertFalse($remplacant->fresh()->hasRole('Superieur'));
        $this->assertSame(1, HistoriqueSuperieur::where('ancien_superieur_id', $remplacant->id)->whereNull('nouveau_superieur_id')->count());
    }

    public function test_creer_un_superieur_dans_une_entite_complete_exige_le_superieur_remplace(): void
    {
        $admin = $this->compte('Admin');
        $agence = Agence::factory()->create();
        $premier = $this->compte(['Demandeur', 'Superieur'], ['agence_id' => $agence->id, 'superieur' => 1]);
        $second = $this->compte(['Demandeur', 'Superieur'], ['agence_id' => $agence->id, 'superieur' => 1]);
        $formulaire = ['name' => 'N', 'prenom' => 'P', 'email' => 'remplacant@ex.test',
            'password' => 'Provisoire#2026', 'password_confirmation' => 'Provisoire#2026', 'agence_id' => $agence->id, 'superieur' => 1];

        // Deux supérieurs en fonction : sans remplacé désigné, refus et aucun compte créé.
        $this->actingAs($admin)->from(route('users.create'))->post(route('users.store'), $formulaire)
            ->assertRedirect(route('users.create'))
            ->assertSessionHas('error', 'Deux supérieurs sont déjà désignés pour cette entité. Indiquez le supérieur remplacé.');
        $this->assertNull(User::where('email', 'remplacant@ex.test')->first());

        $this->actingAs($admin)->post(route('users.store'), $formulaire + ['superieur_remplace_id' => $premier->id])
            ->assertRedirect(route('users.index'));

        $nouveau = User::where('email', 'remplacant@ex.test')->firstOrFail();
        $this->assertTrue($nouveau->hasRole('Superieur'));
        $this->assertFalse($premier->fresh()->hasRole('Superieur'));
        $this->assertTrue($second->fresh()->hasRole('Superieur'));
        $this->assertDatabaseHas('historique_superieurs', ['ancien_superieur_id' => $premier->id, 'nouveau_superieur_id' => $nouveau->id]);
    }

    public function test_blocage_reserve_a_l_administration_et_jamais_sur_soi_ou_un_superadmin(): void
    {
        $dem = $this->compte('Demandeur');
        $admin = $this->compte('Admin');
        $superAdmin = $this->compte('SuperAdmin');
        $cible = $this->compte('Gestionnaire');
        // Lot K (A-24) : un second Gestionnaire actif ; sinon la garde du dernier
        // titulaire refuserait l'opération, qui n'est pas l'objet de ce test.
        $this->compte('Gestionnaire');

        $this->actingAs($dem)->patch(route('users.bloquer', $cible))->assertForbidden();
        $this->actingAs($admin)->patch(route('users.bloquer', $admin))->assertForbidden();
        $this->actingAs($admin)->patch(route('users.bloquer', $superAdmin))->assertForbidden();
        $this->assertFalse((bool) $cible->fresh()->bloque);

        $this->actingAs($admin)->from('/users')->patch(route('users.bloquer', $cible))->assertRedirect('/users');
        $this->assertTrue((bool) $cible->fresh()->bloque);
        $this->actingAs($admin)->from('/users')->patch(route('users.debloquer', $cible));
        $this->assertFalse((bool) $cible->fresh()->bloque);
    }

    public function test_blocage_uniquement_par_patch_protege_par_le_jeton_csrf(): void
    {
        $admin = $this->compte('Admin');
        $cible = $this->compte('Gestionnaire');

        // Les anciens liens GET n'existent plus : aucune action par GET.
        $this->actingAs($admin)->get('/users/'.$cible->id.'/bloquer')->assertStatus(405);
        $this->actingAs($admin)->get('/users/'.$cible->id.'/debloquer')->assertStatus(405);
        $this->assertFalse((bool) $cible->fresh()->bloque);

        // Les routes PATCH sont dans le groupe « web », qui vérifie le jeton CSRF.
        foreach (['users.bloquer', 'users.debloquer', 'users.reactiver'] as $nom) {
            $route = app('router')->getRoutes()->getByName($nom);
            $this->assertSame(['PATCH'], $route->methods());
            $this->assertContains('web', $route->gatherMiddleware());
        }
        $this->assertContains(\App\Http\Middleware\VerifyCsrfToken::class, app('router')->getMiddlewareGroups()['web']);
    }

    public function test_dernier_superadmin_actif_ni_bloque_ni_desactive(): void
    {
        $seul = $this->compte('SuperAdmin');
        $autre = $this->compte('SuperAdmin');
        Demande::factory()->create(['user_id' => $seul->id]);

        // Un SuperAdmin peut bloquer un autre SuperAdmin s'il en reste un actif.
        $this->actingAs($autre)->patch(route('users.bloquer', $seul));
        $this->assertTrue((bool) $seul->fresh()->bloque);
        $this->actingAs($autre)->patch(route('users.debloquer', $seul));

        // Si $autre est bloqué, $seul est le dernier SuperAdmin actif.
        $autre->forceFill(['bloque' => true])->save();
        $tiers = $this->compte('SuperAdmin', ['bloque' => true]);
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($tiers)->allows('bloquer', $seul->fresh()));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($tiers)->allows('desactiver', $seul->fresh()));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($tiers)->allows('attribuerRoles', [$seul->fresh(), ['Admin']]));
    }

    public function test_un_compte_bloque_perd_sa_session_et_ne_peut_plus_se_connecter(): void
    {
        $u = $this->compte('Gestionnaire', ['email' => 'bloque@ex.test', 'password' => Hash::make('Correct#Motdp1')]);
        $this->actingAs($u)->get('/dashboard')->assertOk();

        $u->update(['bloque' => true]);
        $this->actingAs($u->fresh())->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Votre compte est bloqué, veuillez contacter votre administrateur.']);
        $this->assertGuest();

        $this->post('/login', ['email' => 'bloque@ex.test', 'password' => 'Correct#Motdp1'])
            ->assertSessionHasErrors(['email' => 'Votre compte est bloqué, veuillez contacter votre administrateur.']);
        $this->assertGuest();
    }

    public function test_un_mauvais_mot_de_passe_ne_revele_pas_qu_un_compte_est_bloque(): void
    {
        $this->compte('Demandeur', ['email' => 'bloque@ex.test', 'bloque' => true]);

        $this->post('/login', ['email' => 'bloque@ex.test', 'password' => 'mauvais'])
            ->assertSessionHasErrors(['email' => 'Email ou mot de passe incorrect.']);
    }

    // ---------------- Suppression ----------------

    public function test_un_compte_avec_historique_est_desactive_et_jamais_supprime(): void
    {
        $admin = $this->compte('Admin');
        $avecHistorique = $this->compte('Demandeur', ['password' => Hash::make('Motdp#Desactive1')]);
        Demande::factory()->create(['user_id' => $avecHistorique->id]);
        $sansHistorique = $this->compte('Demandeur');

        $this->actingAs($admin)->delete(route('users.destroy', $admin))->assertForbidden();
        $this->actingAs($this->compte('Demandeur'))->delete(route('users.destroy', $avecHistorique))->assertForbidden();

        // Avec historique : désactivation, données conservées.
        $this->actingAs($admin)->delete(route('users.destroy', $avecHistorique))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', 'Ce compte possède un historique : il a été désactivé et conservé, pas supprimé.');
        $this->assertNotNull($avecHistorique->fresh());
        $this->assertNotNull($avecHistorique->fresh()->desactive_le);
        $this->assertSame($admin->id, (int) $avecHistorique->fresh()->desactive_par);
        $this->assertSame(1, Demande::where('user_id', $avecHistorique->id)->count());

        // Sans historique : suppression physique autorisée.
        $this->actingAs($admin)->delete(route('users.destroy', $sansHistorique))->assertRedirect(route('users.index'));
        $this->assertNull($sansHistorique->fresh());
    }

    public function test_compte_desactive_sans_connexion_sessions_revoquees_et_reactivation_habilitee(): void
    {
        $admin = $this->compte('Admin');
        $cible = $this->compte('Demandeur', ['password' => Hash::make('Motdp#Desactive1')]);
        Demande::factory()->create(['user_id' => $cible->id]);

        // Session ouverte du compte, puis désactivation par l'administrateur.
        $this->actingAs($cible)->get('/dashboard')->assertOk();
        $this->actingAs($admin)->delete(route('users.destroy', $cible));
        $this->actingAs($cible->fresh())->get('/dashboard')->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Votre compte est désactivé, veuillez contacter votre administrateur.']);
        $this->assertGuest();

        // Connexion refusée ; mauvais mot de passe : message générique.
        $this->post('/login', ['email' => $cible->email, 'password' => 'Mauvais#Motdp1'])
            ->assertSessionHasErrors(['email' => 'Email ou mot de passe incorrect.']);
        $this->post('/login', ['email' => $cible->email, 'password' => 'Motdp#Desactive1'])
            ->assertSessionHasErrors(['email' => 'Votre compte est désactivé, veuillez contacter votre administrateur.']);
        $this->assertGuest();

        // Réactivation : refusée à un non-habilité, permise à l'administrateur.
        $this->actingAs($this->compte('Gestionnaire'))->patch(route('users.reactiver', $cible))->assertForbidden();
        $this->actingAs($admin)->from('/users')->patch(route('users.reactiver', $cible))->assertRedirect('/users');
        $this->assertNull($cible->fresh()->desactive_le);
        auth()->logout();
        $this->post('/login', ['email' => $cible->email, 'password' => 'Motdp#Desactive1']);
        $this->assertAuthenticatedAs($cible->fresh());
    }

    public function test_annuaire_exports_et_import_reserves_a_l_administration(): void
    {
        $dem = $this->compte('Demandeur');
        foreach (['users.index', 'users.create', 'users.export.csv', 'users.export.excel', 'users.import.form'] as $route) {
            $this->actingAs($dem)->get(route($route))->assertForbidden();
        }
        $this->actingAs($dem)->get(route('users.show', $this->compte('Admin')))->assertForbidden();
        $this->actingAs($dem)->post(route('users.import'), ['file' => $this->fichierCsv("name,prenom,email,agence_id,departement_id,service_id,superieur,roles\nI,M,imp@ex.test,,,,0,Demandeur\n")])
            ->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'imp@ex.test']);
    }

    public function test_import_tout_ou_rien_et_roles_controles(): void
    {
        $admin = $this->compte('Admin');
        $entete = "name,prenom,email,agence_id,departement_id,service_id,superieur,roles\n";
        $ag = Agence::factory()->create()->id; // arbitrage métier : agence obligatoire

        $this->actingAs($admin)->post(route('users.import'), ['file' => $this->fichierCsv($entete
            ."A,A,a@ex.test,{$ag},,,0,Demandeur\nB,B,b@ex.test,{$ag},,,0,SuperAdmin\n")])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'a@ex.test']);
        $this->assertDatabaseMissing('users', ['email' => 'b@ex.test']);

        // Rôle inconnu : erreur de données présentée de façon maîtrisée.
        $this->actingAs($admin)->from('/users-import')->post(route('users.import'), ['file' => $this->fichierCsv($entete."C,C,c@ex.test,{$ag},,,0,RoleInconnu\n")])
            ->assertRedirect('/users-import')
            ->assertSessionHasErrors(['import' => 'Ligne 2 : le rôle « RoleInconnu » n\'existe pas.']);
        $this->assertDatabaseMissing('users', ['email' => 'c@ex.test']);

        $this->actingAs($admin)->post(route('users.import'), ['file' => $this->fichierCsv($entete."D,D,d@ex.test,{$ag},,,0,Gestionnaire;Demandeur\n")])
            ->assertRedirect(route('users.index'));
        $this->assertEqualsCanonicalizing(['Gestionnaire', 'Demandeur'], User::where('email', 'd@ex.test')->firstOrFail()->getRoleNames()->all());

        $superAdmin = $this->compte('SuperAdmin');
        $this->actingAs($superAdmin)->post(route('users.import'), ['file' => $this->fichierCsv($entete."E,E,e@ex.test,{$ag},,,0,SuperAdmin\n")])
            ->assertRedirect(route('users.index'));
        $this->assertTrue(User::where('email', 'e@ex.test')->firstOrFail()->hasRole('SuperAdmin'));
    }

    public function test_import_refuse_un_fichier_qui_n_est_pas_un_tableur(): void
    {
        $admin = $this->compte('Admin');

        $this->actingAs($admin)->from('/users-import')->post(route('users.import'), [
            'file' => UploadedFile::fake()->create('script.php', 1, 'application/x-php'),
        ])->assertSessionHasErrors('file');
    }

    // ---------------- Mot de passe ----------------

    public function test_le_changement_de_mot_de_passe_applique_la_politique_et_leve_l_obligation(): void
    {
        $u = $this->compte('Demandeur', ['password' => Hash::make('Ancien#Motdp1'), 'force_password_change' => true]);

        $this->actingAs($u)->put(route('password.update'), ['current_password' => 'Ancien#Motdp1', 'password' => 'faible12',
            'password_confirmation' => 'faible12'])->assertSessionHasErrorsIn('updatePassword', 'password');
        $this->assertTrue(Hash::check('Ancien#Motdp1', $u->fresh()->password));

        $this->actingAs($u->fresh())->put(route('password.update'), ['current_password' => 'Ancien#Motdp1', 'password' => 'Nouveau#Motdp2026',
            'password_confirmation' => 'Nouveau#Motdp2026']);
        $this->assertTrue(Hash::check('Nouveau#Motdp2026', $u->fresh()->password));
        $this->assertFalse((bool) $u->fresh()->force_password_change);
    }
}
